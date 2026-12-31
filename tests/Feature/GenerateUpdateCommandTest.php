<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Tests\Feature;

use Mahesh\UpdateGenerator\Commands\GenerateUpdateCommand;
use Mahesh\UpdateGenerator\Tests\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Drives the real `update:generate` command (real prompts, real Git, real ZIPs).
 * Interactive answers are fed through the console input stream; an empty answer
 * accepts the prompt's pre-filled default.
 */
final class GenerateUpdateCommandTest extends TestCase
{
    private string $seed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed = $this->seedProject();
        $this->git->write('app/Feature1.php', "<?php // f1\n")->commit('feature 1', '2026-12-05T10:00:00+0000');
    }

    /**
     * @param array<string> $answers interactive answers, in prompt order
     * @param array<string, mixed> $options command options
     * @return array{0: int, 1: string}
     */
    private function runCommand(array $answers = [], array $options = []): array
    {
        $command = $this->app->make(GenerateUpdateCommand::class);
        $command->setLaravel($this->app);

        $tester = new CommandTester($command);
        $tester->setInputs($answers);
        $exitCode = $tester->execute($options, ['interactive' => $answers !== [], 'decorated' => false]);

        return [$exitCode, $tester->getDisplay()];
    }

    /** @return array<string, mixed>|null */
    private function savedState(): ?array
    {
        $file = $this->projectPath . '/.update-generator.json';

        return is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    }

    private function writeState(string $json): void
    {
        file_put_contents($this->projectPath . '/.update-generator.json', $json);
    }

    private function updateZip(string $from, string $to): string
    {
        return $this->outputDir() . "/Update {$from}-to-{$to}.zip";
    }

    /** @return array<string> */
    private function updateFiles(string $from, string $to): array
    {
        return array_values(array_filter(
            $this->updateSourceEntries($this->updateZip($from, $to)),
            fn (string $e) => !str_ends_with($e, '/')
        ));
    }

    /** Answers of a complete manual commit-range run for type "update". */
    private function manualCommitAnswers(string $start, string $end, string $current, string $new): array
    {
        return ['commit', $start, $end, $current, $new, 'update', 'yes'];
    }

    // ------------------------------------------------------------------ A1 / A2 first generation

    public function test_first_generation_asks_everything_and_then_creates_the_state_file(): void
    {
        $this->assertNull($this->savedState(), 'precondition: no state file');

        [$exit, $output] = $this->runCommand($this->manualCommitAnswers($this->seed, 'HEAD', '1.0.0', '1.0.1'));

        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->updateZip('1.0.0', '1.0.1'));
        $this->assertSame(
            ['version' => '1.0.1', 'end_commit' => $this->git->head()],
            $this->savedState(),
            'symbolic HEAD is resolved to the full SHA'
        );
        $this->assertStringNotContainsString('Using saved state', $output);
        $this->assertStringContainsString('Saved .update-generator.json', $output);
    }

    // ------------------------------------------------------------------ A3 / A4 / A5 second generation

    public function test_second_generation_prefills_everything_from_the_saved_state(): void
    {
        $this->runCommand($this->manualCommitAnswers($this->seed, 'HEAD', '1.0.0', '1.0.1'));
        $firstEnd = $this->git->head();

        $this->git->write('app/Feature2.php', "<?php // f2\n")->commit('feature 2', '2026-12-06T10:00:00+0000');
        $secondEnd = $this->git->head();

        // Mode, start commit, end commit, current version, new version: all accepted as pre-filled.
        [$exit, $output] = $this->runCommand(['', '', '', '', '', 'update', 'yes']);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Using saved state from .update-generator.json', $output);
        $this->assertStringContainsString('Start Commit: ' . $firstEnd, $output);
        $this->assertStringContainsString('End Commit: HEAD (' . substr($secondEnd, 0, 8) . ')', $output);
        $this->assertStringContainsString('Current Version: 1.0.1', $output);
        $this->assertStringContainsString('Update Version: 1.0.2', $output, 'patch is incremented');

        $this->assertFileExists($this->updateZip('1.0.1', '1.0.2'));
        $files = $this->updateFiles('1.0.1', '1.0.2');
        $this->assertContains('app/Feature2.php', $files, 'commit after the previous release');
        $this->assertContains('app/Feature1.php', $files, 'previous end commit is the (inclusive) start commit');
        $this->assertNotContains('routes/web.php', $files, 'older history is not repeated');

        $this->assertSame(['version' => '1.0.2', 'end_commit' => $secondEnd], $this->savedState());
    }

    public function test_patch_version_carries_over_double_digits(): void
    {
        $this->writeState(json_encode(['version' => '1.5.9', 'end_commit' => $this->seed]));

        [$exit, $output] = $this->runCommand(['', '', '', '', '', 'update', 'yes']);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Update Version: 1.5.10', $output);
        $this->assertFileExists($this->updateZip('1.5.9', '1.5.10'));
        $this->assertSame('1.5.10', $this->savedState()['version']);
    }

    public function test_prefilled_values_can_be_edited(): void
    {
        $this->writeState(json_encode(['version' => '1.0.0', 'end_commit' => $this->seed]));

        [$exit, $output] = $this->runCommand(['commit', '', 'HEAD', '', '2.0.0', 'update', 'yes']);

        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->updateZip('1.0.0', '2.0.0'));
        $this->assertSame('2.0.0', $this->savedState()['version']);
    }

    public function test_declining_the_confirmation_generates_nothing_and_keeps_the_state(): void
    {
        $original = json_encode(['version' => '1.0.0', 'end_commit' => $this->seed]);
        $this->writeState($original);

        [$exit, $output] = $this->runCommand(['', '', '', '', '', 'update', 'no']);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Operation cancelled', $output);
        $this->assertSame($original, file_get_contents($this->projectPath . '/.update-generator.json'));
        $this->assertSame([], $this->composer->calls(), 'nothing was touched, so nothing needs restoring');
        $this->assertDirectoryDoesNotExist($this->outputDir());
    }

    // ------------------------------------------------------------------ A6 failed generation

    public function test_failed_generation_does_not_advance_the_saved_state(): void
    {
        $original = json_encode(['version' => '1.0.0', 'end_commit' => $this->seed], JSON_PRETTY_PRINT) . "\n";
        $this->writeState($original);
        // Every changed file excluded -> "No files were copied after applying exclusions"
        config([
            'update-generator.exclude_update' => ['app', 'composer.json', 'routes', 'config', 'vendor', 'artisan', '.gitignore', 'README.md', 'tests', 'storage', '.env'],
            'update-generator.add_update_file' => [],
        ]);

        [$exit, $output] = $this->runCommand(['', '', '', '', '', 'both', 'yes']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('No files were copied after applying exclusions', $output);
        $this->assertSame($original, file_get_contents($this->projectPath . '/.update-generator.json'), 'byte-for-byte unchanged');
        $this->assertCount(1, $this->composer->restoreCalls(), 'dependencies restored even though generation failed');
    }

    public function test_state_is_not_saved_when_only_one_of_two_requested_zips_succeeds(): void
    {
        $this->runCommand($this->manualCommitAnswers($this->seed, 'HEAD', '1.0.0', '1.0.1'));
        $saved = $this->savedState();
        $this->git->write('app/Feature2.php', "<?php // f2\n")->commit('feature 2', '2026-12-06T10:00:00+0000');

        // The update ZIP can be written, the fresh installation cannot: the temp copy has nowhere to go.
        config(['update-generator.exclude_new' => ['app', 'bootstrap', 'config', 'database', 'lang', 'public', 'resources', 'routes', 'storage', 'tests', 'vendor', '.env', '.gitignore', 'artisan', 'composer.json', 'README.md']]);

        [$exit] = $this->runCommand(['commit', '', '', '', '', 'both', 'yes']);

        $this->assertSame(1, $exit);
        $this->assertFileExists($this->updateZip('1.0.1', '1.0.2'), 'the update ZIP did get created');
        $this->assertSame($saved, $this->savedState(), 'but the state only advances when ALL requested ZIPs exist');
    }

    public function test_unknown_end_commit_fails_fast_before_the_vendor_folder_is_touched(): void
    {
        [$exit, $output] = $this->runCommand([], [
            '--start_commit' => $this->seed,
            '--end_commit' => 'no-such-branch',
            '--current_version' => '1.0.0',
            '--update_version' => '1.0.1',
            '--type' => 'update',
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString("Ending reference 'no-such-branch' not found", $output);
        $this->assertSame([], $this->composer->productionCalls());
        $this->assertNull($this->savedState());
    }

    // ------------------------------------------------------------------ A7 invalid JSON, A8 invalid commit

    public function test_corrupt_state_file_falls_back_to_manual_input_and_is_repaired_on_success(): void
    {
        $this->writeState('{"version": "1.0.0", "end_comm');

        [$exit, $output] = $this->runCommand($this->manualCommitAnswers($this->seed, 'HEAD', '1.0.0', '1.0.1'));

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('not valid JSON', $output);
        $this->assertStringContainsString('falling back to manual input', $output);
        $this->assertSame(['version' => '1.0.1', 'end_commit' => $this->git->head()], $this->savedState());
    }

    public function test_corrupt_state_file_is_left_alone_when_generation_fails(): void
    {
        $this->writeState('garbage');

        [$exit] = $this->runCommand([], [
            '--start_commit' => $this->seed,
            '--end_commit' => 'no-such-branch',
            '--current_version' => '1.0.0',
            '--update_version' => '1.0.1',
            '--type' => 'update',
        ]);

        $this->assertSame(1, $exit);
        $this->assertSame('garbage', file_get_contents($this->projectPath . '/.update-generator.json'));
    }

    public function test_saved_commit_missing_from_the_repository_falls_back_to_manual_commit_input(): void
    {
        $this->writeState(json_encode(['version' => '1.0.0', 'end_commit' => str_repeat('f', 40)]));

        // Mode default stays `date` (no usable commit), so choose commit explicitly and type the start commit.
        [$exit, $output] = $this->runCommand(['commit', $this->seed, 'HEAD', '', '', 'update', 'yes']);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('was not found in this repository', $output);
        // the valid saved version is still used for the version prompts
        $this->assertFileExists($this->updateZip('1.0.0', '1.0.1'));
    }

    public function test_saved_commit_that_is_not_a_full_sha_is_rejected(): void
    {
        $this->writeState(json_encode(['version' => '1.0.0', 'end_commit' => 'HEAD']));

        [$exit, $output] = $this->runCommand(['commit', $this->seed, 'HEAD', '', '', 'update', 'yes']);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('is not a full commit SHA', $output);
        $this->assertSame($this->git->head(), $this->savedState()['end_commit'], 'repaired with a full SHA');
    }

    public function test_invalid_saved_version_falls_back_to_manual_version_input(): void
    {
        $this->writeState(json_encode(['version' => 'banana', 'end_commit' => $this->seed]));

        [$exit, $output] = $this->runCommand(['', '', '', '3.0.0', '3.0.1', 'update', 'yes']);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('not a valid MAJOR.MINOR.PATCH version', $output);
        $this->assertFileExists($this->updateZip('3.0.0', '3.0.1'));
        $this->assertSame('3.0.1', $this->savedState()['version']);
    }

    // ------------------------------------------------------------------ A9 explicit CLI

    public function test_fully_explicit_options_run_without_prompts_and_ignore_the_saved_state(): void
    {
        $this->writeState(json_encode(['version' => '9.9.9', 'end_commit' => $this->seed]));

        [$exit, $output] = $this->runCommand([], [
            '--start_commit' => substr($this->seed, 0, 10),
            '--end_commit' => 'HEAD',
            '--current_version' => '2.0.0',
            '--update_version' => '2.0.1',
            '--type' => 'update',
        ]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsString('Using saved state', $output);
        $this->assertStringNotContainsString('Confirmation Summary', $output, 'non-interactive runs never asked for confirmation');
        $this->assertFileExists($this->updateZip('2.0.0', '2.0.1'));
        $this->assertContains('composer.json', $this->updateFiles('2.0.0', '2.0.1'));
        $this->assertSame(['version' => '2.0.1', 'end_commit' => $this->git->head()], $this->savedState());
    }

    public function test_explicit_option_wins_over_the_saved_value_while_the_rest_is_prefilled(): void
    {
        $this->writeState(json_encode(['version' => '1.0.0', 'end_commit' => $this->seed]));

        // --update_version given; start/end commit and current version come from the state
        [$exit, $output] = $this->runCommand(['commit', '', '', '', 'update', 'yes'], ['--update_version' => '5.0.0']);

        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->updateZip('1.0.0', '5.0.0'));
        $this->assertSame('5.0.0', $this->savedState()['version']);
    }

    public function test_date_mode_options_keep_working_and_save_the_newest_commit_of_the_window(): void
    {
        $this->git->write('app/Feature2.php', "<?php // f2\n")->commit('feature 2', '2026-12-06T10:00:00+0000');
        $inWindow = $this->git->head();
        $this->git->write('app/Later.php', "<?php // later\n")->commit('later', '2027-02-01T10:00:00+0000');

        [$exit, $output] = $this->runCommand([], [
            '--start_date' => '2026-12-05',
            '--end_date' => '2026-12-06',
            '--current_version' => '1.0.0',
            '--update_version' => '1.0.1',
            '--type' => 'update',
        ]);

        $this->assertSame(0, $exit, $output);
        $files = $this->updateFiles('1.0.0', '1.0.1');
        $this->assertContains('app/Feature1.php', $files, 'start date inclusive');
        $this->assertContains('app/Feature2.php', $files, 'end date inclusive');
        $this->assertSame($inWindow, $this->savedState()['end_commit'], 'the commit the range actually ended at, not HEAD');
    }

    public function test_both_packages_through_the_command(): void
    {
        [$exit, $output] = $this->runCommand([], [
            '--start_commit' => $this->seed,
            '--end_commit' => 'HEAD',
            '--current_version' => '1.0.0',
            '--update_version' => '1.0.1',
            '--type' => 'both',
        ]);

        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->updateZip('1.0.0', '1.0.1'));
        $this->assertFileExists($this->outputDir() . '/New_Installation_V1.0.1.zip');
        $this->assertCount(1, $this->composer->productionCalls());
        $this->assertCount(1, $this->composer->restoreCalls());
        $this->assertNotContains('.update-generator.json', $this->zipEntries($this->outputDir() . '/New_Installation_V1.0.1.zip'));
        $this->assertNotContains('.update-generator.json', $this->updateFiles('1.0.0', '1.0.1'));
    }

    // ------------------------------------------------------------------ type=new

    public function test_fresh_installation_only_saves_head_as_the_baseline_for_the_next_update(): void
    {
        [$exit, $output] = $this->runCommand([], ['--update_version' => '1.0.0', '--type' => 'new']);

        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->outputDir() . '/New_Installation_V1.0.0.zip');
        $this->assertSame(['version' => '1.0.0', 'end_commit' => $this->git->head()], $this->savedState());
    }

    public function test_fresh_installation_still_works_outside_a_git_repository(): void
    {
        $plain = $this->makeTempDir('ug_plain_');
        file_put_contents($plain . '/composer.json', '{"name":"acme/plain","require":{}}');
        mkdir($plain . '/app');
        file_put_contents($plain . '/app/X.php', '<?php');
        $this->app->setBasePath($plain);
        chdir($plain);

        [$exit, $output] = $this->runCommand([], ['--update_version' => '1.0.0', '--type' => 'new']);

        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($plain . '/storage/app/update_files/New_Installation_V1.0.0.zip');
        $this->assertFileDoesNotExist($plain . '/.update-generator.json', 'nothing sensible to save without Git');
        $this->assertStringContainsString('could not be determined', $output);
    }

    // ------------------------------------------------------------------ composer reporting

    public function test_a_failed_restore_after_success_still_saves_state_but_exits_with_failure(): void
    {
        $this->composer->failRestore();

        [$exit, $output] = $this->runCommand([], [
            '--start_commit' => $this->seed,
            '--end_commit' => 'HEAD',
            '--current_version' => '1.0.0',
            '--update_version' => '1.0.1',
            '--type' => 'update',
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('The packages were generated successfully', $output);
        $this->assertStringContainsString('Update 1.0.0-to-1.0.1.zip', $output);
        $this->assertStringContainsString('Composer Error', $output);
        $this->assertStringContainsString('composer install', $output);
        $this->assertStringContainsString('simulated failure', $output, 'Composer output is shown');
        $this->assertSame(['version' => '1.0.1', 'end_commit' => $this->git->head()], $this->savedState(), 'the ZIPs exist, so the release is recorded');
    }

    public function test_when_generation_and_restore_both_fail_both_errors_are_shown_and_state_is_untouched(): void
    {
        $this->composer->failRestore();
        config([
            'update-generator.exclude_update' => ['app', 'composer.json', 'routes', 'config', 'vendor', 'artisan', '.gitignore', 'README.md', 'tests', 'storage', '.env'],
            'update-generator.add_update_file' => [],
        ]);

        [$exit, $output] = $this->runCommand([], [
            '--start_commit' => $this->seed,
            '--end_commit' => 'HEAD',
            '--current_version' => '1.0.0',
            '--update_version' => '1.0.1',
            '--type' => 'update',
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Update Generator Error: No files were copied after applying exclusions', $output, 'original error first');
        $this->assertStringContainsString('Composer Error (in addition to the error above)', $output);
        $this->assertNull($this->savedState());
    }

    public function test_an_unwritable_state_file_only_warns(): void
    {
        // A directory where the file should go makes the atomic rename fail.
        mkdir($this->projectPath . '/.update-generator.json');

        [$exit, $output] = $this->runCommand([], [
            '--start_commit' => $this->seed,
            '--end_commit' => 'HEAD',
            '--current_version' => '1.0.0',
            '--update_version' => '1.0.1',
            '--type' => 'update',
        ]);

        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->updateZip('1.0.0', '1.0.1'));
        $this->assertStringContainsString('could not be saved', $output);
        $this->assertCount(1, $this->composer->restoreCalls());
    }

    public function test_invalid_type_and_missing_values_are_still_validated(): void
    {
        [$exit, $output] = $this->runCommand([], [
            '--start_commit' => $this->seed,
            '--end_commit' => 'HEAD',
            '--current_version' => '1.0.0',
            '--update_version' => '1.0.1',
            '--type' => 'bogus',
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Invalid type: bogus', $output);
    }

    public function test_a_malformed_version_fails_before_composer_is_run(): void
    {
        [$exit, $output] = $this->runCommand([], [
            '--start_commit' => $this->seed,
            '--end_commit' => 'HEAD',
            '--current_version' => '1.0.0',
            '--update_version' => '1.x',
            '--type' => 'update',
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Invalid version format', $output);
        $this->assertSame([], $this->composer->calls(), 'nothing to restore: the vendor folder was never touched');
        $this->assertNull($this->savedState());
    }
}
