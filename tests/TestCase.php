<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Tests;

use Illuminate\Support\Facades\File;
use Mahesh\UpdateGenerator\Tests\Support\FakeComposer;
use Mahesh\UpdateGenerator\Tests\Support\GitRepository;
use Mahesh\UpdateGenerator\UpdateGeneratorServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use ZipArchive;

/**
 * Boots a Laravel app whose base_path() is a throw-away project directory, so
 * nothing in these tests can touch a real project, `vendor/` or Git history.
 */
abstract class TestCase extends Orchestra
{
    protected string $projectPath;

    protected GitRepository $git;

    protected FakeComposer $composer;

    /** @var array<string> */
    private array $tempDirs = [];

    /** @var array<string, string|false> */
    private array $previousEnv = [];

    private string|false $previousCwd = false;

    protected function getPackageProviders($app): array
    {
        return [UpdateGeneratorServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Make Git behave the same on every machine (no user/system config).
        foreach (['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1'] as $key => $value) {
            $this->previousEnv[$key] = getenv($key);
            putenv("{$key}={$value}");
        }

        $this->projectPath = $this->makeTempDir('ug_project_');
        $this->app->setBasePath($this->projectPath);

        // `php artisan` is normally launched from the project root.
        $this->previousCwd = getcwd();
        chdir($this->projectPath);

        $this->git = new GitRepository($this->projectPath);
        $this->composer = FakeComposer::install($this->makeTempDir('ug_composer_'));

        config([
            'update-generator.composer_command' => $this->composer->command(),
            'update-generator.enable_logging' => false,
            'update-generator.clear_cache_before_generation' => false,
            'update-generator.output_directory' => 'storage/app/update_files',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->previousCwd !== false) {
            chdir($this->previousCwd);
        }

        foreach ($this->previousEnv as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }

        foreach ($this->tempDirs as $dir) {
            File::deleteDirectory($dir);
        }

        parent::tearDown();
    }

    protected function makeTempDir(string $prefix): string
    {
        $dir = realpath(sys_get_temp_dir()) . '/' . $prefix . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    /**
     * A small but realistic Laravel-like project, initial commit on 2026-11-01.
     * Returns the SHA of that first commit.
     */
    protected function seedProject(): string
    {
        $this->git->init();

        $this->git
            ->write('.gitignore', "/vendor\n/.env\n/storage/logs/*\n/storage/app/update_files\n")
            ->write('composer.json', '{"name":"acme/app","require":{}}')
            ->write('artisan', '#!/usr/bin/env php')
            ->write('app/Models/User.php', "<?php // user v1\n")
            ->write('app/Http/Controllers/HomeController.php', "<?php // home v1\n")
            ->write('config/app.php', "<?php return [];\n")
            ->write('routes/web.php', "<?php // routes v1\n")
            ->write('README.md', "# app\n")
            ->write('tests/ExampleTest.php', "<?php // test\n");

        // Ignored / untracked runtime files that exist on a developer machine.
        $this->git
            ->write('.env', "APP_KEY=base64:secret\nDB_PASSWORD=hunter2\nCUSTOM=keep\n")
            ->write('vendor/autoload.php', "<?php // autoload\n")
            ->write('vendor/composer/installed.json', '{}')
            ->write('vendor/dev-only/marker.txt', 'dev')
            ->write('storage/logs/laravel.log', "log line\n")
            ->write('storage/logs/.gitignore', "*\n")
            ->write('storage/framework/cache/data/.gitignore', "*\n");

        return $this->git->commit('Initial commit', '2026-11-01T09:00:00+0000');
    }

    /** @return array<string> sorted entry names of a ZIP file */
    protected function zipEntries(string $zipPath): array
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true, "Cannot open ZIP {$zipPath}");

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        sort($names);

        return $names;
    }

    protected function zipContents(string $zipPath, string $entry): string
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true, "Cannot open ZIP {$zipPath}");
        $content = $zip->getFromName($entry);
        $zip->close();

        $this->assertNotFalse($content, "Entry {$entry} not found in {$zipPath}");

        return (string) $content;
    }

    /**
     * Entries of the inner `source_code.zip` of an "Update X-to-Y.zip" package.
     *
     * @return array<string>
     */
    protected function updateSourceEntries(string $updateZipPath): array
    {
        $inner = $this->makeTempDir('ug_inner_') . '/source_code.zip';
        file_put_contents($inner, $this->zipContents($updateZipPath, 'source_code.zip'));

        return $this->zipEntries($inner);
    }

    protected function outputDir(): string
    {
        return $this->projectPath . '/storage/app/update_files';
    }
}
