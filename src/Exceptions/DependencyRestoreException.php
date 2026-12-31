<?php

declare(strict_types=1);

namespace Mahesh\UpdateGenerator\Exceptions;

use Exception;
use Throwable;

/**
 * Thrown when the final `composer install` (which puts the developer's dev
 * dependencies back after a package was built) fails.
 */
final class DependencyRestoreException extends Exception
{
    public function __construct(
        string $message,
        private readonly ?string $composerCommand = null,
        private readonly ?int $exitCode = null,
        private readonly string $composerOutput = '',
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getComposerCommand(): ?string
    {
        return $this->composerCommand;
    }

    /** Null when Composer could not be started at all. */
    public function getExitCode(): ?int
    {
        return $this->exitCode;
    }

    public function getComposerOutput(): string
    {
        return $this->composerOutput;
    }
}
