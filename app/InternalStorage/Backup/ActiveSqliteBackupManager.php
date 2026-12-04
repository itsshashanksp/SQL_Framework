<?php

require_once __DIR__ . '/ActiveSqliteBackupRequest.php';
require_once __DIR__ . '/ActiveSqliteRestoreRequest.php';
require_once __DIR__ . '/ActiveBackupArchive.php';
require_once __DIR__ . '/ActiveBackupRecoveryPlanner.php';
require_once __DIR__ . '/ActiveSqliteOnlineBackup.php';
require_once dirname(__DIR__) . '/Runtime/SqliteRuntimePathValidator.php';
require_once dirname(__DIR__) . '/Runtime/SqliteRuntimeValidator.php';
require_once dirname(__DIR__) . '/Activation/ActivationSafetyValidator.php';
require_once dirname(__DIR__) . '/Authority/AuthorityFileReader.php';
require_once dirname(__DIR__) . '/SqliteConnectionFactory.php';

/** Isolated format-6 active backup and non-operational staged restore. */
final class ActiveSqliteBackupManager
{
    public const FORMAT_VERSION=6;
    private ActiveBackupArchive $archive;private ActiveSqliteOnlineBackup $onlineBackup;
    /** @var null|callable(string):void */ private $stageObserver;
    public function __construct(?ActiveBackupArchive $archive=null,?ActiveSqliteOnlineBackup $onlineBackup=null,?callable $stageObserver=null)
    {$this->archive=$archive??new ActiveBackupArchive();$this->onlineBackup=$onlineBackup??new ActiveSqliteOnlineBackup();$this->stageObserver=$stageObserver;}

    public function create(ActiveSqliteBackupRequest $request,string $destination,?string $backupId=null):array
    {
        $request->environment->assertValid();$this->assertHarnessPath($request->environment,$destination,false);
        if(file_exists($destination))throw new SqliteBackupException('active_backup_destination_collision');
        $backupId??=bin2hex(random_bytes(16));if(preg_match('/^[a-f0-9]{32}$/D',$backupId)!==1)throw new SqliteBackupException('active_backup_identifier_invalid');
        $trusted=$this->trustedBackupState($request);$temporary=$this->temporaryDirectory(dirname($destination),'.active-backup-');
        $snapshot=$temporary.'/snapshot.sqlite';$encrypted=$temporary.'/payload.enc';$temporaryArchive=$temporary.'/archive.tmp';$started=microtime(true);
        try{
            $this->stage('before_snapshot');$this->onlineBackup->snapshot($request->databasePath,$snapshot);$this->stage('after_snapshot');
            $snapshotState=$this->validateActiveDatabase($snapshot,$request->databaseEncryption);
            $this->assertSnapshotBinding($snapshotState,$trusted);
            $crypto=$this->archive->encrypt($snapshot,$encrypted,$backupId,$request->backupKeys);@unlink($snapshot);
            $post=$this->trustedBackupState($request);$this->assertTrustedStateUnchanged($trusted,$post);
            $manifest=$this->manifest($backupId,$snapshotState,$trusted,$crypto,$request->backupKeys);$this->validateManifest($manifest);
            $manifestJson=$this->canonicalJson($manifest);$signature=$this->archive->signature($manifestJson,$request->backupKeys);
            $this->stage('before_publication');$this->archive->publish($temporaryArchive,$manifestJson,$signature,$encrypted);
            $this->verifyForBackup($temporaryArchive,$request);$this->publishNoReplace($temporaryArchive,$destination);$this->stage('after_publication');
            $size=filesize($destination);return ['backupId'=>$backupId,'formatVersion'=>self::FORMAT_VERSION,'status'=>'created',
                'storageState'=>'active','storageGeneration'=>$snapshotState->generation,'activationGeneration'=>$snapshotState->activationGeneration,
                'archiveBytes'=>is_int($size)?$size:0,'durationMilliseconds'=>(int)round((microtime(true)-$started)*1000),
                'peakChunkBytes'=>$crypto['peakChunkBytes'],'encrypted'=>true,'syntheticOnly'=>true,
                'operationalRecoveryPerformed'=>false,'targetId'=>hash('sha256',$destination)];
        }catch(SqliteBackupException $e){throw $e;}catch(Throwable $e){throw new SqliteBackupException('active_backup_failed',$e);}
        finally{$this->removeDirectory($temporary);}
    }

    public function verify(string $archivePath,ActiveSqliteRestoreRequest $request):array
    {
        $request->environment->assertValid();$this->assertHarnessPath($request->environment,$archivePath,true);$temporary=$this->temporaryDirectory($request->environment->root,'.active-verify-');
        try{[$manifest,$metadata]=$this->decryptAndValidate($archivePath,$temporary.'/candidate.sqlite',$request);
            return ['backupId'=>$manifest['backupId'],'formatVersion'=>self::FORMAT_VERSION,'status'=>'verified','storageState'=>'active',
                'storageGeneration'=>$metadata->generation,'encrypted'=>true,'syntheticOnly'=>true];}
        finally{$this->removeDirectory($temporary);}
    }

    public function stageRestore(string $archivePath,string $destination,ActiveSqliteRestoreRequest $request):array
    {
        $request->environment->assertValid();$this->assertHarnessPath($request->environment,$archivePath,true);$this->assertHarnessPath($request->environment,$destination,false);
        if(file_exists($destination))throw new SqliteBackupException('active_restore_destination_collision');
        $temporary=$this->temporaryDirectory(dirname($destination),'.active-restore-');$started=microtime(true);$destinationOwned=false;
        try{
            $this->stage('before_restore_decryption');[$manifest,$metadata]=$this->decryptAndValidate($archivePath,$temporary.'/internal.sqlite',$request);
            $this->stage('after_restore_validation');
            [$authority,$registry,$head]=$this->currentTrustedState($request,$manifest['identities']['activationOperationId']);
            $plan=(new ActiveBackupRecoveryPlanner())->plan($manifest,$metadata,$authority,$registry,$head);
            if(!@mkdir($destination,0700))throw new SqliteBackupException('active_restore_destination_collision');
            $destinationOwned=true;@chmod($destination,0700);
            if(!@rename($temporary.'/internal.sqlite',$destination.'/internal.sqlite'))throw new SqliteBackupException('active_restore_stage_publication_failed');
            @chmod($destination.'/internal.sqlite',0600);
            $this->writeCompletionMarker($destination.'/.staged-restore-complete.json',$manifest,$request->backupKeys);
            $this->syncDirectory($destination);
            $this->syncDirectory(dirname($destination));
            return ['backupId'=>$manifest['backupId'],'formatVersion'=>self::FORMAT_VERSION,'status'=>'staged','ready'=>true,
                'databaseFile'=>'internal.sqlite','completionMarker'=>'.staged-restore-complete.json','storageGeneration'=>$metadata->generation,'recoveryPlan'=>$plan,
                'durationMilliseconds'=>(int)round((microtime(true)-$started)*1000),'syntheticOnly'=>true,
                'activation'=>['performed'=>false,'eligible'=>false],'authorityPublicationPerformed'=>false,
                'externalGenerationMutationPerformed'=>false,'runtimeSwitchPerformed'=>false];
        }catch(Throwable $e){if($destinationOwned)$this->removeDirectory($destination);throw $e;}
        finally{$this->removeDirectory($temporary);}
    }

    private function verifyForBackup(string $archivePath,ActiveSqliteBackupRequest $request):void
    {
        $restore=new ActiveSqliteRestoreRequest($request->environment,$request->authorityPath,$request->authorityKey(),
            $request->authorityKeyVersion,$request->deploymentId,$request->expectedAuthorityId,$request->externalGeneration,
            $request->journal,$request->backupKeys,$request->databaseEncryption);
        $temporary=$this->temporaryDirectory($request->environment->root,'.active-readback-');
        try{$this->decryptAndValidate($archivePath,$temporary.'/candidate.sqlite',$restore);}finally{$this->removeDirectory($temporary);}
    }

    private function decryptAndValidate(string $archivePath,string $databasePath,ActiveSqliteRestoreRequest $request):array
    {
        [$manifest,$stream]=$this->archive->open($archivePath,$request->backupKeys);
        try{$this->validateManifest($manifest);$this->assertKeyIds($manifest,$request->backupKeys);
            $remaining=(int)(fstat($stream)['size']-ftell($stream));
            if($manifest['payload']['encryptedLength']!==$remaining)throw new SqliteBackupException('active_backup_archive_length_mismatch');
            $this->archive->decrypt($stream,$databasePath,$manifest,$request->backupKeys);}
        finally{fclose($stream);}
        $metadata=$this->validateActiveDatabase($databasePath,$request->databaseEncryption);$this->assertManifestDatabase($manifest,$metadata);
        if(!hash_equals($request->deploymentId,$manifest['identities']['deploymentId']))throw new SqliteBackupException('active_backup_deployment_mismatch');
        return [$manifest,$metadata];
    }

    private function trustedBackupState(ActiveSqliteBackupRequest $request):array
    {
        $metadata=$this->validateActiveDatabase($request->databasePath,$request->databaseEncryption);
        $authority=ActivationAuthorityRecord::parse((new AuthorityFileReader())->read($request->authorityPath),$request->authorityKey());
        $registry=$request->externalGeneration->readCurrent($request->deploymentId);$history=$request->journal->readHistory($request->operationId);
        (new ActivationSafetyValidator())->validate($metadata,$authority,$registry,$history,$request->deploymentId,
            $request->expectedAuthorityId,$metadata->schemaVersion,$request->authorityKeyVersion);
        $last=$history[array_key_last($history)];
        return compact('metadata','authority','registry','history')+['authorityDigest'=>$authority->digest(),'journalHead'=>$last->digest()];
    }

    private function currentTrustedState(ActiveSqliteRestoreRequest $request,string $operationId):array
    {
        try{$authority=ActivationAuthorityRecord::parse((new AuthorityFileReader())->read($request->authorityPath),$request->authorityKey());}catch(Throwable){$authority=null;}
        try{$registry=$request->externalGeneration->readCurrent($request->deploymentId);}catch(Throwable){$registry=null;}
        try{$history=$request->journal->readHistory($operationId);$head=$history===[]?null:$history[array_key_last($history)]->digest();}catch(Throwable){$head=null;}
        return [$authority,$registry,$head];
    }

    private function validateActiveDatabase(string $path,?DatabaseCredentialEncryption $encryption):SqliteStorageMetadata
    {
        try{$configuration=(new SqliteRuntimePathValidator())->configuration($path);$connection=(new SqliteConnectionFactory($configuration))->openExistingReadOnly();
            $transactions=new SqliteTransactionManager($connection);$validated=(new SqliteRuntimeValidator())->validateDomains($connection,$transactions,'active',$encryption);
            return $validated['metadata'];
        }catch(Throwable $e){throw new SqliteBackupException('active_backup_database_invalid',$e);}
    }

    private function assertSnapshotBinding(SqliteStorageMetadata $snapshot,array $trusted):void
    {
        $source=$trusted['metadata'];$authority=$trusted['authority'];
        if(!hash_equals($source->databaseId,$snapshot->databaseId)||!hash_equals((string)$source->installationId,(string)$snapshot->installationId)
            ||!hash_equals((string)$source->authorityId,(string)$snapshot->authorityId)||$snapshot->state!=='active'
            ||$snapshot->activationGeneration!==$source->activationGeneration||$snapshot->activatedAt!==$source->activatedAt
            ||$snapshot->generation<$authority->generation())throw new SqliteBackupException('active_backup_snapshot_binding_ambiguous');
    }
    private function assertTrustedStateUnchanged(array $before,array $after):void
    {if(!hash_equals($before['authorityDigest'],$after['authorityDigest'])||!hash_equals($before['registry']->digest(),$after['registry']->digest())
        ||!hash_equals($before['journalHead'],$after['journalHead']))throw new SqliteBackupException('active_backup_trusted_state_changed');}

    private function manifest(string $id,SqliteStorageMetadata $m,array $trusted,array $crypto,ActiveBackupKeyMaterial $keys):array
    {return ['formatVersion'=>self::FORMAT_VERSION,'backupId'=>$id,'scope'=>'internal-sqlite-active','createdAt'=>gmdate(DATE_ATOM),
        'identities'=>['deploymentId'=>$trusted['authority']->deploymentId(),'installationId'=>$m->installationId,'databaseId'=>$m->databaseId,
            'authorityId'=>$m->authorityId,'activationOperationId'=>$trusted['authority']->operationId(),'authorityKeyVersion'=>$trusted['authority']->value('authorityKeyVersion')],
        'sqlite'=>['schemaVersion'=>$m->schemaVersion,'lifecycle'=>$m->state,'storageGeneration'=>$m->generation,
            'activationGeneration'=>$m->activationGeneration,'activatedAt'=>$m->activatedAt],
        'externalRegistry'=>['sequence'=>$trusted['registry']->sequence(),'storageGeneration'=>$trusted['registry']->storageGeneration(),
            'recordDigest'=>$trusted['registry']->digest()],
        'activationJournal'=>['operationId'=>$trusted['authority']->operationId(),'committedStep'=>'committed','headDigest'=>$trusted['journalHead']],
        'payload'=>['entry'=>'storage/internal.sqlite.enc','plainLength'=>$crypto['plainLength'],'plainSha256'=>$crypto['plainSha256'],
            'encryptedLength'=>$crypto['encryptedLength'],'encryptedSha256'=>$crypto['encryptedSha256']],
        'encryption'=>['algorithm'=>'XCHACHA20-POLY1305-SECRETSTREAM','keyId'=>$keys->encryptionKeyId,'header'=>$crypto['header']],
        'authentication'=>['algorithm'=>'HMAC-SHA256','keyId'=>$keys->authenticationKeyId]];}

    private function validateManifest(array $m):void
    {
        $same=static function(array $v,array $keys):bool{$a=array_keys($v);sort($a);sort($keys);return $a===$keys;};
        $id=static fn(mixed $v,int $n)=>is_string($v)&&preg_match('/^[a-f0-9]{'.$n.'}$/D',$v)===1;
        if(!$same($m,['formatVersion','backupId','scope','createdAt','identities','sqlite','externalRegistry','activationJournal','payload','encryption','authentication'])
            ||$m['formatVersion']!==self::FORMAT_VERSION||$m['scope']!=='internal-sqlite-active'||!$id($m['backupId'],32)
            ||!$this->timestamp($m['createdAt']??null)
            ||!is_array($m['identities'])||!$same($m['identities'],['deploymentId','installationId','databaseId','authorityId','activationOperationId','authorityKeyVersion'])
            ||!$id($m['identities']['deploymentId']??null,64)||!$id($m['identities']['installationId']??null,64)||!$id($m['identities']['databaseId']??null,64)
            ||!$id($m['identities']['authorityId']??null,32)||!$id($m['identities']['activationOperationId']??null,32)
            ||preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$m['identities']['authorityKeyVersion']??'')!==1
            ||!is_array($m['sqlite'])||!$same($m['sqlite'],['schemaVersion','lifecycle','storageGeneration','activationGeneration','activatedAt'])
            ||$m['sqlite']['lifecycle']!=='active'||!is_int($m['sqlite']['schemaVersion'])||$m['sqlite']['schemaVersion']<1
            ||!is_int($m['sqlite']['storageGeneration'])||!is_int($m['sqlite']['activationGeneration'])||$m['sqlite']['activationGeneration']<1
            ||$m['sqlite']['storageGeneration']<$m['sqlite']['activationGeneration']||!$this->timestamp($m['sqlite']['activatedAt']??null)
            ||!is_array($m['externalRegistry'])||!$same($m['externalRegistry'],['sequence','storageGeneration','recordDigest'])
            ||!is_int($m['externalRegistry']['sequence'])||$m['externalRegistry']['sequence']<1||!is_int($m['externalRegistry']['storageGeneration'])||!$id($m['externalRegistry']['recordDigest'],64)
            ||$m['externalRegistry']['storageGeneration']!==$m['sqlite']['activationGeneration']
            ||!is_array($m['activationJournal'])||!$same($m['activationJournal'],['operationId','committedStep','headDigest'])
            ||!$id($m['activationJournal']['operationId'],32)||$m['activationJournal']['committedStep']!=='committed'||!$id($m['activationJournal']['headDigest'],64)
            ||$m['activationJournal']['operationId']!==$m['identities']['activationOperationId']
            ||!is_array($m['payload'])||!$same($m['payload'],['entry','plainLength','plainSha256','encryptedLength','encryptedSha256'])
            ||$m['payload']['entry']!=='storage/internal.sqlite.enc'||!is_int($m['payload']['plainLength'])||$m['payload']['plainLength']<100
            ||!is_int($m['payload']['encryptedLength'])||$m['payload']['encryptedLength']<$m['payload']['plainLength']||!$id($m['payload']['plainSha256'],64)||!$id($m['payload']['encryptedSha256'],64)
            ||!is_array($m['encryption'])||!$same($m['encryption'],['algorithm','keyId','header'])||$m['encryption']['algorithm']!=='XCHACHA20-POLY1305-SECRETSTREAM'
            ||preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$m['encryption']['keyId']??'')!==1||!is_string($m['encryption']['header'])
            ||!is_array($m['authentication'])||!$same($m['authentication'],['algorithm','keyId'])||$m['authentication']['algorithm']!=='HMAC-SHA256'
            ||preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$m['authentication']['keyId']??'')!==1)throw new SqliteBackupException('active_backup_manifest_invalid');
    }

    private function assertManifestDatabase(array $m,SqliteStorageMetadata $metadata):void
    {if(!hash_equals($m['identities']['databaseId'],$metadata->databaseId)||!hash_equals($m['identities']['installationId'],(string)$metadata->installationId)
        ||!hash_equals($m['identities']['authorityId'],(string)$metadata->authorityId)||$m['sqlite']['schemaVersion']!==$metadata->schemaVersion
        ||$m['sqlite']['storageGeneration']!==$metadata->generation||$m['sqlite']['activationGeneration']!==$metadata->activationGeneration
        ||$m['sqlite']['activatedAt']!==$metadata->activatedAt)throw new SqliteBackupException('active_backup_manifest_database_mismatch');}
    private function assertKeyIds(array $m,ActiveBackupKeyMaterial $keys):void
    {if($m['encryption']['keyId']!==$keys->encryptionKeyId||$m['authentication']['keyId']!==$keys->authenticationKeyId)throw new SqliteBackupException('active_backup_key_identifier_mismatch');}
    private function canonicalJson(array $v):string{$sort=function(mixed $x)use(&$sort):mixed{if(!is_array($x))return $x;if(!array_is_list($x))ksort($x,SORT_STRING);foreach($x as $k=>$c)$x[$k]=$sort($c);return $x;};return json_encode($sort($v),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;}
    private function temporaryDirectory(string $parent,string $prefix):string{if(PHP_OS_FAMILY!=='Windows'){$permissions=@fileperms($parent);if(!is_int($permissions)||($permissions&0077)!==0)throw new SqliteBackupException('active_backup_parent_permissions_unsafe');}for($i=0;$i<5;$i++){$p=$parent.'/'.$prefix.bin2hex(random_bytes(8));if(@mkdir($p,0700)){@chmod($p,0700);return $p;}}throw new SqliteBackupException('active_backup_temporary_directory_unavailable');}
    private function publishNoReplace(string $source,string $destination):void
    {if(file_exists($destination)||!@link($source,$destination))throw new SqliteBackupException('active_backup_destination_collision');@chmod($destination,0600);
        try{$this->syncDirectory(dirname($destination));}catch(Throwable $e){@unlink($destination);throw $e;}@unlink($source);}
    private function writeCompletionMarker(string $path,array $manifest,ActiveBackupKeyMaterial $keys):void
    {
        $values=['backupId'=>$manifest['backupId'],'databaseSha256'=>$manifest['payload']['plainSha256'],'formatVersion'=>self::FORMAT_VERSION,
            'state'=>'staged_non_operational'];$values['authentication']=hash_hmac('sha256',$this->canonicalJson($values),$keys->authenticationKey());
        $handle=@fopen($path,'x+b');if($handle===false)throw new SqliteBackupException('active_restore_stage_publication_failed');$complete=false;
        try{@chmod($path,0600);$json=$this->canonicalJson($values);$offset=0;while($offset<strlen($json)){$written=fwrite($handle,substr($json,$offset));
                if($written===false||$written===0)throw new SqliteBackupException('active_restore_stage_publication_failed');$offset+=$written;}
            if(!fflush($handle)||function_exists('fsync')&&!fsync($handle))throw new SqliteBackupException('active_restore_stage_publication_failed');$complete=true;}
        finally{fclose($handle);if(!$complete)@unlink($path);}
    }
    private function syncDirectory(string $directory):void{if(PHP_OS_FAMILY==='Windows')return;$h=@fopen($directory,'rb');if($h!==false){try{if(function_exists('fsync')&&!@fsync($h))throw new SqliteBackupException('active_backup_directory_sync_failed');}finally{fclose($h);}}}
    private function assertHarnessPath(SyntheticActivationEnvironment $environment,string $path,bool $mustExist):void
    {$environment->assertPath($path,$mustExist);$current=$mustExist?$path:dirname($path);while($current!==$environment->root){if(is_link($current))throw new InternalStorageException('synthetic_activation_path_outside_harness');$parent=dirname($current);if($parent===$current)break;$current=$parent;}}
    private function timestamp(mixed $value):bool{try{return is_string($value)&&(new DateTimeImmutable($value))->format(DATE_ATOM)===$value;}catch(Throwable){return false;}}
    private function removeDirectory(string $path):void{if(!is_dir($path)||is_link($path))return;$items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($items as $item)$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());@rmdir($path);}
    private function stage(string $name):void{if($this->stageObserver!==null)($this->stageObserver)($name);}
}
