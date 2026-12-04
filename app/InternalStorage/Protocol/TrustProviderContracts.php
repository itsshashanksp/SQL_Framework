<?php

require_once __DIR__ . '/ProtocolEnvelope.php';
require_once __DIR__ . '/WorkloadIdentity.php';
require_once __DIR__ . '/../SqliteStorageMetadata.php';

final class TrustProviderStatus
{
    public function __construct(public readonly bool $available,public readonly bool $ready,public readonly string $classification)
    {if($classification===''||strlen($classification)>96)throw new InvalidArgumentException('Invalid trust-provider status.');}
}

final class ExternalAuthorityLease
{
    public function __construct(public readonly string $deploymentId,public readonly string $databaseId,
        public readonly string $ownerId,public readonly int $epoch,public readonly string $proof,
        public readonly DateTimeImmutable $expiresAt)
    {
        foreach([$deploymentId,$databaseId,$ownerId,$proof]as$id)if(preg_match('/^[a-f0-9]{64}$/D',$id)!==1)throw new DistributedProtocolException('authority_proof_invalid',false,false);
        if($epoch<1)throw new DistributedProtocolException('authority_epoch_invalid',false,false);
    }
}

final class AuthorityCommitPermit
{
    public function __construct(public readonly string $permitId,public readonly string $ownerId,
        public readonly int $epoch,public readonly int $storageGeneration,public readonly DateTimeImmutable $expiresAt)
    {if(preg_match('/^[a-f0-9]{64}$/D',$permitId)!==1||$epoch<1||$storageGeneration<0)throw new DistributedProtocolException('authority_commit_permit_invalid',false,false);}
}

interface ExternalAuthorityProvider
{
    public function acquire(string $deploymentId,string $databaseId,string $ownerId,int $ttlSeconds):ExternalAuthorityLease;
    public function renew(ExternalAuthorityLease $lease,int $ttlSeconds):ExternalAuthorityLease;
    public function current(string $deploymentId,string $databaseId):?ExternalAuthorityLease;
    public function authorizeCommit(DistributedStorageRequest $request,string $databaseId,int $storageGeneration):AuthorityCommitPermit;
    public function revoke(ExternalAuthorityLease $lease):void;
    public function transfer(ExternalAuthorityLease $lease,string $newOwnerId,int $ttlSeconds):ExternalAuthorityLease;
    public function health():TrustProviderStatus;
}

interface MutationCommitGuard
{
    public function assertEligible(DistributedStorageRequest $request,SqliteStorageMetadata $metadata):AuthorityCommitPermit;
}

/** Test-only authority. It models ordering and denial, not infrastructure fencing. */
final class SyntheticExternalAuthorityProvider implements ExternalAuthorityProvider
{
    private ?ExternalAuthorityLease $lease=null;private bool $available=true;
    private int $lastEpoch=0;
    /** @var array<string,bool> */private array $permits=[];
    /** @var null|callable():void */private $authorizationHook=null;

    public function acquire(string $deploymentId,string $databaseId,string $ownerId,int $ttlSeconds):ExternalAuthorityLease
    {
        $this->requireAvailable();$current=$this->lease;
        if($current!==null&&$current->expiresAt>new DateTimeImmutable('now',new DateTimeZone('UTC')))throw new DistributedProtocolException('conflicting_storage_owners',false,false);
        return $this->lease=$this->newLease($deploymentId,$databaseId,$ownerId,++$this->lastEpoch,$ttlSeconds);
    }
    public function renew(ExternalAuthorityLease $lease,int $ttlSeconds):ExternalAuthorityLease
    {$this->requireCurrent($lease);return $this->lease=$this->newLease($lease->deploymentId,$lease->databaseId,$lease->ownerId,$lease->epoch,$ttlSeconds);}
    public function current(string $deploymentId,string $databaseId):?ExternalAuthorityLease
    {if(!$this->available)throw new DistributedProtocolException('authority_provider_unavailable',true,false);$l=$this->lease;return$l!==null&&hash_equals($l->deploymentId,$deploymentId)&&hash_equals($l->databaseId,$databaseId)?$l:null;}
    public function authorizeCommit(DistributedStorageRequest $request,string $databaseId,int $storageGeneration):AuthorityCommitPermit
    {
        $this->requireAvailable();$hook=$this->authorizationHook;$this->authorizationHook=null;if($hook!==null)$hook();$this->requireAvailable();$lease=$this->lease;
        if($lease===null)throw new DistributedProtocolException('authority_missing',false,false);
        if($lease->expiresAt<=new DateTimeImmutable('now',new DateTimeZone('UTC')))throw new DistributedProtocolException('storage_owner_lease_expired',false,false);
        if(!hash_equals($lease->deploymentId,$request->deploymentId))throw new DistributedProtocolException('deployment_identity_mismatch',false,false);
        if(!hash_equals($lease->databaseId,$databaseId))throw new DistributedProtocolException('database_identity_mismatch',false,false);
        if(!hash_equals($lease->ownerId,$request->storageOwnerId))throw new DistributedProtocolException('storage_owner_identity_mismatch',false,false);
        if($lease->epoch!==$request->authorityEpoch)throw new DistributedProtocolException('authority_epoch_stale',false,false);
        if(!hash_equals($lease->proof,$request->fencingToken))throw new DistributedProtocolException('authority_proof_invalid',false,false);
        $id=bin2hex(random_bytes(32));$this->permits[$id]=false;return new AuthorityCommitPermit($id,$lease->ownerId,$lease->epoch,$storageGeneration,(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('+5 seconds'));
    }
    public function consumePermit(AuthorityCommitPermit $permit):void
    {if(!array_key_exists($permit->permitId,$this->permits)||$this->permits[$permit->permitId])throw new DistributedProtocolException('authority_commit_permit_replayed',false,false);if($permit->expiresAt<=new DateTimeImmutable('now',new DateTimeZone('UTC')))throw new DistributedProtocolException('authority_commit_permit_expired',false,false);$this->permits[$permit->permitId]=true;}
    public function revoke(ExternalAuthorityLease $lease):void{$this->requireCurrent($lease);$this->lease=null;}
    public function transfer(ExternalAuthorityLease $lease,string $newOwnerId,int $ttlSeconds):ExternalAuthorityLease
    {$this->requireCurrent($lease);$this->lastEpoch=max($this->lastEpoch,$lease->epoch)+1;return $this->lease=$this->newLease($lease->deploymentId,$lease->databaseId,$newOwnerId,$this->lastEpoch,$ttlSeconds);}
    public function health():TrustProviderStatus{return new TrustProviderStatus($this->available,$this->available,$this->available?'ready':'unavailable');}
    public function setAvailable(bool $available):void{$this->available=$available;}
    public function expire():void{if($this->lease!==null)$this->lease=new ExternalAuthorityLease($this->lease->deploymentId,$this->lease->databaseId,$this->lease->ownerId,$this->lease->epoch,$this->lease->proof,new DateTimeImmutable('-1 second'));}
    public function onNextAuthorization(callable $hook):void{$this->authorizationHook=$hook;}
    private function newLease(string $deployment,string $database,string $owner,int $epoch,int $ttl):ExternalAuthorityLease
    {foreach([$deployment,$database,$owner]as$id)if(preg_match('/^[a-f0-9]{64}$/D',$id)!==1)throw new DistributedProtocolException('authority_identifier_invalid',false,false);if($ttl<1||$ttl>300)throw new DistributedProtocolException('authority_lease_ttl_invalid',false,false);return new ExternalAuthorityLease($deployment,$database,$owner,$epoch,bin2hex(random_bytes(32)),(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('+'.$ttl.' seconds'));}
    private function requireCurrent(ExternalAuthorityLease $lease):void{$this->requireAvailable();$current=$this->lease;if($current===null||$current->epoch!==$lease->epoch||!hash_equals($current->ownerId,$lease->ownerId)||!hash_equals($current->proof,$lease->proof))throw new DistributedProtocolException('authority_epoch_stale',false,false);}
    private function requireAvailable():void{if(!$this->available)throw new DistributedProtocolException('authority_provider_unavailable',true,false);}
}

final class ProviderMutationCommitGuard implements MutationCommitGuard
{
    public function __construct(private readonly ExternalAuthorityProvider $provider) {}
    public function assertEligible(DistributedStorageRequest $request,SqliteStorageMetadata $metadata):AuthorityCommitPermit
    {
        $permit=$this->provider->authorizeCommit($request,$metadata->databaseId,$metadata->generation);
        if($this->provider instanceof SyntheticExternalAuthorityProvider)$this->provider->consumePermit($permit);
        return $permit;
    }
}

final class TransportIdentityEvidence
{
    public function __construct(public readonly string $certificateFingerprint,public readonly string $deploymentId,
        public readonly string $storageOwnerId,public readonly string $correlationId,public readonly bool $transportVerified)
    {foreach([$certificateFingerprint,$deploymentId,$storageOwnerId,$correlationId]as$id)if(preg_match('/^[a-f0-9]{64}$/D',$id)!==1)throw new DistributedProtocolException('transport_identity_invalid',false,false);if(!$transportVerified)throw new DistributedProtocolException('transport_identity_unverified',false,false);}
}
final class VerifiedWorkloadContext
{public function __construct(public readonly WorkloadCertificateIdentity $identity,public readonly string $storageOwnerId,public readonly string $correlationId){}
}
interface WorkloadRevocationProvider{public function revoked(string $certificateFingerprint,DateTimeImmutable $at):bool;public function health():TrustProviderStatus;}
interface WorkloadIdentityVerifier{public function verify(TransportIdentityEvidence $evidence,DateTimeImmutable $at,string $protocolVersion):VerifiedWorkloadContext;public function health():TrustProviderStatus;}

final class SyntheticWorkloadRevocationProvider implements WorkloadRevocationProvider
{
    /** @var array<string,bool> */private array $revoked=[];private bool $available=true;
    public function revoke(string $fingerprint):void{$this->revoked[$fingerprint]=true;}
    public function restored(string $fingerprint):void{unset($this->revoked[$fingerprint]);}
    public function setAvailable(bool $available):void{$this->available=$available;}
    public function revoked(string $fingerprint,DateTimeImmutable $at):bool{if(!$this->available)throw new DistributedProtocolException('revocation_provider_unavailable',true,false);return$this->revoked[$fingerprint]??false;}
    public function health():TrustProviderStatus{return new TrustProviderStatus($this->available,$this->available,$this->available?'ready':'unavailable');}
}

final class SyntheticVerifiedWorkloadIdentityProvider implements WorkloadIdentityVerifier
{
    /** @param array<string,WorkloadCertificateIdentity> $identities */
    public function __construct(private readonly array $identities,private readonly WorkloadRevocationProvider $revocations,
        /** @var array<string,string> */private readonly array $storageOwners=[]){ }
    public function verify(TransportIdentityEvidence $evidence,DateTimeImmutable $at,string $protocolVersion):VerifiedWorkloadContext
    {
        if(!$this->health()->ready)throw new DistributedProtocolException('identity_provider_unavailable',true,false);
        $identity=$this->identities[$evidence->certificateFingerprint]??null;
        if(!$identity instanceof WorkloadCertificateIdentity||!hash_equals($identity->deploymentId,$evidence->deploymentId))throw new DistributedProtocolException('workload_identity_unverified',false,false);
        $owner=$this->storageOwners[$identity->certificateFingerprint]??null;if(!is_string($owner)||!hash_equals($owner,$evidence->storageOwnerId))throw new DistributedProtocolException('storage_owner_identity_mismatch',false,false);
        if($identity->revoked||$this->revocations->revoked($identity->certificateFingerprint,$at))throw new DistributedProtocolException('workload_identity_revoked',false,false);
        if($at<$identity->notBefore||$at>=$identity->notAfter)throw new DistributedProtocolException('workload_identity_expired',false,false);
        [$major,$minor]=array_map('intval',explode('.',$protocolVersion));[$minMajor,$minMinor]=array_map('intval',explode('.',$identity->protocolMinimum));[$maxMajor,$maxMinor]=array_map('intval',explode('.',$identity->protocolMaximum));$value=$major*100000+$minor;
        if($value<$minMajor*100000+$minMinor||$value>$maxMajor*100000+$maxMinor)throw new DistributedProtocolException('protocol_version_unsupported',false,false);
        return new VerifiedWorkloadContext($identity,$owner,$evidence->correlationId);
    }
    public function health():TrustProviderStatus{$status=$this->revocations->health();return new TrustProviderStatus($status->available,$status->ready,$status->ready?'ready':'revocation_unavailable');}
}

interface CredentialDeliveryAuthorizer
{
    public function authorize(VerifiedWorkloadContext $workload,array $capabilityClaims,ExternalAuthorityLease $authority,string $deliveryPurpose):void;
}
final class StrictCredentialDeliveryAuthorizer implements CredentialDeliveryAuthorizer
{
    public function authorize(VerifiedWorkloadContext $workload,array $claims,ExternalAuthorityLease $authority,string $purpose):void
    {$identity=$workload->identity;if(!hash_equals($identity->nodeId,(string)($claims['nodeId']??''))||!hash_equals($identity->deploymentId,(string)($claims['deploymentId']??''))||!hash_equals($purpose,(string)($claims['purpose']??''))||!hash_equals($authority->databaseId,(string)($claims['databaseId']??''))||!hash_equals($workload->storageOwnerId,$authority->ownerId)||$authority->epoch!==($claims['authorityEpoch']??null)||$authority->expiresAt<=new DateTimeImmutable('now',new DateTimeZone('UTC'))||!in_array('runtime',$identity->roles,true))throw new DistributedProtocolException('credential_delivery_unauthorized',false,false);}
}
