<?php

require_once __DIR__.'/../app/Configuration/InternalStorageConfiguration.php';
require_once __DIR__.'/../app/Configuration/RuntimeConfiguration.php';
require_once __DIR__.'/../app/InternalStorage/SqliteConnectionFactory.php';
require_once __DIR__.'/../app/InternalStorage/SqliteMigrationRunner.php';
require_once __DIR__.'/../app/InternalStorage/SqliteLifecycleManager.php';
require_once __DIR__.'/../app/Storage/Sqlite/SqliteStorageContextBuilder.php';
require_once __DIR__.'/../app/InternalStorage/Protocol/RepositoryProtocolDispatcher.php';
require_once __DIR__.'/../app/Security/DatabaseCredentialEncryption.php';

function repositoryProtocolAssert(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function repositoryProtocolRemove(string $root):void{if(!is_dir($root))return;foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST)as$item)$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());@rmdir($root);}

$root=sys_get_temp_dir().'/generic-repository-protocol-'.bin2hex(random_bytes(8));mkdir($root,0700,true);$path=$root.'/repository.sqlite';
$id=static fn(string $v):string=>hash('sha256',$v);$deployment=$id('repository-deployment');$owner=$id('repository-owner');$token=$id('repository-token');$installationId=$id('repository-installation');
$runtimeIdentity=new SyntheticProtocolIdentity($id('repository-runtime'),['runtime']);$admin=new SyntheticProtocolIdentity($id('repository-admin'),['runtime','administrator']);$operator=new SyntheticProtocolIdentity($id('repository-operator'),['operator']);$identities=[$runtimeIdentity->nodeId=>$runtimeIdentity,$admin->nodeId=>$admin,$operator->nodeId=>$operator];

try{
    $configuration=new InternalStorageConfiguration(['GENERIC_INTERNAL_STORAGE'=>'sqlite','GENERIC_INTERNAL_DATABASE_PATH'=>$path],$root,PHP_OS_FAMILY,[]);
    $pdo=(new SqliteConnectionFactory($configuration))->createForInitialization();$transactions=new SqliteTransactionManager($pdo,new ExclusiveSetupWriterAdmission($root),'setup');(new SqliteMigrationRunner($pdo,$transactions))->initialize();
    $encryption=new DatabaseCredentialEncryption(base64_encode(str_repeat('r',32)));$storage=SqliteStorageContextBuilder::build($pdo,$transactions,$encryption);
    $storage->installation->save(['version'=>1,'installationId'=>$installationId,'initialized'=>false]);
    $storage->users->save(['version'=>4,'users'=>[]]);$storage->apiKeys->update(static function(array &$v):void{$v=['version'=>3,'keys'=>[]];});
    $storage->authorization->save(RuntimeConfiguration::authorizationDefaults());$storage->adminConfiguration->save(RuntimeConfiguration::adminDefaults());
    $connection=['provider'=>'sqlserver','driver'=>'ODBC Driver 18 for SQL Server','server'=>'127.0.0.1','port'=>'1433','authentication'=>'sql','username'=>'synthetic_user','password'=>'synthetic-registry-password','options'=>['encrypt'=>true,'trustServerCertificate'=>false,'loginTimeoutSeconds'=>2]];
    $storage->databaseRegistry->saveServer('primary','Primary',true,$connection);$storage->databaseRegistry->saveDatabase('company','Company','primary',true,'SyntheticCompany');$storage->databaseRegistry->saveDatabase('obsolete','Obsolete','primary',true,'SyntheticObsolete');$storage->databaseRegistry->setDefaultDatabase('company');
    $lifecycle=new SqliteLifecycleManager($pdo,$transactions);$lifecycle->transition('initializing','cutover_ready');$beforeActive=SqliteStorageMetadata::load($pdo);$lifecycle->transition('cutover_ready','active',['authorityId'=>str_repeat('a',32),'installationId'=>$installationId,'generation'=>$beforeActive->generation]);
    $activeMetadata=SqliteStorageMetadata::load($pdo);$protocolHost=$id('repository-protocol-host');$protocolBarrier=DurableWriterAdmissionBarrier::initialize($root.'/admission',$deployment,$protocolHost);
    $transactions=new SqliteTransactionManager($pdo,new DurableSqliteWriterAdmission($protocolBarrier,$activeMetadata->databaseId,(string)$activeMetadata->installationId),'admin');$storage=SqliteStorageContextBuilder::build($pdo,$transactions,$encryption);
    $fencing=new SyntheticFencingProvider($deployment,$owner,7,$token);$protocolMetadata=RepositoryProtocolMetadata::install($pdo,$deployment,$owner,7,$token,SqliteStorageMetadata::load($pdo)->generation);
    $adapter=new RepositoryOperationAdapter($storage);$dispatcher=new RepositoryProtocolDispatcher($pdo,$transactions,$protocolMetadata,$adapter,$fencing,$identities);

    $request=function(SyntheticProtocolIdentity $identity,string $domain,string $operation,array $payload=[],?string $key=null,array $overrides=[])use($dispatcher,$adapter,$fencing,$deployment):DistributedStorageRequest{
        $definition=DistributedOperationCatalog::resolve($domain,$operation);$resource=$adapter->resourceKey($definition,$payload);
        $v=['protocolVersion'=>'1.0','requestId'=>hash('sha256','request-'.bin2hex(random_bytes(12))),'deploymentId'=>$deployment,'nodeId'=>$identity->nodeId,'storageOwnerId'=>$fencing->ownerId(),'authorityEpoch'=>$fencing->authorityEpoch(),'fencingToken'=>$fencing->fencingToken(),'domain'=>$domain,'operation'=>$operation,'payload'=>$payload,'expectedRevision'=>$definition->mutation?$dispatcher->revision($resource):null,'expectedGeneration'=>$definition->mutation?$dispatcher->generation():null,'idempotencyKey'=>$definition->mutation?($key??hash('sha256','idem-'.bin2hex(random_bytes(12)))):null,'correlationId'=>hash('sha256','correlation-'.bin2hex(random_bytes(12)))];foreach($overrides as $field=>$value)$v[$field]=$value;return new DistributedStorageRequest(...array_values($v));
    };
    $ok=function(DistributedStorageRequest $r)use($dispatcher):DistributedStorageResponse{$response=$dispatcher->dispatch($r);repositoryProtocolAssert($response->success,'Repository protocol operation failed: '.($response->errorCode??'unknown'));return $response;};

    // Every catalog entry is either repository-backed below or explicitly unsupported.
    repositoryProtocolAssert(count(DistributedOperationCatalog::all())===26,'Operation catalog changed unexpectedly.');
    repositoryProtocolAssert(RepositoryOperationAdapter::unsupportedOperations()===[],'Phase 3.7B-13 operation inventory is incomplete.');

    $ok($request($runtimeIdentity,'installation','read'));
    $passwordOne=password_hash('first-admin-password',PASSWORD_DEFAULT);$init=$ok($request($operator,'installation','initialize_with_first_admin',['installationId'=>$installationId,'username'=>'First.Admin','passwordHash'=>$passwordOne]));repositoryProtocolAssert($init->storageGeneration===SqliteStorageMetadata::load($pdo)->generation,'Initialization response did not report committed generation.');
    $first=$storage->users->findUser('First.Admin');repositoryProtocolAssert($first!==null,'First administrator was not persisted by actual user repository.');
    $ok($request($runtimeIdentity,'users','find_enabled',['username'=>'first.admin']));$ok($request($runtimeIdentity,'users','find_by_id',['id'=>$first['id']]));
    $userId=str_repeat('b',32);$oldHash=password_hash('old-user-password',PASSWORD_DEFAULT);$newHash=password_hash('new-user-password',PASSWORD_DEFAULT);
    $ok($request($admin,'users','create',['id'=>$userId,'username'=>'Protocol.User','passwordHash'=>$oldHash,'enabled'=>true]));$ok($request($admin,'users','set_enabled',['id'=>$userId,'enabled'=>true]));$ok($request($runtimeIdentity,'users','replace_password_hash',['id'=>$userId,'expectedHash'=>$oldHash,'newHash'=>$newHash]));
    $keyId=str_repeat('c',16);$storage->apiKeys->update(function(array &$v)use($keyId,$userId):void{$v['keys'][]=['id'=>$keyId,'name'=>'Synthetic key','ownerUserId'=>$userId,'roles'=>['read-only'],'secretHash'=>password_hash('synthetic-api-key',PASSWORD_DEFAULT),'fingerprint'=>str_repeat('d',12),'enabled'=>true,'revokedAt'=>null,'createdAt'=>gmdate(DATE_ATOM),'lastUsedAt'=>null];});
    $ok($request($runtimeIdentity,'api_keys','find_by_id',['id'=>$keyId]));$ok($request($admin,'api_keys','revoke',['id'=>$keyId]));
    $keyTwo=str_repeat('e',16);$storage->apiKeys->update(function(array &$v)use($keyTwo,$userId):void{$v['keys'][]=['id'=>$keyTwo,'name'=>'Owned key','ownerUserId'=>$userId,'roles'=>['read-only'],'secretHash'=>password_hash('owned-api-key',PASSWORD_DEFAULT),'fingerprint'=>str_repeat('f',12),'enabled'=>true,'revokedAt'=>null,'createdAt'=>gmdate(DATE_ATOM),'lastUsedAt'=>null];});
    $beforeRollback=$dispatcher->generation();$dispatcher->injectFaultOnce('composite_midpoint');$failed=$dispatcher->dispatch($request($admin,'users','disable_with_api_key_revocation',['id'=>$userId]));repositoryProtocolAssert(!$failed->success&&$dispatcher->generation()===$beforeRollback&&$storage->users->findUserById($userId)['enabled']&&$storage->apiKeys->findById($keyTwo)['enabled'],'Composite failure partially committed.');
    $disable=$ok($request($admin,'users','disable_with_api_key_revocation',['id'=>$userId]));repositoryProtocolAssert($disable->result['revokedApiKeys']===1&&!$storage->apiKeys->findById($keyTwo)['enabled'],'Disable composite did not revoke owned API keys.');

    $snapshot=$ok($request($runtimeIdentity,'authorization','snapshot'))->result;$ok($request($admin,'authorization','replace',$snapshot));$ok($request($runtimeIdentity,'admin_configuration','read'));$ok($request($admin,'admin_configuration','update',['changes'=>['runtime'=>['query'=>['timeoutSeconds'=>31]]]]));
    $ok($request($runtimeIdentity,'database_registry','read'));$ok($request($admin,'database_registry','set_default',['id'=>'company']));$storage->databaseAvailability->setAvailable(true,'obsolete');$delete=$ok($request($admin,'database_registry','delete_database_with_availability',['id'=>'obsolete']));repositoryProtocolAssert($delete->result['deleted']&&!isset($storage->databaseRegistry->metadata()['databases']['obsolete'])&&!$storage->databaseAvailability->status('obsolete')['available'],'Registry composite did not clean availability.');
    $ok($request($runtimeIdentity,'database_availability','status',['databaseId'=>'company']));$ok($request($admin,'database_availability','set',['databaseId'=>'company','available'=>true]));$ok($request($admin,'database_availability','forget',['databaseId'=>'company']));
    $ok($request($runtimeIdentity,'application_runtime','status',['service'=>'api']));$ok($request($admin,'application_runtime','control',['service'=>'api','command'=>'stop']));

    // Durable replay and ambiguous post-commit reconciliation do not re-execute.
    $idem=$id('repository-idempotency');$mutation=$request($admin,'admin_configuration','update',['changes'=>['runtime'=>['query'=>['timeoutSeconds'=>32]]]],$idem);$firstMutation=$ok($mutation);$generation=$dispatcher->generation();$replay=$ok(new DistributedStorageRequest(...array_values([...$mutation->toArray(),'requestId'=>$id('repository-retry'),'correlationId'=>$id('repository-retry-correlation')])));repositoryProtocolAssert($replay->storageGeneration===$firstMutation->storageGeneration&&$dispatcher->generation()===$generation,'Idempotent replay advanced generation.');
    $lostKey=$id('repository-lost-response');$lost=$request($admin,'admin_configuration','update',['changes'=>['runtime'=>['query'=>['timeoutSeconds'=>33]]]],$lostKey);$dispatcher->injectFaultOnce('after_commit_before_response');try{$dispatcher->dispatch($lost);throw new RuntimeException('Post-commit fault did not interrupt response.');}catch(SyntheticTransportException){}$reconciled=$dispatcher->reconcile($admin,$lostKey);repositoryProtocolAssert($reconciled!==null&&$reconciled->success,'Committed result was not recoverable after response loss.');

    // Independent PHP processes serialize on WAL and converge on one commit.
    $concurrent=$request($admin,'admin_configuration','update',['changes'=>['runtime'=>['query'=>['timeoutSeconds'=>34]]]],$id('repository-concurrent-idempotency'));
    $worker=__DIR__.'/RepositoryProtocolConcurrentWorker.php';$encoded=base64_encode(json_encode($concurrent->toArray(),JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));$encryptionKey=base64_encode(str_repeat('r',32));$processes=[];
    for($i=0;$i<2;$i++){$pipes=[];$process=proc_open([PHP_BINARY,$worker,$path,$encoded,$encryptionKey],[1=>['pipe','w'],2=>['pipe','w']],$pipes);repositoryProtocolAssert(is_resource($process),'Could not start repository protocol worker.');$processes[]=[$process,$pipes];}
    $responses=[];foreach($processes as[$process,$pipes]){$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);repositoryProtocolAssert($exit===0,'Repository protocol worker failed: '.$stderr);$responses[]=json_decode($stdout,true,32,JSON_THROW_ON_ERROR);}
    repositoryProtocolAssert($responses[0]['success']&&$responses[1]['success']&&$responses[0]['storageGeneration']===$responses[1]['storageGeneration'],'Concurrent duplicate mutation did not converge.');

    $adminResource='admin_configuration:singleton';$currentRevision=$dispatcher->revision($adminResource);$currentGeneration=$dispatcher->generation();
    $revisionConflict=$dispatcher->dispatch($request($admin,'admin_configuration','update',['changes'=>[]],null,['expectedRevision'=>$currentRevision-1]));repositoryProtocolAssert($revisionConflict->errorCode==='resource_revision_conflict'&&$dispatcher->generation()===$currentGeneration,'Stale resource revision was not rejected without generation advancement.');
    $generationConflict=$dispatcher->dispatch($request($admin,'admin_configuration','update',['changes'=>[]],null,['expectedGeneration'=>$currentGeneration-1]));repositoryProtocolAssert($generationConflict->errorCode==='storage_generation_conflict'&&$dispatcher->generation()===$currentGeneration,'Stale storage generation was not rejected.');

    // Authority and authorization remain fail closed.
    $unauthorized=$dispatcher->dispatch($request($runtimeIdentity,'admin_configuration','update',['changes'=>[]]));repositoryProtocolAssert($unauthorized->errorCode==='operation_unauthorized','Unauthorized mutation was accepted.');
    $stale=$request($admin,'admin_configuration','update',['changes'=>[]],null,['authorityEpoch'=>6]);repositoryProtocolAssert($dispatcher->dispatch($stale)->errorCode==='authority_epoch_stale','Stale authority epoch was accepted.');
    $wrongDeployment=$dispatcher->dispatch($request($admin,'admin_configuration','update',['changes'=>[]],null,['deploymentId'=>$id('wrong-deployment')]));repositoryProtocolAssert($wrongDeployment->errorCode==='deployment_identity_mismatch','Wrong deployment was accepted.');
    $wrongToken=$dispatcher->dispatch($request($admin,'admin_configuration','update',['changes'=>[]],null,['fencingToken'=>$id('wrong-token')]));repositoryProtocolAssert($wrongToken->errorCode==='fencing_token_stale','Stale fencing token was accepted.');
    $fencing->setTrustAvailable(false);$trust=$dispatcher->dispatch($request($admin,'admin_configuration','update',['changes'=>[]]));repositoryProtocolAssert($trust->errorCode==='external_trust_unavailable','Missing external trust was accepted.');$fencing->setTrustAvailable(true);
    $dispatcher->setAuthorityState(false,true,false);$lease=$dispatcher->dispatch($request($admin,'admin_configuration','update',['changes'=>[]]));repositoryProtocolAssert($lease->errorCode==='storage_owner_lease_expired','Expired lease was accepted.');$dispatcher->setAuthorityState(true,true,false);
    $databaseId=(string)$pdo->query('SELECT database_id FROM repository_protocol_authority WHERE singleton_id=1')->fetchColumn();$pdo->exec("UPDATE repository_protocol_authority SET database_id='".str_repeat('0',64)."' WHERE singleton_id=1");$wrongDatabase=$dispatcher->dispatch($request($runtimeIdentity,'installation','read'));repositoryProtocolAssert($wrongDatabase->errorCode==='database_identity_mismatch','Wrong database identity was accepted.');$restore=$pdo->prepare('UPDATE repository_protocol_authority SET database_id=:id WHERE singleton_id=1');$restore->execute(['id'=>$databaseId]);
    $pdo->exec('UPDATE repository_protocol_authority SET external_generation=external_generation+1000000 WHERE singleton_id=1');$rollback=$dispatcher->dispatch($request($runtimeIdentity,'installation','read'));repositoryProtocolAssert($rollback->errorCode==='external_generation_rollback','External generation rollback was accepted.');$restore=$pdo->prepare('UPDATE repository_protocol_authority SET external_generation=:generation WHERE singleton_id=1');$restore->execute(['generation'=>$dispatcher->generation()]);

    // Metadata stores only safe results and identifiers, not transported hashes/envelopes.
    $protocolBytes='';foreach(['repository_protocol_idempotency','repository_protocol_audit']as$table)$protocolBytes.=json_encode($pdo->query('SELECT * FROM '.$table)->fetchAll(),JSON_THROW_ON_ERROR);repositoryProtocolAssert(!str_contains($protocolBytes,$passwordOne)&&!str_contains($protocolBytes,$oldHash)&&!str_contains($protocolBytes,$newHash)&&!str_contains($protocolBytes,'synthetic-registry-password'),'Protocol metadata leaked sensitive input.');
    $domainTables=['installation','users','api_keys','roles','admin_configuration','database_server_profiles','database_availability','application_services'];foreach($domainTables as$table)repositoryProtocolAssert((int)$pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn()>=0,'Existing domain table was unavailable: '.$table);
    $parallel=(int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='protocol_state'")->fetchColumn();repositoryProtocolAssert($parallel===0,'Repository integration created a parallel synthetic domain state table.');
    repositoryProtocolAssert((int)$pdo->query("SELECT COUNT(*) FROM pragma_table_info('repository_protocol_authority') WHERE name='generation'")->fetchColumn()===0,'Protocol metadata introduced a second authoritative generation counter.');

    $start=hrtime(true);for($i=0;$i<100;$i++)$ok($request($runtimeIdentity,'authorization','snapshot'));$elapsed=(hrtime(true)-$start)/1_000_000;echo 'Repository protocol synthetic observation: reads=100, elapsedMs='.round($elapsed,2).', readsPerSecond='.round(100/max($elapsed/1000,.000001),2).', phpPeakBytes='.memory_get_peak_usage(true).".\n";
    echo "Repository-backed distributed storage protocol tests passed.\n";
}finally{unset($pdo);repositoryProtocolRemove($root);}
