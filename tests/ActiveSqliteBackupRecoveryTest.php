<?php

require_once __DIR__ . '/../app/InternalStorage/Installation/SqliteInstallationInitializer.php';
require_once __DIR__ . '/../app/InternalStorage/Activation/SyntheticSqliteActivationCoordinator.php';
require_once __DIR__ . '/../app/InternalStorage/Activation/SyntheticProtectedGenerationRegistry.php';
require_once __DIR__ . '/../app/InternalStorage/Backup/ActiveSqliteBackupManager.php';
require_once __DIR__ . '/../app/Runtime/SqliteRuntimeCapability.php';

function activeBackupAssert(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function activeBackupReason(Throwable $e):string{return $e instanceof SqliteBackupException?$e->reason:($e instanceof InternalStorageException?$e->reason():$e->getMessage());}
function activeBackupFailure(callable $operation,string|array $reasons):void{try{$operation();}catch(Throwable $e){$expected=is_array($reasons)?$reasons:[$reasons];activeBackupAssert(in_array(activeBackupReason($e),$expected,true),'Unexpected active-backup failure: '.activeBackupReason($e));return;}throw new RuntimeException('Expected active-backup failure.');}
function activeBackupRemove(string $path):void{if(!is_dir($path))return;$items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($items as $item)$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());@rmdir($path);}
function activeBackupInstall(string $path):SqliteInstallationRequest{return SqliteInstallationRequest::fromArray(['destinationPath'=>$path,'name'=>'Active Backup Administrator','username'=>'Backup.Admin','mobile'=>'+15550009991','email'=>'backup@example.test','password'=>'Active-Backup-Password-1!','passwordConfirmation'=>'Active-Backup-Password-1!']);}

/** @return array<string,mixed> */
function activeBackupFixture(string $root,string $name):array
{
    $path=$root.'/'.$name;mkdir($path,0700,true);chmod($path,0700);$environment=SyntheticActivationEnvironment::create($path);
    $database=$path.'/internal.sqlite';(new SqliteInstallationInitializer())->initialize(activeBackupInstall($database));
    $config=new InternalStorageConfiguration(['GENERIC_INTERNAL_STORAGE'=>'sqlite','GENERIC_INTERNAL_DATABASE_PATH'=>$database],$path,PHP_OS_FAMILY,[]);
    $connection=(new SqliteConnectionFactory($config))->openExistingReadOnly();$metadata=SqliteStorageMetadata::load($connection);$connection=null;
    $deploymentId=hash('sha256','active-backup-deployment-'.$name);$operationId=substr(hash('sha256','active-backup-operation-'.$name),0,32);$authorityId=substr(hash('sha256','active-backup-authority-'.$name),0,32);
    $keys=['maintenance'=>random_bytes(32),'approval'=>random_bytes(32),'authority'=>random_bytes(32),'registry'=>random_bytes(32),
        'registryWriter'=>random_bytes(32),'journal'=>random_bytes(32),'journalWriter'=>random_bytes(32),'backupEncryption'=>random_bytes(32),'backupAuthentication'=>random_bytes(32)];
    foreach(['registry','journal','authority','archives','restore'] as $directory){mkdir($path.'/'.$directory,0700);chmod($path.'/'.$directory,0700);}
    $registry=SyntheticProtectedGenerationRegistry::initialize($path.'/registry',$deploymentId,$keys['registry'],$keys['registryWriter']);
    $journal=ActivationJournal::initializeStorage($path.'/journal',$keys['journal'],$keys['journalWriter']);
    $ownership=bin2hex(random_bytes(16));$lock=$path.'/maintenance.lock';file_put_contents($lock,$ownership.PHP_EOL);chmod($lock,0600);
    $sourceFingerprint=hash('sha256','active-backup-source-'.$metadata->databaseId);$now=gmdate(DATE_ATOM);$writers=[];
    foreach(OfflineMaintenanceEvidence::WRITERS as $writer)$writers[$writer]=['observedAt'=>$now,'proof'=>hash('sha256',$writer.$ownership),'state'=>'stopped'];
    $evidence=$path.'/maintenance-evidence.json';$evidenceJson=OfflineMaintenanceEvidence::signedJson(['ownershipId'=>$ownership,
        'lockFingerprint'=>hash_file('sha256',$lock),'sourceFingerprint'=>$sourceFingerprint,'issuedAt'=>$now,
        'expiresAt'=>(new DateTimeImmutable('+1 hour'))->format(DATE_ATOM),'writers'=>$writers],$keys['maintenance']);
    file_put_contents($evidence,$evidenceJson,LOCK_EX);chmod($evidence,0600);
    $approval=$path.'/operator-approval.json';SyntheticOperatorApproval::publish($approval,['deploymentId'=>$deploymentId,'databaseId'=>$metadata->databaseId,
        'installationId'=>$metadata->installationId,'migrationId'=>null,'operationId'=>$operationId,'authorityId'=>$authorityId,'previousAuthorityId'=>null,
        'registrySequence'=>0,'registryStorageGeneration'=>0,'maintenanceEvidenceFingerprint'=>hash('sha256',$evidenceJson),'issuedAt'=>$now,
        'expiresAt'=>(new DateTimeImmutable('+1 hour'))->format(DATE_ATOM)],$keys['approval']);
    $authority=$path.'/authority/authority-v2.json';
    $activation=new SyntheticActivationRequest($environment,$database,$authority,$approval,$keys['approval'],$lock,$evidence,$keys['maintenance'],
        $journal,$path.'/journal',$keys['journalWriter'],$registry,$keys['registryWriter'],$keys['authority'],'synthetic-v1',$deploymentId,
        $metadata->installationId,$metadata->databaseId,null,$operationId,$authorityId,null,0,0);
    (new SyntheticSqliteActivationCoordinator())->activate($activation);
    $separated=array_map(static fn(string $key):string=>hash('sha256',$key),[$keys['authority'],$keys['registry'],$keys['registryWriter'],$keys['journal'],$keys['journalWriter'],$keys['maintenance'],$keys['approval']]);
    $backupKeys=new ActiveBackupKeyMaterial($keys['backupEncryption'],$keys['backupAuthentication'],'backup-encryption-v1','backup-authentication-v1',$separated);
    $backup=new ActiveSqliteBackupRequest($environment,$database,$authority,$keys['authority'],'synthetic-v1',$deploymentId,$authorityId,$operationId,$registry,$journal,$backupKeys);
    $restore=new ActiveSqliteRestoreRequest($environment,$authority,$keys['authority'],'synthetic-v1',$deploymentId,$authorityId,$registry,$journal,$backupKeys);
    return compact('path','environment','database','metadata','deploymentId','operationId','authorityId','authority','keys','registry','journal','backupKeys','backup','restore');
}

/** @return array{manifest:array,manifestJson:string,signatureJson:string,cipher:string} */
function activeBackupParts(string $path):array
{
    $bytes=file_get_contents($path);$offset=strlen(ActiveBackupArchive::MAGIC);$newline=strpos($bytes,"\n",$offset);$manifestLength=(int)substr($bytes,$offset,$newline-$offset);$offset=$newline+1;
    $newline=strpos($bytes,"\n",$offset);$signatureLength=(int)substr($bytes,$offset,$newline-$offset);$offset=$newline+1;
    $manifestJson=substr($bytes,$offset,$manifestLength);$offset+=$manifestLength;$signatureJson=substr($bytes,$offset,$signatureLength);$offset+=$signatureLength;
    return ['manifest'=>json_decode($manifestJson,true,64,JSON_THROW_ON_ERROR),'manifestJson'=>$manifestJson,'signatureJson'=>$signatureJson,'cipher'=>substr($bytes,$offset)];
}
function activeBackupCanonical(array $value):string{$sort=function(mixed $v)use(&$sort):mixed{if(!is_array($v))return $v;if(!array_is_list($v))ksort($v,SORT_STRING);foreach($v as $k=>$child)$v[$k]=$sort($child);return $v;};return json_encode($sort($value),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;}
function activeBackupRepack(string $target,array $parts,array $manifest,ActiveBackupKeyMaterial $keys):void
{
    $json=activeBackupCanonical($manifest);$signature=(new ActiveBackupArchive())->signature($json,$keys);
    file_put_contents($target,ActiveBackupArchive::MAGIC.strlen($json)."\n".strlen($signature)."\n".$json.$signature.$parts['cipher']);chmod($target,0600);
}
function activeBackupEncryptDatabase(string $database,string $target,array $parts,ActiveBackupKeyMaterial $keys):void
{
    $encrypted=$target.'.enc';$archive=new ActiveBackupArchive();$crypto=$archive->encrypt($database,$encrypted,$parts['manifest']['backupId'],$keys);
    $manifest=$parts['manifest'];$manifest['payload']['plainLength']=$crypto['plainLength'];$manifest['payload']['plainSha256']=$crypto['plainSha256'];
    $manifest['payload']['encryptedLength']=$crypto['encryptedLength'];$manifest['payload']['encryptedSha256']=$crypto['encryptedSha256'];
    $manifest['encryption']['header']=$crypto['header'];$json=activeBackupCanonical($manifest);$signature=$archive->signature($json,$keys);
    $archive->publish($target,$json,$signature,$encrypted);@unlink($encrypted);
}

$root=sys_get_temp_dir().'/generic-active-backup-'.bin2hex(random_bytes(8));mkdir($root,0700,true);chmod($root,0700);
try{
    $fixture=activeBackupFixture($root,'primary');$manager=new ActiveSqliteBackupManager();$archive=$fixture['path'].'/archives/active.grfbackup';

    // Exceed the old format-5 limit without loading the payload into PHP memory.
    $pdo=new PDO('sqlite:'.$fixture['database']);$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    activeBackupAssert(strtolower((string)$pdo->query('PRAGMA journal_mode')->fetchColumn())==='wal','Active source is not in WAL mode.');
    $pdo->exec('CREATE TABLE synthetic_large_payload (id INTEGER PRIMARY KEY, bytes BLOB NOT NULL)');
    $pdo->exec("INSERT INTO synthetic_large_payload(bytes) VALUES(randomblob(6291456))");$pdo=null;
    $report=$manager->create($fixture['backup'],$archive,str_repeat('a',32));
    activeBackupAssert($report['formatVersion']===6&&$report['encrypted']&&$report['archiveBytes']>5*1024*1024
        &&$report['peakChunkBytes']===1048576,'Active streaming backup report is invalid.');
    $raw=file_get_contents($archive);activeBackupAssert(!str_contains($raw,'SQLite format 3')&&!str_contains($raw,'Active Backup Administrator'),
        'Active archive exposed plaintext SQLite content.');
    $verified=$manager->verify($archive,$fixture['restore']);activeBackupAssert($verified['status']==='verified','Active backup did not verify.');
    activeBackupFailure(fn()=>$manager->create($fixture['backup'],$archive,str_repeat('f',32)),'active_backup_destination_collision');
    $sourceHash=hash_file('sha256',$fixture['database']);$authorityHash=hash_file('sha256',$fixture['authority']);
    $registryDigest=$fixture['registry']->readCurrent($fixture['deploymentId'])->digest();
    $staging=$fixture['path'].'/restore/candidate';$staged=$manager->stageRestore($archive,$staging,$fixture['restore']);
    activeBackupAssert($staged['ready']&&is_file($staging.'/internal.sqlite')&&is_file($staging.'/.staged-restore-complete.json')
        &&$staged['recoveryPlan']['classification']==='candidate_consistent_with_current_authority'
        &&!$staged['activation']['performed']&&!$staged['authorityPublicationPerformed']&&!$staged['externalGenerationMutationPerformed'],
        'Staged restore was not non-operational or consistently classified.');
    activeBackupAssert(hash_equals($sourceHash,hash_file('sha256',$fixture['database']))
        &&hash_equals($authorityHash,hash_file('sha256',$fixture['authority']))
        &&hash_equals($registryDigest,$fixture['registry']->readCurrent($fixture['deploymentId'])->digest()),
        'Staged restore modified active database, authority, or registry state.');

    // A concurrent committed writer must not invalidate the online snapshot.
    $ready=$fixture['path'].'/writer.ready';$process=proc_open([PHP_BINARY,__DIR__.'/SqliteBackupConcurrentWriter.php',$fixture['database'],$ready],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);activeBackupAssert(is_resource($process),'Concurrent writer failed to start.');
    $deadline=microtime(true)+5;while(!is_file($ready)&&microtime(true)<$deadline)usleep(10000);activeBackupAssert(is_file($ready),'Concurrent writer not ready.');
    $concurrentArchive=$fixture['path'].'/archives/concurrent.grfbackup';$manager->create($fixture['backup'],$concurrentArchive,str_repeat('b',32));
    foreach($pipes as $pipe)fclose($pipe);activeBackupAssert(proc_close($process)===0,'Concurrent writer failed.');
    activeBackupAssert($manager->verify($concurrentArchive,$fixture['restore'])['status']==='verified','Concurrent active snapshot was inconsistent.');

    // Wrong keys and ciphertext/manifest tampering fail before a candidate is trusted.
    $wrongKeys=new ActiveBackupKeyMaterial(random_bytes(32),random_bytes(32),'backup-encryption-v1','backup-authentication-v1');
    $wrongRestore=new ActiveSqliteRestoreRequest($fixture['environment'],$fixture['authority'],$fixture['keys']['authority'],'synthetic-v1',
        $fixture['deploymentId'],$fixture['authorityId'],$fixture['registry'],$fixture['journal'],$wrongKeys);
    activeBackupFailure(fn()=>$manager->verify($archive,$wrongRestore),'active_backup_manifest_authentication_failed');
    $parts=activeBackupParts($archive);$tamperedCipher=$fixture['path'].'/archives/tampered-cipher.grfbackup';$tampered=$raw;$tampered[strlen($tampered)-20]=chr(ord($tampered[strlen($tampered)-20])^1);file_put_contents($tamperedCipher,$tampered);chmod($tamperedCipher,0600);
    activeBackupFailure(fn()=>$manager->verify($tamperedCipher,$fixture['restore']),['active_backup_payload_authentication_failed','active_backup_payload_mismatch']);
    $tamperedManifest=$fixture['path'].'/archives/tampered-manifest.grfbackup';$changed=$raw;$manifestStart=strlen(ActiveBackupArchive::MAGIC)+strlen((string)strlen($parts['manifestJson']))+1+strlen((string)strlen($parts['signatureJson']))+1;
    $changed[$manifestStart+10]=chr(ord($changed[$manifestStart+10])^1);file_put_contents($tamperedManifest,$changed);chmod($tamperedManifest,0600);
    activeBackupFailure(fn()=>$manager->verify($tamperedManifest,$fixture['restore']),['active_backup_manifest_authentication_failed','active_backup_manifest_invalid']);

    // Strict manifest identity, required fields, and fixed entry name reject confusion/traversal.
    foreach([
        'wrong-deployment'=>static function(array &$m):void{$m['identities']['deploymentId']=str_repeat('f',64);},
        'wrong-database'=>static function(array &$m):void{$m['identities']['databaseId']=str_repeat('f',64);},
        'wrong-installation'=>static function(array &$m):void{$m['identities']['installationId']=str_repeat('f',64);},
        'wrong-authority'=>static function(array &$m):void{$m['identities']['authorityId']=str_repeat('f',32);},
        'traversal'=>static function(array &$m):void{$m['payload']['entry']='../../active.sqlite';},
        'unknown-field'=>static function(array &$m):void{$m['unexpected']=true;},
        'missing-field'=>static function(array &$m):void{unset($m['sqlite']['activationGeneration']);},
        'archive-bomb'=>static function(array &$m):void{$m['payload']['plainLength']=1000000000000;},
    ] as $name=>$mutate){$manifest=$parts['manifest'];$mutate($manifest);$path=$fixture['path'].'/archives/'.$name.'.grfbackup';activeBackupRepack($path,$parts,$manifest,$fixture['backupKeys']);
        activeBackupFailure(fn()=>$manager->verify($path,$fixture['restore']),$name==='wrong-deployment'?'active_backup_deployment_mismatch':($name==='wrong-database'||$name==='wrong-installation'||$name==='wrong-authority'?'active_backup_manifest_database_mismatch':'active_backup_manifest_invalid'));}

    // Authenticated corruption, unsupported schema, and a missing domain are rejected by SQLite validation.
    $invalidDirectory=$fixture['path'].'/invalid-payloads';mkdir($invalidDirectory,0700);chmod($invalidDirectory,0700);
    $corruptDatabase=$invalidDirectory.'/corrupt.sqlite';file_put_contents($corruptDatabase,"SQLite format 3\0".random_bytes(2048));chmod($corruptDatabase,0600);
    $corruptArchive=$fixture['path'].'/archives/corrupt-database.grfbackup';activeBackupEncryptDatabase($corruptDatabase,$corruptArchive,$parts,$fixture['backupKeys']);
    activeBackupFailure(fn()=>$manager->verify($corruptArchive,$fixture['restore']),'active_backup_database_invalid');
    $futureDatabase=$invalidDirectory.'/future.sqlite';copy($staging.'/internal.sqlite',$futureDatabase);chmod($futureDatabase,0600);
    $futurePdo=new PDO('sqlite:'.$futureDatabase);$futurePdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $futureVersion=InternalSchema::latestVersion()+1;$futurePdo->exec("INSERT INTO schema_migrations(version,name,checksum,applied_at) VALUES({$futureVersion},'unsupported',lower(hex(randomblob(32))),CURRENT_TIMESTAMP)");$futurePdo=null;
    $futureArchive=$fixture['path'].'/archives/future-schema.grfbackup';activeBackupEncryptDatabase($futureDatabase,$futureArchive,$parts,$fixture['backupKeys']);
    activeBackupFailure(fn()=>$manager->verify($futureArchive,$fixture['restore']),'active_backup_database_invalid');
    $missingDomainDatabase=$invalidDirectory.'/missing-domain.sqlite';copy($staging.'/internal.sqlite',$missingDomainDatabase);chmod($missingDomainDatabase,0600);
    $missingPdo=new PDO('sqlite:'.$missingDomainDatabase);$missingPdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $missingPdo->exec('PRAGMA foreign_keys=OFF');$missingPdo->exec('DROP TABLE application_services');$missingPdo=null;
    $missingDomainArchive=$fixture['path'].'/archives/missing-domain.grfbackup';activeBackupEncryptDatabase($missingDomainDatabase,$missingDomainArchive,$parts,$fixture['backupKeys']);
    activeBackupFailure(fn()=>$manager->verify($missingDomainArchive,$fixture['restore']),'active_backup_database_invalid');

    // Destination collision and symlink paths preserve existing targets.
    $collision=$fixture['path'].'/restore/existing';mkdir($collision,0700);file_put_contents($collision.'/marker','preserve');
    activeBackupFailure(fn()=>$manager->stageRestore($archive,$collision,$fixture['restore']),'active_restore_destination_collision');
    activeBackupAssert(file_get_contents($collision.'/marker')==='preserve','Restore collision modified existing content.');
    $link=$fixture['path'].'/restore/link';symlink($collision,$link);activeBackupFailure(fn()=>$manager->stageRestore($archive,$link,$fixture['restore']),'synthetic_activation_path_outside_harness');

    // Interrupted backup and restore clean only operation-owned temporary artifacts.
    $interruptedArchive=$fixture['path'].'/archives/interrupted.grfbackup';$interruptBackup=new ActiveSqliteBackupManager(null,null,
        static function(string $stage):void{if($stage==='before_publication')throw new RuntimeException('simulated_backup_interruption');});
    activeBackupFailure(fn()=>$interruptBackup->create($fixture['backup'],$interruptedArchive,str_repeat('c',32)),'active_backup_failed');
    activeBackupAssert(!file_exists($interruptedArchive)&&(glob($fixture['path'].'/archives/.active-backup-*')?:[])===[],'Interrupted backup left artifacts.');
    $diskFullArchive=$fixture['path'].'/archives/disk-full.grfbackup';$diskFull=new ActiveSqliteBackupManager(null,null,
        static function(string $stage):void{if($stage==='before_publication')throw new SqliteBackupException('simulated_disk_full');});
    activeBackupFailure(fn()=>$diskFull->create($fixture['backup'],$diskFullArchive,str_repeat('e',32)),'simulated_disk_full');
    activeBackupAssert(!file_exists($diskFullArchive),'Disk-full simulation published an archive.');
    $interruptedStage=$fixture['path'].'/restore/interrupted';$interruptRestore=new ActiveSqliteBackupManager(null,null,
        static function(string $stage):void{if($stage==='after_restore_validation')throw new RuntimeException('simulated_restore_interruption');});
    activeBackupFailure(fn()=>$interruptRestore->stageRestore($archive,$interruptedStage,$fixture['restore']),'simulated_restore_interruption');
    activeBackupAssert(!file_exists($interruptedStage)&&(glob($fixture['path'].'/restore/.active-restore-*')?:[])===[],'Interrupted restore left plaintext artifacts.');

    // Missing registry and stale generation are plans, never automatic mutations or JSON fallback.
    $missingReader=new class implements ExternalGenerationReader{public function readCurrent(string $deploymentId):ExternalGenerationRecord{throw new InternalStorageException('external_generation_missing');}};
    $missingRestore=new ActiveSqliteRestoreRequest($fixture['environment'],$fixture['authority'],$fixture['keys']['authority'],'synthetic-v1',
        $fixture['deploymentId'],$fixture['authorityId'],$missingReader,$fixture['journal'],$fixture['backupKeys']);
    $missingStage=$fixture['path'].'/restore/missing-registry';$missing=$manager->stageRestore($archive,$missingStage,$missingRestore);
    activeBackupAssert($missing['recoveryPlan']['classification']==='candidate_with_missing_trusted_state'&&!$missing['recoveryPlan']['jsonFallbackPermitted'],
        'Missing registry did not fail closed into planning.');
    $current=$fixture['registry']->readCurrent($fixture['deploymentId']);$advanced=$fixture['registry']->compareAndAdvance(new ExternalGenerationAdvanceRequest(
        $fixture['deploymentId'],$current->sequence(),$current->digest(),$fixture['authorityId'],$report['storageGeneration']+100,
        $fixture['metadata']->databaseId,$fixture['authorityId'],str_repeat('d',32)),$fixture['keys']['registryWriter'])->record;
    $candidatePdo=new PDO('sqlite:'.$staging.'/internal.sqlite');$candidate=SqliteStorageMetadata::load($candidatePdo);$candidatePdo=null;
    $authorityRecord=ActivationAuthorityRecord::parse((new AuthorityFileReader())->read($fixture['authority']),$fixture['keys']['authority']);
    $stalePlan=(new ActiveBackupRecoveryPlanner())->plan($parts['manifest'],$candidate,$authorityRecord,$advanced,$parts['manifest']['activationJournal']['headDigest']);
    activeBackupAssert($stalePlan['classification']==='candidate_older_than_trusted_generation'&&$stalePlan['manualOperatorApprovalRequired'],
        'Stale backup was not rejected by recovery planning.');

    // Incomplete activation evidence cannot create a backup.
    $incomplete=activeBackupFixture($root,'incomplete-journal');$emptyJournalPath=$incomplete['path'].'/empty-journal';mkdir($emptyJournalPath,0700);chmod($emptyJournalPath,0700);
    $emptyJournal=ActivationJournal::initializeStorage($emptyJournalPath,random_bytes(32),random_bytes(32));
    $badRequest=new ActiveSqliteBackupRequest($incomplete['environment'],$incomplete['database'],$incomplete['authority'],$incomplete['keys']['authority'],
        'synthetic-v1',$incomplete['deploymentId'],$incomplete['authorityId'],$incomplete['operationId'],$incomplete['registry'],$emptyJournal,$incomplete['backupKeys']);
    activeBackupFailure(fn()=>$manager->create($badRequest,$incomplete['path'].'/archives/invalid.grfbackup'),['activation_journal_incomplete','active_backup_failed']);

    // Production composition and application-driver boundaries remain untouched.
    $capability=(new SqliteRuntimeCapability())->report(new InternalStorageConfiguration([],$root,PHP_OS_FAMILY,[]));
    activeBackupAssert($capability['activeBackend']==='json'&&!$capability['sqliteActivationImplemented'],'Active backup enabled SQLite runtime.');
    foreach(['api/index.php','admin/api.php','sqlparser/index.php','app/Storage/StorageRepositoryFactory.php','database/drivers/SQLiteDriver.php'] as $file)
        activeBackupAssert(!str_contains((string)file_get_contents(dirname(__DIR__).'/'.$file),'ActiveSqliteBackupManager'),'Production routing references active backup.');
    echo 'Active SQLite synthetic observation: archiveBytes='.$report['archiveBytes']
        .', backupMs='.$report['durationMilliseconds'].', restoreValidationMs='.$staged['durationMilliseconds']
        .', phpPeakBytes='.memory_get_peak_usage(true).", chunkBytes={$report['peakChunkBytes']}.\n";
    echo "Active SQLite backup and staged recovery tests passed.\n";
}finally{activeBackupRemove($root);}
