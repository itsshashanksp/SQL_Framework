<?php

require_once __DIR__ . '/../app/InternalStorage/Protocol/DurableProtocolDispatcher.php';
require_once __DIR__ . '/../app/InternalStorage/Protocol/WorkloadIdentity.php';
require_once __DIR__ . '/../app/Configuration/InternalStorageConfiguration.php';
require_once __DIR__ . '/../app/Runtime/SqliteRuntimeCapability.php';

function durableAssert(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function durableRemove(string $path):void{foreach(['','-wal','-shm'] as $suffix)if(is_file($path.$suffix))@unlink($path.$suffix);}
function durableRequest(DurableProtocolDispatcher $dispatcher,SyntheticFencingProvider $fencing,SyntheticProtocolIdentity $identity,string $deployment,
    string $domain,string $operation,array $payload=[],?string $key=null,array $overrides=[]):DistributedStorageRequest
{$definition=DistributedOperationCatalog::resolve($domain,$operation);$values=['protocolVersion'=>'1.0','requestId'=>hash('sha256','request-'.bin2hex(random_bytes(16))),
    'deploymentId'=>$deployment,'nodeId'=>$identity->nodeId,'storageOwnerId'=>$fencing->ownerId(),'authorityEpoch'=>$fencing->authorityEpoch(),
    'fencingToken'=>$fencing->fencingToken(),'domain'=>$domain,'operation'=>$operation,'payload'=>$payload,
    'expectedRevision'=>$definition->mutation?$dispatcher->revision($domain):null,'expectedGeneration'=>$definition->mutation?$dispatcher->generation():null,
    'idempotencyKey'=>$definition->mutation?($key??hash('sha256','key-'.bin2hex(random_bytes(16)))):null,
    'correlationId'=>hash('sha256','correlation-'.bin2hex(random_bytes(16)))];foreach($overrides as $field=>$value)$values[$field]=$value;
    return new DistributedStorageRequest(...array_values($values));}

$root=sys_get_temp_dir().'/generic-durable-protocol-'.bin2hex(random_bytes(8));mkdir($root,0700,true);$database=$root.'/protocol.sqlite';
$id=static fn(string $value):string=>hash('sha256',$value);$deployment=$id('durable-deployment');$ownerId=$id('durable-owner');$token=$id('durable-token');
$runtime=new SyntheticProtocolIdentity($id('durable-runtime'),['runtime']);$admin=new SyntheticProtocolIdentity($id('durable-admin'),['runtime','administrator']);$operator=new SyntheticProtocolIdentity($id('durable-operator'),['operator']);
$identities=[$runtime->nodeId=>$runtime,$admin->nodeId=>$admin,$operator->nodeId=>$operator];$fencing=new SyntheticFencingProvider($deployment,$ownerId,1,$token);
try{
    // Codec security: canonical ordering, round-trip, duplicate keys, bounds and UTF-8.
    $codec=new CanonicalJsonCodec();$pdo=DurableProtocolDatabase::initialize($database,$deployment,$ownerId,1,$token);$dispatcher=new DurableProtocolDispatcher($pdo,$fencing,$identities);
    $read=durableRequest($dispatcher,$fencing,$runtime,$deployment,'installation','read');$encoded=$codec->encodeRequest($read);$decoded=$codec->decodeRequest($encoded);
    durableAssert($decoded->digest()===$read->digest()&&$codec->encodeRequest($decoded)===$encoded,'Canonical request round-trip was unstable.');
    foreach([
        ['{"a":1,"a":2}','json_duplicate_key'],['{"a":','json_syntax_invalid'],
        [str_repeat('[',18).str_repeat(']',18),'json_depth_exceeded'],["{\"a\":\"\xFF\"}",'json_utf8_invalid'],
    ] as [$input,$expected]){$caught=false;try{$codec->decodeResponse($input);}catch(DistributedProtocolException $e){$caught=$e->errorCode===$expected;}durableAssert($caught,'Codec did not classify '.$expected.'.');}
    $small=new CanonicalJsonCodec(new ProtocolCodecLimits(64,64,4,16,4));$oversized=false;try{$small->decodeResponse('{"value":"'.str_repeat('a',80).'"}');}catch(DistributedProtocolException $e){$oversized=$e->errorCode==='message_size_exceeded';}durableAssert($oversized,'Oversized JSON was not rejected.');
    $float=false;try{$codec->decodeResponse('{"value":1.5}');}catch(DistributedProtocolException $e){$float=$e->errorCode==='json_number_unsupported';}durableAssert($float,'Unsupported numeric form was not rejected.');

    // Response contracts validate successful and error envelopes.
    $response=$dispatcher->dispatch($read);$responseBytes=$codec->encodeResponse($response);$responseValue=$codec->decodeResponse($responseBytes);$validator=new ProtocolResponseValidator();
    $validator->validateDecoded(DistributedOperationCatalog::resolve('installation','read'),$responseValue);$invalid=$responseValue;$invalid['result']=['unexpected'=>true];$bad=false;
    try{$validator->validateDecoded(DistributedOperationCatalog::resolve('installation','read'),$invalid);}catch(DistributedProtocolException $e){$bad=$e->errorCode==='response_schema_invalid';}durableAssert($bad,'Malformed successful response was accepted.');
    $invalidError=$responseValue;$invalidError['success']=false;$invalidError['errorCode']='failure';$invalidError['result']=['secret'=>'leak'];$badError=false;
    try{$validator->validateDecoded(DistributedOperationCatalog::resolve('installation','read'),$invalidError);}catch(DistributedProtocolException $e){$badError=$e->errorCode==='response_schema_invalid';}durableAssert($badError,'Invalid error envelope was accepted.');

    // Durable composite initialization: one generation, two domain revisions, restart persistence.
    $initialGeneration=$dispatcher->generation();$initialize=durableRequest($dispatcher,$fencing,$operator,$deployment,'installation','initialize_with_first_admin',[
        'installationId'=>$id('durable-installation'),'username'=>'durable-admin','passwordHash'=>'sensitive-password-hash'],$id('initialize'));
    $initialized=$dispatcher->dispatch($initialize);durableAssert($initialized->success&&$dispatcher->generation()===$initialGeneration+1
        &&$dispatcher->revision('installation')===1&&$dispatcher->revision('users')===1,'Composite initialization generation/revisions were incorrect.');
    unset($dispatcher,$pdo);gc_collect_cycles();$pdo=DurableProtocolDatabase::open($database);$dispatcher=new DurableProtocolDispatcher($pdo,$fencing,$identities);
    $persisted=$dispatcher->dispatch(durableRequest($dispatcher,$fencing,$runtime,$deployment,'users','find_enabled',['username'=>'durable-admin']));
    durableAssert($persisted->success&&($persisted->result['username']??null)==='durable-admin'&&!str_contains(json_encode($persisted->result),'password'), 'Durable state or redaction failed after restart.');

    // Atomic idempotency, conflict and restart reconciliation.
    $key=$id('durable-admin-update');$mutation=durableRequest($dispatcher,$fencing,$admin,$deployment,'admin_configuration','update',['changes'=>['mode'=>'safe']],$key);
    $first=$dispatcher->dispatch($mutation);$afterFirst=$dispatcher->generation();$same=$dispatcher->dispatch($mutation);
    durableAssert($first->success&&$same->success&&$dispatcher->generation()===$afterFirst,'Durable duplicate mutation executed twice.');
    $conflict=durableRequest($dispatcher,$fencing,$admin,$deployment,'admin_configuration','update',['changes'=>['mode'=>'other']],$key);
    durableAssert($dispatcher->dispatch($conflict)->errorCode==='idempotency_key_conflict','Durable conflicting idempotency key was not rejected.');
    unset($dispatcher,$pdo);gc_collect_cycles();$pdo=DurableProtocolDatabase::open($database);$dispatcher=new DurableProtocolDispatcher($pdo,$fencing,$identities);
    durableAssert($dispatcher->reconcile($admin,$key)?->success===true,'Idempotency outcome was not recoverable after restart.');

    // All pre-commit crash boundaries roll back generation and state.
    foreach(['before_transaction','after_idempotency_lookup','during_domain_mutation','before_generation_advancement','before_commit'] as $stage){$before=$dispatcher->generation();$dispatcher->injectFaultOnce($stage);
        $failed=$dispatcher->dispatch(durableRequest($dispatcher,$fencing,$admin,$deployment,'admin_configuration','update',['changes'=>['fault'=>$stage]]));
        durableAssert(!$failed->success&&$dispatcher->generation()===$before,'Fault '.$stage.' advanced generation.');}

    // Commit succeeds but response is lost; restart reconciliation proves the outcome.
    $lostKey=$id('lost-response');$lost=durableRequest($dispatcher,$fencing,$admin,$deployment,'admin_configuration','update',['changes'=>['committed'=>'yes']],$lostKey);$beforeLost=$dispatcher->generation();
    $dispatcher->injectFaultOnce('after_commit_before_response');$lostThrown=false;try{$dispatcher->dispatch($lost);}catch(SyntheticTransportException $e){$lostThrown=$e->outcomeAmbiguous;}
    durableAssert($lostThrown&&$dispatcher->generation()===$beforeLost+1,'Post-commit response loss did not preserve the commit.');unset($dispatcher,$pdo);gc_collect_cycles();
    $pdo=DurableProtocolDatabase::open($database);$dispatcher=new DurableProtocolDispatcher($pdo,$fencing,$identities);durableAssert($dispatcher->reconcile($admin,$lostKey)?->success===true,'Lost response could not be reconciled after restart.');
    $dispatcher->injectFaultOnce('during_reconciliation');$reconcileFailed=false;try{$dispatcher->reconcile($admin,$lostKey);}catch(Throwable){$reconcileFailed=true;}durableAssert($reconcileFailed,'Reconciliation fault was not injected.');

    // Reads/rejections/rollbacks do not advance; ordinary and composite mutations advance once.
    $beforeRead=$dispatcher->generation();$dispatcher->dispatch(durableRequest($dispatcher,$fencing,$runtime,$deployment,'authorization','snapshot'));durableAssert($dispatcher->generation()===$beforeRead,'Read advanced generation.');
    $unauthorized=durableRequest($dispatcher,$fencing,$runtime,$deployment,'admin_configuration','update',['changes'=>['bad'=>true]]);$dispatcher->dispatch($unauthorized);durableAssert($dispatcher->generation()===$beforeRead,'Rejected mutation advanced generation.');
    $userId=$id('durable-user');durableAssert($dispatcher->dispatch(durableRequest($dispatcher,$fencing,$admin,$deployment,'users','create',['id'=>$userId,'username'=>'user','passwordHash'=>'hash','enabled'=>true]))->success,'Durable user mutation failed.');
    durableAssert($dispatcher->dispatch(durableRequest($dispatcher,$fencing,$admin,$deployment,'api_keys','create',['ownerId'=>$userId,'name'=>'Durable key','role'=>'read-only','scopes'=>['read-only'],'expiresAt'=>null,'deliveryRecipient'=>$admin->nodeId]))->success,'Durable key mutation failed.');
    $beforeComposite=$dispatcher->generation();$composite=$dispatcher->dispatch(durableRequest($dispatcher,$fencing,$admin,$deployment,'users','disable_with_api_key_revocation',['id'=>$userId]));
    durableAssert($composite->success&&$dispatcher->generation()===$beforeComposite+1,'Durable composite did not advance once.');
    $ledger=$pdo->query("SELECT result_json FROM protocol_idempotency WHERE operation='api_keys.create' ORDER BY committed_at DESC LIMIT 1")->fetchColumn();
    durableAssert(is_string($ledger)&&!str_contains($ledger,'secret-hash')&&!str_contains($ledger,'secretHash'),'Idempotency ledger stored sensitive result data.');

    // Two processes issue one identical mutation: one commit, one durable replay.
    $concurrentKey=$id('concurrent-duplicate');$concurrent=durableRequest($dispatcher,$fencing,$admin,$deployment,'admin_configuration','update',['changes'=>['concurrent'=>true]],$concurrentKey);
    $wire=base64_encode($codec->encodeRequest($concurrent));$command=[PHP_BINARY,__DIR__.'/DurableProtocolConcurrentWorker.php',$database,$wire];$processes=[];$beforeConcurrent=$dispatcher->generation();
    for($i=0;$i<2;$i++){$p=proc_open($command,[1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__));durableAssert(is_resource($p),'Unable to start concurrent worker.');$processes[]=[$p,$pipes];}
    foreach($processes as [$process,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$status=proc_close($process);durableAssert($status===0,'Concurrent worker failed: '.$err);$value=$codec->decodeResponse($out);durableAssert($value['success']===true,'Concurrent duplicate did not reconcile.');}
    durableAssert($dispatcher->generation()===$beforeConcurrent+1,'Concurrent duplicate advanced generation more than once.');

    // Durable authority and independent synthetic provider both reject stale owners.
    $oldRequest=durableRequest($dispatcher,$fencing,$admin,$deployment,'admin_configuration','update',['changes'=>['owner'=>'old']]);$newOwner=$id('durable-owner-2');$newToken=$id('durable-token-2');$beforeOwner=$dispatcher->generation();
    $dispatcher->replaceOwner($newOwner,2,$newToken);durableAssert($dispatcher->generation()===$beforeOwner+1,'Owner replacement metadata did not advance generation.');
    durableAssert($dispatcher->dispatch($oldRequest)->errorCode==='storage_owner_identity_mismatch','Stale owner mutated after replacement.');
    $newMutation=durableRequest($dispatcher,$fencing,$admin,$deployment,'admin_configuration','update',['changes'=>['owner'=>'new']]);durableAssert($dispatcher->dispatch($newMutation)->success,'New owner could not mutate.');
    $dispatcher->setDurableAuthorityState(false,true,false);$blocked=durableRequest($dispatcher,$fencing,$admin,$deployment,'admin_configuration','update',['changes'=>['lease'=>'invalid']]);
    durableAssert($dispatcher->dispatch($blocked)->errorCode==='storage_owner_lease_expired','Durable lease loss did not block mutation.');$dispatcher->setDurableAuthorityState(true,true,false);

    // Synthetic workload certificate mapping covers expiry, revocation and compatibility.
    $now=new DateTimeImmutable();$certificate=$id('certificate');$record=new WorkloadCertificateIdentity($certificate,$admin->nodeId,$deployment,['administrator'],false,$now->modify('-1 minute'),$now->modify('+1 hour'),'1.0','1.9');
    $mapper=new SyntheticWorkloadIdentityMapper([$certificate=>$record]);durableAssert($mapper->resolve($certificate,$now,'1.0')===$record&&$mapper->resolve($certificate,$now,'2.0')===null,'Workload protocol compatibility failed.');
    $revokedRecord=new WorkloadCertificateIdentity($id('revoked-certificate'),$admin->nodeId,$deployment,['administrator'],true,$now->modify('-1 minute'),$now->modify('+1 hour'),'1.0','1.0');
    $revokedMapper=new SyntheticWorkloadIdentityMapper([$revokedRecord->certificateFingerprint=>$revokedRecord]);durableAssert($revokedMapper->resolve($revokedRecord->certificateFingerprint,$now,'1.0')===null,'Revoked certificate identity was accepted.');

    // Audit is deterministic metadata only.
    foreach($dispatcher->auditEvents() as $event){$json=json_encode($event,JSON_THROW_ON_ERROR);durableAssert(!preg_match('/password|secret|token|credential|envelope|hash/i',$json),'Audit metadata leaked a sensitive field.');}

    // Constraint, schema and corruption failures classify predictably on isolated copies.
    $constraint=false;try{$pdo->exec("INSERT INTO protocol_resource_revisions(domain,revision) VALUES('invalid',-1)");}catch(PDOException){$constraint=true;}durableAssert($constraint,'SQLite constraint violation was not enforced.');
    $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');$incompatible=$root.'/incompatible.sqlite';copy($database,$incompatible);$badPdo=new PDO('sqlite:'.$incompatible);$badPdo->exec('UPDATE protocol_metadata SET schema_version=99 WHERE singleton_id=1');$badPdo=null;$badSchema=false;
    try{DurableProtocolDatabase::open($incompatible);}catch(DistributedProtocolException $e){$badSchema=$e->errorCode==='protocol_schema_incompatible';}durableAssert($badSchema,'Incompatible protocol schema was accepted.');
    $corrupt=$root.'/corrupt.sqlite';copy($database,$corrupt);$h=fopen($corrupt,'r+b');fwrite($h,'not-a-sqlite-database');fclose($h);$corruptRejected=false;
    try{DurableProtocolDatabase::open($corrupt);}catch(DistributedProtocolException $e){$corruptRejected=$e->errorCode==='protocol_database_corrupt';}durableAssert($corruptRejected,'Corrupt protocol database was accepted.');

    // Bounded synthetic measurements; values are environment observations only.
    $start=hrtime(true);$operations=0;for($i=0;$i<100;$i++){$dispatcher->dispatch(durableRequest($dispatcher,$fencing,$runtime,$deployment,'authorization','snapshot'));$operations++;}
    for($i=0;$i<20;$i++){$dispatcher->dispatch(durableRequest($dispatcher,$fencing,$admin,$deployment,'admin_configuration','update',['changes'=>['benchmarkCounter'=>$i]]));$operations++;}
    $elapsed=(hrtime(true)-$start)/1_000_000;$pdo->exec('PRAGMA wal_checkpoint(PASSIVE)');$databaseBytes=filesize($database)?:0;$walBytes=is_file($database.'-wal')?(filesize($database.'-wal')?:0):0;
    echo 'Durable protocol synthetic observation: operations='.$operations.', elapsedMs='.round($elapsed,2).', operationsPerSecond='.round($operations/max($elapsed/1000,0.000001),2)
        .', phpPeakBytes='.memory_get_peak_usage(true).', databaseBytes='.$databaseBytes.', walBytes='.$walBytes.', requestBytes='.strlen($encoded).".\n";

    // Missing authority in a separate database is fail-closed.
    $missingPath=$root.'/missing-authority.sqlite';$missingPdo=DurableProtocolDatabase::initialize($missingPath,$deployment,$newOwner,2,$newToken);$missingDispatcher=new DurableProtocolDispatcher($missingPdo,$fencing,$identities);$missingPdo->exec('DELETE FROM protocol_metadata WHERE singleton_id=1');
    $missingRequest=durableRequest($missingDispatcher,$fencing,$admin,$deployment,'admin_configuration','update',['changes'=>['missing'=>true]]);
    durableAssert($missingDispatcher->dispatch($missingRequest)->errorCode==='authority_missing','Missing durable authority was not rejected.');

    // Isolation and activation state remain unchanged.
    $capability=(new SqliteRuntimeCapability())->report(new InternalStorageConfiguration([],$root,PHP_OS_FAMILY,[]));durableAssert($capability['activeBackend']==='json'&&!$capability['sqliteActivationImplemented'],'Durable harness enabled SQLite.');
    foreach(['api/index.php','admin/api.php','sqlparser/index.php','app/Storage/StorageRepositoryFactory.php'] as $file)
        durableAssert(!str_contains((string)file_get_contents(dirname(__DIR__).'/'.$file),'DurableProtocolDispatcher'),'Production routing references durable dispatcher.');
    echo "Durable distributed storage protocol tests passed.\n";
}finally{
    foreach(glob($root.'/*')?:[] as $path)if(is_file($path))@unlink($path);@rmdir($root);
}
