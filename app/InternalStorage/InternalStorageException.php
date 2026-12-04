<?php

/** A path-safe internal SQLite failure. Detailed records must not be attached. */
final class InternalStorageException extends RuntimeException
{
    public function __construct(private readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct('Internal SQLite storage is unavailable (' . $reason . ').', 0, $previous);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
