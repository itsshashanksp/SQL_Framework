<?php

/** Secret-free distinction between staging inspection and operational readiness. */
final class SqliteRuntimeInspectionResult
{
    public function __construct(
        public readonly string $state,
        public readonly int $schemaVersion,
        public readonly int $storageGeneration,
        public readonly bool $inspectionReady = true,
        public readonly bool $operationalReady = false
    ) {}

    public function toArray(): array
    {
        return [
            'inspectionReady' => $this->inspectionReady,
            'operationalReady' => $this->operationalReady,
            'state' => $this->state,
            'schemaVersion' => $this->schemaVersion,
            'storageGeneration' => $this->storageGeneration,
        ];
    }
}
