<?php

require_once __DIR__ . '/../app/InternalStorage/Protocol/InMemoryTransport.php';
require_once __DIR__ . '/../app/Configuration/InternalStorageConfiguration.php';
require_once __DIR__ . '/../app/Runtime/SqliteRuntimeCapability.php';

function protocolAssert(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function protocolContainsSensitive(mixed $value):bool
{
    if(!is_array($value))return false;
    foreach($value as $key=>$child){if(is_string($key)&&preg_match('/password|secret|token|credential|envelope|hash/i',$key)===1)return true;if(protocolContainsSensitive($child))return true;}
    return false;
}

$id=static fn(string $value):string=>hash('sha256',$value);
$deployment=$id('protocol-deployment');$ownerId=$id('protocol-owner');$token=$id('protocol-fence');
$runtimeId=$id('protocol-runtime');$adminId=$id('protocol-admin');$operatorId=$id('protocol-operator');
$runtime=new SyntheticProtocolIdentity($runtimeId,['runtime']);$admin=new SyntheticProtocolIdentity($adminId,['runtime','administrator']);
$operator=new SyntheticProtocolIdentity($operatorId,['operator']);$ownerIdentity=new SyntheticProtocolIdentity($ownerId,['storage_owner']);
$fencing=new SyntheticFencingProvider($deployment,$ownerId,1,$token);
$owner=new InMemoryStorageOwner($fencing,[$runtimeId=>$runtime,$adminId=>$admin,$operatorId=>$operator,$ownerId=>$ownerIdentity]);
$transport=new InMemoryProtocolTransport($owner);
$runtimeClient=new InMemoryProtocolClient($transport,$owner,$runtime,$deployment,$fencing);
$adminClient=new InMemoryProtocolClient($transport,$owner,$admin,$deployment,$fencing);
$operatorClient=new InMemoryProtocolClient($transport,$owner,$operator,$deployment,$fencing);

// The catalog is closed, versioned, domain-specific, and covers all eight contracts.
$catalog=DistributedOperationCatalog::all();$domains=[];
foreach($catalog as $operation){$domains[$operation->domain]=true;protocolAssert($operation->version==='1.0','Operation version was not explicit.');
    protocolAssert(in_array($operation->requiredRole,DistributedOperationCatalog::ROLES,true),'Operation role was invalid.');}
protocolAssert(array_keys($domains)===DistributedOperationCatalog::DOMAINS,'The operation catalog did not cover all eight domains.');
protocolAssert(count($catalog)===26,'Unexpected operation catalog size.');

// Strict envelope schema rejects missing/unknown fields and unsupported operations.
$validRead=$runtimeClient->request('installation','read');$values=$validRead->toArray();unset($values['correlationId']);$malformed=false;
try{DistributedStorageRequest::fromArray($values);}catch(DistributedProtocolException $e){$malformed=$e->errorCode==='request_schema_invalid';}
protocolAssert($malformed,'Malformed request schema was not rejected.');
$unknownValues=$validRead->toArray();$unknownValues['operation']='arbitrary_sql';$unknown=DistributedStorageRequest::fromArray($unknownValues);
protocolAssert($owner->dispatch($unknown)->errorCode==='operation_unsupported','Unknown operation was not rejected.');
$wrongPayload=$adminClient->request('users','create',['id'=>'u']);
protocolAssert($owner->dispatch($wrongPayload)->errorCode==='payload_schema_invalid','Invalid payload schema was not rejected.');

// Major versions and newer mutation minors fail before execution; compatible read minors remain readable.
$unsupported=$runtimeClient->request('installation','read',[],null,['protocolVersion'=>'2.0']);
protocolAssert($owner->dispatch($unsupported)->errorCode==='protocol_version_unsupported','Unsupported major version was not rejected.');
$compatibleRead=$runtimeClient->request('installation','read',[],null,['protocolVersion'=>'1.9']);
protocolAssert($owner->dispatch($compatibleRead)->success,'Backward-compatible read minor was rejected.');
$futureMutation=$adminClient->request('admin_configuration','update',['changes'=>['mode'=>'safe']],null,['protocolVersion'=>'1.1']);
protocolAssert($owner->dispatch($futureMutation)->errorCode==='protocol_version_unsupported','Unknown mutation minor was not rejected.');

// Operator-only composite initialization commits installation and first admin once.
$initKey=$id('initialize');$init=$operatorClient->request('installation','initialize_with_first_admin',[
    'installationId'=>$id('installation'),'username'=>'first-admin','passwordHash'=>'synthetic-password-hash'], $initKey);
$initResult=$operatorClient->send($init);protocolAssert($initResult->success&&$owner->generation()===1,'Composite initialization failed.');
protocolAssert(!protocolContainsSensitive($initResult->result),'Initialization response exposed sensitive fields.');
$installation=$runtimeClient->send($runtimeClient->request('installation','read'));
protocolAssert(($installation->result['initialized']??false)===true,'Installation read failed.');
$firstAdmin=$runtimeClient->send($runtimeClient->request('users','find_enabled',['username'=>'first-admin']));
protocolAssert($firstAdmin->success&&!protocolContainsSensitive($firstAdmin->result),'User response exposed a password hash.');

// Runtime identities cannot invoke administrative or operator operations.
$unauthorized=$runtimeClient->request('admin_configuration','update',['changes'=>['mode'=>'unsafe']]);
protocolAssert($runtimeClient->send($unauthorized)->errorCode==='operation_unauthorized','Unauthorized mutation was not rejected.');
$unknownNode=$runtimeClient->request('installation','read',[],null,['nodeId'=>$id('unknown-node')]);
protocolAssert($owner->dispatch($unknownNode)->errorCode==='operation_unauthorized','Unknown node identity was not rejected.');

// Successful duplicate replay is stable and conflicting use of the key is rejected.
$adminKey=$id('admin-update');$adminRequest=$adminClient->request('admin_configuration','update',['changes'=>['cors'=>['https://example.test']]],$adminKey);
$adminResult=$adminClient->send($adminRequest);$afterAdmin=$owner->generation();$duplicate=$adminClient->send($adminRequest);
protocolAssert($adminResult->success&&$duplicate->success&&$owner->generation()===$afterAdmin,'Duplicate idempotent mutation executed twice.');
$conflicting=$adminClient->request('admin_configuration','update',['changes'=>['cors'=>[]]],$adminKey);
protocolAssert($adminClient->send($conflicting)->errorCode==='idempotency_key_conflict','Conflicting idempotency payload was not rejected.');

// Create a user and key using typed operations, then prove revision concurrency.
$userId=$id('ordinary-user');$createUser=$adminClient->request('users','create',[
    'id'=>$userId,'username'=>'ordinary','passwordHash'=>'user-hash','enabled'=>true]);
protocolAssert($adminClient->send($createUser)->success,'Typed user creation failed.');
$oldUserRevision=$owner->revision('users');$firstToggle=$adminClient->request('users','set_enabled',['id'=>$userId,'enabled'=>false]);
protocolAssert($adminClient->send($firstToggle)->success,'First concurrent mutation failed.');
$revisionConflict=$adminClient->request('users','set_enabled',['id'=>$userId,'enabled'=>true],null,['expectedRevision'=>$oldUserRevision]);
protocolAssert($adminClient->send($revisionConflict)->errorCode==='resource_revision_conflict','Optimistic revision conflict was not detected.');
$reordered=$adminClient->request('users','set_enabled',['id'=>$userId,'enabled'=>true],null,['expectedGeneration'=>$owner->generation()-1]);
protocolAssert($adminClient->send($reordered)->errorCode==='storage_generation_conflict','Delayed generation was not rejected.');
protocolAssert($adminClient->send($adminClient->request('users','set_enabled',['id'=>$userId,'enabled'=>true]))->success,
    'User setup for composite rollback failed.');

$apiRequest=$adminClient->request('api_keys','create',['ownerId'=>$userId,'name'=>'Synthetic key','role'=>'read-only',
    'scopes'=>['read-only'],'expiresAt'=>null,'deliveryRecipient'=>$admin->nodeId]);
protocolAssert($adminClient->send($apiRequest)->success,'Typed API-key creation failed.');
$createdKey=$adminClient->send($apiRequest)->result['id'];
$keyRead=$runtimeClient->send($runtimeClient->request('api_keys','find_by_id',['id'=>$createdKey]));
protocolAssert($keyRead->success&&!protocolContainsSensitive($keyRead->result),'API-key response exposed a secret hash.');

// Composite failure rolls back both domains and does not advance generation.
$beforeComposite=$owner->generation();$owner->injectFailureOnce('users.disable_with_api_key_revocation');
$failedComposite=$adminClient->send($adminClient->request('users','disable_with_api_key_revocation',['id'=>$userId]));
protocolAssert($failedComposite->errorCode==='transaction_rolled_back'&&$owner->generation()===$beforeComposite,'Composite failure did not roll back atomically.');
$userAfterFailure=$runtimeClient->send($runtimeClient->request('users','find_by_id',['id'=>$userId]));
$keyAfterFailure=$runtimeClient->send($runtimeClient->request('api_keys','find_by_id',['id'=>$createdKey]));
protocolAssert(($userAfterFailure->result['enabled']??false)===true&&($keyAfterFailure->result['revoked']??true)===false,
    'Composite rollback did not preserve both domain states.');
$successfulComposite=$adminClient->send($adminClient->request('users','disable_with_api_key_revocation',['id'=>$userId]));
protocolAssert($successfulComposite->success&&$successfulComposite->storageGeneration===$beforeComposite+1,'Composite success did not advance one generation.');

// Exercise remaining domain operations without transporting closures or arbitrary SQL.
$auth=$adminClient->send($adminClient->request('authorization','replace',['roles'=>['reader'=>['read']], 'assignments'=>['ordinary'=>['reader']]]));
protocolAssert($auth->success&&$runtimeClient->send($runtimeClient->request('authorization','snapshot'))->success,'Authorization operations failed.');
$server=$adminClient->send($adminClient->request('database_registry','save_server',[
    'id'=>'server-1','name'=>'Primary','enabled'=>true,'connectionEnvelope'=>['ciphertext'=>'opaque']]));
protocolAssert($server->success&&!protocolContainsSensitive($server->result),'Database server operation exposed an envelope.');
protocolAssert($adminClient->send($adminClient->request('database_registry','save_database',[
    'id'=>'db-1','name'=>'Business','serverId'=>'server-1','enabled'=>true,'catalogEnvelope'=>['ciphertext'=>'opaque']]))->success,'Database save failed.');
protocolAssert($adminClient->send($adminClient->request('database_registry','set_default',['id'=>'db-1']))->success,'Default database selection failed.');
protocolAssert($adminClient->send($adminClient->request('database_availability','set',['databaseId'=>'db-1','available'=>true]))->success,'Availability mutation failed.');
protocolAssert($runtimeClient->send($runtimeClient->request('database_availability','status',['databaseId'=>'db-1']))->success,'Availability read failed.');
protocolAssert($adminClient->send($adminClient->request('application_runtime','control',['service'=>'api','command'=>'start']))->success,'Runtime control failed.');
protocolAssert($runtimeClient->send($runtimeClient->request('application_runtime','status',['service'=>'api']))->success,'Runtime status failed.');
$capability=$runtimeClient->send($runtimeClient->request('database_registry','connection_capability',['databaseId'=>'db-1','purpose'=>'query']));
protocolAssert($capability->success&&!protocolContainsSensitive($capability->result),'Connection capability exposed credential material.');

// Timeout after commit produces an unknown outcome; reconciliation and exact retry return the one result.
$timeoutKey=$id('timeout-after-commit');$timeoutRequest=$adminClient->request('admin_configuration','update',['changes'=>['audit'=>true]],$timeoutKey);
$beforeTimeout=$owner->generation();$transport->failAfterCommitOnce('admin_configuration.update');$unknownOutcome=$adminClient->send($timeoutRequest);
protocolAssert($unknownOutcome->outcomeAmbiguous&&$unknownOutcome->errorCode==='mutation_outcome_unknown'&&$owner->generation()===$beforeTimeout+1,
    'Post-commit timeout was not classified as unknown outcome.');
$reconciled=$adminClient->reconcile($timeoutKey);protocolAssert($reconciled?->success===true,'Unknown outcome could not be reconciled.');
$retried=$adminClient->send($timeoutRequest);protocolAssert($retried->success&&$owner->generation()===$beforeTimeout+1,'Retry re-executed a committed mutation.');
$transport->failBeforeOnce('installation.read');$unavailable=$runtimeClient->send($runtimeClient->request('installation','read'));
protocolAssert($unavailable->errorCode==='transport_unavailable'&&!$unavailable->outcomeAmbiguous,'Pre-execution timeout was misclassified.');

// Cache entries are authoritative only at the current revision and epoch.
$cache=new ProtocolRevisionCache();$authSnapshot=$runtimeClient->send($runtimeClient->request('authorization','snapshot'));
$cache->put('authorization.snapshot',$authSnapshot->authorityEpoch,(int)$authSnapshot->resourceRevision,$authSnapshot->result);
protocolAssert($cache->get('authorization.snapshot',1,(int)$authSnapshot->resourceRevision,true)!==null,'Current cache entry was rejected.');
$adminClient->send($adminClient->request('authorization','replace',['roles'=>['admin'=>['all']],'assignments'=>[]]));
protocolAssert($cache->get('authorization.snapshot',1,$owner->revision('authorization'),true)===null,'Revision change did not invalidate cache.');
$cache->put('authorization.snapshot',1,$owner->revision('authorization'),[]);
$fencing->setTrustAvailable(false);protocolAssert($cache->get('authorization.snapshot',1,$owner->revision('authorization'),$fencing->trustAvailable())===null,
    'Cache did not fail closed while authority was unavailable.');
$trustFailure=$adminClient->send($adminClient->request('admin_configuration','update',['changes'=>['blocked'=>true]]));
protocolAssert($trustFailure->errorCode==='external_trust_unavailable','Missing external trust did not block writes.');$fencing->setTrustAvailable(true);

// Lease loss, conflicts, stale token/epoch, and owner replacement all fail closed.
$leaseRequest=$adminClient->request('admin_configuration','update',['changes'=>['lease'=>'old']]);$fencing->expireLease();
protocolAssert($adminClient->send($leaseRequest)->errorCode==='storage_owner_lease_expired','Expired owner lease did not block writes.');
$newOwnerId=$id('protocol-owner-2');$newToken=$id('protocol-fence-2');$fencing->replaceOwner($newOwnerId,2,$newToken);
protocolAssert($adminClient->send($leaseRequest)->errorCode==='storage_owner_identity_mismatch','Stale owner request was not rejected.');
$newClient=new InMemoryProtocolClient($transport,$owner,$admin,$deployment,$fencing);
$staleEpoch=$newClient->request('admin_configuration','update',['changes'=>['epoch'=>'stale']],null,['authorityEpoch'=>1]);
protocolAssert($newClient->send($staleEpoch)->errorCode==='authority_epoch_stale','Stale authority epoch was not rejected.');
$staleToken=$newClient->request('admin_configuration','update',['changes'=>['fence'=>'stale']],null,['fencingToken'=>$token]);
protocolAssert($newClient->send($staleToken)->errorCode==='fencing_token_stale','Stale fencing token was not rejected.');
$fencing->setConflictingOwner(true);$conflict=$newClient->send($newClient->request('admin_configuration','update',['changes'=>['split'=>'brain']]));
protocolAssert($conflict->errorCode==='conflicting_storage_owners','Conflicting owners did not block writes.');$fencing->setConflictingOwner(false);

// Audit records and errors contain no payload or secret material.
foreach($owner->auditEvents() as $event)protocolAssert(!protocolContainsSensitive($event)&&!isset($event['payload']),'Audit event exposed sensitive data.');
protocolAssert(!str_contains(json_encode($owner->auditEvents(),JSON_THROW_ON_ERROR),'synthetic-password-hash'),'Audit log contained a password hash.');

// The harness remains isolated from production composition and leaves JSON authoritative.
$root=sys_get_temp_dir().'/generic-distributed-protocol-'.bin2hex(random_bytes(8));mkdir($root,0700,true);
try{$runtimeCapability=(new SqliteRuntimeCapability())->report(new InternalStorageConfiguration([],$root,PHP_OS_FAMILY,[]));
    protocolAssert($runtimeCapability['activeBackend']==='json'&&!$runtimeCapability['sqliteActivationImplemented'],'Protocol harness enabled SQLite.');
    foreach(['api/index.php','admin/api.php','sqlparser/index.php','app/Storage/StorageRepositoryFactory.php'] as $file)
        protocolAssert(!str_contains((string)file_get_contents(dirname(__DIR__).'/'.$file),'InMemoryStorageOwner'),'Production routing references protocol harness.');
}finally{@rmdir($root);}

echo "Distributed internal storage protocol conformance tests passed.\n";
