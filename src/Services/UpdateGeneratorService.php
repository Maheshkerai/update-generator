<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Mahesh\UpdateGenerator\Exceptions\DependencyRestoreException;
use Mahesh\UpdateGenerator\Exceptions\GitException;
use Mahesh\UpdateGenerator\Exceptions\UpdateGeneratorException;

final class UpdateGeneratorService
{
    /** Nesting level of withDependencyRestoration(); 0 = no generation attempt running. */
    private int $lifecycleDepth = 0;

    /** Production vendor build + cache clear already done in this attempt. */
    private bool $buildEnvironmentPrepared = false;

    private ?DependencyRestoreException $lastDependencyRestoreFailure = null;

    public function __construct(
        private readonly GitService $gitService,
        private readonly FileService $fileService
    ) {}

    /**
     * Run a generation attempt and ALWAYS restore the developer's Composer
     * dependencies afterwards (`composer install`), whether the callback
     * succeeds or throws.
     *
     * Every public generate*() method uses this itself; callers (the Artisan
     * command) wrap it around "generate + save state" so that the state is
     * written after the ZIPs exist and before the restore. Nested calls are
     * pass-through, so `composer install` runs at most once per attempt.
     *
     * Error semantics:
     *  - callback throws, restore ok      -> the original exception propagates
     *  - callback throws, restore fails   -> the ORIGINAL exception still propagates; the restore
     *                                        failure is logged and kept in getLastDependencyRestoreFailure()
     *  - callback ok, restore fails       -> DependencyRestoreException
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     * @throws DependencyRestoreException
     */
    public function withDependencyRestoration(callable $callback): mixed
    {
        if ($this->lifecycleDepth > 0) {
            return $callback();
        }

        // Load what the cleanup path needs while vendor/ is still intact; after a
        // `--no-dev --classmap-authoritative` build nothing new is safe to autoload.
        class_exists(DependencyRestoreException::class);

        $this->lifecycleDepth = 1;
        $this->buildEnvironmentPrepared = false;
        $this->lastDependencyRestoreFailure = null;
        $generationError = null;

        try {
            return $callback();
        } catch (\Throwable $e) {
            $generationError = $e;
            throw $e;
        } finally {
            $this->lifecycleDepth = 0;
            $this->buildEnvironmentPrepared = false;
            $this->restoreDependencies($generationError);
        }
    }

    /**
     * The failure of the last dependency restore, if it failed while the
     * generation itself had already failed (otherwise it is thrown).
     */
    public function getLastDependencyRestoreFailure(): ?DependencyRestoreException
    {
        return $this->lastDependencyRestoreFailure;
    }

    /**
     * @throws DependencyRestoreException when there is no generation error to preserve
     */
    private function restoreDependencies(?\Throwable $generationError): void
    {
        try {
            $this->fileService->restoreDevelopmentVendor();
        } catch (\Throwable $e) {
            $failure = $e instanceof DependencyRestoreException
                ? $e
                : new DependencyRestoreException($e->getMessage(), previous: $e);

            $this->lastDependencyRestoreFailure = $failure;

            if ($generationError === null) {
                throw $failure;
            }

            // Do not let the restore failure replace the original generation error.
            if (config('update-generator.enable_logging', true)) {
                Log::error('Composer dependency restore failed after a failed generation', [
                    'generation_error' => $generationError->getMessage(),
                    'restore_error' => $failure->getMessage()
                ]);
            }
        }
    }

    /**
     * Build the production vendor folder and clear caches - once per attempt
     * (previously this ran twice for "both").
     *
     * @throws UpdateGeneratorException
     */
    private function prepareBuildEnvironment(): void
    {
        if ($this->buildEnvironmentPrepared) {
            return;
        }

        // Flag first: a half-finished production install must still be restored.
        $this->buildEnvironmentPrepared = true;

        // Build production vendor folder (runs before cache clear so bootstrap/cache is rebuilt against it)
        $this->fileService->installProductionVendor();

        // Clear all cache before generating packages
        if (config('update-generator.clear_cache_before_generation', true)) {
            $this->fileService->clearCache();
        }
    }

    /**
     * Generate update package
     *
     * @param string $startDate
     * @param string $endDate
     * @param string $currentVersion
     * @param string $updateVersion
     * @return array<string> Generated file paths
     * @throws GitException|UpdateGeneratorException
     */
    public function generateUpdate(string $startDate, string $endDate, string $currentVersion, string $updateVersion): array
    {
        $this->validateVersions($currentVersion, $updateVersion);

        return $this->withDependencyRestoration(function () use ($startDate, $endDate, $currentVersion, $updateVersion) {
            $changedFiles = $this->gitService->getChangedFiles($startDate, $endDate);

            return $this->processUpdateGeneration(
                $changedFiles,
                $currentVersion,
                $updateVersion,
                ['start_date' => $startDate, 'end_date' => $endDate]
            );
        });
    }

    /**
     * Generate update package by commit range
     *
     * @param string $startRef
     * @param string $endRef
     * @param string $currentVersion
     * @param string $updateVersion
     * @return array<string> Generated file paths
     * @throws GitException|UpdateGeneratorException
     */
    public function generateUpdateByCommitRange(string $startRef, string $endRef, string $currentVersion, string $updateVersion): array
    {
        $this->validateVersions($currentVersion, $updateVersion);

        return $this->withDependencyRestoration(function () use ($startRef, $endRef, $currentVersion, $updateVersion) {
            $changedFiles = $this->gitService->getChangedFilesByRange($startRef, $endRef);

            return $this->processUpdateGeneration(
                $changedFiles,
                $currentVersion,
                $updateVersion,
                ['start_ref' => $startRef, 'end_ref' => $endRef]
            );
        });
    }

    /**
     * Process the core update package generation logic
     *
     * @param array<string> $changedFiles
     * @param string $currentVersion
     * @param string $updateVersion
     * @param array<string, mixed> $logContext
     * @return array<string>
     * @throws UpdateGeneratorException
     */
    private function processUpdateGeneration(array $changedFiles, string $currentVersion, string $updateVersion, array $logContext = []): array
    {
        $this->validateVersions($currentVersion, $updateVersion);

        // Production vendor build + cache clear (once per attempt)
        $this->prepareBuildEnvironment();

        $outputDir = $this->getOutputDirectory();
        $updatePath = $outputDir . '/update_temp';
        $versionInfoPath = $outputDir . '/version_info.php';
        $sourceZipPath = $outputDir . '/source_code.zip';
        $finalZipPath = $outputDir . "/Update {$currentVersion}-to-{$updateVersion}.zip";
        $temporaryPaths = [$updatePath, $sourceZipPath, $versionInfoPath];

        // Leftovers of a crashed earlier run must not leak into this package
        $this->fileService->cleanup($temporaryPaths);

        try {
            if (empty($changedFiles)) {
                throw new UpdateGeneratorException('No files found for the specified range');
            }

            // Copy changed files
            $excludePaths = config('update-generator.exclude_update', []);
            $copiedCount = $this->fileService->copyFiles($changedFiles, $updatePath, $excludePaths);

            if ($copiedCount === 0) {
                throw new UpdateGeneratorException('No files were copied after applying exclusions');
            }

            // Copy composer.json
            $this->fileService->copyFiles(['composer.json'], $updatePath);

            // Create version info file
            $this->fileService->createVersionInfo($currentVersion, $updateVersion, $versionInfoPath);

            // Create source code ZIP
            $this->fileService->createZip($updatePath, $sourceZipPath);

            // Create final nested ZIP
            $this->fileService->createNestedZip($sourceZipPath, $versionInfoPath, $finalZipPath);

            if (config('update-generator.enable_logging', true)) {
                Log::info('Update package generated successfully', array_merge($logContext, [
                    'current_version' => $currentVersion,
                    'update_version' => $updateVersion,
                    'files_processed' => count($changedFiles),
                    'files_copied' => $copiedCount,
                    'final_zip' => $finalZipPath
                ]));
            }

            return [$finalZipPath];
        } finally {
            // Success or failure (any Throwable): never leave temporary files behind
            $this->fileService->cleanup($temporaryPaths);
        }
    }

    /**
     * Generate new installation package
     *
     * @param string $version
     * @return array<string> Generated file paths
     * @throws UpdateGeneratorException
     */
    public function generateNewInstallation(string $version): array
    {
        $this->validateVersion($version);

        return $this->withDependencyRestoration(function () use ($version) {
            // Production vendor build + cache clear (once per attempt)
            $this->prepareBuildEnvironment();

            $outputDir = $this->getOutputDirectory();
            // Use system temp directory to avoid infinite loops
            $newPath = sys_get_temp_dir() . '/laravel_installation_' . uniqid();
            $finalZipPath = $outputDir . "/New_Installation_V{$version}.zip";

            try {
                // Copy all files (the output directory and the state file are always excluded)
                $excludePaths = config('update-generator.exclude_new', []);
                $copiedCount = $this->fileService->copyAllFiles(base_path(), $newPath, $excludePaths);

                if ($copiedCount === 0) {
                    throw new UpdateGeneratorException('No files were copied after applying exclusions');
                }

                // Create ZIP
                $this->fileService->createZip($newPath, $finalZipPath);

                if (config('update-generator.enable_logging', true)) {
                    Log::info('New installation package generated successfully', [
                        'version' => $version,
                        'files_copied' => $copiedCount,
                        'final_zip' => $finalZipPath
                    ]);
                }

                return [$finalZipPath];
            } finally {
                // Success or failure (any Throwable): remove the temporary copy
                $this->fileService->cleanup([$newPath]);
            }
        });
    }

    /**
     * Generate both update and new installation packages
     *
     * @param string $startDate
     * @param string $endDate
     * @param string $currentVersion
     * @param string $updateVersion
     * @return array<string> Generated file paths
     * @throws GitException|UpdateGeneratorException
     */
    public function generateBoth(string $startDate, string $endDate, string $currentVersion, string $updateVersion): array
    {
        $this->validateVersions($currentVersion, $updateVersion);

        // One lifecycle for both packages: one production build, one restore
        return $this->withDependencyRestoration(function () use ($startDate, $endDate, $currentVersion, $updateVersion) {
            $updateFiles = $this->generateUpdate($startDate, $endDate, $currentVersion, $updateVersion);
            $installationFiles = $this->generateNewInstallation($updateVersion);

            return array_merge($updateFiles, $installationFiles);
        });
    }

    /**
     * Generate both update and new installation packages by commit range
     *
     * @param string $startRef
     * @param string $endRef
     * @param string $currentVersion
     * @param string $updateVersion
     * @return array<string> Generated file paths
     * @throws GitException|UpdateGeneratorException
     */
    public function generateBothByCommitRange(string $startRef, string $endRef, string $currentVersion, string $updateVersion): array
    {
        $this->validateVersions($currentVersion, $updateVersion);

        // One lifecycle for both packages: one production build, one restore
        return $this->withDependencyRestoration(function () use ($startRef, $endRef, $currentVersion, $updateVersion) {
            $updateFiles = $this->generateUpdateByCommitRange($startRef, $endRef, $currentVersion, $updateVersion);
            $installationFiles = $this->generateNewInstallation($updateVersion);

            return array_merge($updateFiles, $installationFiles);
        });
    }

    /**
     * Get output directory
     *
     * @return string
     */
    private function getOutputDirectory(): string
    {
        $outputDir = config('update-generator.output_directory', 'storage/app/update_files');
        
        // Convert relative path to absolute if needed
        if (!str_starts_with($outputDir, '/')) {
            $outputDir = base_path($outputDir);
        }

        File::ensureDirectoryExists($outputDir);
        
        return $outputDir;
    }

    /**
     * Validate version format
     *
     * @param string $version
     * @throws UpdateGeneratorException
     */
    public function validateVersion(string $version): void
    {
        if (empty($version) || !preg_match('/^[\d.]+$/', $version)) {
            throw new UpdateGeneratorException('Invalid version format. Use format like 1.0.0');
        }
    }

    /**
     * Validate both versions
     *
     * @param string $currentVersion
     * @param string $updateVersion
     * @throws UpdateGeneratorException
     */
    public function validateVersions(string $currentVersion, string $updateVersion): void
    {
        $this->validateVersion($currentVersion);
        $this->validateVersion($updateVersion);

        if ($currentVersion === $updateVersion) {
            throw new UpdateGeneratorException('Current version and update version cannot be the same');
        }
    }
} 