<?php

require_once __DIR__ . '/../core/JsonFileStore.php';
require_once __DIR__ . '/../app/Configuration/RuntimeConfiguration.php';
require_once __DIR__ . '/../app/InternalStorage/Migration/OfflineMigrationCoordinator.php';
require_once __DIR__ . '/../app/InternalStorage/Authority/AuthorityRecordPublisher.php';

function offlineAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function offlineFailure(callable $operation, string|array $reasons): void
{
    try { $operation(); }
    catch (MigrationException|InternalStorageException $exception) {
        $reason = $exception instanceof MigrationException ? $exception->reason : $exception->reason();
        $expected = is_array($reasons) ? $reasons : [$reasons];
        offlineAssert(in_array($reason, $expected, true), "Unexpected offline failure: {$reason}.");
        return;
    }
    throw new RuntimeException('Expected offline operation to fail.');
}

function offlineDocuments(DatabaseCredentialEncryption $encryption): array
{
    $userId = str_repeat('b', 32);
    return [
        'installation'=>['version'=>1, 'installationId'=>str_repeat('a',64), 'initialized'=>true],
        'users'=>['version'=>4, 'users'=>[[
            'id'=>$userId, 'name'=>'Offline Admin', 'username'=>'Offline.Admin', 'mobile'=>'+15550009001',
            'email'=>null, 'passwordHash'=>password_hash('offline-password', PASSWORD_DEFAULT),
            'enabled'=>true, 'backendRole'=>'system-administrator', 'frontendAccess'=>true,
            'frontendRole'=>'application-administrator', 'createdAt'=>'2026-01-01T00:00:00+00:00', 'authVersion'=>1,
        ]]],
        'apiKeys'=>['version'=>3, 'keys'=>[[
            'id'=>str_repeat('d',16), 'name'=>'Offline synthetic key', 'ownerUserId'=>$userId,
            'roles'=>['read-only'], 'secretHash'=>password_hash('offline-api-key', PASSWORD_DEFAULT),
            'fingerprint'=>str_repeat('e',12), 'enabled'=>true, 'revokedAt'=>null,
            'createdAt'=>'2026-01-02T00:00:00+00:00', 'lastUsedAt'=>null,
        ]]],
        'authorization'=>RuntimeConfiguration::authorizationDefaults(),
        'admin'=>RuntimeConfiguration::adminDefaults(),
        'databaseRegistry'=>[
            'version'=>DatabaseRegistry::VERSION, 'defaultDatabase'=>'reporting',
            'servers'=>['primary'=>['name'=>'Primary','enabled'=>true,'connection'=>$encryption->encryptBound([
                'provider'=>'sqlserver','driver'=>'ODBC Driver 18 for SQL Server','server'=>'sql.invalid.test',
                'port'=>'1433','authentication'=>'sql','username'=>'synthetic','password'=>'synthetic-password',
                'options'=>['encrypt'=>true,'trustServerCertificate'=>false,'loginTimeoutSeconds'=>2],
            ], DatabaseRegistry::serverBinding('primary'))]],
            'databases'=>['reporting'=>['name'=>'Reporting','server'=>'primary','enabled'=>true,
                'catalog'=>$encryption->encryptBound(['database'=>'SyntheticCatalog'],DatabaseRegistry::databaseBinding('reporting'))]],
        ],
        'databaseAvailability'=>['version'=>2,'databases'=>['reporting'=>['available'=>false,'updatedAt'=>'2026-01-03T00:00:00+00:00']]],
        'applicationRuntime'=>RuntimeConfiguration::applicationRuntimeDefaults(),
    ];
}

function offlineSources(string $root, array $documents): MigrationSourceSet
{
    if (!is_dir($root)) mkdir($root,0700,true);
    $paths=[];
    foreach (MigrationSourceSet::DOMAINS as $domain) {
        $paths[$domain]=$root.'/'.$domain.'.json'; JsonFileStore::save($paths[$domain],$documents[$domain]);
    }
    return new MigrationSourceSet($paths);
}

function offlineEvidence(string $root, MigrationSourceSet $sources, string $key, ?string $sourceFingerprint=null, ?string $ownership=null): array
{
    $ownership ??= bin2hex(random_bytes(16));
    $lock=$root.'/maintenance.lock'; file_put_contents($lock,$ownership.PHP_EOL); chmod($lock,0600);
    $snapshot=(new JsonSnapshotCapture())->capture($sources);
    $now=gmdate(DATE_ATOM); $writers=[];
    foreach (OfflineMaintenanceEvidence::WRITERS as $writer) {
        $writers[$writer]=['observedAt'=>$now,'proof'=>hash('sha256',$writer.'-'.$ownership),'state'=>'stopped'];
    }
    $values=[
        'ownershipId'=>$ownership,'lockFingerprint'=>hash_file('sha256',$lock),
        'sourceFingerprint'=>$sourceFingerprint ?? $snapshot->sourceFingerprint,
        'issuedAt'=>$now,'expiresAt'=>(new DateTimeImmutable('+1 hour'))->format(DATE_ATOM),'writers'=>$writers,
    ];
    $path=$root.'/maintenance-evidence.json';
    file_put_contents($path,OfflineMaintenanceEvidence::signedJson($values,$key)); chmod($path,0600);
    return ['lock'=>$lock,'evidence'=>$path,'ownership'=>$ownership,'snapshot'=>$snapshot];
}

function offlineRequest(MigrationSourceSet $sources,string $destination,DatabaseCredentialEncryption $encryption,array $maintenance,string $maintenanceKey,string $attestation,string $attestationKey): OfflineMigrationRequest
{
    return new OfflineMigrationRequest($sources,$destination,$encryption,'offline_maintenance_confirmed',$maintenance['lock'],$maintenance['evidence'],
        $maintenanceKey,$attestation,$attestationKey);
}

function offlineRemove(string $path): void
{
    if (!is_dir($path)) return;
    $items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($items as $item)$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname()); @rmdir($path);
}

$root=sys_get_temp_dir().'/generic-offline-migration-'.bin2hex(random_bytes(8)); mkdir($root,0700,true);
$maintenanceKey=random_bytes(32); $attestationKey=random_bytes(32);

try {
    $encryption=new DatabaseCredentialEncryption(base64_encode(str_repeat('o',32)));
    $documents=offlineDocuments($encryption);
    $sourceRoot=$root.'/source'; $sources=offlineSources($sourceRoot,$documents);
    $maintenance=offlineEvidence($root,$sources,$maintenanceKey);
    $destination=$root.'/offline.sqlite'; $attestationPath=$root.'/migration-attestation.json';
    $request=offlineRequest($sources,$destination,$encryption,$maintenance,$maintenanceKey,$attestationPath,$attestationKey);
    offlineFailure(fn()=>new OfflineMigrationRequest($sources,$root.'/unconfirmed.sqlite',$encryption,'yes',
        $maintenance['lock'],$maintenance['evidence'],$maintenanceKey,$root.'/unconfirmed-attestation.json',$attestationKey),
        'offline_migration_request_invalid');
    $sourceHashes=[]; foreach($sources->paths() as $domain=>$path)$sourceHashes[$domain]=hash_file('sha256',$path);
    $report=(new OfflineMigrationCoordinator())->migrate($request);
    offlineAssert($report['state']==='cutover_ready' && $report['activation']['performed']===false
        && $report['inspection']['operationalReady']===false && is_file($destination) && is_file($attestationPath),
        'Successful offline migration did not remain non-operational cutover_ready.');
    foreach($sources->paths() as $domain=>$path)offlineAssert(hash_equals($sourceHashes[$domain],hash_file('sha256',$path)),'Legacy JSON was modified.');
    $attestation=OfflineMigrationAttestation::validateFile($attestationPath,$attestationKey);
    offlineAssert(hash_equals($report['migrationId'],$attestation['migrationId'])
        && hash_equals($maintenance['snapshot']->sourceFingerprint,$attestation['sourceFingerprint']),
        'Migration attestation did not bind source and migration identity.');
    $configuration=new InternalStorageConfiguration(['GENERIC_INTERNAL_STORAGE'=>'sqlite','GENERIC_INTERNAL_DATABASE_PATH'=>$destination],$root,PHP_OS_FAMILY,[]);
    $connection=(new SqliteConnectionFactory($configuration))->openExistingReadOnly();
    $metadata=SqliteStorageMetadata::load($connection);
    offlineAssert($metadata->state==='cutover_ready' && hash_equals(str_repeat('a',64),$metadata->installationId),
        'Installation identity or lifecycle was not preserved.');
    offlineAssert(json_decode((string)$connection->query("SELECT connection_envelope FROM database_server_profiles WHERE id='primary'")->fetchColumn(),true)
        ===$documents['databaseRegistry']['servers']['primary']['connection'], 'Encrypted envelope changed during offline migration.');
    try{$metadata->requireOperational();throw new RuntimeException('Offline destination became operational.');}
    catch(InternalStorageException $exception){offlineAssert($exception->reason()==='initialization_incomplete','Unexpected inactive reason.');}
    $connection=null;
    $lifecycleConnection=(new SqliteConnectionFactory($configuration))->openExisting();
    $lifecycleTransactions=new SqliteTransactionManager($lifecycleConnection);
    offlineFailure(fn()=>(new SqliteLifecycleManager($lifecycleConnection,$lifecycleTransactions))
        ->prepareOfflineMigration($report['migrationId'],$report['sourceFingerprint']),'offline_migration_precondition_failed');
    unset($lifecycleTransactions,$lifecycleConnection); gc_collect_cycles();

    $tampered=json_decode(file_get_contents($attestationPath),true,32,JSON_THROW_ON_ERROR); $tampered['sourceVerification']='failed';
    file_put_contents($attestationPath,json_encode($tampered,JSON_THROW_ON_ERROR)); chmod($attestationPath,0600);
    offlineFailure(fn()=>OfflineMigrationAttestation::validateFile($attestationPath,$attestationKey),['attestation_invalid','attestation_authentication_failed']);

    $missingRoot=$root.'/missing-evidence'; mkdir($missingRoot,0700); $missingSources=offlineSources($missingRoot.'/source',$documents);
    $missingLock=$missingRoot.'/maintenance.lock'; file_put_contents($missingLock,str_repeat('1',32).PHP_EOL); chmod($missingLock,0600);
    $missingRequest=new OfflineMigrationRequest($missingSources,$missingRoot.'/db.sqlite',$encryption,'offline_maintenance_confirmed',$missingLock,
        $missingRoot.'/absent.json',$maintenanceKey,$missingRoot.'/attestation.json',$attestationKey);
    offlineFailure(fn()=>(new OfflineMigrationCoordinator())->migrate($missingRequest),'maintenance_evidence_invalid');

    $mismatchRoot=$root.'/ownership-mismatch'; mkdir($mismatchRoot,0700); $mismatchSources=offlineSources($mismatchRoot.'/source',$documents);
    $mismatchMaintenance=offlineEvidence($mismatchRoot,$mismatchSources,$maintenanceKey);
    file_put_contents($mismatchMaintenance['lock'],str_repeat('2',32).PHP_EOL); chmod($mismatchMaintenance['lock'],0600);
    offlineFailure(fn()=>(new OfflineMigrationCoordinator())->migrate(offlineRequest($mismatchSources,$mismatchRoot.'/db.sqlite',$encryption,
        $mismatchMaintenance,$maintenanceKey,$mismatchRoot.'/attestation.json',$attestationKey)),
        ['maintenance_evidence_invalid','maintenance_ownership_mismatch']);

    $fingerRoot=$root.'/fingerprint'; mkdir($fingerRoot,0700); $fingerSources=offlineSources($fingerRoot.'/source',$documents);
    $fingerMaintenance=offlineEvidence($fingerRoot,$fingerSources,$maintenanceKey);
    $changed=$documents['applicationRuntime']; $changed['generation']++; JsonFileStore::save($fingerSources->paths()['applicationRuntime'],$changed);
    offlineFailure(fn()=>(new OfflineMigrationCoordinator())->migrate(offlineRequest($fingerSources,$fingerRoot.'/db.sqlite',$encryption,
        $fingerMaintenance,$maintenanceKey,$fingerRoot.'/attestation.json',$attestationKey)),'maintenance_source_fingerprint_mismatch');

    $invalidRoot=$root.'/invalid-source'; mkdir($invalidRoot,0700); $invalidDocuments=$documents;
    $invalidDocuments['users']['version']=99; $invalidSources=offlineSources($invalidRoot.'/source',$invalidDocuments);
    $invalidMaintenance=offlineEvidence($invalidRoot,$invalidSources,$maintenanceKey);
    offlineFailure(fn()=>(new OfflineMigrationCoordinator())->migrate(offlineRequest($invalidSources,$invalidRoot.'/db.sqlite',$encryption,
        $invalidMaintenance,$maintenanceKey,$invalidRoot.'/attestation.json',$attestationKey)),'source_validation_failed');
    $missingDomainRoot=$root.'/missing-domain'; mkdir($missingDomainRoot,0700); $missingDomainSources=offlineSources($missingDomainRoot.'/source',$documents);
    $missingDomainMaintenance=offlineEvidence($missingDomainRoot,$missingDomainSources,$maintenanceKey);
    unlink($missingDomainSources->paths()['admin']);
    offlineFailure(fn()=>(new OfflineMigrationCoordinator())->migrate(offlineRequest($missingDomainSources,$missingDomainRoot.'/db.sqlite',$encryption,
        $missingDomainMaintenance,$maintenanceKey,$missingDomainRoot.'/attestation.json',$attestationKey)),'source_missing');

    $mutationRoot=$root.'/source-mutation'; mkdir($mutationRoot,0700); $mutationSources=offlineSources($mutationRoot.'/source',$documents);
    $mutationMaintenance=offlineEvidence($mutationRoot,$mutationSources,$maintenanceKey);
    $mutationCoordinator=new OfflineMigrationCoordinator(function(string $stage)use($mutationSources,$documents):void{
        if($stage==='inside_import'){$state=$documents['applicationRuntime'];$state['generation']++;JsonFileStore::save($mutationSources->paths()['applicationRuntime'],$state);}
    });
    offlineFailure(fn()=>$mutationCoordinator->migrate(offlineRequest($mutationSources,$mutationRoot.'/db.sqlite',$encryption,
        $mutationMaintenance,$maintenanceKey,$mutationRoot.'/attestation.json',$attestationKey)),'source_changed');
    offlineAssert(!is_file($mutationRoot.'/db.sqlite'),'Concurrent source mutation retained a destination.');

    $concurrentRoot=$root.'/concurrent'; mkdir($concurrentRoot,0700); $concurrentSources=offlineSources($concurrentRoot.'/source',$documents);
    $concurrentMaintenance=offlineEvidence($concurrentRoot,$concurrentSources,$maintenanceKey); $secondRejected=false;
    $secondRequest=offlineRequest($concurrentSources,$concurrentRoot.'/second.sqlite',$encryption,$concurrentMaintenance,$maintenanceKey,
        $concurrentRoot.'/second-attestation.json',$attestationKey);
    $firstCoordinator=new OfflineMigrationCoordinator(function(string $stage)use($secondRequest,&$secondRejected):void{
        if($stage==='maintenance_acquired'){try{(new OfflineMigrationCoordinator())->migrate($secondRequest);}catch(MigrationException $e){$secondRejected=$e->reason==='maintenance_ownership_unavailable';}}
    });
    $firstCoordinator->migrate(offlineRequest($concurrentSources,$concurrentRoot.'/first.sqlite',$encryption,$concurrentMaintenance,$maintenanceKey,
        $concurrentRoot.'/first-attestation.json',$attestationKey));
    offlineAssert($secondRejected,'Concurrent offline migration did not reject the second owner.');

    $interruptRoot=$root.'/interrupted'; mkdir($interruptRoot,0700); $interruptSources=offlineSources($interruptRoot.'/source',$documents);
    $interruptMaintenance=offlineEvidence($interruptRoot,$interruptSources,$maintenanceKey);
    $interruptCoordinator=new OfflineMigrationCoordinator(static function(string $stage):void{if($stage==='migration_completed')throw new RuntimeException('interrupt');});
    offlineFailure(fn()=>$interruptCoordinator->migrate(offlineRequest($interruptSources,$interruptRoot.'/shadow.sqlite',$encryption,
        $interruptMaintenance,$maintenanceKey,$interruptRoot.'/attestation.json',$attestationKey)),'offline_migration_failed');
    $interruptedPdo=(new SqliteConnectionFactory(new InternalStorageConfiguration(['GENERIC_INTERNAL_STORAGE'=>'sqlite',
        'GENERIC_INTERNAL_DATABASE_PATH'=>$interruptRoot.'/shadow.sqlite'],$root,PHP_OS_FAMILY,[])))->openExistingReadOnly();
    offlineAssert(SqliteStorageMetadata::load($interruptedPdo)->state==='shadow'&&!is_file($interruptRoot.'/attestation.json'),
        'Interrupted migration became operational or published attestation.'); $interruptedPdo=null;

    $collisionRoot=$root.'/collision'; mkdir($collisionRoot,0700); $collisionSources=offlineSources($collisionRoot.'/source',$documents);
    $collisionMaintenance=offlineEvidence($collisionRoot,$collisionSources,$maintenanceKey);
    file_put_contents($collisionRoot.'/attestation.json','preserve'); chmod($collisionRoot.'/attestation.json',0600);
    offlineFailure(fn()=>(new OfflineMigrationCoordinator())->migrate(offlineRequest($collisionSources,$collisionRoot.'/shadow.sqlite',$encryption,
        $collisionMaintenance,$maintenanceKey,$collisionRoot.'/attestation.json',$attestationKey)),'publication_destination_exists');
    offlineAssert(file_get_contents($collisionRoot.'/attestation.json')==='preserve','Publication collision overwrote an existing attestation.');

    $authorityPath=$root.'/synthetic-authority.json'; $authorityKey=random_bytes(32); $activationId=bin2hex(random_bytes(16));
    $authorityRequest=new AuthorityPublicationRequest($authorityPath,$authorityKey,$metadata->installationId,$metadata->databaseId,
        $metadata->installationId,$activationId,$metadata->schemaVersion,$metadata->generation+1,gmdate(DATE_ATOM));
    $publisher=new AuthorityRecordPublisher(); $prepared=$publisher->prepare($authorityRequest); $record=AuthorityRecord::parse($prepared);
    offlineAssert(hash_equals(hash_hmac('sha256',$record->authenticatedPayload(),$authorityKey),$record->signature()),'Authority signature is invalid.');
    $publisher->publish($authorityRequest); offlineAssert(is_file($authorityPath),'Synthetic authority was not published.');
    offlineFailure(fn()=>$publisher->publish($authorityRequest),'publication_destination_exists');
    $authorityBytes=file_get_contents($authorityPath); offlineAssert($authorityBytes===$prepared,'Authority collision changed the record.');
    try { new AuthorityPublicationRequest($root.'/bad-authority.json',$authorityKey,str_repeat('f',64),$metadata->databaseId,
        $metadata->installationId,$activationId,$metadata->schemaVersion,$metadata->generation+1,gmdate(DATE_ATOM));
        throw new RuntimeException('Mismatched deployment identity was accepted.');
    } catch (InternalStorageException $exception) { offlineAssert($exception->reason()==='authority_publication_input_invalid','Unexpected publication identity failure.'); }

    $activatedAt='2026-11-11T00:00:00+00:00';
    $currentMetadata=new SqliteStorageMetadata($metadata->schemaVersion,'active',10,$metadata->databaseId,
        $metadata->installationId,$activationId,5,$activatedAt);
    $oldMetadata=new SqliteStorageMetadata($metadata->schemaVersion,'active',5,$metadata->databaseId,
        $metadata->installationId,$activationId,5,$activatedAt);
    $authorityValidator=new AuthorityRecordValidator();
    $recordFor=function(int $floor,string $path)use($publisher,$authorityKey,$metadata,$activationId,$activatedAt):void{
        $request=new AuthorityPublicationRequest($path,$authorityKey,$metadata->installationId,$metadata->databaseId,
            $metadata->installationId,$activationId,$metadata->schemaVersion,$floor,$activatedAt);
        file_put_contents($path,$publisher->prepare($request)); chmod($path,0600);
    };
    $currentRecord=$root.'/current-record.json'; $recordFor(10,$currentRecord);
    offlineFailure(fn()=>$authorityValidator->validateFile($currentRecord,$authorityKey,$oldMetadata,
        $metadata->installationId,$activationId,$metadata->schemaVersion),'storage_generation_stale');
    $oldRecord=$root.'/old-record.json'; $recordFor(5,$oldRecord);
    offlineAssert($authorityValidator->validateFile($oldRecord,$authorityKey,$currentMetadata,
        $metadata->installationId,$activationId,$metadata->schemaVersion) instanceof AuthorityRecord,
        'Test precondition: same-identity older authority should expose the documented replay limitation.');
    offlineAssert($authorityValidator->validateFile($oldRecord,$authorityKey,$oldMetadata,
        $metadata->installationId,$activationId,$metadata->schemaVersion) instanceof AuthorityRecord,
        'Test precondition: combined database/authority rollback limitation was not reproduced.');
    $tamperedAuthority=json_decode(file_get_contents($currentRecord),true,32,JSON_THROW_ON_ERROR);
    $tamperedAuthority['minimumStorageGeneration']=9; file_put_contents($currentRecord,json_encode($tamperedAuthority,JSON_THROW_ON_ERROR)); chmod($currentRecord,0600);
    offlineFailure(fn()=>$authorityValidator->validateFile($currentRecord,$authorityKey,$currentMetadata,
        $metadata->installationId,$activationId,$metadata->schemaVersion),'authority_authentication_failed');

    offlineAssert(!str_contains((string)file_get_contents(__DIR__.'/../app/Storage/StorageRepositoryFactory.php'),'OfflineMigrationCoordinator'),
        'Operational repository factory was changed.');
    foreach(['api/index.php','admin/api.php','sqlparser/index.php']as$entry)offlineAssert(!str_contains((string)file_get_contents(dirname(__DIR__).'/'.$entry),'OfflineMigrationCoordinator'),'Production routing changed.');
    echo "Offline migration coordinator and authority publication preparation tests passed.\n";
} finally { offlineRemove($root); }
