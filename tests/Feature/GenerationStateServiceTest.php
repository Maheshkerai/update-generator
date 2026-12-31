<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Tests\Feature;

use Mahesh\UpdateGenerator\Exceptions\UpdateGeneratorException;
use Mahesh\UpdateGenerator\Services\GenerationStateService;
use Mahesh\UpdateGenerator\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class GenerationStateServiceTest extends TestCase
{
    private GenerationStateService $state;

    private string $sha;

    protected function setUp(): void
    {
        parent::setUp();

        $this->state = new GenerationStateService();
        $this->sha = str_repeat('ab12', 10);
    }

    private function stateFile(): string
    {
        return $this->projectPath . '/.update-generator.json';
    }

    // ------------------------------------------------------------------ load

    public function test_missing_file_is_a_first_run(): void
    {
        $state = $this->state->load();

        $this->assertFalse($state->exists);
        $this->assertNull($state->version);
        $this->assertNull($state->endCommit);
        $this->assertSame([], $state->problems);
    }

    public function test_valid_file_is_loaded(): void
    {
        file_put_contents($this->stateFile(), json_encode(['version' => '1.4.2', 'end_commit' => strtoupper($this->sha)]));

        $state = $this->state->load();

        $this->assertTrue($state->exists);
        $this->assertSame('1.4.2', $state->version);
        $this->assertSame($this->sha, $state->endCommit, 'SHA is normalised to lower case');
        $this->assertSame([], $state->problems);
    }

    /** @return array<string, array{0: string}> */
    public static function unusableFiles(): array
    {
        return [
            'truncated json' => ['{"version": "1.0.0", "end_comm'],
            'garbage' => ['<<<<<<< HEAD'],
            'empty file' => [''],
            'whitespace only' => ["  \n"],
            'json list' => ['["1.0.0"]'],
            'json string' => ['"1.0.0"'],
            'json number' => ['42'],
            'json null' => ['null'],
        ];
    }

    #[DataProvider('unusableFiles')]
    public function test_unusable_files_never_throw_and_are_left_untouched(string $content): void
    {
        file_put_contents($this->stateFile(), $content);

        $state = $this->state->load();

        $this->assertTrue($state->exists);
        $this->assertNull($state->version);
        $this->assertNull($state->endCommit);
        $this->assertNotEmpty($state->problems);
        $this->assertSame($content, file_get_contents($this->stateFile()), 'load() must not modify the file');
    }

    /** @return array<string, array{0: mixed}> */
    public static function invalidVersions(): array
    {
        return [
            'two parts' => ['1.0'],
            'v prefix' => ['v1.0.0'],
            'pre-release' => ['1.0.0-beta'],
            'four parts' => ['1.0.0.1'],
            'empty segment' => ['1..0'],
            'text' => ['latest'],
            'empty' => [''],
            'integer' => [1],
            'null' => [null],
            'array' => [['1.0.0']],
            'overflowing segment' => ['1.0.99999999999999999999'],
        ];
    }

    #[DataProvider('invalidVersions')]
    public function test_invalid_saved_version_is_rejected_but_a_valid_commit_is_kept(mixed $version): void
    {
        file_put_contents($this->stateFile(), json_encode(['version' => $version, 'end_commit' => $this->sha]));

        $state = $this->state->load();

        $this->assertNull($state->version);
        $this->assertSame($this->sha, $state->endCommit);
        $this->assertCount(1, $state->problems);
        $this->assertStringContainsString('version', $state->problems[0]);
    }

    /** @return array<string, array{0: mixed}> */
    public static function invalidCommits(): array
    {
        return [
            'symbolic HEAD' => ['HEAD'],
            'branch' => ['main'],
            'short sha' => ['abc1234'],
            'non-hex' => [str_repeat('z', 40)],
            'too long' => [str_repeat('a', 41)],
            'empty' => [''],
            'integer' => [123],
            'null' => [null],
        ];
    }

    #[DataProvider('invalidCommits')]
    public function test_invalid_saved_commit_is_rejected_but_a_valid_version_is_kept(mixed $commit): void
    {
        file_put_contents($this->stateFile(), json_encode(['version' => '1.0.0', 'end_commit' => $commit]));

        $state = $this->state->load();

        $this->assertSame('1.0.0', $state->version);
        $this->assertNull($state->endCommit);
        $this->assertCount(1, $state->problems);
        $this->assertStringContainsString('end_commit', $state->problems[0]);
    }

    public function test_missing_keys_are_reported(): void
    {
        file_put_contents($this->stateFile(), '{}');

        $state = $this->state->load();

        $this->assertNull($state->version);
        $this->assertNull($state->endCommit);
        $this->assertCount(2, $state->problems);
    }

    public function test_sha256_object_ids_are_accepted(): void
    {
        $sha256 = str_repeat('0f', 32);
        file_put_contents($this->stateFile(), json_encode(['version' => '1.0.0', 'end_commit' => $sha256]));

        $this->assertSame($sha256, $this->state->load()->endCommit);
    }

    // ------------------------------------------------------------------ save

    public function test_save_creates_the_documented_lightweight_file(): void
    {
        $this->state->save('1.0.0', $this->sha);

        $this->assertSame(
            "{\n    \"version\": \"1.0.0\",\n    \"end_commit\": \"{$this->sha}\"\n}\n",
            file_get_contents($this->stateFile())
        );
    }

    public function test_save_then_load_round_trips(): void
    {
        $this->state->save('3.2.1', $this->sha);

        $state = $this->state->load();

        $this->assertSame('3.2.1', $state->version);
        $this->assertSame($this->sha, $state->endCommit);
    }

    public function test_save_overwrites_a_corrupt_file_and_keeps_unknown_keys_of_a_valid_one(): void
    {
        file_put_contents($this->stateFile(), 'not json at all');
        $this->state->save('1.0.0', $this->sha);
        $this->assertSame([], $this->state->load()->problems);

        file_put_contents($this->stateFile(), json_encode(['version' => '1.0.0', 'end_commit' => $this->sha, 'note' => 'hand written']));
        $this->state->save('1.0.1', $this->sha);

        $this->assertSame('hand written', json_decode((string) file_get_contents($this->stateFile()), true)['note']);
        $this->assertSame('1.0.1', $this->state->load()->version);
    }

    public function test_save_leaves_no_temporary_files_behind(): void
    {
        $this->state->save('1.0.0', $this->sha);
        $this->state->save('1.0.1', $this->sha);

        $this->assertSame(['.update-generator.json'], array_values(array_diff(scandir($this->projectPath), ['.', '..'])));
    }

    public function test_save_refuses_a_symbolic_ref(): void
    {
        $this->expectException(UpdateGeneratorException::class);

        $this->state->save('1.0.0', 'HEAD');
    }

    public function test_file_name_is_configurable(): void
    {
        config(['update-generator.state_file' => '.release-state.json']);

        $this->state->save('1.0.0', $this->sha);

        $this->assertFileExists($this->projectPath . '/.release-state.json');
        $this->assertFileDoesNotExist($this->stateFile());
        $this->assertSame('.release-state.json', $this->state->getFileName());
    }

    // ------------------------------------------------------------------ version increment

    /** @return array<string, array{0: string, 1: string}> */
    public static function patchIncrements(): array
    {
        return [
            '1.0.0' => ['1.0.0', '1.0.1'],
            '1.0.1' => ['1.0.1', '1.0.2'],
            '1.5.9' => ['1.5.9', '1.5.10'],
            '2.9.9' => ['2.9.9', '2.9.10'],
            '1.0.9' => ['1.0.9', '1.0.10'],
            '0.0.0' => ['0.0.0', '0.0.1'],
            '10.20.99' => ['10.20.99', '10.20.100'],
            '1.99.99' => ['1.99.99', '1.99.100'],
        ];
    }

    #[DataProvider('patchIncrements')]
    public function test_only_the_patch_component_is_incremented(string $from, string $to): void
    {
        $this->assertSame($to, $this->state->incrementPatch($from));
    }

    /** @return array<string, array{0: string}> */
    public static function invalidVersionStrings(): array
    {
        // incrementPatch() is string-typed; non-strings are already rejected by load()
        return array_filter(self::invalidVersions(), fn (array $case) => is_string($case[0]));
    }

    #[DataProvider('invalidVersionStrings')]
    public function test_incrementing_an_invalid_version_fails_clearly(string $version): void
    {
        $this->expectException(UpdateGeneratorException::class);
        $this->expectExceptionMessage('MAJOR.MINOR.PATCH');

        $this->state->incrementPatch($version);
    }
}
