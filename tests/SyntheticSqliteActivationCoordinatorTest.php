<?php

require_once __DIR__ . '/../app/InternalStorage/Installation/SqliteInstallationInitializer.php';
require_once __DIR__ . '/../app/InternalStorage/Activation/SyntheticSqliteActivationCoordinator.php';
require_once __DIR__ . '/../app/InternalStorage/Activation/SyntheticActivationRecoveryPlanner.php';
require_once __DIR__ . '/../app/InternalStorage/Activation/SyntheticProtectedGenerationRegistry.php';
require_once __DIR__ . '/../app/InternalStorage/Migration/OfflineMigrationCoordinator.php';
require_once __DIR__ . '/../core/JsonFileStore.php';
require_once __DIR__ . '/../app/Runtime/SqliteRuntimeCapability.php';

function b8Assert(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function b8Reason(Throwable $e):string{return $e instanceof MigrationException?$e->reason:($e instanceof InternalStorageException?$e->reason():$e->getMessage());}
function b8Failure(callable $operation,string|array $reasons):void{
    try{$operation();}catch(Throwable $e){$expected=is_array($reasons)?$reasons:[$reasons];b8Assert(in_array(b8Reason($e),$expected,true),'Unexpected B8A failure: '.b8Reason($e));return;}
    throw new RuntimeException('Expected B8A failure.');
}
function b8Remove(string $path):void{if(!is_dir($path))return;$items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($items as $item)$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());@rmdir($path);}
function b8InstallRequest(string $path):SqliteInstallationRequest{return SqliteInstallationRequest::fromArray([
    'destinationPath'=>$path,'name'=>'B8A Synthetic Administrator','username'=>'B8A.Admin','mobile'=>'+15550009981',
    'email'=>'b8a@example.test','password'=>'B8A-Synthetic-Password-1!','passwordConfirmation'=>'B8A-Synthetic-Password-1!',
]);}

/** @return array<string,mixed> */
function b8Fixture(string $parent,string $name,?callable $journalPublisher=null):array
{
    $root=$parent.'/'.$name;mkdir($root,0700,true);chmod($root,0700);$environment=SyntheticActivationEnvironment::create($root);
    $database=$root.'/internal.sqlite';(new SqliteInstallationInitializer())->initialize(b8InstallRequest($database));
    $configuration=new InternalStorageConfiguration(['GENERIC_INTERNAL_STORAGE'=>'sqlite','GENERIC_INTERNAL_DATABASE_PATH'=>$database,'GENERIC_APP_ENV'=>'production'],$root,PHP_OS_FAMILY,[]);
    $connection=(new SqliteConnectionFactory($configuration))->openExistingReadOnly();$metadata=SqliteStorageMetadata::load($connection);$connection=null;
    $deploymentId=hash('sha256','deployment-'.$name);$operationId=substr(hash('sha256','operation-'.$name),0,32);
    $authorityId=substr(hash('sha256','authority-'.$name),0,32);$sourceFingerprint=hash('sha256','fresh-install-'.$metadata->databaseId);
    $keys=['maintenance'=>random_bytes(32),'approval'=>random_bytes(32),'authority'=>random_bytes(32),
        'registry'=>random_bytes(32),'registryWriter'=>random_bytes(32),'journal'=>random_bytes(32),'journalWriter'=>random_bytes(32)];
    foreach(['registry','journal','authority'] as $directory){mkdir($root.'/'.$directory,0700);chmod($root.'/'.$directory,0700);}
    $registry=SyntheticProtectedGenerationRegistry::initialize($root.'/registry',$deploymentId,$keys['registry'],$keys['registryWriter']);
    $journal=ActivationJournal::initializeStorage($root.'/journal',$keys['journal'],$keys['journalWriter']);
    if($journalPublisher!==null)$journal=new ActivationJournal($root.'/journal',$keys['journal'],$keys['journalWriter'],$journalPublisher);
    $ownership=bin2hex(random_bytes(16));$lock=$root.'/maintenance.lock';file_put_contents($lock,$ownership.PHP_EOL);chmod($lock,0600);
    $now=gmdate(DATE_ATOM);$writers=[];foreach(OfflineMaintenanceEvidence::WRITERS as $writer)$writers[$writer]=['observedAt'=>$now,'proof'=>hash('sha256',$writer.$ownership),'state'=>'stopped'];
    $evidence=$root.'/maintenance-evidence.json';$evidenceJson=OfflineMaintenanceEvidence::signedJson([
        'ownershipId'=>$ownership,'lockFingerprint'=>hash_file('sha256',$lock),'sourceFingerprint'=>$sourceFingerprint,
        'issuedAt'=>$now,'expiresAt'=>(new DateTimeImmutable('+1 hour'))->format(DATE_ATOM),'writers'=>$writers,
    ],$keys['maintenance']);file_put_contents($evidence,$evidenceJson,LOCK_EX);chmod($evidence,0600);
    $approval=$root.'/operator-approval.json';SyntheticOperatorApproval::publish($approval,[
        'deploymentId'=>$deploymentId,'databaseId'=>$metadata->databaseId,'installationId'=>$metadata->installationId,
        'migrationId'=>null,'operationId'=>$operationId,'authorityId'=>$authorityId,'previousAuthorityId'=>null,
        'registrySequence'=>0,'registryStorageGeneration'=>0,'maintenanceEvidenceFingerprint'=>hash('sha256',$evidenceJson),
        'issuedAt'=>$now,'expiresAt'=>(new DateTimeImmutable('+1 hour'))->format(DATE_ATOM),
    ],$keys['approval']);
    $migrationId=null;$migrationAttestationPath=null;$migrationAttestationKey=null;$databaseEncryption=null;
    $values=compact('environment','database','metadata','deploymentId','operationId','authorityId','registry','journal','lock','evidence','approval','keys','root',
        'migrationId','migrationAttestationPath','migrationAttestationKey','databaseEncryption');
    $values['authority']=$root.'/authority/authority-v2.json';return $values;
}

function b8Request(array $f,array $override=[]):SyntheticActivationRequest
{
    $v=array_replace($f,$override);
    return new SyntheticActivationRequest($v['environment'],$v['database'],$v['authority'],$v['approval'],$v['keys']['approval'],
        $v['lock'],$v['evidence'],$v['keys']['maintenance'],$v['journal'],$v['root'].'/journal',$v['keys']['journalWriter'],
        $v['registry'],$v['keys']['registryWriter'],$v['keys']['authority'],'synthetic-v1',$v['deploymentId'],
        $v['metadata']->installationId,$v['metadata']->databaseId,$v['migrationId'],$v['operationId'],$v['authorityId'],null,0,0,
        $v['databaseEncryption'],$v['migrationAttestationPath'],$v['migrationAttestationKey']);
}

function b8ConvertToMigrated(array $f):array
{
    @unlink($f['database']);@unlink($f['database'].'-wal');@unlink($f['database'].'-shm');
    $encryption=new DatabaseCredentialEncryption(base64_encode(str_repeat('m',32)));
    $installationId=hash('sha256','migrated-install-'.$f['root']);$userId=str_repeat('9',32);
    $documents=[
        'installation'=>['version'=>1,'installationId'=>$installationId,'initialized'=>true],
        'users'=>['version'=>4,'users'=>[['id'=>$userId,'name'=>'Migrated Admin','username'=>'Migrated.Admin',
            'mobile'=>'+15550009982','email'=>null,'passwordHash'=>password_hash('migrated-password',PASSWORD_DEFAULT),
            'enabled'=>true,'backendRole'=>'system-administrator','frontendAccess'=>true,
            'frontendRole'=>'application-administrator','createdAt'=>'2026-01-01T00:00:00+00:00','authVersion'=>1]]],
        'apiKeys'=>RuntimeConfiguration::apiKeyDefaults(),'authorization'=>RuntimeConfiguration::authorizationDefaults(),
        'admin'=>RuntimeConfiguration::adminDefaults(),'databaseRegistry'=>DatabaseRegistry::emptyDocument(),
        'databaseAvailability'=>RuntimeConfiguration::databaseAvailabilityDefaults(),
        'applicationRuntime'=>RuntimeConfiguration::applicationRuntimeDefaults(),
    ];
    $sourceRoot=$f['root'].'/legacy-source';mkdir($sourceRoot,0700);$paths=[];
    foreach(MigrationSourceSet::DOMAINS as $domain){$paths[$domain]=$sourceRoot.'/'.$domain.'.json';JsonFileStore::save($paths[$domain],$documents[$domain]);}
    $sources=new MigrationSourceSet($paths);$snapshot=(new JsonSnapshotCapture())->capture($sources);
    $ownership=trim((string)file_get_contents($f['lock']));$now=gmdate(DATE_ATOM);$writers=[];
    foreach(OfflineMaintenanceEvidence::WRITERS as $writer)$writers[$writer]=['observedAt'=>$now,'proof'=>hash('sha256',$writer.$ownership),'state'=>'stopped'];
    $evidenceJson=OfflineMaintenanceEvidence::signedJson(['ownershipId'=>$ownership,'lockFingerprint'=>hash_file('sha256',$f['lock']),
        'sourceFingerprint'=>$snapshot->sourceFingerprint,'issuedAt'=>$now,'expiresAt'=>(new DateTimeImmutable('+1 hour'))->format(DATE_ATOM),'writers'=>$writers],$f['keys']['maintenance']);
    file_put_contents($f['evidence'],$evidenceJson,LOCK_EX);chmod($f['evidence'],0600);
    $attestation=$f['root'].'/migration-attestation.json';$attestationKey=random_bytes(32);
    $migration=(new OfflineMigrationCoordinator())->migrate(new OfflineMigrationRequest($sources,$f['database'],$encryption,
        'offline_maintenance_confirmed',$f['lock'],$f['evidence'],$f['keys']['maintenance'],$attestation,$attestationKey));
    $configuration=new InternalStorageConfiguration(['GENERIC_INTERNAL_STORAGE'=>'sqlite','GENERIC_INTERNAL_DATABASE_PATH'=>$f['database']],$f['root'],PHP_OS_FAMILY,[]);
    $connection=(new SqliteConnectionFactory($configuration))->openExistingReadOnly();$metadata=SqliteStorageMetadata::load($connection);$connection=null;
    unlink($f['approval']);SyntheticOperatorApproval::publish($f['approval'],[
        'deploymentId'=>$f['deploymentId'],'databaseId'=>$metadata->databaseId,'installationId'=>$metadata->installationId,
        'migrationId'=>$migration['migrationId'],'operationId'=>$f['operationId'],'authorityId'=>$f['authorityId'],'previousAuthorityId'=>null,
        'registrySequence'=>0,'registryStorageGeneration'=>0,'maintenanceEvidenceFingerprint'=>hash('sha256',$evidenceJson),
        'issuedAt'=>$now,'expiresAt'=>(new DateTimeImmutable('+1 hour'))->format(DATE_ATOM)],$f['keys']['approval']);
    return [...$f,'metadata'=>$metadata,'migrationId'=>$migration['migrationId'],'migrationAttestationPath'=>$attestation,
        'migrationAttestationKey'=>$attestationKey,'databaseEncryption'=>$encryption];
}

$root=sys_get_temp_dir().'/generic-b8a-activation-'.bin2hex(random_bytes(8));mkdir($root,0700,true);
try{
    $happy=b8Fixture($root,'happy');$request=b8Request($happy);
    $report=(new SyntheticSqliteActivationCoordinator())->activate($request);
    b8Assert($report['syntheticOnly']&&$report['state']==='committed'&&!$report['runtimeProductionEligible']
        &&$report['recoveryClassification']==='fully_committed_activation','Synthetic activation did not commit safely.');
    $repeat=(new SyntheticSqliteActivationCoordinator())->activate($request);
    b8Assert($repeat['activationPerformed']===false&&count($happy['journal']->readHistory($happy['operationId']))===5,
        'Same-operation retry duplicated activation effects.');
    $plan=(new SyntheticActivationRecoveryPlanner())->plan($request);
    b8Assert($plan['readOnly']&&$plan['proposedAction']==='no_action'&&!$plan['jsonFallbackPermitted'],'Committed recovery plan invalid.');

    $migrated=b8ConvertToMigrated(b8Fixture($root,'migrated'));
    $migratedReport=(new SyntheticSqliteActivationCoordinator())->activate(b8Request($migrated));
    b8Assert($migratedReport['state']==='committed'
        &&$migratedReport['migrationIdentityFingerprint']===hash('sha256',$migrated['migrationId']),
        'Migrated installation attestation was not bound during activation.');

    $boundaries=[
        'before_intent'=>'prepared_not_activated','after_intent'=>'activation_intent_recorded',
        'before_sqlite_activation'=>'activation_intent_recorded','after_sqlite_activation'=>'sqlite_active_without_authority',
        'before_authority_publication'=>'sqlite_active_without_authority',
        'after_authority_publication'=>'authority_published_registry_not_advanced',
        'before_registry_advance'=>'authority_published_registry_not_advanced',
        'after_registry_advance'=>'registry_advanced_journal_not_committed',
        'before_journal_commitment'=>'registry_advanced_journal_not_committed',
        'after_journal_commitment'=>'fully_committed_activation',
    ];
    foreach($boundaries as $stage=>$classification){
        $f=b8Fixture($root,'boundary-'.str_replace('_','-',$stage));$r=b8Request($f);
        $coordinator=new SyntheticSqliteActivationCoordinator(static function(string $current)use($stage):void{if($current===$stage)throw new RuntimeException('simulated-process-interruption');});
        b8Failure(fn()=>$coordinator->activate($r),'simulated-process-interruption');
        $recovery=(new SyntheticActivationRecoveryPlanner())->plan($r);
        b8Assert($recovery['classification']===$classification,"Unexpected recovery classification after {$stage}: ".$recovery['classification']);
        $resumed=(new SyntheticSqliteActivationCoordinator())->activate($r);
        b8Assert($resumed['state']==='committed',"Same operation could not resume after {$stage}.");
    }

    // Concurrent use is rejected by the maintenance lease before mutation.
    $concurrent=b8Fixture($root,'concurrent');$concurrentRequest=b8Request($concurrent);$secondRejected=false;
    $first=new SyntheticSqliteActivationCoordinator(function(string $stage)use($concurrentRequest,&$secondRejected):void{
        if($stage==='after_intent'){try{(new SyntheticSqliteActivationCoordinator())->activate($concurrentRequest);}catch(Throwable $e){$secondRejected=b8Reason($e)==='maintenance_ownership_unavailable';}}
    });
    $first->activate($concurrentRequest);b8Assert($secondRejected,'Concurrent coordinator was not rejected.');

    // A conflicting operation cannot claim an already-active partial operation.
    $conflict=b8Fixture($root,'operation-conflict');$conflictRequest=b8Request($conflict);
    $interrupt=new SyntheticSqliteActivationCoordinator(static function(string $stage):void{if($stage==='after_sqlite_activation')throw new RuntimeException('stop');});
    b8Failure(fn()=>$interrupt->activate($conflictRequest),'stop');
    $otherOperation=substr(hash('sha256','other-operation'),0,32);$otherAuthority=substr(hash('sha256','other-authority'),0,32);
    $now=gmdate(DATE_ATOM);$approvalValues=json_decode((new AuthorityFileReader())->read($conflict['approval']),true,32,JSON_THROW_ON_ERROR);
    foreach(['formatVersion','algorithm','scope','signature'] as $field)unset($approvalValues[$field]);
    $approvalValues['operationId']=$otherOperation;$approvalValues['authorityId']=$otherAuthority;$approvalValues['issuedAt']=$now;
    $approvalValues['expiresAt']=(new DateTimeImmutable('+1 hour'))->format(DATE_ATOM);
    $otherApproval=$conflict['root'].'/operator-approval-other.json';SyntheticOperatorApproval::publish($otherApproval,$approvalValues,$conflict['keys']['approval']);
    $other=b8Request($conflict,['operationId'=>$otherOperation,'authorityId'=>$otherAuthority,'approval'=>$otherApproval]);
    b8Failure(fn()=>(new SyntheticSqliteActivationCoordinator())->activate($other),
        ['activation_resume_evidence_missing','activation_conflicting_operation']);

    // Invalid evidence and approval fail before SQLite mutation.
    $badEvidence=b8Fixture($root,'bad-evidence');$badEvidenceBytes=json_decode(file_get_contents($badEvidence['evidence']),true,32,JSON_THROW_ON_ERROR);
    $badEvidenceBytes['writers']['api']['state']='running';file_put_contents($badEvidence['evidence'],json_encode($badEvidenceBytes,JSON_THROW_ON_ERROR),LOCK_EX);chmod($badEvidence['evidence'],0600);
    b8Failure(fn()=>(new SyntheticSqliteActivationCoordinator())->activate(b8Request($badEvidence)),['writer_evidence_invalid','maintenance_evidence_authentication_failed']);
    $badApproval=b8Fixture($root,'bad-approval');$badApprovalBytes=json_decode(file_get_contents($badApproval['approval']),true,32,JSON_THROW_ON_ERROR);
    $badApprovalBytes['operationId']=str_repeat('f',32);file_put_contents($badApproval['approval'],json_encode($badApprovalBytes,JSON_THROW_ON_ERROR),LOCK_EX);chmod($badApproval['approval'],0600);
    b8Failure(fn()=>(new SyntheticSqliteActivationCoordinator())->activate(b8Request($badApproval)),'operator_approval_authentication_failed');

    // Existing authority collision and conflicting registry CAS both fail closed.
    $authorityCollision=b8Fixture($root,'authority-collision');file_put_contents($authorityCollision['authority'],'preserve',LOCK_EX);chmod($authorityCollision['authority'],0600);
    b8Failure(fn()=>(new SyntheticSqliteActivationCoordinator())->activate(b8Request($authorityCollision)),'activation_authority_collision');
    b8Assert(file_get_contents($authorityCollision['authority'])==='preserve','Authority collision overwrote existing bytes.');
    $registryConflict=b8Fixture($root,'registry-conflict');$current=$registryConflict['registry']->readCurrent($registryConflict['deploymentId']);
    $registryConflict['registry']->compareAndAdvance(new ExternalGenerationAdvanceRequest($registryConflict['deploymentId'],0,$current->digest(),null,3,
        $registryConflict['metadata']->databaseId,str_repeat('e',32),str_repeat('c',32)),$registryConflict['keys']['registryWriter']);
    b8Failure(fn()=>(new SyntheticSqliteActivationCoordinator())->activate(b8Request($registryConflict)),['activation_registry_conflict','activation_registry_predecessor_mismatch']);

    // Journal/disk-full publication failure and SQLite generation overflow remain recoverable and non-committed.
    $journalFailure=b8Fixture($root,'journal-disk-full',static fn(string $path,string $contents)=>throw new InternalStorageException('simulated_disk_full'));
    b8Failure(fn()=>(new SyntheticSqliteActivationCoordinator())->activate(b8Request($journalFailure)),'simulated_disk_full');
    $journalFailurePlan=(new SyntheticActivationRecoveryPlanner())->plan(b8Request($journalFailure));
    b8Assert($journalFailurePlan['classification']==='prepared_not_activated','Journal publication failure changed activation state.');
    $sqliteFailure=b8Fixture($root,'sqlite-failure');
    $failingTransition=new SyntheticSqliteActivationCoordinator(null,
        static fn(PDO $pdo,SqliteTransactionManager $transactions,SqliteStorageMetadata $metadata,SyntheticActivationRequest $request)
            =>throw new InternalStorageException('simulated_sqlite_transaction_failure'));
    b8Failure(fn()=>$failingTransition->activate(b8Request($sqliteFailure)),'simulated_sqlite_transaction_failure');
    b8Assert((new SyntheticActivationRecoveryPlanner())->plan(b8Request($sqliteFailure))['classification']==='activation_intent_recorded',
        'Failed SQLite transaction was misclassified.');

    // Wrong deployment request fails against authenticated approval/registry state.
    $wrongDeployment=b8Fixture($root,'wrong-deployment');
    b8Failure(fn()=>(new SyntheticSqliteActivationCoordinator())->activate(b8Request($wrongDeployment,['deploymentId'=>str_repeat('f',64)])),
        ['operator_approval_binding_mismatch','external_generation_history_invalid']);

    // Hard-disabled integration boundary and compatibility invariants.
    $capability=(new SqliteRuntimeCapability())->report(new InternalStorageConfiguration([],$root,PHP_OS_FAMILY,[]));
    b8Assert($capability['activeBackend']==='json'&&$capability['sqliteActivationImplemented']===false,'B8A enabled SQLite operationally.');
    $factory=(string)file_get_contents(__DIR__.'/../app/Storage/StorageRepositoryFactory.php');
    b8Assert(!str_contains($factory,'SyntheticSqliteActivationCoordinator'),'StorageRepositoryFactory references the coordinator.');
    foreach(['api/index.php','admin/api.php','sqlparser/index.php'] as $entry)b8Assert(!str_contains((string)file_get_contents(dirname(__DIR__).'/'.$entry),'SyntheticSqliteActivationCoordinator'),'Production entry point references the coordinator.');
    foreach(['database/drivers/DatabaseDriverInterface.php','database/drivers/SQLiteDriver.php'] as $driver)b8Assert(!str_contains((string)file_get_contents(dirname(__DIR__).'/'.$driver),'SyntheticSqliteActivationCoordinator'),'Application driver changed.');
    echo "Synthetic SQLite activation coordinator tests passed.\n";
}finally{b8Remove($root);}
