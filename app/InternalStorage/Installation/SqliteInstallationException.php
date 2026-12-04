<?php

/** Path- and credential-safe failure from the explicit installation workflow. */
final class SqliteInstallationException extends RuntimeException
{
    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct('SQLite installation initialization failed.', 0, $previous);
    }
}
