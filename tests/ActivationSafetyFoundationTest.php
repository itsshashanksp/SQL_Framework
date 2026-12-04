<?php

require_once __DIR__ . '/../app/InternalStorage/Installation/SqliteInstallationInitializer.php';
require_once __DIR__ . '/../app/InternalStorage/Activation/SyntheticProtectedGenerationRegistry.php';
require_once __DIR__ . '/../app/InternalStorage/Activation/ActivationJournal.php';
require_once __DIR__ . '/../app/InternalStorage/Activation/ActivationRecoveryInspector.php';
require_once __DIR__ . '/../app/InternalStorage/Authority/ActivationAuthorityPublisher.php';
require_once __DIR__ . '/../app/Runtime/SqliteRuntimeCapability.php';

function activationAssert(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function activationFailure(callable $operation,string|array $reasons):void{
    try{$operation();}catch(InternalStorageException $e){$expected=is_array($reasons)?$reasons:[$reasons];activationAssert(in_array($e->reason(),$expected,true),'Unexpected failure '.$e->reason());return;}
    throw new RuntimeException('Expected activation safety failure.');
}
function activationRemove(string $path):void{
    if(!is_dir($path)){@unlink($path);return;}$items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($items as $item)$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());@rmdir($path);
}
function activationCopyDirectory(string $source,string $destination):void{
    mkdir($destination,0700);chmod($destination,0700);
    foreach(scandir($source)?:[] as $name){if($name==='.'||$name==='..')continue;$from=$source.DIRECTORY_SEPARATOR.$name;$to=$destination.DIRECTORY_SEPARATOR.$name;
        if(is_dir($from))activationCopyDirectory($from,$to);else{copy($from,$to);chmod($to,0600);}}
}
function activationInstallRequest(string $path):SqliteInstallationRequest{return SqliteInstallationRequest::fromArray([
    'destinationPath'=>$path,'name'=>'Activation Safety Administrator','username'=>'Activation.Admin',
    'mobile'=>'+15550009901','email'=>'activation@example.test','password'=>'Activation-Safety-Password-1!',
    'passwordConfirmation'=>'Activation-Safety-Password-1!',
]);}

$root=sys_get_temp_dir().'/generic-activation-safety-'.bin2hex(random_bytes(8));mkdir($root,0700,true);
try{
    $database=$root.'/internal.sqlite';(new SqliteInstallationInitializer())->initialize(activationInstallRequest($database));
    $configuration=new InternalStorageConfiguration(['GENERIC_INTERNAL_STORAGE'=>'sqlite','GENERIC_INTERNAL_DATABASE_PATH'=>$database,'GENERIC_APP_ENV'=>'production'],$root,PHP_OS_FAMILY,[]);
    $connection=(new SqliteConnectionFactory($configuration))->openExisting();$transactions=new SqliteTransactionManager($connection);
    $ready=SqliteStorageMetadata::load($connection);$installationId=(string)$ready->installationId;
    $deploymentId=str_repeat('d',64);$authorityId=str_repeat('a',32);$operationId=str_repeat('b',32);
    $registryKey=random_bytes(32);$registryWriter=random_bytes(32);$journalKey=random_bytes(32);$journalWriter=random_bytes(32);$authorityKey=random_bytes(32);
    foreach(['registry','journal','authority'] as $dir){mkdir($root.'/'.$dir,0700);chmod($root.'/'.$dir,0700);}
    $registry=SyntheticProtectedGenerationRegistry::initialize($root.'/registry',$deploymentId,$registryKey,$registryWriter);
    $initial=$registry->readCurrent($deploymentId);
    activationAssert($initial->sequence()===0&&$initial->storageGeneration()===0&&$initial->authorityId()===null,'Registry initialization invalid.');
    activationFailure(fn()=>$registry->readCurrent(str_repeat('e',64)),'external_generation_history_invalid');

    $request=new ExternalGenerationAdvanceRequest($deploymentId,0,$initial->digest(),null,$ready->generation+1,
        $ready->databaseId,$authorityId,$operationId);
    activationFailure(fn()=>$registry->compareAndAdvance($request,random_bytes(32)),'external_generation_writer_unauthorized');

    // True cross-process CAS: exactly one contender advances generation.
    $concurrentDirectory=$root.'/registry-concurrent';mkdir($concurrentDirectory,0700);chmod($concurrentDirectory,0700);
    $concurrent=SyntheticProtectedGenerationRegistry::initialize($concurrentDirectory,$deploymentId,$registryKey,$registryWriter);
    $concurrentInitial=$concurrent->readCurrent($deploymentId);
    $input=['directory'=>$concurrentDirectory,'authenticationKey'=>bin2hex($registryKey),'writerAuthorization'=>bin2hex($registryWriter),
        'deploymentId'=>$deploymentId,'expectedSequence'=>0,'expectedRecordDigest'=>$concurrentInitial->digest(),'expectedAuthorityId'=>null,
        'nextStorageGeneration'=>3,'databaseId'=>$ready->databaseId,'authorityId'=>$authorityId,'operationId'=>$operationId];
    $inputPath=$root.'/concurrent.json';file_put_contents($inputPath,json_encode($input,JSON_THROW_ON_ERROR),LOCK_EX);chmod($inputPath,0600);
    $command=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/ActivationGenerationConcurrentWorker.php').' '.escapeshellarg($inputPath);
    $processes=[];foreach([1,2] as $_)$processes[]=proc_open($command,[1=>['pipe','w'],2=>['pipe','w']],$pipes[]);
    $statuses=[];$outputs=[];foreach($processes as $i=>$process){$outputs[]=stream_get_contents($pipes[$i][1]).stream_get_contents($pipes[$i][2]);fclose($pipes[$i][1]);fclose($pipes[$i][2]);$statuses[]=proc_close($process);}
    sort($statuses);activationAssert($statuses===[0,3],'Concurrent registry CAS did not produce one winner and one stale contender: '.implode('|',$outputs));

    $journal=ActivationJournal::initializeStorage($root.'/journal',$journalKey,$journalWriter);
    $journalRequest=fn(string $step)=>new ActivationJournalAppendRequest($deploymentId,$operationId,$ready->databaseId,$installationId,
        null,$authorityId,null,$ready->generation,$ready->generation+1,$step);
    activationFailure(fn()=>$journal->append($journalRequest('intent'),random_bytes(32)),'activation_journal_writer_unauthorized');
    $intent=$journal->append($journalRequest('intent'),$journalWriter);
    activationFailure(fn()=>$journal->append($journalRequest('authority_published'),$journalWriter),'activation_journal_step_invalid');
    activationFailure(fn()=>$journal->append($journalRequest('intent'),$journalWriter),'activation_journal_step_invalid');

    $active=(new SqliteLifecycleManager($connection,$transactions))->transition('cutover_ready','active',[
        'authorityId'=>$authorityId,'installationId'=>$installationId,'generation'=>$ready->generation,
    ]);
    $journal->append($journalRequest('database_active'),$journalWriter);
    $connection->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();$connection=null;$transactions=null;gc_collect_cycles();

    $authorityValues=['deploymentId'=>$deploymentId,'activationOperationId'=>$operationId,'authorityId'=>$authorityId,
        'databaseId'=>$active->databaseId,'installationId'=>$installationId,'schemaVersion'=>$active->schemaVersion,
        'minimumStorageGeneration'=>$active->generation,'registrySequence'=>1,'registryStorageGeneration'=>$active->generation,
        'activatedAt'=>$active->activatedAt,'expectedPredecessorAuthorityId'=>null,'authorityKeyVersion'=>'test-v1','state'=>'active'];
    $authorityPath=$root.'/authority/authority-v2.json';(new ActivationAuthorityPublisher())->publish($authorityPath,$authorityValues,$authorityKey);
    $parsed=ActivationAuthorityRecord::parse((new AuthorityFileReader())->read($authorityPath),$authorityKey);
    activationAssert($parsed->deploymentId()===$deploymentId&&$parsed->operationId()===$operationId,'Authority v2 binding invalid.');
    activationFailure(fn()=>AuthorityRecord::parse((new AuthorityFileReader())->read($authorityPath)),
        ['authority_record_version_unsupported','authority_record_fields_invalid']);
    activationFailure(fn()=>ActivationAuthorityRecord::parse((new AuthorityFileReader())->read($authorityPath),random_bytes(32)),'activation_authority_authentication_failed');
    $journal->append($journalRequest('authority_published'),$journalWriter);

    $advanced=$registry->compareAndAdvance($request,$registryWriter)->record;
    activationAssert($advanced->storageGeneration()===$active->generation&&$advanced->sequence()===1,'Registry advance invalid.');
    activationFailure(fn()=>$registry->compareAndAdvance($request,$registryWriter),'external_generation_compare_failed');
    $journal->append($journalRequest('registry_advanced'),$journalWriter);

    $preCommit=(new ActivationRecoveryInspector())->inspect(new RecoveryInspectionRequest($database,$authorityPath,$authorityKey,
        $deploymentId,$authorityId,'test-v1',$operationId,$registry,$journal));
    activationAssert($preCommit->classification==='registry_advanced_journal_not_committed'&&!$preCommit->runtimeEligible,'Precommit recovery classification invalid.');
    $committed=$journal->append($journalRequest('committed'),$journalWriter);
    $history=$journal->readHistory($operationId,$committed->digest());
    $full=(new ActivationRecoveryInspector())->inspect(new RecoveryInspectionRequest($database,$authorityPath,$authorityKey,
        $deploymentId,$authorityId,'test-v1',$operationId,$registry,$journal));
    activationAssert($full->classification==='fully_committed_activation'&&$full->runtimeEligible&&!$full->recoveryRequired,'Committed recovery classification invalid.');
    (new ActivationSafetyValidator())->validate($active,$parsed,$advanced,$history,$deploymentId,$authorityId,InternalSchema::latestVersion(),'test-v1');

    activationFailure(fn()=>(new ActivationSafetyValidator())->validate($active,$parsed,$advanced,$history,str_repeat('c',64),$authorityId,InternalSchema::latestVersion(),'test-v1'),'activation_deployment_mismatch');
    activationFailure(fn()=>(new ActivationSafetyValidator())->validate($active,$parsed,$advanced,array_slice($history,0,4),$deploymentId,$authorityId,InternalSchema::latestVersion(),'test-v1'),'activation_journal_incomplete');
    activationFailure(fn()=>ActivationJournalEntry::parse((new AuthorityFileReader())->read($root.'/journal/'.$operationId.'-01.json'),random_bytes(32)),
        'activation_journal_authentication_failed');

    $wrongDatabaseValues=$authorityValues;$wrongDatabaseValues['databaseId']=str_repeat('1',64);
    $wrongDatabase=ActivationAuthorityRecord::parse(ActivationAuthorityRecord::signedJson($wrongDatabaseValues,$authorityKey),$authorityKey);
    activationFailure(fn()=>(new ActivationSafetyValidator())->validate($active,$wrongDatabase,$advanced,$history,$deploymentId,$authorityId,InternalSchema::latestVersion(),'test-v1'),'activation_database_mismatch');
    $wrongInstallationValues=$authorityValues;$wrongInstallationValues['installationId']=str_repeat('2',64);
    $wrongInstallation=ActivationAuthorityRecord::parse(ActivationAuthorityRecord::signedJson($wrongInstallationValues,$authorityKey),$authorityKey);
    activationFailure(fn()=>(new ActivationSafetyValidator())->validate($active,$wrongInstallation,$advanced,$history,$deploymentId,$authorityId,InternalSchema::latestVersion(),'test-v1'),'activation_installation_mismatch');

    $withoutAuthority=(new ActivationRecoveryInspector())->inspect(new RecoveryInspectionRequest($database,null,$authorityKey,
        $deploymentId,$authorityId,'test-v1',$operationId,$registry,$journal));
    activationAssert($withoutAuthority->classification==='sqlite_active_without_authority','Missing authority classification invalid.');
    $predecessorReader=new class($initial) implements ExternalGenerationReader{
        public function __construct(private ExternalGenerationRecord $record){}
        public function readCurrent(string $deploymentId):ExternalGenerationRecord{return $this->record;}
    };
    $authorityBeforeRegistry=(new ActivationRecoveryInspector())->inspect(new RecoveryInspectionRequest($database,$authorityPath,$authorityKey,
        $deploymentId,$authorityId,'test-v1',$operationId,$predecessorReader,$journal));
    activationAssert($authorityBeforeRegistry->classification==='authority_published_registry_not_advanced','Authority-before-registry classification invalid.');
    $missingReader=new class implements ExternalGenerationReader{
        public function readCurrent(string $deploymentId):ExternalGenerationRecord{throw new InternalStorageException('external_generation_missing');}
    };
    $missingTrusted=(new ActivationRecoveryInspector())->inspect(new RecoveryInspectionRequest($database,$authorityPath,$authorityKey,
        $deploymentId,$authorityId,'test-v1',$operationId,$missingReader,$journal));
    activationAssert($missingTrusted->classification==='missing_trusted_state','Missing trusted-state classification invalid.');

    $staleDatabaseDirectory=$root.'/registry-stale-database';mkdir($staleDatabaseDirectory,0700);chmod($staleDatabaseDirectory,0700);
    $staleDatabaseRegistry=SyntheticProtectedGenerationRegistry::initialize($staleDatabaseDirectory,$deploymentId,$registryKey,$registryWriter);
    $staleInitial=$staleDatabaseRegistry->readCurrent($deploymentId);
    $staleDatabaseRegistry->compareAndAdvance(new ExternalGenerationAdvanceRequest($deploymentId,0,$staleInitial->digest(),null,
        $active->generation+1,$active->databaseId,$authorityId,$operationId),$registryWriter);
    $staleDatabase=(new ActivationRecoveryInspector())->inspect(new RecoveryInspectionRequest($database,$authorityPath,$authorityKey,
        $deploymentId,$authorityId,'test-v1',$operationId,$staleDatabaseRegistry,$journal));
    activationAssert($staleDatabase->classification==='stale_database','Database replay was not rejected by current external generation.');

    $staleAuthorityDirectory=$root.'/registry-stale-authority';mkdir($staleAuthorityDirectory,0700);chmod($staleAuthorityDirectory,0700);
    $staleAuthorityRegistry=SyntheticProtectedGenerationRegistry::initialize($staleAuthorityDirectory,$deploymentId,$registryKey,$registryWriter);
    $staleAuthorityInitial=$staleAuthorityRegistry->readCurrent($deploymentId);
    $staleAuthorityRegistry->compareAndAdvance(new ExternalGenerationAdvanceRequest($deploymentId,0,$staleAuthorityInitial->digest(),null,
        $active->generation,$active->databaseId,str_repeat('f',32),$operationId),$registryWriter);
    $staleAuthority=(new ActivationRecoveryInspector())->inspect(new RecoveryInspectionRequest($database,$authorityPath,$authorityKey,
        $deploymentId,$authorityId,'test-v1',$operationId,$staleAuthorityRegistry,$journal));
    activationAssert($staleAuthority->classification==='stale_authority','Authority replay was not rejected by current registry binding.');

    // A complete replay of every local trust artifact remains self-consistent.
    $replayRoot=$root.'/complete-replay';mkdir($replayRoot,0700);chmod($replayRoot,0700);
    copy($database,$replayRoot.'/internal.sqlite');chmod($replayRoot.'/internal.sqlite',0600);
    activationCopyDirectory($root.'/registry',$replayRoot.'/registry');
    activationCopyDirectory($root.'/journal',$replayRoot.'/journal');
    activationCopyDirectory($root.'/authority',$replayRoot.'/authority');
    $replayRegistry=new SyntheticProtectedGenerationRegistry($replayRoot.'/registry',$registryKey,$registryWriter);
    $replayJournal=new ActivationJournal($replayRoot.'/journal',$journalKey,$journalWriter);
    $completeReplay=(new ActivationRecoveryInspector())->inspect(new RecoveryInspectionRequest($replayRoot.'/internal.sqlite',
        $replayRoot.'/authority/authority-v2.json',$authorityKey,$deploymentId,$authorityId,'test-v1',$operationId,$replayRegistry,$replayJournal));
    activationAssert($completeReplay->classification==='fully_committed_activation',
        'Complete local replay limitation changed; only an independent anchor can reject it.');

    // Journal authentication, rollback/truncation, and fork detection.
    $lastPath=$root.'/journal/'.$operationId.'-05.json';$lastBytes=file_get_contents($lastPath);unlink($lastPath);
    activationFailure(fn()=>$journal->readHistory($operationId,$committed->digest()),'activation_journal_truncated');
    file_put_contents($lastPath,$lastBytes,LOCK_EX);chmod($lastPath,0600);
    $tampered=json_decode($lastBytes,true,32,JSON_THROW_ON_ERROR);$tampered['resultingGeneration']++;
    file_put_contents($lastPath,json_encode($tampered,JSON_THROW_ON_ERROR),LOCK_EX);chmod($lastPath,0600);
    activationFailure(fn()=>$journal->readHistory($operationId),'activation_journal_authentication_failed');
    file_put_contents($lastPath,$lastBytes,LOCK_EX);chmod($lastPath,0600);
    $fork=$root.'/journal/'.$operationId.'-05-fork.json';file_put_contents($fork,$lastBytes,LOCK_EX);chmod($fork,0600);
    activationFailure(fn()=>$journal->readHistory($operationId),'activation_journal_fork_detected');unlink($fork);

    // Registry authentication and rollback/history detection.
    $recordPath=$root.'/registry/generation-00000000000000000001.json';$recordBytes=file_get_contents($recordPath);
    $recordTampered=json_decode($recordBytes,true,32,JSON_THROW_ON_ERROR);$recordTampered['storageGeneration']++;
    file_put_contents($recordPath,json_encode($recordTampered,JSON_THROW_ON_ERROR),LOCK_EX);chmod($recordPath,0600);
    activationFailure(fn()=>$registry->readCurrent($deploymentId),'external_generation_authentication_failed');
    file_put_contents($recordPath,$recordBytes,LOCK_EX);chmod($recordPath,0600);

    // Publication failure is fail-closed and does not create state.
    $failureDir=$root.'/registry-failure';mkdir($failureDir,0700);chmod($failureDir,0700);
    SyntheticProtectedGenerationRegistry::initialize($failureDir,$deploymentId,$registryKey,$registryWriter);
    $failing=new SyntheticProtectedGenerationRegistry($failureDir,$registryKey,$registryWriter,
        static fn(string $path,string $contents)=>throw new InternalStorageException('simulated_disk_full'));
    $failureCurrent=$failing->readCurrent($deploymentId);
    $failureRequest=new ExternalGenerationAdvanceRequest($deploymentId,0,$failureCurrent->digest(),null,3,$active->databaseId,$authorityId,$operationId);
    activationFailure(fn()=>$failing->compareAndAdvance($failureRequest,$registryWriter),'simulated_disk_full');
    activationAssert($failing->readCurrent($deploymentId)->sequence()===0,'Failed registry publication advanced state.');

    if(function_exists('symlink')){$link=$root.'/registry-link';if(@symlink($root.'/registry',$link))activationFailure(fn()=>new SyntheticProtectedGenerationRegistry($link,$registryKey,$registryWriter),'external_generation_path_unsafe');}
    $unsupported=json_decode($recordBytes,true,32,JSON_THROW_ON_ERROR);$unsupported['formatVersion']=2;
    $unsupported['signature']=hash_hmac('sha256',AuthorityRecord::canonicalJson(array_diff_key($unsupported,['signature'=>true])),$registryKey);
    activationFailure(fn()=>ExternalGenerationRecord::parse(json_encode($unsupported,JSON_THROW_ON_ERROR),$registryKey),'external_generation_record_invalid');

    // Replay limitations: local database+authority+journal+registry replay is internally self-consistent.
    // It cannot be detected without an independently retained registry head.
    activationAssert($full->runtimeEligible,'Synthetic committed state unexpectedly failed before replay limitation assertion.');

    $capability=(new SqliteRuntimeCapability())->report(new InternalStorageConfiguration([],$root,PHP_OS_FAMILY,[]));
    activationAssert($capability['activeBackend']==='json'&&$capability['sqliteActivationImplemented']===false,'Activation foundation changed operational authority.');
    $factory=(string)file_get_contents(__DIR__.'/../app/Storage/StorageRepositoryFactory.php');
    activationAssert(!str_contains($factory,'ActivationRecoveryInspector')&&!str_contains($factory,'SyntheticProtectedGenerationRegistry'),'Production factory was coupled to activation safety.');
    foreach(['database/drivers/DatabaseDriverInterface.php','database/drivers/SQLiteDriver.php'] as $driver)activationAssert(!str_contains((string)file_get_contents(dirname(__DIR__).'/'.$driver),'ActivationJournal'),'Application driver architecture changed.');
    echo "SQLite activation safety foundation tests passed.\n";
}finally{unset($connection,$transactions);activationRemove($root);}
