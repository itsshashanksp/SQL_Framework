<?php

require_once __DIR__ . '/ActiveSqliteBackupRequest.php';

/** Trusted-state inputs for archive authentication and non-operational staging. */
final class ActiveSqliteRestoreRequest
{
    public function __construct(
        public readonly SyntheticActivationEnvironment $environment,
        public readonly string $authorityPath,
        private readonly string $authorityKey,
        public readonly string $authorityKeyVersion,
        public readonly string $deploymentId,
        public readonly string $expectedAuthorityId,
        public readonly ExternalGenerationReader $externalGeneration,
        public readonly ActivationJournal $journal,
        public readonly ActiveBackupKeyMaterial $backupKeys,
        public readonly ?DatabaseCredentialEncryption $databaseEncryption=null
    ) {
        $environment->assertPath($authorityPath,true);$environment->assertPath($journal->directory(),true);
        if(strlen($authorityKey)<32||preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$authorityKeyVersion)!==1
            ||preg_match('/^[a-f0-9]{64}$/D',$deploymentId)!==1
            ||preg_match('/^[a-f0-9]{32}$/D',$expectedAuthorityId)!==1) {
            throw new InternalStorageException('active_restore_request_invalid');
        }
    }
    public function authorityKey():string{return $this->authorityKey;}
}
