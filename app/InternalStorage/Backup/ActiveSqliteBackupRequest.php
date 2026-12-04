<?php

require_once __DIR__ . '/ActiveBackupKeyMaterial.php';
require_once dirname(__DIR__) . '/Activation/SyntheticActivationEnvironment.php';
require_once dirname(__DIR__) . '/Activation/ExternalGenerationReader.php';
require_once dirname(__DIR__) . '/Activation/ActivationJournal.php';
require_once dirname(__DIR__,2) . '/Security/DatabaseCredentialEncryption.php';

/** Explicit synthetic-harness request. No production composition root constructs it. */
final class ActiveSqliteBackupRequest
{
    public function __construct(
        public readonly SyntheticActivationEnvironment $environment,
        public readonly string $databasePath,
        public readonly string $authorityPath,
        private readonly string $authorityKey,
        public readonly string $authorityKeyVersion,
        public readonly string $deploymentId,
        public readonly string $expectedAuthorityId,
        public readonly string $operationId,
        public readonly ExternalGenerationReader $externalGeneration,
        public readonly ActivationJournal $journal,
        public readonly ActiveBackupKeyMaterial $backupKeys,
        public readonly ?DatabaseCredentialEncryption $databaseEncryption=null
    ) {
        $environment->assertPath($databasePath,true);$environment->assertPath($authorityPath,true);
        $environment->assertPath($journal->directory(),true);
        if(strlen($authorityKey)<32||preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$authorityKeyVersion)!==1
            ||preg_match('/^[a-f0-9]{64}$/D',$deploymentId)!==1
            ||preg_match('/^[a-f0-9]{32}$/D',$expectedAuthorityId)!==1
            ||preg_match('/^[a-f0-9]{32}$/D',$operationId)!==1
            ||hash_equals(hash('sha256',$authorityKey),hash('sha256',$backupKeys->encryptionKey()))
            ||hash_equals(hash('sha256',$authorityKey),hash('sha256',$backupKeys->authenticationKey()))) {
            throw new InternalStorageException('active_backup_request_invalid');
        }
    }
    public function authorityKey():string{return $this->authorityKey;}
}
