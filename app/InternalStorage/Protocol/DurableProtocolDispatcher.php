<?php

require_once __DIR__ . '/DurableProtocolDatabase.php';
require_once __DIR__ . '/ProtocolDomainStateMachine.php';
require_once __DIR__ . '/ProtocolResponseValidator.php';
require_once __DIR__ . '/CanonicalJsonCodec.php';
require_once __DIR__ . '/SyntheticAuthority.php';

/** Temporary-SQLite conformance dispatcher; absent from production composition. */
final class DurableProtocolDispatcher
{
    private SqliteTransactionManager $transactions;private ProtocolDomainStateMachine $engine;private ProtocolResponseValidator $responses;
    /** @var array<string,bool> */private array $faults=[];
    /** @param array<string,SyntheticProtocolIdentity> $identities */
    public function __construct(private readonly PDO $connection,private readonly SyntheticFencingProvider $fencing,private readonly array $identities)
    {$this->transactions=new SqliteTransactionManager($connection);$this->engine=new ProtocolDomainStateMachine();$this->responses=new ProtocolResponseValidator();}

    public function injectFaultOnce(string $stage):void{$allowed=['before_transaction','after_idempotency_lookup','during_domain_mutation','before_generation_advancement','before_commit','after_commit_before_response','during_reconciliation','during_owner_replacement'];if(!in_array($stage,$allowed,true))throw new InvalidArgumentException('Unknown durable protocol fault stage.');$this->faults[$stage]=true;}

    public function dispatch(DistributedStorageRequest $request):DistributedStorageResponse
    {
        $definition=null;
        try{$definition=DistributedOperationCatalog::resolve($request->domain,$request->operation);DistributedProtocolVersion::assertCompatible($request->protocolVersion,$definition->mutation);$definition->validatePayload($request->payload);
            $identity=$this->identities[$request->nodeId]??null;if(!$identity instanceof SyntheticProtocolIdentity||!$identity->permits($definition->requiredRole))throw new DistributedProtocolException('operation_unauthorized',false,false);
            $this->fencing->validate($request);$this->validateDurableAuthority($request);
            $response=$definition->mutation?$this->mutate($request,$definition):$this->read($request,$definition);
            $this->responses->validateDecoded($definition,$response->toArray());return $response;
        }catch(SyntheticTransportException $e){throw $e;}catch(DistributedProtocolException $e){$this->auditRejected($request,$e->errorCode);return $this->failure($request,$e);}
        catch(Throwable $e){$error=new DistributedProtocolException('durable_operation_failed',false,false,$e);$this->auditRejected($request,$error->errorCode);return $this->failure($request,$error);}
    }

    public function reconcile(SyntheticProtocolIdentity $identity,string $idempotencyKey):?DistributedStorageResponse
    {
        $this->fault('during_reconciliation');if(!isset($this->identities[$identity->nodeId])||preg_match('/^[a-f0-9]{64}$/D',$idempotencyKey)!==1)throw new DistributedProtocolException('operation_unauthorized',false,false);
        if(!$this->fencing->trustAvailable())throw new DistributedProtocolException('external_trust_unavailable',true,false);
        $s=$this->connection->prepare('SELECT result_json,authority_epoch,storage_generation,resource_revision FROM protocol_idempotency WHERE node_id=:node AND idempotency_key=:key');$s->execute(['node'=>$identity->nodeId,'key'=>$idempotencyKey]);$row=$s->fetch();if(!is_array($row))return null;
        $result=json_decode($row['result_json'],true,16,JSON_THROW_ON_ERROR);return new DistributedStorageResponse(hash('sha256','reconciliation-'.$identity->nodeId.$idempotencyKey),true,$result,(int)$row['authority_epoch'],(int)$row['storage_generation'],(int)$row['resource_revision'],null,false,false);
    }

    public function replaceOwner(string $ownerId,int $epoch,string $token):void
    {
        $this->fencing->replaceOwner($ownerId,$epoch,$token);$this->fault('during_owner_replacement');
        $this->transactions->immediate(function(PDO $pdo)use($ownerId,$epoch,$token):void{$s=$pdo->prepare('UPDATE protocol_metadata SET owner_id=:owner,authority_epoch=:epoch,fencing_token_digest=:token,lease_valid=1,conflicting_owner=0 WHERE singleton_id=1 AND authority_epoch<:epoch');$s->execute(['owner'=>$ownerId,'epoch'=>$epoch,'token'=>hash('sha256',$token)]);if($s->rowCount()!==1)throw new DistributedProtocolException('authority_epoch_not_advanced',false,false);$this->transactions->markMutation();});
    }
    public function setDurableAuthorityState(bool $leaseValid,bool $trustAvailable,bool $conflictingOwner):void
    {$s=$this->connection->prepare('UPDATE protocol_metadata SET lease_valid=:lease,trust_available=:trust,conflicting_owner=:conflict WHERE singleton_id=1');$s->execute(['lease'=>$leaseValid?1:0,'trust'=>$trustAvailable?1:0,'conflict'=>$conflictingOwner?1:0]);}
    public function generation():int{return (int)$this->connection->query('SELECT generation FROM storage_metadata WHERE singleton_id=1')->fetchColumn();}
    public function revision(string $domain):int{$s=$this->connection->prepare('SELECT revision FROM protocol_resource_revisions WHERE domain=:domain');$s->execute(['domain'=>$domain]);$value=$s->fetchColumn();if($value===false)throw new InvalidArgumentException('Unknown domain.');return(int)$value;}
    public function auditEvents():array{return $this->connection->query('SELECT request_id,operation,node_id,deployment_id,authority_epoch,storage_generation,result_classification,correlation_id,recorded_at FROM protocol_audit ORDER BY sequence')->fetchAll();}

    private function mutate(DistributedStorageRequest $request,DistributedOperation $definition):DistributedStorageResponse
    {
        if($request->idempotencyKey===null)throw new DistributedProtocolException('idempotency_key_required',false,false);$this->fault('before_transaction');
        $data=$this->transactions->immediate(function(PDO $pdo)use($request,$definition):array{
            $existing=$this->idempotency($request->nodeId,$request->idempotencyKey);$this->fault('after_idempotency_lookup');
            if($existing!==null){if(!hash_equals($existing['request_digest'],$request->digest()))throw new DistributedProtocolException('idempotency_key_conflict',false,false);return ['replay'=>$existing];}
            $generation=$this->generation();$revision=$this->revision($definition->domain);if($request->expectedGeneration!==$generation)throw new DistributedProtocolException('storage_generation_conflict',false,false);if($request->expectedRevision!==$revision)throw new DistributedProtocolException('resource_revision_conflict',false,false);
            $state=$this->loadState();$result=$this->engine->execute($state,$definition,$request->payload);$this->fault('during_domain_mutation');$result=$this->engine->redact($result);
            $affected=$this->engine->affectedDomains($definition);$write=$pdo->prepare('UPDATE protocol_state SET document_json=:document WHERE domain=:domain');$revisionUpdate=$pdo->prepare('UPDATE protocol_resource_revisions SET revision=revision+1 WHERE domain=:domain');
            foreach($affected as $domain){$write->execute(['document'=>json_encode($state[$domain],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),'domain'=>$domain]);$revisionUpdate->execute(['domain'=>$domain]);}
            $resultingRevision=$revision+1;$resultingGeneration=$generation+1;$safeJson=json_encode($result,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $insert=$pdo->prepare('INSERT INTO protocol_idempotency(node_id,idempotency_key,request_digest,operation,result_json,authority_epoch,storage_generation,resource_revision) VALUES(:node,:key,:digest,:operation,:result,:epoch,:generation,:revision)');
            $insert->execute(['node'=>$request->nodeId,'key'=>$request->idempotencyKey,'digest'=>$request->digest(),'operation'=>$definition->domain.'.'.$definition->name,'result'=>$safeJson,'epoch'=>$request->authorityEpoch,'generation'=>$resultingGeneration,'revision'=>$resultingRevision]);
            $this->insertAudit($pdo,$request,'committed',$resultingGeneration);$this->fault('before_generation_advancement');$this->transactions->markMutation();$this->fault('before_commit');
            return ['replay'=>null,'result'=>$result,'generation'=>$resultingGeneration,'revision'=>$resultingRevision];});
        if($data['replay']!==null){$row=$data['replay'];$result=json_decode($row['result_json'],true,16,JSON_THROW_ON_ERROR);return new DistributedStorageResponse($request->requestId,true,$result,(int)$row['authority_epoch'],(int)$row['storage_generation'],(int)$row['resource_revision'],null,false,false);}
        $this->fault('after_commit_before_response',true);return new DistributedStorageResponse($request->requestId,true,$data['result'],$request->authorityEpoch,$data['generation'],$data['revision'],null,false,false);
    }

    private function read(DistributedStorageRequest $request,DistributedOperation $definition):DistributedStorageResponse
    {
        if($request->idempotencyKey!==null)throw new DistributedProtocolException('idempotency_key_read_forbidden',false,false);$state=$this->loadState();$result=$this->engine->redact($this->engine->execute($state,$definition,$request->payload));$generation=$this->generation();$revision=$this->revision($definition->domain);$this->insertAudit($this->connection,$request,'read',$generation);return new DistributedStorageResponse($request->requestId,true,$result,$request->authorityEpoch,$generation,$revision,null,false,false);
    }
    private function loadState():array{$rows=$this->connection->query('SELECT domain,document_json FROM protocol_state')->fetchAll();$state=[];foreach($rows as $row)$state[$row['domain']]=json_decode($row['document_json'],true,32,JSON_THROW_ON_ERROR);return $state;}
    private function idempotency(string $node,string $key):?array{$s=$this->connection->prepare('SELECT request_digest,result_json,authority_epoch,storage_generation,resource_revision FROM protocol_idempotency WHERE node_id=:node AND idempotency_key=:key');$s->execute(['node'=>$node,'key'=>$key]);$row=$s->fetch();return is_array($row)?$row:null;}
    private function validateDurableAuthority(DistributedStorageRequest $request):void{$row=$this->connection->query('SELECT deployment_id,owner_id,authority_epoch,fencing_token_digest,lease_valid,trust_available,conflicting_owner FROM protocol_metadata WHERE singleton_id=1')->fetch();if(!is_array($row))throw new DistributedProtocolException('authority_missing',false,false);if(!(bool)$row['trust_available'])throw new DistributedProtocolException('external_trust_unavailable',true,false);if((bool)$row['conflicting_owner'])throw new DistributedProtocolException('conflicting_storage_owners',false,false);if(!(bool)$row['lease_valid'])throw new DistributedProtocolException('storage_owner_lease_expired',false,false);if(!hash_equals($row['deployment_id'],$request->deploymentId))throw new DistributedProtocolException('deployment_identity_mismatch',false,false);if(!hash_equals($row['owner_id'],$request->storageOwnerId))throw new DistributedProtocolException('storage_owner_identity_mismatch',false,false);if((int)$row['authority_epoch']!==$request->authorityEpoch)throw new DistributedProtocolException('authority_epoch_stale',false,false);if(!hash_equals($row['fencing_token_digest'],hash('sha256',$request->fencingToken)))throw new DistributedProtocolException('fencing_token_stale',false,false);}
    private function insertAudit(PDO $pdo,DistributedStorageRequest $request,string $classification,int $generation):void{$s=$pdo->prepare('INSERT INTO protocol_audit(request_id,operation,node_id,deployment_id,authority_epoch,storage_generation,result_classification,correlation_id) VALUES(:request,:operation,:node,:deployment,:epoch,:generation,:classification,:correlation)');$s->execute(['request'=>$request->requestId,'operation'=>$request->domain.'.'.$request->operation,'node'=>$request->nodeId,'deployment'=>$request->deploymentId,'epoch'=>$request->authorityEpoch,'generation'=>$generation,'classification'=>$classification,'correlation'=>$request->correlationId]);}
    private function auditRejected(DistributedStorageRequest $request,string $classification):void{try{$this->insertAudit($this->connection,$request,$classification,$this->generation());}catch(Throwable){}}
    private function failure(DistributedStorageRequest $request,DistributedProtocolException $e):DistributedStorageResponse{return new DistributedStorageResponse($request->requestId,false,[],$this->fencing->authorityEpoch(),$this->generation(),isset(DistributedOperationCatalog::all()[$request->domain.'.'.$request->operation])?$this->revision($request->domain):null,$e->errorCode,$e->retryable,$e->ambiguous);}
    private function fault(string $stage,bool $transport=false):void{if(!($this->faults[$stage]??false))return;unset($this->faults[$stage]);if($transport)throw new SyntheticTransportException(true);throw new RuntimeException('synthetic_fault_'.$stage);}
}
