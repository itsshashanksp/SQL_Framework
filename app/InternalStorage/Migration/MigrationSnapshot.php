<?php

final class MigrationSnapshot
{
    /**
     * @param array<string,array> $documents
     * @param array<string,string> $domainFingerprints
     */
    public function __construct(
        public readonly array $documents,
        public readonly array $domainFingerprints,
        public readonly string $sourceFingerprint,
        public readonly string $consistencyStatus = 'provisional'
    ) {}
}
