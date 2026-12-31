<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Support;

/**
 * Result of reading `.update-generator.json`.
 *
 * `version` / `endCommit` are only set when the stored value passed validation;
 * everything that was rejected is described in `problems`.
 */
final class GenerationState
{
    /**
     * @param array<string> $problems Human-readable reasons why (part of) the file was not used
     */
    public function __construct(
        public readonly bool $exists,
        public readonly ?string $version = null,
        public readonly ?string $endCommit = null,
        public readonly array $problems = [],
    ) {
    }

    public static function missing(): self
    {
        return new self(false);
    }

    public function hasVersion(): bool
    {
        return $this->version !== null;
    }

    public function hasEndCommit(): bool
    {
        return $this->endCommit !== null;
    }
}
