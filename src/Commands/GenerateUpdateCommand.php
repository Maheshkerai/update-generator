<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Commands;

use Illuminate\Console\Command;
use Mahesh\UpdateGenerator\Exceptions\DependencyRestoreException;
use Mahesh\UpdateGenerator\Exceptions\GitException;
use Mahesh\UpdateGenerator\Exceptions\UpdateGeneratorException;
use Mahesh\UpdateGenerator\Services\GenerationStateService;
use Mahesh\UpdateGenerator\Services\GitService;
use Mahesh\UpdateGenerator\Services\UpdateGeneratorService;

use function Laravel\Prompts\text;
use function Laravel\Prompts\select;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\warning;

final class GenerateUpdateCommand extends Command
{
    protected $signature = 'update:generate 
                            {--start_date= : Start date (YYYY-MM-DD)} 
                            {--end_date= : End date (YYYY-MM-DD)} 
                            {--start_commit= : Starting commit reference (SHA, branch, tag)}
                            {--end_commit= : Ending commit reference (SHA, branch, tag)}
                            {--current_version= : Current version} 
                            {--update_version= : New version}
                            {--type= : Type of package to generate (update, new, both)}';

    protected $description = 'Generate Laravel update and installation packages';

    public function __construct(
        private readonly UpdateGeneratorService $updateGeneratorService,
        private readonly GitService $gitService,
        private readonly GenerationStateService $stateService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $type = null;
        $generatedFiles = [];

        try {
            $startDate = $this->option('start_date');
            $endDate = $this->option('end_date');
            $startCommit = $this->option('start_commit');
            $endCommit = $this->option('end_commit');
            $currentVersion = $this->option('current_version');
            $updateVersion = $this->option('update_version');
            $type = $this->option('type');

            $prompted = false;
            $mode = 'date'; // default mode

            // Values remembered from the last successful generation (.update-generator.json).
            // Only read when something could actually be pre-filled from it.
            $saved = ['start_commit' => null, 'current_version' => null, 'update_version' => null];
            $needsSavedState = !$updateVersion
                || ($type !== 'new' && (!$currentVersion || (!$startCommit && !$startDate)));

            if ($needsSavedState) {
                $saved = $this->loadSavedDefaults();
            }

            // Determine mode if not explicitly provided via options
            if (!$startDate && !$endDate && ($startCommit || $endCommit)) {
                $mode = 'commit';
            }

            // Step 1: Mode Selection (Only if not provided via options)
            if (!$startDate && !$endDate && !$startCommit && !$endCommit) {
                $hasSavedCommit = $saved['start_commit'] !== null;

                $modeChoice = select(
                    label: 'Select filtering method',
                    options: $hasSavedCommit
                        ? [
                            'commit' => 'Commit Range (continue from last generation)',
                            'date' => 'Date Range',
                        ]
                        : [
                            'date' => 'Date Range (Default)',
                            'commit' => 'Commit Range',
                        ],
                    default: $hasSavedCommit ? 'commit' : 'date'
                );
                $mode = $modeChoice;
                $prompted = true;
            }

            // Step 2 & 3: Conditional Inputs + Sequence
            if ($type !== 'new') {
                if ($mode === 'date') {
                    if (!$startDate) {
                        $startDate = $this->promptForDate('Enter start date');
                        $prompted = true;
                    }
                    if (!$endDate) {
                        $endDate = $this->promptForDate('Enter end date');
                        $prompted = true;
                    }
                } else {
                    if (!$startCommit) {
                        $startCommit = text(
                            label: 'Enter the starting commit reference',
                            placeholder: 'SHA',
                            default: $saved['start_commit'] ?? '',
                            hint: $saved['start_commit'] !== null
                                ? 'Pre-filled with the end commit of the last generation (included again, by design)'
                                : 'Supports SHA (full/short)',
                            required: true
                        );
                        $prompted = true;
                    }
                    if (!$endCommit) {
                        $endCommit = text(
                            label: 'Enter the ending commit reference',
                            placeholder: 'SHA, branch, or tag',
                            default: $saved['start_commit'] !== null ? 'HEAD' : '',
                            hint: 'Example: a1b2c3d, main, v1.0.0',
                            required: true
                        );
                        $prompted = true;
                    }
                }

                // Current Version
                if (!$currentVersion) {
                    $currentVersion = $this->promptForVersion('Enter current system version', $saved['current_version']);
                    $prompted = true;
                }
            }

            // Update Version
            if (!$updateVersion) {
                $updateVersion = $this->promptForVersion('Enter update version', $saved['update_version']);
                $prompted = true;
            }

            // Type Selection
            if (!$type) {
                $type = $this->promptForType('Select package type');
                $prompted = true;
            }

            // Summary confirmation for interactive flow
            if ($prompted) {
                $this->newLine();
                info('Confirmation Summary:');
                $this->line("Mode: " . ($mode === 'date' ? 'Date Range' : 'Commit Range'));

                if (in_array($type, ['update', 'both'])) {
                    if ($mode === 'date') {
                        $this->line("Start Date: {$startDate}");
                        $this->line("End Date: {$endDate}");
                    } else {
                        $this->line("Start Commit: " . $this->describeCommit((string) $startCommit));
                        $this->line("End Commit: " . $this->describeCommit((string) $endCommit));
                    }
                    $this->line("Current Version: {$currentVersion}");
                }
                $this->line("Update Version: {$updateVersion}");
                $this->line("Type: {$type}");

                if (!confirm('Proceed with generation?', true)) {
                    warning('Operation cancelled by user.');
                    return self::SUCCESS;
                }
            }

            $this->validateData($type, $startDate, $endDate, $startCommit, $endCommit, $currentVersion, $updateVersion, $mode);

            // Version format is checked here too, so a typo fails before Composer is touched.
            if (in_array($type, ['update', 'both'])) {
                $this->updateGeneratorService->validateVersions($currentVersion, $updateVersion);
            } else {
                $this->updateGeneratorService->validateVersion($updateVersion);
            }

            // Resolve the full SHA that will be saved on success. Done up front so a bad
            // range fails before the (slow, vendor-modifying) package build starts.
            $stateEndCommit = $this->resolveStateEndCommit($type, $mode, $startDate, $endDate, $endCommit);

            info('🚀 Starting package generation...');

            // Generate -> save state, inside one dependency-restoring lifecycle:
            //   state is written only after every requested ZIP exists, and
            //   `composer install` runs afterwards no matter what happened.
            $this->updateGeneratorService->withDependencyRestoration(function () use (
                &$generatedFiles,
                $type,
                $mode,
                $startDate,
                $endDate,
                $startCommit,
                $endCommit,
                $currentVersion,
                $updateVersion,
                $stateEndCommit
            ) {
                $generatedFiles = match ($type) {
                    'update' => $mode === 'date'
                        ? $this->updateGeneratorService->generateUpdate($startDate, $endDate, $currentVersion, $updateVersion)
                        : $this->updateGeneratorService->generateUpdateByCommitRange($startCommit, $endCommit, $currentVersion, $updateVersion),
                    'new' => $this->updateGeneratorService->generateNewInstallation($updateVersion),
                    'both' => $mode === 'date'
                        ? $this->updateGeneratorService->generateBoth($startDate, $endDate, $currentVersion, $updateVersion)
                        : $this->updateGeneratorService->generateBothByCommitRange($startCommit, $endCommit, $currentVersion, $updateVersion),
                    default => throw new UpdateGeneratorException("Invalid type: {$type}. Use 'update', 'new', or 'both'")
                };

                $this->persistState($updateVersion, $stateEndCommit);
            });

            $this->displayResults($generatedFiles, $type);

            return self::SUCCESS;
        } catch (DependencyRestoreException $e) {
            // Generation (and state saving) succeeded; only the final `composer install` failed.
            if ($generatedFiles !== []) {
                $this->newLine();
                $this->warn('The packages were generated successfully:');
                $this->displayGeneratedFiles($generatedFiles, (string) $type);
            }
            $this->error("❌ Composer Error: {$e->getMessage()}");
            $this->error('Your vendor/ folder is still the production build. Run "composer install" in the project root to restore your dev dependencies.');
            return self::FAILURE;
        } catch (GitException $e) {
            $this->error("❌ Git Error: {$e->getMessage()}");
            $this->reportDependencyRestoreFailure();
            return self::FAILURE;
        } catch (UpdateGeneratorException $e) {
            $this->error("❌ Update Generator Error: {$e->getMessage()}");
            $this->reportDependencyRestoreFailure();
            return self::FAILURE;
        } catch (\Exception $e) {
            $this->error("❌ Unexpected Error: {$e->getMessage()}");
            if (config('app.debug')) {
                $this->error("Stack trace: {$e->getTraceAsString()}");
            }
            $this->reportDependencyRestoreFailure();
            return self::FAILURE;
        }
    }

    /**
     * Pre-fill values from `.update-generator.json`. Invalid or unusable parts are
     * reported and simply not pre-filled (the developer is asked as before).
     *
     * @return array{start_commit: ?string, current_version: ?string, update_version: ?string}
     */
    private function loadSavedDefaults(): array
    {
        $defaults = ['start_commit' => null, 'current_version' => null, 'update_version' => null];

        $state = $this->stateService->load();

        if (!$state->exists) {
            return $defaults;
        }

        foreach ($state->problems as $problem) {
            warning("Saved generation state: {$problem} – falling back to manual input.");
        }

        if ($state->hasVersion()) {
            $defaults['current_version'] = $state->version;
            $defaults['update_version'] = $this->stateService->incrementPatch($state->version);
        }

        if ($state->hasEndCommit()) {
            $resolved = $this->gitService->resolveReference($state->endCommit);

            if ($resolved === null) {
                warning(
                    "Saved generation state: end_commit {$state->endCommit} was not found in this repository "
                        . '(rewritten history or shallow clone?) – falling back to manual input.'
                );
            } else {
                $defaults['start_commit'] = $resolved;
            }
        }

        if ($defaults['start_commit'] !== null || $defaults['update_version'] !== null) {
            note('Using saved state from ' . $this->stateService->getFileName() . ' – values are pre-filled, you can edit them.');
        }

        return $defaults;
    }

    /**
     * Full SHA of the commit this generation ends at, or null if there is none to save.
     *
     * @throws GitException
     */
    private function resolveStateEndCommit(string $type, string $mode, ?string $startDate, ?string $endDate, ?string $endCommit): ?string
    {
        if ($type === 'new') {
            // A fresh install has no range; it contains everything up to HEAD. It must keep
            // working outside a Git repository, so a missing HEAD only means "do not save".
            return $this->gitService->resolveReference('HEAD');
        }

        if ($mode === 'date') {
            return $this->gitService->resolveDateRange((string) $startDate, (string) $endDate)['end'];
        }

        return $this->gitService->resolveReference((string) $endCommit)
            ?? throw new GitException("Ending reference '{$endCommit}' not found");
    }

    /**
     * Save version + ending commit. Only ever called after all ZIPs were created.
     */
    private function persistState(string $updateVersion, ?string $endCommit): void
    {
        $file = $this->stateService->getFileName();

        if ($endCommit === null) {
            warning("{$file} was not updated: the current Git commit could not be determined.");
            return;
        }

        try {
            $this->stateService->save($updateVersion, $endCommit);
        } catch (UpdateGeneratorException $e) {
            // The packages exist; losing the bookkeeping must not turn a good run into a failure.
            warning("Packages were generated, but {$file} could not be saved: {$e->getMessage()}");
            return;
        }

        info("Saved {$file} (version {$updateVersion}, commit " . substr($endCommit, 0, 8) . '). Commit this file to Git so your team continues from here.');
    }

    /**
     * Shown after a failed generation if the dependency restore failed as well.
     */
    private function reportDependencyRestoreFailure(): void
    {
        $failure = $this->updateGeneratorService->getLastDependencyRestoreFailure();

        if ($failure === null) {
            return;
        }

        $this->error("❌ Composer Error (in addition to the error above): {$failure->getMessage()}");
        $this->error('Your vendor/ folder is still the production build. Run "composer install" in the project root to restore your dev dependencies.');
    }

    private function describeCommit(string $reference): string
    {
        $resolved = $this->gitService->resolveReference($reference);

        return $resolved !== null && $resolved !== $reference
            ? "{$reference} ({$this->shortSha($resolved)})"
            : $reference;
    }

    private function shortSha(string $sha): string
    {
        return substr($sha, 0, 8);
    }

    private function promptForDate(string $question): string
    {
        return text(
            label: $question,
            placeholder: 'YYYY-MM-DD',
            hint: 'Enter date in YYYY-MM-DD format (Ensure dates are within repository activity range)',
            validate: fn(string $value) => $this->isValidDate($value)
                ? null
                : 'Invalid date format. Please use YYYY-MM-DD'
        );
    }

    private function promptForVersion(string $question, ?string $default = null): string
    {
        return text(
            label: $question,
            placeholder: 'e.g. 1.0.0',
            default: $default ?? '',
            validate: fn(string $value) => !empty(trim($value))
                ? null
                : 'Version cannot be empty'
        );
    }

    private function promptForType(string $question): string
    {
        return select(
            label: $question,
            options: [
                'both' => 'Both',
                'update' => 'Update',
                'new' => 'New',
            ],
            default: 'both'
        );
    }

    private function isValidDate(?string $date): bool
    {
        if (empty($date)) {
            return false;
        }
        $d = \DateTime::createFromFormat('Y-m-d', $date);
        return $d && $d->format('Y-m-d') === $date;
    }

    /**
     * Validate command inputs
     *
     * @throws UpdateGeneratorException
     */
    private function validateData(
        ?string $type,
        ?string $startDate,
        ?string $endDate,
        ?string $startCommit,
        ?string $endCommit,
        ?string $currentVersion,
        ?string $updateVersion,
        string $mode = 'date'
    ): void {
        if (!in_array($type, ['update', 'new', 'both'])) {
            throw new UpdateGeneratorException("Invalid type: {$type}. Use 'update', 'new', or 'both'");
        }

        if (in_array($type, ['update', 'both'])) {
            if ($mode === 'date') {
                if (!$startDate) {
                    throw new UpdateGeneratorException('Start date is required for update packages in date mode');
                }
                if (!$this->isValidDate($startDate)) {
                    throw new UpdateGeneratorException('Invalid start date format. Please use YYYY-MM-DD');
                }

                if (!$endDate) {
                    throw new UpdateGeneratorException('End date is required for update packages in date mode');
                }
                if (!$this->isValidDate($endDate)) {
                    throw new UpdateGeneratorException('Invalid end date format. Please use YYYY-MM-DD');
                }
            } else {
                if (!$startCommit) {
                    throw new UpdateGeneratorException('Starting commit reference is required for update packages in commit mode');
                }
                if (!$endCommit) {
                    throw new UpdateGeneratorException('Ending commit reference is required for update packages in commit mode');
                }
            }

            if (!$currentVersion) {
                throw new UpdateGeneratorException('Current version is required for update packages');
            }
        }

        if (!$updateVersion) {
            throw new UpdateGeneratorException('Update version is required');
        }
    }

    /**
     * Display generation results
     *
     * @param array<string> $generatedFiles
     * @param string $type
     */
    private function displayResults(array $generatedFiles, string $type): void
    {
        $this->newLine();
        $this->info('✅ Package generation completed successfully!');
        $this->newLine();

        $this->displayGeneratedFiles($generatedFiles, $type);

        // $this->displaySupportFooter();
    }

    /**
     * @param array<string> $generatedFiles
     */
    private function displayGeneratedFiles(array $generatedFiles, string $type): void
    {
        $this->table(
            ['Type', 'Generated File'],
            array_map(fn($file) => [$type, basename($file)], $generatedFiles)
        );

        $this->newLine();
        $this->info('📁 Files saved to: ' . dirname($generatedFiles[0]));
    }

    /**
     * Display Buy Me a Coffee support footer (final output line)
     */
    private function displaySupportFooter(): void
    {
        $this->newLine();

        $this->line('  Enjoying Update Generator? Support this project:');

        $this->line('');

        // Yellow highlighted button-style link
        $this->line(
            '  <bg=yellow;fg=black;options=bold> ☕ Buy Me a Coffee </> ' .
                '<fg=yellow;options=bold>→</> ' .
                '<fg=bright-blue;options=underscore>https://buymeacoffee.com/maheshkerai</>'
        );

        $this->newLine();
    }
}
