<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Tests\Support;

/**
 * Stand-in for the `composer` executable.
 *
 * It is a real PHP script run through a real process, so the package's
 * proc_open code path is exercised end to end. It records every invocation and
 * mimics the observable effect of Composer on the project:
 *
 *   `--no-dev` run  -> deletes vendor/dev-only/marker.txt   (dev deps gone)
 *   plain `install` -> recreates vendor/dev-only/marker.txt (dev deps back)
 */
final class FakeComposer
{
    private function __construct(private readonly string $dir)
    {
    }

    public static function install(string $dir): self
    {
        file_put_contents($dir . '/composer-fake.php', <<<'PHP'
<?php
$dir = __DIR__;
$args = array_slice($argv, 1);
file_put_contents($dir . '/calls.log', json_encode(['args' => $args, 'cwd' => getcwd()]) . "\n", FILE_APPEND);

$production = in_array('--no-dev', $args, true);
$marker = getcwd() . '/vendor/dev-only/marker.txt';

echo 'fake composer ' . ($production ? 'production' : 'restore') . " output\n";

if (file_exists($dir . '/fail-' . ($production ? 'production' : 'restore'))) {
    echo "fake composer: simulated failure\n";
    exit(2);
}

if ($production) {
    @unlink($marker);
} else {
    @mkdir(dirname($marker), 0777, true);
    file_put_contents($marker, 'dev');
}
exit(0);
PHP);

        return new self($dir);
    }

    /** Value for config('update-generator.composer_command'). */
    public function command(): string
    {
        return escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->dir . '/composer-fake.php');
    }

    public function failProduction(): void
    {
        touch($this->dir . '/fail-production');
    }

    public function failRestore(): void
    {
        touch($this->dir . '/fail-restore');
    }

    /** Make every later invocation succeed again. */
    public function heal(): void
    {
        foreach (['fail-production', 'fail-restore'] as $marker) {
            @unlink($this->dir . '/' . $marker);
        }
    }

    /** @return array<int, array{args: array<string>, cwd: string}> */
    public function calls(): array
    {
        $file = $this->dir . '/calls.log';

        if (!is_file($file)) {
            return [];
        }

        return array_map(
            fn (string $line) => json_decode($line, true),
            array_values(array_filter(explode("\n", (string) file_get_contents($file))))
        );
    }

    /** @return array<int, array{args: array<string>, cwd: string}> */
    public function productionCalls(): array
    {
        return array_values(array_filter($this->calls(), fn ($c) => in_array('--no-dev', $c['args'], true)));
    }

    /** @return array<int, array{args: array<string>, cwd: string}> */
    public function restoreCalls(): array
    {
        return array_values(array_filter($this->calls(), fn ($c) => !in_array('--no-dev', $c['args'], true)));
    }
}
