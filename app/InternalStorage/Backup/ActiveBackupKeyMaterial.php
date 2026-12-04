<?php

require_once dirname(__DIR__) . '/InternalStorageException.php';

/** Secret-bearing active-backup keys. Keys are never serialized or reported. */
final class ActiveBackupKeyMaterial
{
    public function __construct(
        private readonly string $encryptionKey,
        private readonly string $authenticationKey,
        public readonly string $encryptionKeyId,
        public readonly string $authenticationKeyId,
        array $separatedKeyFingerprints=[]
    ) {
        if(strlen($encryptionKey)!==32||strlen($authenticationKey)<32
            ||hash_equals($encryptionKey,$authenticationKey)
            ||preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$encryptionKeyId)!==1
            ||preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$authenticationKeyId)!==1
            ||hash_equals($encryptionKeyId,$authenticationKeyId)) {
            throw new InternalStorageException('active_backup_key_material_invalid');
        }
        $own=[hash('sha256',$encryptionKey),hash('sha256',$authenticationKey)];
        foreach($separatedKeyFingerprints as $fingerprint){
            if(!is_string($fingerprint)||preg_match('/^[a-f0-9]{64}$/D',$fingerprint)!==1)
                throw new InternalStorageException('active_backup_key_separation_invalid');
            if(in_array($fingerprint,$own,true))throw new InternalStorageException('active_backup_key_separation_invalid');
        }
    }
    public function encryptionKey():string{return $this->encryptionKey;}
    public function authenticationKey():string{return $this->authenticationKey;}
}
