<?php

require_once __DIR__ . '/ExternalGenerationReader.php';
require_once __DIR__ . '/ActivationJournal.php';

final class RecoveryInspectionRequest
{
    public function __construct(
        public readonly string $databasePath,
        public readonly ?string $authorityPath,
        private readonly string $authorityKey,
        public readonly string $deploymentId,
        public readonly string $expectedAuthorityId,
        public readonly string $expectedAuthorityKeyVersion,
        public readonly string $operationId,
        public readonly ExternalGenerationReader $externalGeneration,
        public readonly ActivationJournal $journal,
        public readonly ?string $migrationAttestationPath=null,
        private readonly ?string $migrationAttestationKey=null
    ) {
        if($databasePath===''||preg_match('/^[a-f0-9]{64}$/D',$deploymentId)!==1
            ||preg_match('/^[a-f0-9]{32}$/D',$expectedAuthorityId)!==1
            ||preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$expectedAuthorityKeyVersion)!==1
            ||preg_match('/^[a-f0-9]{32}$/D',$operationId)!==1)throw new InternalStorageException('recovery_inspection_request_invalid');
    }
    public function authorityKey():string{return $this->authorityKey;}
    public function attestationKey():?string{return $this->migrationAttestationKey;}
}
