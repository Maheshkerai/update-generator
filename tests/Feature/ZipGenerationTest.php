<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Tests\Feature;

use Mahesh\UpdateGenerator\Services\UpdateGeneratorService;
use Mahesh\UpdateGenerator\Tests\TestCase;

/**
 * Generates real packages from a real Git history and inspects the ZIP files.
 */
final class ZipGenerationTest extends TestCase
{
    private UpdateGeneratorService $service;

    private string $firstCommit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->app->make(UpdateGeneratorService::class);
    }

    /**
     * c0 seed -> R1 (feature + state file) -> R2 (rename + state file, stale ZIPs committed by mistake)
     */
    private function releaseHistory(): void
    {
        $this->firstCommit = $this->seedProject();

        $this->git
            ->write('.update-generator.json', "{\n    \"version\": \"1.0.0\",\n    \"end_commit\": \"" . str_repeat('a', 40) . "\"\n}\n")
            ->write('routes/web.php', "<?php // routes v2\n")
            ->write('app/Services/Billing.php', "<?php // billing\n")
            ->commit('R1: billing', '2026-12-05T10:00:00+0000');

        // Output of earlier runs sitting inside the project (normally git-ignored)
        $this->git
            ->write('storage/app/update_files/Update 0.9.0-to-1.0.0.zip', 'stale-update')
            ->write('storage/app/update_files/New_Installation_V1.0.0.zip', 'stale-install')
            ->run(['add', '-f', 'storage/app/update_files/Update 0.9.0-to-1.0.0.zip']);

        $this->git
            ->move('app/Models/User.php', 'app/Domain/Account.php')
            ->write('.update-generator.json', "{\n    \"version\": \"1.0.1\",\n    \"end_commit\": \"" . str_repeat('b', 40) . "\"\n}\n")
            ->commit('R2: rename User -> Account', '2026-12-10T10:00:00+0000');
    }

    /** @param array<string> $entries @return array<string> files only (no directory entries) */
    private function onlyFiles(array $entries): array
    {
        return array_values(array_filter($entries, fn (string $e) => !str_ends_with($e, '/')));
    }

    private function generateUpdateZip(): string
    {
        return $this->service->generateUpdateByCommitRange($this->firstCommit, 'HEAD', '1.0.0', '1.0.1')[0];
    }

    // ------------------------------------------------------------------ update ZIP

    public function test_update_zip_has_the_documented_nested_structure(): void
    {
        $this->releaseHistory();

        $zip = $this->generateUpdateZip();

        $this->assertSame('Update 1.0.0-to-1.0.1.zip', basename($zip));
        $this->assertSame(['source_code.zip', 'version_info.php'], $this->zipEntries($zip));
        $this->assertSame(
            "<?php\nreturn array('current_version' => '1.0.0','update_version' => '1.0.1');",
            $this->zipContents($zip, 'version_info.php')
        );
    }

    public function test_update_zip_contains_changed_files_and_the_start_commits_files(): void
    {
        $this->releaseHistory();

        // start = the seed commit itself, so ITS files must be part of the update
        $files = $this->onlyFiles($this->updateSourceEntries($this->generateUpdateZip()));

        $this->assertContains('routes/web.php', $files);
        $this->assertContains('app/Services/Billing.php', $files);
        $this->assertContains('app/Http/Controllers/HomeController.php', $files, 'file introduced by the start commit');
        $this->assertContains('composer.json', $files);
        // add_update_file entries bypass the exclusions on purpose
        $this->assertContains('vendor/autoload.php', $files);
        $this->assertContains('vendor/composer/installed.json', $files);
    }

    public function test_existing_update_exclusions_still_apply(): void
    {
        $this->releaseHistory();

        $files = $this->onlyFiles($this->updateSourceEntries($this->generateUpdateZip()));

        foreach (['README.md', '.gitignore', 'tests/ExampleTest.php', '.env'] as $excluded) {
            $this->assertNotContains($excluded, $files, "{$excluded} is in exclude_update");
        }
    }

    public function test_wildcard_patterns_in_exclude_update_still_work(): void
    {
        $this->releaseHistory();
        config(['update-generator.exclude_update' => array_merge(config('update-generator.exclude_update'), ['routes/*'])]);

        $files = $this->onlyFiles($this->updateSourceEntries($this->generateUpdateZip()));

        $this->assertNotContains('routes/web.php', $files);
        $this->assertContains('app/Services/Billing.php', $files);
    }

    public function test_state_file_is_never_in_the_update_zip_even_though_it_is_committed_and_changed(): void
    {
        $this->releaseHistory();

        $files = $this->onlyFiles($this->updateSourceEntries($this->generateUpdateZip()));

        $this->assertNotContains('.update-generator.json', $files);
    }

    public function test_state_file_and_generated_zips_are_excluded_even_with_an_outdated_published_config(): void
    {
        $this->releaseHistory();
        // A published config from before this feature: no state file, no output directory entries.
        config(['update-generator.exclude_update' => ['.env']]);

        $files = $this->onlyFiles($this->updateSourceEntries($this->generateUpdateZip()));

        $this->assertNotContains('.update-generator.json', $files);
        $this->assertSame([], array_filter($files, fn ($f) => str_starts_with($f, 'storage/app/update_files')), 'committed ZIPs must not be repackaged');
        $this->assertContains('app/Services/Billing.php', $files, 'sanity: normal files still packaged');
    }

    public function test_renamed_file_is_packaged_at_its_new_path_with_the_working_tree_content_and_without_the_old_path(): void
    {
        $this->releaseHistory();

        $zip = $this->generateUpdateZip();
        $files = $this->onlyFiles($this->updateSourceEntries($zip));

        $this->assertContains('app/Domain/Account.php', $files);
        $this->assertNotContains('app/Models/User.php', $files);

        $inner = $this->makeTempDir('ug_inner_') . '/source_code.zip';
        file_put_contents($inner, $this->zipContents($zip, 'source_code.zip'));
        $this->assertSame("<?php // user v1\n", $this->zipContents($inner, 'app/Domain/Account.php'));
    }

    public function test_no_duplicate_entries_in_update_zip(): void
    {
        $this->releaseHistory();

        $entries = $this->updateSourceEntries($this->generateUpdateZip());

        $this->assertSame($entries, array_values(array_unique($entries)));
    }

    // ------------------------------------------------------------------ fresh installation ZIP

    public function test_fresh_install_zip_contains_the_project_and_sanitizes_env(): void
    {
        $this->releaseHistory();

        $zip = $this->service->generateNewInstallation('1.0.1')[0];

        $this->assertSame('New_Installation_V1.0.1.zip', basename($zip));

        $entries = $this->zipEntries($zip);
        foreach (['app/Domain/Account.php', 'composer.json', 'artisan', 'vendor/autoload.php', 'routes/web.php', '.gitignore'] as $expected) {
            $this->assertContains($expected, $entries);
        }

        $env = $this->zipContents($zip, '.env');
        $this->assertStringNotContainsString('hunter2', $env);
        $this->assertStringContainsString('DB_PASSWORD=', $env);
        $this->assertStringContainsString('CUSTOM=keep', $env, 'non-sanitized variables are untouched');
    }

    public function test_fresh_install_zip_does_not_contain_old_zip_files(): void
    {
        $this->releaseHistory();
        $this->assertFileExists($this->outputDir() . '/New_Installation_V1.0.0.zip', 'precondition: an old ZIP is lying in the output directory');

        $zip = $this->service->generateNewInstallation('1.0.1')[0];
        $entries = $this->zipEntries($zip);

        $this->assertSame(
            [],
            array_values(array_filter($entries, fn ($e) => str_contains($e, 'update_files') || str_ends_with($e, '.zip'))),
            'previously generated ZIPs (or their directory) leaked into the fresh installation'
        );
        $this->assertContains('storage/app/', $entries, 'rest of storage/app is still there');
    }

    public function test_fresh_install_zip_is_independent_of_how_many_releases_were_generated_before(): void
    {
        $this->releaseHistory();

        $first = $this->service->generateNewInstallation('1.0.1')[0];
        $sizeAfterFirst = filesize($first);
        $this->service->generateNewInstallation('1.0.2');
        $third = $this->service->generateNewInstallation('1.0.3')[0];

        $this->assertSame($this->zipEntries($first), $this->zipEntries($third), 'ZIP must not grow with every release');
        $this->assertEqualsWithDelta($sizeAfterFirst, filesize($third), 64);
    }

    public function test_state_file_is_excluded_from_fresh_installs(): void
    {
        $this->releaseHistory();

        $zip = $this->service->generateNewInstallation('1.0.1')[0];

        $this->assertNotContains('.update-generator.json', $this->zipEntries($zip));
    }

    public function test_fresh_install_exclusions_hold_with_an_outdated_published_config(): void
    {
        $this->releaseHistory();
        config(['update-generator.exclude_new' => ['storage/logs/*', '.git']]);

        $entries = $this->zipEntries($this->service->generateNewInstallation('1.0.1')[0]);

        $this->assertSame([], array_values(array_filter($entries, fn ($e) => str_contains($e, 'update_files'))));
        $this->assertNotContains('.update-generator.json', $entries);
    }

    public function test_a_custom_relative_output_directory_is_excluded_automatically(): void
    {
        $this->releaseHistory();
        config([
            'update-generator.output_directory' => 'storage/releases',
            'update-generator.exclude_new' => [],
        ]);

        $this->service->generateNewInstallation('1.0.1');
        $entries = $this->zipEntries($this->service->generateNewInstallation('1.0.2')[0]);

        $this->assertSame([], array_values(array_filter($entries, fn ($e) => str_contains($e, 'storage/releases'))));
    }

    public function test_an_absolute_output_directory_inside_the_project_is_excluded_automatically(): void
    {
        $this->releaseHistory();
        config([
            'update-generator.output_directory' => $this->projectPath . '/storage/absolute_out',
            'update-generator.exclude_new' => [],
        ]);

        $this->service->generateNewInstallation('1.0.1');
        $entries = $this->zipEntries($this->service->generateNewInstallation('1.0.2')[0]);

        $this->assertSame([], array_values(array_filter($entries, fn ($e) => str_contains($e, 'absolute_out'))));
    }

    public function test_existing_fresh_install_exclusions_still_work(): void
    {
        $this->releaseHistory();

        $entries = $this->zipEntries($this->service->generateNewInstallation('1.0.1')[0]);

        // `storage/logs/*` empties the directory but keeps it
        $this->assertContains('storage/logs/', $entries);
        $this->assertNotContains('storage/logs/laravel.log', $entries);
        $this->assertNotContains('storage/logs/.gitignore', $entries);
        $this->assertNotContains('.git/HEAD', $entries);
    }

    // ------------------------------------------------------------------ both

    public function test_both_packages_in_one_run_do_not_package_each_other(): void
    {
        $this->releaseHistory();

        $files = $this->service->generateBothByCommitRange($this->firstCommit, 'HEAD', '1.0.0', '1.0.1');

        $this->assertCount(2, $files);
        $this->assertFileExists($files[0]);
        $this->assertFileExists($files[1]);

        // the update ZIP was created *before* the fresh install – it must not be inside it
        $this->assertSame('Update 1.0.0-to-1.0.1.zip', basename($files[0]));
        $this->assertNotContains(
            'storage/app/update_files/Update 1.0.0-to-1.0.1.zip',
            $this->zipEntries($files[1])
        );
        $this->assertSame([], array_filter($this->zipEntries($files[1]), fn ($e) => str_ends_with($e, '.zip')));
    }

    public function test_date_mode_generates_the_same_kind_of_update(): void
    {
        $this->releaseHistory();

        $zip = $this->service->generateUpdate('2026-12-05', '2026-12-10', '1.0.0', '1.0.1')[0];
        $files = $this->onlyFiles($this->updateSourceEntries($zip));

        $this->assertContains('app/Services/Billing.php', $files, 'commit on the start date');
        $this->assertContains('app/Domain/Account.php', $files, 'commit on the end date');
        $this->assertNotContains('app/Http/Controllers/HomeController.php', $files, 'seed commit is before the window');
    }
}
