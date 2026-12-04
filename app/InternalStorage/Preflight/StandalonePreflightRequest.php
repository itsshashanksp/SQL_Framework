<?php

require_once __DIR__ . '/../Qualification/StandaloneSqliteReadiness.php';
require_once __DIR__ . '/../../Security/DatabaseCredentialEncryption.php';

final class StandalonePreflightRequest
{
    public function __construct(
        public readonly string $deploymentProfile,
        public readonly string $databasePath,
        public readonly string $expectedState='cutover_ready',
        public readonly ?DatabaseCredentialEncryption $databaseEncryption=null,
        public readonly ?string $writerDrainEvidenceJson=null,
        private readonly ?string $writerDrainAuthenticationKey=null,
        public readonly array $writerDrainExpectedBindings=[],
        public readonly bool $backupReady=false,
        public readonly bool $recoveryReady=false,
        public readonly bool $requireProductionEvidence=true,
        public readonly ?string $authorityPath=null,
        private readonly ?string $authorityAuthenticationKey=null,
        public readonly ?string $expectedInstallationId=null,
        public readonly ?string $expectedAuthorityId=null,
        public readonly ?string $temporaryDirectory=null,
        public readonly bool $dryRun=false
    ) {}
    public function writerDrainKey():?string{return $this->writerDrainAuthenticationKey;}
    public function authorityKey():?string{return $this->authorityAuthenticationKey;}
}
