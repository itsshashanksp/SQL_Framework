<?php

require_once __DIR__ . '/RepositoryProtocolMetadata.php';
require_once __DIR__ . '/RepositoryOperationAdapter.php';
require_once __DIR__ . '/ProtocolResponseValidator.php';
require_once __DIR__ . '/../SqliteTransactionManager.php';
require_once __DIR__ . '/../SqliteStorageMetadata.php';
require_once __DIR__ . '/TrustProviderContracts.php';

/** Isolated transport-neutral dispatcher over the real SQLite repositories. */
final class RepositoryProtocolDispatcher
{
    /** @var array<string,bool> */ private array $faults=[];
    private ProtocolResponseValidator $responses;

    /** @param array<string,SyntheticProtocolIdentity> $identities */
    public function __construct(private readonly PDO $connection,private readonly SqliteTransactionManager $transactions,
        private readonly RepositoryProtocolMetadata $metadata,private readonly RepositoryOperationAdapter $adapter,
        private readonly SyntheticFencingProvider $fencing,private readonly array $identities,
        private readonly ?MutationCommitGuard $commitGuard=null)
    {$this->responses=new ProtocolResponseValidator();$this->metadata->verify();}

    public function injectFaultOnce(string $stage):void
    {if(!in_array($stage,['before_transaction','after_idempotency_lookup','composite_midpoint','before_commit','during_secret_delivery','after_commit_before_response','during_reconciliation'],true))throw new InvalidArgumentException('Unknown repository protocol fault stage.');$this->faults[$stage]=true;}

    public function dispatch(DistributedStorageRequest $request):DistributedStorageResponse
    {
        $definition=null;
        try{
            $definition=DistributedOperationCatalog::resolve($request->domain,$request->operation);
            DistributedProtocolVersion::assertCompatible($request->protocolVersion,$definition->mutation);
            $definition->validatePayload($request->payload);
            $identity=$this->identities[$request->nodeId]??null;
            if(!$identity instanceof SyntheticProtocolIdentity||!$identity->permits($definition->requiredRole))throw new DistributedProtocolException('operation_unauthorized',false,false);
            // Synthetic external evidence is checked before entering SQLite. A real
            // provider must independently fence stale owners at the write boundary.
            $this->fencing->validate($request);$this->metadata->validateAuthority($request);
            $response=$definition->mutation?$this->mutate($request,$definition):$this->read($request,$definition);
            $this->responses->validateDecoded($definition,$response->toArray());return $response;
        }catch(SyntheticTransportException $e){throw $e;}
        catch(DistributedProtocolException $e){$this->auditRejected($request,$e->errorCode);return $this->failure($request,$definition,$e);}
        catch(Throwable $e){$error=new DistributedProtocolException('repository_operation_failed',false,false,$e);$this->auditRejected($request,$error->errorCode);return $this->failure($request,$definition,$error);}
    }

    public function reconcile(SyntheticProtocolIdentity $identity,string $idempotencyKey):?DistributedStorageResponse
    {
        $this->fault('during_reconciliation');
        if(!isset($this->identities[$identity->nodeId])||preg_match('/^[a-f0-9]{64}$/D',$idempotencyKey)!==1)throw new DistributedProtocolException('operation_unauthorized',false,false);
        if(!$this->fencing->trustAvailable())throw new DistributedProtocolException('external_trust_unavailable',true,false);
        $s=$this->connection->prepare('SELECT result_json,authority_epoch,storage_generation,resource_revision FROM repository_protocol_idempotency WHERE node_id=:node AND idempotency_key=:key');$s->execute(['node'=>$identity->nodeId,'key'=>$idempotencyKey]);$rows=$s->fetchAll();
        if($rows===[])return null;if(count($rows)!==1)throw new DistributedProtocolException('idempotency_reconciliation_ambiguous',false,false);
        $row=$rows[0];$result=json_decode($row['result_json'],true,32,JSON_THROW_ON_ERROR);
        if(($result['deliveryStatus']??null)==='pending'){$status=$this->adapter->secretDeliveryStatus((string)$result['deliveryId'],$identity->nodeId);$result=$this->metadata->updateDeliveryStatus($identity->nodeId,(string)$this->idempotencyOperation($identity->nodeId,$idempotencyKey),$idempotencyKey,$status);}
        return new DistributedStorageResponse(hash('sha256','repository-reconcile'.$identity->nodeId.$idempotencyKey),true,$result,(int)$row['authority_epoch'],(int)$row['storage_generation'],(int)$row['resource_revision'],null,false,false);
    }

    public function generation():int{return SqliteStorageMetadata::load($this->connection)->generation;}
    public function revision(string $key):int{return $this->metadata->revision($key);}
    public function setAuthorityState(bool $lease,bool $trust,bool $conflict):void{$s=$this->connection->prepare('UPDATE repository_protocol_authority SET lease_valid=:lease,trust_available=:trust,conflicting_owner=:conflict,updated_at=:at WHERE singleton_id=1');$s->execute(['lease'=>$lease?1:0,'trust'=>$trust?1:0,'conflict'=>$conflict?1:0,'at'=>gmdate(DATE_ATOM)]);}

    private function mutate(DistributedStorageRequest $request,DistributedOperation $definition):DistributedStorageResponse
    {
        if($request->idempotencyKey===null)throw new DistributedProtocolException('idempotency_key_required',false,false);
        if($request->expectedGeneration===null||$request->expectedRevision===null)throw new DistributedProtocolException('mutation_precondition_required',false,false);
        $this->fault('before_transaction');$operation=$definition->domain.'.'.$definition->name;$resource=$this->adapter->resourceKey($definition,$request->payload);
        $mutation=function()use($request,$definition,$operation,$resource):array{
            $existing=$this->metadata->idempotency($request->nodeId,$operation,$request->idempotencyKey);$this->fault('after_idempotency_lookup');
            if($existing!==null){if(!hash_equals((string)$existing['request_digest'],$request->digest()))throw new DistributedProtocolException('idempotency_key_conflict',false,false);return ['replay'=>$existing];}
            $generation=$this->generation();$revision=$this->metadata->revision($resource);
            if($request->expectedGeneration!==$generation)throw new DistributedProtocolException('storage_generation_conflict',false,false);
            if($request->expectedRevision!==$revision)throw new DistributedProtocolException('resource_revision_conflict',false,false);
            $execution=$this->adapter->execute($definition,$request->payload,fn(string $stage)=>$this->fault($stage),$request);
            $this->metadata->advance($execution['affected']);$resultRevision=$revision+1;$resultGeneration=$generation+1;
            $this->metadata->remember($request,$operation,$execution['result'],$resultGeneration,$resultRevision);
            $this->metadata->audit($request,'committed',$resultGeneration);$this->transactions->markMutation();$this->fault('before_commit');
            return ['replay'=>null,'result'=>$execution['result'],'generation'=>$resultGeneration,'revision'=>$resultRevision,'postCommit'=>$execution['postCommit']??null,'operation'=>$operation];
        };
        $writerClass=$this->transactions->configuredWriterClass()??'background';
        $data=$this->transactions->withAdmission($writerClass,function()use($mutation,$request):array{
            return $this->commitGuard===null
                ?$this->transactions->immediate($mutation)
                :$this->transactions->immediateWithCommitGuard($mutation,function(PDO $connection)use($request):void{
                    $this->commitGuard->assertEligible($request,SqliteStorageMetadata::load($connection));
                });
        });
        if($data['replay']!==null){$row=$data['replay'];return new DistributedStorageResponse($request->requestId,true,json_decode($row['result_json'],true,32,JSON_THROW_ON_ERROR),(int)$row['authority_epoch'],(int)$row['storage_generation'],(int)$row['resource_revision'],null,false,false);}
        if($data['postCommit']!==null){$status='available';try{$this->fault('during_secret_delivery');($data['postCommit'])();}catch(Throwable){$status='unrecoverable';}$data['result']=$this->metadata->updateDeliveryStatus($request->nodeId,$data['operation'],$request->idempotencyKey,$status);}
        if($this->generation()!==$data['generation'])throw new DistributedProtocolException('storage_generation_commit_mismatch',false,true);
        $this->fault('after_commit_before_response',true);
        return new DistributedStorageResponse($request->requestId,true,$data['result'],$request->authorityEpoch,$data['generation'],$data['revision'],null,false,false);
    }

    private function read(DistributedStorageRequest $request,DistributedOperation $definition):DistributedStorageResponse
    {
        if($request->idempotencyKey!==null)throw new DistributedProtocolException('idempotency_key_read_forbidden',false,false);
        $resource=$this->adapter->resourceKey($definition,$request->payload);$generation=$this->generation();$revision=$this->metadata->revision($resource);
        $result=$this->adapter->execute($definition,$request->payload,null,$request)['result'];$this->metadata->audit($request,'read',$generation);
        return new DistributedStorageResponse($request->requestId,true,$result,$request->authorityEpoch,$generation,$revision,null,false,false);
    }

    private function failure(DistributedStorageRequest $request,?DistributedOperation $definition,DistributedProtocolException $error):DistributedStorageResponse
    {
        $revision=null;if($definition!==null){try{$revision=$this->metadata->revision($this->adapter->resourceKey($definition,$request->payload));}catch(Throwable){}}
        return new DistributedStorageResponse($request->requestId,false,[],$this->fencing->authorityEpoch(),$this->generation(),$revision,$error->errorCode,$error->retryable,$error->ambiguous);
    }
    private function auditRejected(DistributedStorageRequest $request,string $classification):void{try{$this->metadata->audit($request,$classification,$this->generation());}catch(Throwable){}}
    private function idempotencyOperation(string $node,string $key):string{$s=$this->connection->prepare('SELECT operation FROM repository_protocol_idempotency WHERE node_id=:node AND idempotency_key=:key');$s->execute(['node'=>$node,'key'=>$key]);$operations=$s->fetchAll(PDO::FETCH_COLUMN);if(count($operations)!==1)throw new DistributedProtocolException('idempotency_reconciliation_ambiguous',false,false);return(string)$operations[0];}
    private function fault(string $stage,bool $transport=false):void{if(!($this->faults[$stage]??false))return;unset($this->faults[$stage]);if($transport)throw new SyntheticTransportException(true);throw new RuntimeException('synthetic_fault_'.$stage);}
}
