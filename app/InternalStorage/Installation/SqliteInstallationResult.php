<?php

/** Secret-free result of a successful installation publication. */
final class SqliteInstallationResult
{
    public function __construct(
        public readonly string $state,
        public readonly int $schemaVersion,
        public readonly int $storageGeneration,
        public readonly string $targetFingerprint
    ) {}

    public function toArray(): array
    {
        return [
            'initialized' => true,
            'state' => $this->state,
            'schemaVersion' => $this->schemaVersion,
            'storageGeneration' => $this->storageGeneration,
            'targetFingerprint' => $this->targetFingerprint,
        ];
    }
}
