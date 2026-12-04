<?php

require_once __DIR__ . '/SqliteBackupException.php';
require_once __DIR__ . '/ActiveBackupKeyMaterial.php';

/** Strict streaming format-6 container. It has no paths, compression, or extraction semantics. */
final class ActiveBackupArchive
{
    public const MAGIC="GRF-ACTIVE-SQLITE\n";
    public const CHUNK_BYTES=1048576;
    private const MAX_CONTROL_BYTES=131072;

    public function encrypt(string $plainPath,string $encryptedPath,string $backupId,ActiveBackupKeyMaterial $keys):array
    {
        if(!function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push'))
            throw new SqliteBackupException('active_backup_encryption_unavailable');
        $input=@fopen($plainPath,'rb');$output=@fopen($encryptedPath,'x+b');
        if($input===false||$output===false){if(is_resource($input))fclose($input);if(is_resource($output))fclose($output);throw new SqliteBackupException('active_backup_stream_unavailable');}
        @chmod($encryptedPath,0600);$plainHash=hash_init('sha256');$cipherHash=hash_init('sha256');$plainLength=0;$cipherLength=0;$complete=false;
        try{
            [$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($keys->encryptionKey());
            $aad=$this->aad($backupId,$keys->encryptionKeyId);$current=fread($input,self::CHUNK_BYTES);
            if($current===false)throw new SqliteBackupException('active_backup_snapshot_read_failed');
            do{
                $next=fread($input,self::CHUNK_BYTES);if($next===false)throw new SqliteBackupException('active_backup_snapshot_read_failed');
                $tag=$next===''?SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL:SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                $cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,$current,$aad,$tag);
                $frame=pack('N',strlen($cipher)).$cipher;$this->writeAll($output,$frame);
                hash_update($plainHash,$current);hash_update($cipherHash,$frame);$plainLength+=strlen($current);$cipherLength+=strlen($frame);
                $current=$next;
            }while($current!=='');
            if(!fflush($output)||function_exists('fsync')&&!fsync($output))throw new SqliteBackupException('active_backup_flush_failed');
            $complete=true;return ['header'=>base64_encode($header),'plainLength'=>$plainLength,'plainSha256'=>hash_final($plainHash),
                'encryptedLength'=>$cipherLength,'encryptedSha256'=>hash_final($cipherHash),'peakChunkBytes'=>self::CHUNK_BYTES];
        }finally{fclose($input);fclose($output);if(!$complete)@unlink($encryptedPath);}
    }

    public function decrypt($input,string $plainPath,array $manifest,ActiveBackupKeyMaterial $keys):array
    {
        $header=base64_decode((string)$manifest['encryption']['header'],true);
        if(!is_string($header)||strlen($header)!==SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES)
            throw new SqliteBackupException('active_backup_encryption_header_invalid');
        try{$state=sodium_crypto_secretstream_xchacha20poly1305_init_pull($header,$keys->encryptionKey());}
        catch(Throwable $e){throw new SqliteBackupException('active_backup_key_invalid',$e);}
        $output=@fopen($plainPath,'x+b');if($output===false)throw new SqliteBackupException('active_restore_temporary_write_failed');@chmod($plainPath,0600);
        $remaining=$manifest['payload']['encryptedLength'];$plainHash=hash_init('sha256');$cipherHash=hash_init('sha256');$plainLength=0;$final=false;$complete=false;
        try{
            while($remaining>0){
                if($remaining<4)throw new SqliteBackupException('active_backup_ciphertext_invalid');
                $prefix=$this->readExact($input,4);$remaining-=4;$length=unpack('Nlength',$prefix)['length'];
                if($length<SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES||$length>self::CHUNK_BYTES+SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES||$length>$remaining)
                    throw new SqliteBackupException('active_backup_ciphertext_invalid');
                $cipher=$this->readExact($input,$length);$remaining-=$length;hash_update($cipherHash,$prefix.$cipher);
                $pulled=sodium_crypto_secretstream_xchacha20poly1305_pull($state,$cipher,$this->aad($manifest['backupId'],$keys->encryptionKeyId));
                if($pulled===false)throw new SqliteBackupException('active_backup_payload_authentication_failed');
                [$plain,$tag]=$pulled;if($final||($tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL&&$remaining!==0))throw new SqliteBackupException('active_backup_ciphertext_invalid');
                if($tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL)$final=true;
                $this->writeAll($output,$plain);hash_update($plainHash,$plain);$plainLength+=strlen($plain);
            }
            if(!$final||$plainLength!==$manifest['payload']['plainLength']
                ||!hash_equals($manifest['payload']['plainSha256'],hash_final($plainHash))
                ||!hash_equals($manifest['payload']['encryptedSha256'],hash_final($cipherHash)))
                throw new SqliteBackupException('active_backup_payload_mismatch');
            if(!fflush($output)||function_exists('fsync')&&!fsync($output))throw new SqliteBackupException('active_restore_temporary_write_failed');
            $complete=true;return ['plainLength'=>$plainLength];
        }finally{fclose($output);if(!$complete)@unlink($plainPath);}
    }

    public function publish(string $path,string $manifestJson,string $signatureJson,string $encryptedPath):void
    {
        $output=@fopen($path,'x+b');$encrypted=@fopen($encryptedPath,'rb');
        if($output===false||$encrypted===false){if(is_resource($output))fclose($output);if(is_resource($encrypted))fclose($encrypted);throw new SqliteBackupException('active_backup_publication_failed');}
        $complete=false;try{
            @chmod($path,0600);$this->writeAll($output,self::MAGIC.strlen($manifestJson)."\n".strlen($signatureJson)."\n".$manifestJson.$signatureJson);
            while(!feof($encrypted)){$chunk=fread($encrypted,self::CHUNK_BYTES);if($chunk===false)throw new SqliteBackupException('active_backup_publication_failed');if($chunk!=='')$this->writeAll($output,$chunk);}
            if(!fflush($output)||function_exists('fsync')&&!fsync($output))throw new SqliteBackupException('active_backup_publication_failed');$complete=true;
        }finally{fclose($encrypted);fclose($output);if(!$complete)@unlink($path);}
    }

    /** @return array{0:array,1:resource} */
    public function open(string $path,ActiveBackupKeyMaterial $keys):array
    {
        $stream=@fopen($path,'rb');if($stream===false)throw new SqliteBackupException('active_backup_archive_missing');
        try{
            if($this->readExact($stream,strlen(self::MAGIC))!==self::MAGIC)throw new SqliteBackupException('active_backup_archive_invalid');
            $manifestLength=$this->readLength($stream);$signatureLength=$this->readLength($stream);
            $manifestJson=$this->readExact($stream,$manifestLength);$signatureJson=$this->readExact($stream,$signatureLength);
            $manifest=$this->decodeObject($manifestJson,'active_backup_manifest_invalid');$signature=$this->decodeObject($signatureJson,'active_backup_signature_invalid');
            if(array_keys($signature)!==['algorithm','keyId','manifestSha256','signature']
                ||$signature['algorithm']!=='HMAC-SHA256'||$signature['keyId']!==$keys->authenticationKeyId
                ||!hash_equals(hash('sha256',$manifestJson),(string)$signature['manifestSha256'])
                ||!hash_equals(hash_hmac('sha256',$manifestJson,$keys->authenticationKey()),(string)$signature['signature']))
                throw new SqliteBackupException('active_backup_manifest_authentication_failed');
            return [$manifest,$stream];
        }catch(Throwable $e){fclose($stream);if($e instanceof SqliteBackupException)throw $e;throw new SqliteBackupException('active_backup_archive_invalid',$e);}
    }

    public function signature(string $manifestJson,ActiveBackupKeyMaterial $keys):string
    {return json_encode(['algorithm'=>'HMAC-SHA256','keyId'=>$keys->authenticationKeyId,'manifestSha256'=>hash('sha256',$manifestJson),
        'signature'=>hash_hmac('sha256',$manifestJson,$keys->authenticationKey())],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;}
    private function aad(string $backupId,string $keyId):string{return "GRF-ACTIVE-SQLITE\0{$backupId}\0{$keyId}";}
    private function readLength($stream):int{$line=fgets($stream,24);if(!is_string($line)||preg_match('/^(0|[1-9][0-9]{0,8})\n$/D',$line)!==1)throw new SqliteBackupException('active_backup_archive_invalid');$v=(int)$line;if($v<2||$v>self::MAX_CONTROL_BYTES)throw new SqliteBackupException('active_backup_archive_invalid');return $v;}
    private function readExact($stream,int $length):string{$value='';while(strlen($value)<$length){$chunk=fread($stream,$length-strlen($value));if($chunk===false||$chunk==='')throw new SqliteBackupException('active_backup_archive_truncated');$value.=$chunk;}return $value;}
    private function writeAll($stream,string $value):void{$offset=0;while($offset<strlen($value)){$written=fwrite($stream,substr($value,$offset));if($written===false||$written===0)throw new SqliteBackupException('active_backup_stream_write_failed');$offset+=$written;}}
    private function decodeObject(string $json,string $reason):array{try{$v=json_decode($json,true,64,JSON_THROW_ON_ERROR);}catch(Throwable $e){throw new SqliteBackupException($reason,$e);}if(!is_array($v)||array_is_list($v))throw new SqliteBackupException($reason);return $v;}
}
