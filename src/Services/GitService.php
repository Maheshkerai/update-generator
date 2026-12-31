<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Mahesh\UpdateGenerator\Exceptions\GitException;

final class GitService
{
    private const GIT_COMMAND_TIMEOUT = 300;

    /**
     * Well-known id of the empty tree in SHA-1 repositories. Only used as a
     * fallback; normally the id is asked from Git so SHA-256 repositories work.
     */
    private const EMPTY_TREE_SHA1 = '4b825dc642cb6eb9a060e54bf8d69288fbee4904';

    /**
     * Get changed files between two dates (both dates inclusive).
     *
     * A commit is inside the window when the calendar date of its committer date
     * (in the commit's own recorded timezone, as shown by `git log --date=short`)
     * is >= $startDate and <= $endDate. The files are then the net difference
     * from the parent of the oldest commit in the window up to the newest one.
     *
     * @param string $startDate
     * @param string $endDate
     * @return array<string>
     * @throws GitException
     */
    public function getChangedFiles(string $startDate, string $endDate): array
    {
        $range = $this->resolveDateRange($startDate, $endDate);

        return $this->getFilesFromDiff($range['start'], $range['end'], [
            'start_date' => $startDate,
            'end_date' => $endDate,
            'start_commit' => $range['start'],
            'end_commit' => $range['end'],
        ]);
    }

    /**
     * Get changed files between two commit references (both commits inclusive).
     *
     * @param string $startRef
     * @param string $endRef
     * @return array<string>
     * @throws GitException
     */
    public function getChangedFilesByRange(string $startRef, string $endRef): array
    {
        $this->ensureGitRepository();

        $startCommit = $this->resolveReference($startRef);
        $endCommit = $this->resolveReference($endRef);

        if (!$startCommit) {
            throw new GitException("Starting reference '{$startRef}' not found");
        }

        if (!$endCommit) {
            throw new GitException("Ending reference '{$endRef}' not found");
        }

        $this->validateCommitRange($startCommit, $endCommit);

        return $this->getFilesFromDiff($startCommit, $endCommit, [
            'start_ref' => $startRef,
            'end_ref' => $endRef,
            'start_commit' => $startCommit,
            'end_commit' => $endCommit,
        ]);
    }

    /**
     * Find the oldest and the newest commit (reachable from HEAD) that fall
     * inside the inclusive date window.
     *
     * @return array{start: string, end: string} full commit SHAs
     * @throws GitException
     */
    public function resolveDateRange(string $startDate, string $endDate): array
    {
        [$start, $end] = $this->validateDates($startDate, $endDate);
        $this->ensureGitRepository();

        $output = $this->executeGitCommand(
            ['log', '--topo-order', '--format=%H%x09%cd', '--date=short', 'HEAD']
        );

        if ($output === null) {
            throw new GitException('Unable to read the commit history');
        }

        $inWindow = [];

        foreach (explode("\n", $output) as $line) {
            $parts = explode("\t", trim($line));

            if (count($parts) !== 2) {
                continue;
            }

            // ISO dates compare correctly as strings; both bounds are inclusive.
            if ($parts[1] >= $start && $parts[1] <= $end) {
                $inWindow[] = $parts[0];
            }
        }

        if ($inWindow === []) {
            throw new GitException("No commits found between {$start} and {$end} (inclusive)");
        }

        return [
            'start' => $inWindow[array_key_last($inWindow)],
            'end' => $inWindow[0],
        ];
    }

    /**
     * Get the files changed by every commit from $startCommit to $endCommit,
     * both included.
     *
     * `git diff A B` ignores what A itself introduced, so the comparison base is
     * the parent of the start commit (or the empty tree for a root commit).
     *
     * @param string $startCommit
     * @param string $endCommit
     * @param array<string, mixed> $context
     * @return array<string>
     * @throws GitException
     */
    private function getFilesFromDiff(string $startCommit, string $endCommit, array $context = []): array
    {
        $base = $this->getInclusiveBase($startCommit);

        // ACMR: Added, Copied, Modified, Renamed. -M makes rename detection independent
        // of the user's diff.renames setting; for a rename --name-only prints the NEW
        // path only. -z keeps unusual file names (spaces, quotes, non-ASCII) intact.
        $output = $this->executeGitCommand(
            ['diff', '-z', '--name-only', '--diff-filter=ACMR', '-M', $base, $endCommit, '--']
        );

        if ($output === null) {
            throw new GitException('Failed to get changed files from Git');
        }

        $files = array_values(array_unique(array_filter(explode("\0", $output), fn (string $file) => $file !== '')));

        if (config('update-generator.enable_logging', true)) {
            Log::info('Git changed files retrieved', array_merge($context, [
                'diff_base' => $base,
                'file_count' => count($files),
                'files' => $files
            ]));
        }

        return $files;
    }

    /**
     * Revision to diff against so that $startCommit's own changes are included.
     */
    private function getInclusiveBase(string $startCommit): string
    {
        $parent = $this->executeGitCommand(
            ['rev-parse', '--verify', '--quiet', $startCommit . '^'],
            false
        );

        if ($parent !== null && trim($parent) !== '') {
            return trim($parent);
        }

        // Root commit: compare against the empty tree.
        $emptyTree = $this->executeGitCommand(['hash-object', '-t', 'tree', '--stdin'], false);

        return $emptyTree !== null && trim($emptyTree) !== '' ? trim($emptyTree) : self::EMPTY_TREE_SHA1;
    }

    /**
     * Validate date format and logic
     *
     * @param string $startDate
     * @param string $endDate
     * @return array{0: string, 1: string} normalised Y-m-d dates
     * @throws GitException
     */
    private function validateDates(string $startDate, string $endDate): array
    {
        try {
            $start = Carbon::parse($startDate);
            $end = Carbon::parse($endDate);
        } catch (\Exception) {
            throw new GitException('Invalid date format. Use YYYY-MM-DD format');
        }

        if ($start->isAfter($end)) {
            throw new GitException('Start date cannot be after end date');
        }

        return [$start->format('Y-m-d'), $end->format('Y-m-d')];
    }

    /**
     * Ensure we're in a Git repository
     *
     * @throws GitException
     */
    private function ensureGitRepository(): void
    {
        $output = $this->executeGitCommand(['rev-parse', '--git-dir'], false);

        if ($output === null) {
            throw new GitException('Not a Git repository or Git is not installed');
        }
    }

    /**
     * Resolve git reference (SHA, branch, tag) to full commit hash
     *
     * @param string $ref
     * @return string|null
     */
    public function resolveReference(string $ref): ?string
    {
        $ref = trim($ref);

        // Never let user input be parsed as a git option.
        if ($ref === '' || str_starts_with($ref, '-')) {
            return null;
        }

        // ^{commit} peels annotated tags to the commit they point to.
        $output = $this->executeGitCommand(['rev-parse', '--verify', '--quiet', $ref . '^{commit}'], false);
        $sha = $output === null ? '' : trim($output);

        return $sha !== '' ? $sha : null;
    }

    /**
     * Validate that start commit precedes (or equals) end commit
     *
     * @param string $startCommit
     * @param string $endCommit
     * @throws GitException
     */
    private function validateCommitRange(string $startCommit, string $endCommit): void
    {
        [$exitCode] = $this->runGit(['merge-base', '--is-ancestor', $startCommit, $endCommit]);

        // Exit status 1 is the normal "not an ancestor" answer, anything else is a real error.
        if ($exitCode === 0) {
            return;
        }

        if ($exitCode === 1) {
            throw new GitException("The starting commit '{$startCommit}' is not an ancestor of the ending commit '{$endCommit}'");
        }

        throw new GitException("Unable to compare commits '{$startCommit}' and '{$endCommit}'");
    }

    /**
     * Execute Git command safely
     *
     * @param array<string> $arguments Arguments after `git` (no shell is involved)
     * @param bool $logFailure Log non-zero exits (disable for probes where failure is an answer)
     * @return string|null stdout, or null if Git failed
     */
    private function executeGitCommand(array $arguments, bool $logFailure = true): ?string
    {
        [$returnCode, $output, $error] = $this->runGit($arguments);

        if ($returnCode !== 0) {
            if ($logFailure && config('update-generator.enable_logging', true)) {
                Log::error('Git command failed', [
                    'command' => 'git ' . implode(' ', $arguments),
                    'error' => $error,
                    'return_code' => $returnCode
                ]);
            }
            return null;
        }

        return $output;
    }

    /**
     * Run git in the project directory without going through a shell.
     *
     * @param array<string> $arguments
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private function runGit(array $arguments): array
    {
        $timeout = config('update-generator.git_timeout', self::GIT_COMMAND_TIMEOUT);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open(array_merge(['git'], $arguments), $descriptors, $pipes, base_path());

        if (!is_resource($process)) {
            return [-1, '', 'Unable to start git'];
        }

        // Nothing is ever written to stdin; closing it lets `--stdin` commands see EOF.
        fclose($pipes[0]);

        stream_set_timeout($pipes[1], (int) $timeout);
        stream_set_timeout($pipes[2], (int) $timeout);

        $output = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output, $error];
    }
}
