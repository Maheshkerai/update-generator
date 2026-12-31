<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Tests\Feature;

use Illuminate\Support\Facades\Log;
use Mahesh\UpdateGenerator\Exceptions\DependencyRestoreException;
use Mahesh\UpdateGenerator\Exceptions\GitException;
use Mahesh\UpdateGenerator\Exceptions\UpdateGeneratorException;
use Mahesh\UpdateGenerator\Services\UpdateGeneratorService;
use Mahesh\UpdateGenerator\Tests\TestCase;

/**
 * `composer install --no-dev` destroys the developer's dev dependencies; these
 * tests prove they are restored, exactly once, whatever happens.
 *
 * Composer itself is a real process (a fake script, see FakeComposer) so the
 * production code path - proc_open, cwd, exit code, output - is the real one.
 */
final class ComposerRestorationTest extends TestCase
{
    private UpdateGeneratorService $service;

    private string $firstCommit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->app->make(UpdateGeneratorService::class);
        $this->firstCommit = $this->seedProject();
        $this->git->write('app/Feature.php', "<?php // feature\n")->commit('feature', '2026-12-05T10:00:00+0000');
    }

    private function devMarker(): string
    {
        return $this->projectPath . '/vendor/dev-only/marker.txt';
    }

    /** @return array<string> */
    private function leftoverTemporaryPaths(): array
    {
        $found = [];

        foreach (['update_temp', 'source_code.zip', 'version_info.php'] as $name) {
            if (file_exists($this->outputDir() . '/' . $name)) {
                $found[] = $this->outputDir() . '/' . $name;
            }
        }

        return array_merge($found, glob(sys_get_temp_dir() . '/laravel_installation_*') ?: []);
    }

    /** Makes the file-processing step fail with 'No files were copied after applying exclusions'. */
    private function makeEveryChangedFileExcluded(): void
    {
        config([
            'update-generator.exclude_update' => ['app', 'composer.json', 'routes', 'config', 'vendor', 'artisan', '.gitignore', 'README.md', 'tests', 'storage', '.env'],
            'update-generator.add_update_file' => [],
        ]);
    }

    private function generateUpdate(): array
    {
        return $this->service->generateUpdateByCommitRange($this->firstCommit, 'HEAD', '1.0.0', '1.0.1');
    }

    // ------------------------------------------------------------------ D1 success

    public function test_dependencies_are_restored_after_a_successful_generation(): void
    {
        $files = $this->generateUpdate();

        $this->assertFileExists($files[0]);

        $calls = $this->composer->calls();
        $this->assertCount(2, $calls);
        $this->assertContains('--no-dev', $calls[0]['args'], 'production build first');
        $this->assertSame(['install', '--no-interaction', '--no-progress'], $calls[1]['args'], 'plain `composer install` last');
        $this->assertSame($this->projectPath, $calls[1]['cwd'], 'restored in the project root');
        $this->assertFileExists($this->devMarker(), 'dev dependencies are back');
    }

    public function test_both_packages_cause_one_production_build_and_one_restore(): void
    {
        $this->service->generateBothByCommitRange($this->firstCommit, 'HEAD', '1.0.0', '1.0.1');

        $this->assertCount(1, $this->composer->productionCalls(), 'production vendor is built once per attempt');
        $this->assertCount(1, $this->composer->restoreCalls(), '`composer install` runs once per attempt');
        $this->assertFileExists($this->devMarker());
    }

    public function test_fresh_installation_alone_also_restores(): void
    {
        $this->service->generateNewInstallation('1.0.1');

        $this->assertCount(1, $this->composer->productionCalls());
        $this->assertCount(1, $this->composer->restoreCalls());
        $this->assertFileExists($this->devMarker());
    }

    public function test_the_package_is_built_without_dev_dependencies_while_generating(): void
    {
        $this->service->generateNewInstallation('1.0.1');

        // vendor/dev-only is untracked in the fixture, and `--no-dev` removed it before packaging
        $zip = $this->outputDir() . '/New_Installation_V1.0.1.zip';
        $this->assertNotContains('vendor/dev-only/marker.txt', $this->zipEntries($zip));
        $this->assertContains('vendor/autoload.php', $this->zipEntries($zip));
    }

    // ------------------------------------------------------------------ D2 / D3 failures

    public function test_dependencies_are_restored_after_zip_creation_fails(): void
    {
        // A non-empty directory sits where the final ZIP must be written.
        mkdir($this->outputDir() . '/Update 1.0.0-to-1.0.1.zip', 0777, true);
        file_put_contents($this->outputDir() . '/Update 1.0.0-to-1.0.1.zip/blocker.txt', 'x');

        try {
            $this->generateUpdate();
            $this->fail('ZIP creation was supposed to fail');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(DependencyRestoreException::class, $e);
        }

        $this->assertCount(1, $this->composer->productionCalls());
        $this->assertCount(1, $this->composer->restoreCalls());
        $this->assertFileExists($this->devMarker());
        $this->assertSame([], $this->leftoverTemporaryPaths());
    }

    public function test_dependencies_are_restored_after_an_exception_during_file_processing(): void
    {
        $this->makeEveryChangedFileExcluded();

        try {
            $this->generateUpdate();
            $this->fail('expected an exception');
        } catch (UpdateGeneratorException $e) {
            $this->assertSame('No files were copied after applying exclusions', $e->getMessage());
        }

        $this->assertCount(1, $this->composer->restoreCalls());
        $this->assertFileExists($this->devMarker());
        $this->assertSame([], $this->leftoverTemporaryPaths());
    }

    public function test_dependencies_are_restored_after_a_fresh_installation_fails(): void
    {
        config(['update-generator.exclude_new' => ['app', 'bootstrap', 'config', 'database', 'lang', 'public', 'resources', 'routes', 'storage', 'tests', 'vendor', '.env', '.gitignore', 'artisan', 'composer.json', 'README.md']]);

        $this->expectException(UpdateGeneratorException::class);

        try {
            $this->service->generateNewInstallation('1.0.1');
        } finally {
            $this->assertCount(1, $this->composer->restoreCalls());
            $this->assertFileExists($this->devMarker());
            $this->assertSame([], $this->leftoverTemporaryPaths());
        }
    }

    public function test_dependencies_are_restored_after_a_git_failure(): void
    {
        try {
            $this->service->generateUpdateByCommitRange('no-such-ref', 'HEAD', '1.0.0', '1.0.1');
            $this->fail('expected GitException');
        } catch (GitException $e) {
            $this->assertStringContainsString('no-such-ref', $e->getMessage());
        }

        $this->assertCount(0, $this->composer->productionCalls(), 'failed before the vendor folder was touched');
        $this->assertCount(1, $this->composer->restoreCalls(), 'restore is unconditional once an attempt has started');
    }

    public function test_dependencies_are_restored_when_the_production_build_itself_fails(): void
    {
        $this->composer->failProduction();

        try {
            $this->generateUpdate();
            $this->fail('expected UpdateGeneratorException');
        } catch (UpdateGeneratorException $e) {
            $this->assertStringContainsString('Composer production install failed (exit code 2)', $e->getMessage());
        }

        $this->assertCount(1, $this->composer->restoreCalls(), 'a half-finished --no-dev run must be repaired');
        $this->assertFileExists($this->devMarker());
    }

    public function test_invalid_input_does_not_run_composer_at_all(): void
    {
        try {
            $this->service->generateNewInstallation('not-a-version');
            $this->fail('expected exception');
        } catch (UpdateGeneratorException) {
        }

        try {
            $this->service->generateUpdateByCommitRange('a', 'b', '1.0.0', '1.0.0');
            $this->fail('expected exception');
        } catch (UpdateGeneratorException) {
        }

        $this->assertSame([], $this->composer->calls());
    }

    // ------------------------------------------------------------------ D4 / D5 restore failures

    public function test_a_failed_restore_after_a_successful_generation_is_reported(): void
    {
        $this->composer->failRestore();

        try {
            $this->generateUpdate();
            $this->fail('expected DependencyRestoreException');
        } catch (DependencyRestoreException $e) {
            $this->assertSame(2, $e->getExitCode());
            $this->assertStringContainsString('exit code 2', $e->getMessage());
            $this->assertStringContainsString('composer install', $e->getMessage());
            $this->assertStringContainsString('fake composer restore output', $e->getComposerOutput());
            $this->assertStringContainsString('simulated failure', $e->getComposerOutput());
            $this->assertStringContainsString('install --no-interaction --no-progress', (string) $e->getComposerCommand());
        }

        // the packages themselves were produced
        $this->assertFileExists($this->outputDir() . '/Update 1.0.0-to-1.0.1.zip');
        $this->assertFileDoesNotExist($this->devMarker(), 'and the developer really is left without dev dependencies');
        $this->assertSame($this->service->getLastDependencyRestoreFailure()?->getExitCode(), 2);
    }

    public function test_the_original_generation_error_is_not_replaced_by_a_restore_failure(): void
    {
        $this->composer->failRestore();
        $this->makeEveryChangedFileExcluded();

        try {
            $this->generateUpdate();
            $this->fail('expected the ORIGINAL exception');
        } catch (UpdateGeneratorException $e) {
            $this->assertSame('No files were copied after applying exclusions', $e->getMessage());
        }

        $failure = $this->service->getLastDependencyRestoreFailure();
        $this->assertInstanceOf(DependencyRestoreException::class, $failure, 'the restore failure is still reported, separately');
        $this->assertSame(2, $failure->getExitCode());
        $this->assertCount(1, $this->composer->restoreCalls(), 'no retry loop');
    }

    public function test_restore_failure_state_does_not_leak_into_the_next_attempt(): void
    {
        $this->composer->failRestore();
        try {
            $this->generateUpdate();
        } catch (DependencyRestoreException) {
        }
        $this->assertNotNull($this->service->getLastDependencyRestoreFailure());

        $this->composer->heal();

        $this->generateUpdate();

        $this->assertNull($this->service->getLastDependencyRestoreFailure());
        $this->assertCount(2, $this->composer->restoreCalls(), 'the service can be reused after a failure');
        $this->assertFileExists($this->devMarker());
    }

    public function test_nested_lifecycles_restore_exactly_once(): void
    {
        $result = $this->service->withDependencyRestoration(function () {
            return $this->service->withDependencyRestoration(fn () => 'inner');
        });

        $this->assertSame('inner', $result);
        $this->assertCount(1, $this->composer->restoreCalls());
    }

    public function test_the_callback_exception_is_rethrown_unchanged(): void
    {
        $original = new \DomainException('boom');

        try {
            $this->service->withDependencyRestoration(function () use ($original) {
                throw $original;
            });
            $this->fail('expected exception');
        } catch (\DomainException $e) {
            $this->assertSame($original, $e);
        }

        $this->assertCount(1, $this->composer->restoreCalls());
    }

    // ------------------------------------------------------------------ logging & cleanup

    public function test_composer_command_exit_status_and_output_are_logged(): void
    {
        config(['update-generator.enable_logging' => true]);
        Log::spy();

        $this->generateUpdate();

        Log::shouldHaveReceived('info')->withArgs(function ($message, $context = []) {
            return $message === 'Composer dependencies restored'
                && $context['return_code'] === 0
                && str_contains($context['command'], 'install --no-interaction --no-progress')
                && str_contains($context['output'], 'fake composer restore output');
        })->once();
    }

    public function test_a_failed_restore_is_logged_with_exit_status_and_output(): void
    {
        config(['update-generator.enable_logging' => true]);
        $this->composer->failRestore();
        Log::spy();

        try {
            $this->generateUpdate();
        } catch (DependencyRestoreException) {
        }

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) {
            return $message === 'Composer dependency restore failed'
                && $context['return_code'] === 2
                && str_contains($context['output'], 'simulated failure');
        })->once();
    }

    public function test_temporary_files_are_removed_after_success(): void
    {
        $this->service->generateBothByCommitRange($this->firstCommit, 'HEAD', '1.0.0', '1.0.1');

        $this->assertSame([], $this->leftoverTemporaryPaths());
        $this->assertSame(
            ['New_Installation_V1.0.1.zip', 'Update 1.0.0-to-1.0.1.zip'],
            array_values(array_diff(scandir($this->outputDir()), ['.', '..'])),
            'only the two final ZIPs remain in the output directory'
        );
    }

    public function test_leftovers_of_a_crashed_earlier_run_do_not_leak_into_the_next_package(): void
    {
        mkdir($this->outputDir() . '/update_temp/stale', 0777, true);
        file_put_contents($this->outputDir() . '/update_temp/stale/old-file.php', 'from a crashed run');

        $zip = $this->generateUpdate()[0];

        $inner = $this->makeTempDir('ug_inner_') . '/source_code.zip';
        file_put_contents($inner, $this->zipContents($zip, 'source_code.zip'));
        $this->assertNotContains('stale/old-file.php', $this->zipEntries($inner));
        $this->assertSame([], $this->leftoverTemporaryPaths());
    }

}
