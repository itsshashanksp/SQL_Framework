<?php

final class ExternalGenerationAdvanceResult
{
    public function __construct(
        public readonly ExternalGenerationRecord $record,
        public readonly bool $advanced
    ) {}

    public function toArray(): array
    {
        return [
            'advanced'=>$this->advanced,
            'sequence'=>$this->record->sequence(),
            'storageGeneration'=>$this->record->storageGeneration(),
            'recordDigest'=>$this->record->digest(),
        ];
    }
}
