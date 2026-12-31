<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Tests\Support;

use RuntimeException;

/**
 * Throw-away Git repository used as a realistic fixture.
 *
 * Commit dates are set explicitly so date-range tests are deterministic.
 */
final class GitRepository
{
    public function __construct(public readonly string $path)
    {
    }

    public function init(): self
    {
        $this->run(['init', '-q']);
        $this->run(['config', 'user.name', 'Fixture']);
        $this->run(['config', 'user.email', 'fixture@example.test']);
        $this->run(['config', 'commit.gpgsign', 'false']);

        return $this;
    }

    public function write(string $relativePath, string $content): self
    {
        $full = $this->path . '/' . $relativePath;

        if (!is_dir(dirname($full))) {
            mkdir(dirname($full), 0777, true);
        }

        file_put_contents($full, $content);

        return $this;
    }

    public function move(string $from, string $to): self
    {
        if (!is_dir(dirname($this->path . '/' . $to))) {
            mkdir(dirname($this->path . '/' . $to), 0777, true);
        }

        $this->run(['mv', $from, $to]);

        return $this;
    }

    public function delete(string $relativePath): self
    {
        $this->run(['rm', '-q', '-f', $relativePath]);

        return $this;
    }

    /**
     * Stage everything and commit. $isoDate e.g. "2026-12-01T10:00:00+0000".
     *
     * @return string full SHA of the new commit
     */
    public function commit(string $message, string $isoDate = '2026-01-01T12:00:00+0000'): string
    {
        $this->run(['add', '-A']);
        $this->run(
            ['commit', '-q', '--allow-empty', '-m', $message],
            ['GIT_AUTHOR_DATE' => $isoDate, 'GIT_COMMITTER_DATE' => $isoDate]
        );

        return $this->head();
    }

    public function head(): string
    {
        return trim($this->run(['rev-parse', 'HEAD']));
    }

    /**
     * @param array<string> $args
     * @param array<string,string> $env
     */
    public function run(array $args, array $env = []): string
    {
        $process = proc_open(
            array_merge(['git'], $args),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->path,
            array_merge(getenv(), $env)
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start git');
        }

        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException('git ' . implode(' ', $args) . " failed: {$err}");
        }

        return $out;
    }
}
