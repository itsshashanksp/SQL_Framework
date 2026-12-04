<?php

require_once __DIR__ . '/SyntheticActivationEnvironment.php';
require_once __DIR__ . '/ExternalGenerationProvider.php';
require_once __DIR__ . '/ActivationJournal.php';
require_once dirname(__DIR__,2) . '/Security/DatabaseCredentialEncryption.php';

final class SyntheticActivationRequest
{
    public function __construct(
        public readonly SyntheticActivationEnvironment $environment,
        public readonly string $databasePath,
        public readonly string $authorityDestination,
        public readonly string $operatorApprovalPath,
        private readonly string $operatorApprovalKey,
        public readonly string $maintenanceLockPath,
        public readonly string $maintenanceEvidencePath,
        private readonly string $maintenanceKey,
        public readonly ActivationJournal $journal,
        public readonly string $journalLocation,
        private readonly string $journalWriterAuthorization,
        public readonly ExternalGenerationProvider $externalGeneration,
        private readonly string $registryWriterAuthorization,
        private readonly string $authorityKey,
        public readonly string $authorityKeyVersion,
        public readonly string $deploymentId,
        public readonly string $installationId,
        public readonly string $databaseId,
        public readonly ?string $migrationId,
        public readonly string $operationId,
        public readonly string $authorityId,
        public readonly ?string $expectedPredecessorAuthorityId,
        public readonly int $expectedRegistrySequence,
        public readonly int $expectedRegistryStorageGeneration,
        public readonly ?DatabaseCredentialEncryption $databaseEncryption=null,
        public readonly ?string $migrationAttestationPath=null,
        private readonly ?string $migrationAttestationKey=null
    ) {
        foreach([$databasePath,$authorityDestination,$operatorApprovalPath,$maintenanceLockPath,$maintenanceEvidencePath,$journalLocation] as $path)$environment->assertPath($path,$path!==$authorityDestination);
        if($migrationAttestationPath!==null)$environment->assertPath($migrationAttestationPath,true);
        if(strlen($operatorApprovalKey)<32||strlen($maintenanceKey)<32||strlen($journalWriterAuthorization)<32
            ||strlen($registryWriterAuthorization)<32||strlen($authorityKey)<32
            ||count(array_unique([hash('sha256',$operatorApprovalKey),hash('sha256',$maintenanceKey),hash('sha256',$authorityKey)]))!==3
            ||preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$authorityKeyVersion)!==1
            ||!self::id($deploymentId,64)||!self::id($installationId,64)||!self::id($databaseId,64)
            ||($migrationId!==null&&!self::id($migrationId,32))||!self::id($operationId,32)||!self::id($authorityId,32)
            ||($expectedPredecessorAuthorityId!==null&&!self::id($expectedPredecessorAuthorityId,32))
            ||$expectedRegistrySequence<0||$expectedRegistryStorageGeneration<0
            ||realpath($journalLocation)!==realpath($journal->directory())
            ||(($migrationId===null)!==($migrationAttestationPath===null))
            ||($migrationAttestationPath!==null&&($migrationAttestationKey===null||strlen($migrationAttestationKey)<32))) {
            throw new InternalStorageException('synthetic_activation_request_invalid');
        }
    }
    public function operatorApprovalKey():string{return $this->operatorApprovalKey;}
    public function maintenanceKey():string{return $this->maintenanceKey;}
    public function journalWriterAuthorization():string{return $this->journalWriterAuthorization;}
    public function registryWriterAuthorization():string{return $this->registryWriterAuthorization;}
    public function authorityKey():string{return $this->authorityKey;}
    public function attestationKey():?string{return $this->migrationAttestationKey;}
    private static function id(string $v,int $length):bool{return preg_match('/^[a-f0-9]{'.$length.'}$/D',$v)===1;}
}
