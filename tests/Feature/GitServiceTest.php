<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Tests\Feature;

use Mahesh\UpdateGenerator\Exceptions\GitException;
use Mahesh\UpdateGenerator\Services\GitService;
use Mahesh\UpdateGenerator\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Runs the real `git` binary against throw-away repositories with realistic,
 * explicitly dated histories.
 */
final class GitServiceTest extends TestCase
{
    private GitService $gitService;

    /** @var array<string, string> label => full SHA */
    private array $c = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->gitService = new GitService();
    }

    /**
     * c0 (2026-11-01) project seed
     * A  (2026-12-01 00:00:00Z) + a.txt
     * B  (2026-12-10)           + b.txt
     * C  (2026-12-20)           ~ b.txt, + c.txt
     * D  (2026-12-30 23:59:59Z) + d.txt
     * E  (2027-01-02)           + e.txt
     */
    private function linearHistory(): void
    {
        $this->c['c0'] = $this->seedProject();
        $this->c['A'] = $this->git->write('a.txt', "a1\n")->commit('A', '2026-12-01T00:00:00+0000');
        $this->c['B'] = $this->git->write('b.txt', "b1\n")->commit('B', '2026-12-10T10:00:00+0000');
        $this->c['C'] = $this->git->write('b.txt', "b2\n")->write('c.txt', "c1\n")->commit('C', '2026-12-20T10:00:00+0000');
        $this->c['D'] = $this->git->write('d.txt', "d1\n")->commit('D', '2026-12-30T23:59:59+0000');
        $this->c['E'] = $this->git->write('e.txt', "e1\n")->commit('E', '2027-01-02T10:00:00+0000');
    }

    /** @param array<string> $files */
    private function sorted(array $files): array
    {
        sort($files);

        return array_values($files);
    }

    // ---------------------------------------------------------------- commit mode

    public function test_starting_commit_is_included(): void
    {
        $this->linearHistory();

        $files = $this->gitService->getChangedFilesByRange($this->c['A'], $this->c['C']);

        $this->assertContains('a.txt', $files, 'files introduced by the START commit must be included');
    }

    public function test_ending_commit_is_included(): void
    {
        $this->linearHistory();

        $files = $this->gitService->getChangedFilesByRange($this->c['A'], $this->c['C']);

        $this->assertContains('c.txt', $files);
    }

    public function test_intermediate_commits_are_included_and_outside_commits_are_not(): void
    {
        $this->linearHistory();

        $files = $this->gitService->getChangedFilesByRange($this->c['A'], $this->c['C']);

        $this->assertSame(['a.txt', 'b.txt', 'c.txt'], $this->sorted($files));
        $this->assertNotContains('d.txt', $files, 'commit after END must not leak in');
        $this->assertNotContains('routes/web.php', $files, 'commit before START must not leak in');
    }

    public function test_start_and_end_commit_identical_yields_exactly_that_commits_changes(): void
    {
        $this->linearHistory();

        $files = $this->gitService->getChangedFilesByRange($this->c['C'], $this->c['C']);

        $this->assertSame(['b.txt', 'c.txt'], $this->sorted($files));
    }

    public function test_start_may_be_the_root_commit(): void
    {
        $this->linearHistory();

        $files = $this->gitService->getChangedFilesByRange($this->c['c0'], $this->c['A']);

        $this->assertContains('composer.json', $files);
        $this->assertContains('app/Models/User.php', $files);
        $this->assertContains('a.txt', $files);
    }

    public function test_refs_may_be_branches_and_tags_and_short_shas(): void
    {
        $this->linearHistory();
        $this->git->run(['tag', '-a', 'v1', '-m', 'release', $this->c['A']]);
        $this->git->run(['branch', 'feature', $this->c['C']]);

        $files = $this->gitService->getChangedFilesByRange('v1', 'feature');
        $this->assertSame(['a.txt', 'b.txt', 'c.txt'], $this->sorted($files));

        // short SHA of B (inclusive) .. HEAD~2 (= C)
        $files = $this->gitService->getChangedFilesByRange(substr($this->c['B'], 0, 8), 'HEAD~2');
        $this->assertSame(['b.txt', 'c.txt'], $this->sorted($files));
    }

    public function test_start_commit_that_is_not_an_ancestor_is_rejected(): void
    {
        $this->linearHistory();
        $this->git->run(['checkout', '-q', '-b', 'side', $this->c['A']]);
        $side = $this->git->write('side.txt', "s\n")->commit('side', '2026-12-05T10:00:00+0000');
        $this->git->run(['checkout', '-q', '-']);

        $this->expectException(GitException::class);
        $this->expectExceptionMessage('not an ancestor');

        $this->gitService->getChangedFilesByRange($side, $this->c['D']);
    }

    public function test_unknown_references_are_rejected(): void
    {
        $this->linearHistory();

        $this->expectException(GitException::class);
        $this->expectExceptionMessage("Starting reference 'nope' not found");

        $this->gitService->getChangedFilesByRange('nope', 'HEAD');
    }

    public function test_reference_is_not_interpreted_by_a_shell(): void
    {
        $this->linearHistory();
        $marker = $this->projectPath . '/pwned.txt';

        $resolved = $this->gitService->resolveReference('HEAD; touch ' . $marker);

        $this->assertNull($resolved);
        $this->assertFileDoesNotExist($marker);
    }

    public function test_resolve_reference_returns_full_commit_sha(): void
    {
        $this->linearHistory();
        $this->git->run(['tag', '-a', 'v2', '-m', 'release', $this->c['B']]);

        $this->assertSame($this->c['E'], $this->gitService->resolveReference('HEAD'));
        $this->assertSame($this->c['B'], $this->gitService->resolveReference('v2'), 'annotated tag must peel to the commit');
        $this->assertSame($this->c['B'], $this->gitService->resolveReference(substr($this->c['B'], 0, 10)));
        $this->assertNull($this->gitService->resolveReference('does-not-exist'));
    }

    // ---------------------------------------------------------------- date mode

    public function test_date_range_includes_changes_on_both_boundary_dates(): void
    {
        $this->linearHistory();

        // A is committed 2026-12-01 00:00:00, D on 2026-12-30 23:59:59 – the very edges.
        $files = $this->gitService->getChangedFiles('2026-12-01', '2026-12-30');

        $this->assertContains('a.txt', $files, 'start date is inclusive (00:00:00)');
        $this->assertContains('d.txt', $files, 'end date is inclusive (23:59:59)');
        $this->assertSame(['a.txt', 'b.txt', 'c.txt', 'd.txt'], $this->sorted($files));
    }

    public function test_date_range_excludes_the_day_before_and_the_day_after(): void
    {
        $this->linearHistory();
        $this->git->run(['reset', '-q', '--hard', $this->c['c0']]);
        $this->git->write('before.txt', "x\n")->commit('before', '2026-11-30T23:59:59+0000');
        $this->git->write('in.txt', "x\n")->commit('in', '2026-12-15T12:00:00+0000');
        $this->git->write('after.txt', "x\n")->commit('after', '2026-12-31T00:00:00+0000');

        $files = $this->gitService->getChangedFiles('2026-12-01', '2026-12-30');

        $this->assertSame(['in.txt'], $this->sorted($files));
    }

    public function test_date_boundaries_follow_the_calendar_date_recorded_in_the_commit(): void
    {
        $this->c['c0'] = $this->seedProject();
        // 2026-11-30 18:40 UTC, but 2026-12-01 00:10 on the author's clock.
        $this->git->write('early.txt', "x\n")->commit('early', '2026-12-01T00:10:00+0530');
        // 2026-12-31 07:30 UTC, but 2026-12-30 23:30 on the author's clock.
        $this->git->write('late.txt', "x\n")->commit('late', '2026-12-30T23:30:00-0800');

        $files = $this->gitService->getChangedFiles('2026-12-01', '2026-12-30');

        $this->assertSame(['early.txt', 'late.txt'], $this->sorted($files));
    }

    public function test_single_day_date_range(): void
    {
        $this->linearHistory();

        $files = $this->gitService->getChangedFiles('2026-12-10', '2026-12-10');

        $this->assertSame(['b.txt'], $files);
    }

    public function test_date_range_without_commits_is_reported(): void
    {
        $this->linearHistory();

        $this->expectException(GitException::class);
        $this->expectExceptionMessage('No commits found between 2026-06-01 and 2026-06-30');

        $this->gitService->getChangedFiles('2026-06-01', '2026-06-30');
    }

    public function test_start_date_after_end_date_is_rejected(): void
    {
        $this->linearHistory();

        $this->expectException(GitException::class);
        $this->expectExceptionMessage('Start date cannot be after end date');

        $this->gitService->getChangedFiles('2026-12-30', '2026-12-01');
    }

    public function test_resolve_date_range_returns_oldest_and_newest_commit_in_window(): void
    {
        $this->linearHistory();

        $range = $this->gitService->resolveDateRange('2026-12-01', '2026-12-30');

        $this->assertSame($this->c['A'], $range['start']);
        $this->assertSame($this->c['D'], $range['end']);
    }

    // ---------------------------------------------------------------- file statuses

    /** @return array<string, array{0: array<string>}> */
    public static function renameDetectionConfigs(): array
    {
        return [
            'diff.renames default (true)' => [[]],
            'diff.renames=false' => [['config', 'diff.renames', 'false']],
            'diff.renames=copies' => [['config', 'diff.renames', 'copies']],
        ];
    }

    /** @param array<string> $gitConfig */
    #[DataProvider('renameDetectionConfigs')]
    public function test_renamed_file_is_listed_at_its_new_path_only(array $gitConfig): void
    {
        $this->linearHistory();
        if ($gitConfig !== []) {
            $this->git->run($gitConfig);
        }

        $renameCommit = $this->git->move('app/Models/User.php', 'app/Domain/Account.php')
            ->commit('rename User -> Account', '2027-01-03T10:00:00+0000');

        $files = $this->gitService->getChangedFilesByRange($renameCommit, $renameCommit);

        $this->assertSame(['app/Domain/Account.php'], $files);
        $this->assertContains('app/Domain/Account.php', $files, 'renamed file must be in the update');
        $this->assertNotContains('app/Models/User.php', $files, 'old path must not be listed');
        $this->assertCount(count(array_unique($files)), $files, 'no duplicates');
    }

    public function test_rename_with_modification_is_listed_once_at_new_path(): void
    {
        $this->linearHistory();
        $body = "<?php\n" . implode('', array_map(fn ($i) => "// line {$i}\n", range(1, 20)));
        $this->git->write('app/Http/Controllers/HomeController.php', $body)->commit('grow', '2027-01-02T11:00:00+0000');

        // 20 identical lines + 1 new line: well above Git's 50% similarity threshold.
        $commit = $this->git->move('app/Http/Controllers/HomeController.php', 'app/Http/Controllers/DashboardController.php')
            ->write('app/Http/Controllers/DashboardController.php', $body . "// plus a small edit\n")
            ->commit('rename + edit', '2027-01-03T10:00:00+0000');

        $files = $this->gitService->getChangedFilesByRange($commit, $commit);

        $this->assertSame(['app/Http/Controllers/DashboardController.php'], $files);
        $this->assertContains('app/Http/Controllers/DashboardController.php', $files);
        $this->assertNotContains('app/Http/Controllers/HomeController.php', $files);
    }

    public function test_added_modified_and_copied_files_are_listed_and_deleted_files_are_not(): void
    {
        $this->linearHistory();

        $this->git->write('routes/web.php', "<?php // routes v2\n");                  // M
        $this->git->write('app/New.php', "<?php // new\n");                           // A
        $this->git->write('app/Copy.php', "<?php // home v1\n");                      // copy of HomeController
        $this->git->delete('config/app.php');                                         // D
        $commit = $this->git->commit('mixed', '2027-01-03T10:00:00+0000');

        $files = $this->gitService->getChangedFilesByRange($commit, $commit);

        $this->assertSame(['app/Copy.php', 'app/New.php', 'routes/web.php'], $this->sorted($files));
        $this->assertNotContains('config/app.php', $files, 'deleted files are not part of an update package');
    }

    public function test_file_changed_in_many_commits_is_listed_once(): void
    {
        $this->linearHistory();

        $files = $this->gitService->getChangedFilesByRange($this->c['A'], $this->c['C']);

        // b.txt was added in B and edited in C
        $this->assertSame(1, count(array_keys($files, 'b.txt', true)));
    }

    public function test_file_names_with_spaces_and_non_ascii_characters_are_returned_verbatim(): void
    {
        $this->linearHistory();
        $commit = $this->git->write('docs/My File.txt', "x\n")->write('docs/résumé.txt', "x\n")->commit('odd names', '2027-01-03T10:00:00+0000');

        $files = $this->gitService->getChangedFilesByRange($commit, $commit);

        $this->assertSame(['docs/My File.txt', 'docs/résumé.txt'], $this->sorted($files));
    }

    public function test_directory_that_is_not_a_git_repository_is_reported(): void
    {
        // projectPath exists but was never `git init`-ed
        $this->expectException(GitException::class);
        $this->expectExceptionMessage('Not a Git repository');

        $this->gitService->getChangedFilesByRange('HEAD~1', 'HEAD');
    }
}
