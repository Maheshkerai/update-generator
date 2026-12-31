<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Services;

use Mahesh\UpdateGenerator\Exceptions\UpdateGeneratorException;
use Mahesh\UpdateGenerator\Support\GenerationState;

/**
 * Reads and writes `.update-generator.json`: the version and ending commit of
 * the last successful generation.
 *
 * Reading never throws and never modifies the file. Writing is atomic.
 */
final class GenerationStateService
{
    private const DEFAULT_FILE = '.update-generator.json';

    /** Strict MAJOR.MINOR.PATCH, digits only (bounded so (int) arithmetic cannot overflow). */
    private const VERSION_PATTERN = '/^\d{1,9}\.\d{1,9}\.\d{1,9}$/';

    /** Full object id: 40 hex (SHA-1) or 64 hex (SHA-256). */
    private const COMMIT_PATTERN = '/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/i';

    public function getPath(): string
    {
        $file = (string) config('update-generator.state_file', self::DEFAULT_FILE);

        return base_path($file !== '' ? $file : self::DEFAULT_FILE);
    }

    public function getFileName(): string
    {
        return basename($this->getPath());
    }

    /**
     * Load and validate the saved state.
     */
    public function load(): GenerationState
    {
        $path = $this->getPath();

        if (!is_file($path)) {
            return GenerationState::missing();
        }

        $name = $this->getFileName();
        $raw = @file_get_contents($path);

        if ($raw === false) {
            return new GenerationState(true, problems: ["{$name} could not be read"]);
        }

        if (trim($raw) === '') {
            return new GenerationState(true, problems: ["{$name} is empty"]);
        }

        $data = json_decode($raw, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return new GenerationState(true, problems: ["{$name} is not valid JSON (" . json_last_error_msg() . ')']);
        }

        // A JSON list ([...]) or scalar is syntactically fine but not our format.
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            return new GenerationState(true, problems: ["{$name} must contain a JSON object"]);
        }

        $problems = [];
        $version = $data['version'] ?? null;
        $endCommit = $data['end_commit'] ?? null;

        if (!is_string($version) || !$this->isValidVersion($version)) {
            $problems[] = "saved version " . $this->describe($version) . ' is not a valid MAJOR.MINOR.PATCH version';
            $version = null;
        }

        if (!is_string($endCommit) || !$this->isValidCommitSha($endCommit)) {
            $problems[] = "saved end_commit " . $this->describe($endCommit) . ' is not a full commit SHA';
            $endCommit = null;
        }

        return new GenerationState(true, $version, $endCommit !== null ? strtolower($endCommit) : null, $problems);
    }

    /**
     * Persist a successful generation. Unknown keys already in the file are kept.
     *
     * @throws UpdateGeneratorException
     */
    public function save(string $version, string $endCommit): void
    {
        if (!$this->isValidCommitSha($endCommit)) {
            throw new UpdateGeneratorException("Refusing to save state: '{$endCommit}' is not a full commit SHA");
        }

        $path = $this->getPath();

        $existing = [];
        if (is_file($path)) {
            $decoded = json_decode((string) @file_get_contents($path), true);
            if (is_array($decoded) && !array_is_list($decoded)) {
                $existing = $decoded;
            }
        }

        $data = array_merge($existing, [
            'version' => $version,
            'end_commit' => strtolower($endCommit),
        ]);

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        // Write to a sibling temp file, then rename: readers never see a half-written file.
        $temp = $path . '.tmp' . bin2hex(random_bytes(4));

        if (@file_put_contents($temp, $json . "\n") === false) {
            throw new UpdateGeneratorException("Unable to write generation state to {$path}");
        }

        if (!@rename($temp, $path)) {
            @unlink($temp);
            throw new UpdateGeneratorException("Unable to write generation state to {$path}");
        }
    }

    public function isValidVersion(string $version): bool
    {
        return preg_match(self::VERSION_PATTERN, $version) === 1;
    }

    public function isValidCommitSha(string $commit): bool
    {
        return preg_match(self::COMMIT_PATTERN, $commit) === 1;
    }

    /**
     * Increment only the patch component: 1.5.9 -> 1.5.10.
     *
     * @throws UpdateGeneratorException when $version is not strict MAJOR.MINOR.PATCH
     */
    public function incrementPatch(string $version): string
    {
        if (!$this->isValidVersion($version)) {
            throw new UpdateGeneratorException("Cannot increment '{$version}': expected format MAJOR.MINOR.PATCH (e.g. 1.0.0)");
        }

        [$major, $minor, $patch] = explode('.', $version);

        return $major . '.' . $minor . '.' . ((int) $patch + 1);
    }

    private function describe(mixed $value): string
    {
        if (is_string($value)) {
            return "'" . (strlen($value) > 60 ? substr($value, 0, 60) . '…' : $value) . "'";
        }

        return $value === null ? '(missing)' : '(' . get_debug_type($value) . ')';
    }
}
