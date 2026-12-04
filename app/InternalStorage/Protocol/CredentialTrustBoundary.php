<?php

require_once __DIR__ . '/ProtocolEnvelope.php';
require_once __DIR__ . '/../../Security/DatabaseCredentialEncryption.php';

/**
 * Synthetic recipient-bound channel. It models transport encryption only and
 * is deliberately independent from registry at-rest encryption.
 */
final class SyntheticRecipientCredentialChannel
{
    /** @var array<string,bool> */ private array $redeemed=[];
    public function __construct(private readonly DatabaseCredentialEncryption $encryption) {}

    public function seal(string $deploymentId,string $nodeId,int $authorityEpoch,string $purpose,array $value,int $ttlSeconds=60):array
    {
        $this->validateIdentity($deploymentId,$nodeId,$authorityEpoch,$purpose);
        if($ttlSeconds<1||$ttlSeconds>300)throw new DistributedProtocolException('credential_envelope_ttl_invalid',false,false);
        $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
        $claims=['deploymentId'=>$deploymentId,'nodeId'=>$nodeId,'authorityEpoch'=>$authorityEpoch,'purpose'=>$purpose,
            'nonce'=>bin2hex(random_bytes(16)),'issuedAt'=>$now->format(DATE_ATOM),
            'expiresAt'=>$now->modify('+'.$ttlSeconds.' seconds')->format(DATE_ATOM),'value'=>$value];
        return $this->encryption->encryptBound($claims,$this->binding($deploymentId,$nodeId,$purpose));
    }

    public function open(array $envelope,DistributedStorageRequest $request,string $purpose):array
    {return $this->openFor($envelope,$request->deploymentId,$request->nodeId,$request->authorityEpoch,$purpose);}

    public function openFor(array $envelope,string $deploymentId,string $nodeId,int $authorityEpoch,string $purpose):array
    {
        $this->validateIdentity($deploymentId,$nodeId,$authorityEpoch,$purpose);
        try{$claims=$this->encryption->decryptBound($envelope,$this->binding($deploymentId,$nodeId,$purpose));}
        catch(Throwable $e){throw new DistributedProtocolException('credential_envelope_invalid',false,false,$e);}
        $required=['deploymentId','nodeId','authorityEpoch','purpose','nonce','issuedAt','expiresAt','value'];
        $keys=array_keys($claims);sort($keys);sort($required);
        if($keys!==$required||!hash_equals($deploymentId,(string)$claims['deploymentId'])||!hash_equals($nodeId,(string)$claims['nodeId'])
            ||$authorityEpoch!==$claims['authorityEpoch']||!hash_equals($purpose,(string)$claims['purpose'])
            ||preg_match('/^[a-f0-9]{32}$/D',(string)$claims['nonce'])!==1||!is_array($claims['value'])||array_is_list($claims['value']))
            throw new DistributedProtocolException('credential_envelope_invalid',false,false);
        try{$issued=new DateTimeImmutable((string)$claims['issuedAt']);$expires=new DateTimeImmutable((string)$claims['expiresAt']);}
        catch(Throwable $e){throw new DistributedProtocolException('credential_envelope_invalid',false,false,$e);}
        $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
        if($issued>$now->modify('+5 seconds')||$expires<=$now||$expires<=$issued)throw new DistributedProtocolException('credential_envelope_expired',false,false);
        $nonce=(string)$claims['nonce'];if(isset($this->redeemed[$nonce]))throw new DistributedProtocolException('credential_envelope_replayed',false,false);
        $this->redeemed[$nonce]=true;return $claims['value'];
    }

    private function binding(string $deploymentId,string $nodeId,string $purpose):string
    {return 'protocol-recipient/'.$deploymentId.'/'.$nodeId.'/'.hash('sha256',$purpose);}
    private function validateIdentity(string $deploymentId,string $nodeId,int $epoch,string $purpose):void
    {if(preg_match('/^[a-f0-9]{64}$/D',$deploymentId)!==1||preg_match('/^[a-f0-9]{64}$/D',$nodeId)!==1||$epoch<0||$purpose===''||strlen($purpose)>160)throw new DistributedProtocolException('credential_envelope_binding_invalid',false,false);}
}

/** In-memory encrypted first-delivery mailbox; never stores plaintext. */
final class SyntheticOneTimeSecretBroker
{
    /** @var array<string,array{node:string,envelope:array,consumed:bool}> */ private array $records=[];
    public function __construct(private readonly SyntheticRecipientCredentialChannel $channel) {}
    public function deliveryId():string{return bin2hex(random_bytes(32));}
    public function publish(string $deliveryId,string $deploymentId,string $nodeId,int $epoch,string $secret):void
    {
        if(preg_match('/^[a-f0-9]{64}$/D',$deliveryId)!==1||isset($this->records[$deliveryId]))throw new DistributedProtocolException('secret_delivery_invalid',false,false);
        $envelope=$this->channel->seal($deploymentId,$nodeId,$epoch,'api_key_delivery:'.$deliveryId,['apiKey'=>$secret],120);
        $this->records[$deliveryId]=['node'=>$nodeId,'envelope'=>$envelope,'consumed'=>false];
    }
    public function status(string $deliveryId,string $nodeId):string
    {$r=$this->records[$deliveryId]??null;return $r!==null&&hash_equals($r['node'],$nodeId)&&!$r['consumed']?'available':'unrecoverable';}
    public function redeem(string $deliveryId,string $nodeId):array
    {
        $r=$this->records[$deliveryId]??null;
        if($r===null||!hash_equals($r['node'],$nodeId))throw new DistributedProtocolException('secret_delivery_audience_mismatch',false,false);
        if($r['consumed'])throw new DistributedProtocolException('secret_delivery_replayed',false,false);
        $this->records[$deliveryId]['consumed']=true;return $r['envelope'];
    }
}

interface ConnectionCapabilityProvider
{
    public function issue(DistributedStorageRequest $request,string $databaseId,string $purpose,int $ttlSeconds=30):array;
    public function redeem(string $id,string $deploymentId,string $nodeId,int $epoch,string $purpose,?DateTimeImmutable $at=null):array;
    public function revoke(string $id):void;
}

/** Authorization artifact only: redemption never returns SQL credentials. */
final class SyntheticConnectionCapabilityIssuer implements ConnectionCapabilityProvider
{
    /** @var array<string,array<string,mixed>> */ private array $capabilities=[];
    public function issue(DistributedStorageRequest $request,string $databaseId,string $purpose,int $ttlSeconds=30):array
    {
        if($purpose===''||strlen($purpose)>96||$ttlSeconds<1||$ttlSeconds>120)throw new DistributedProtocolException('capability_request_invalid',false,false);
        $id=bin2hex(random_bytes(32));$expires=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('+'.$ttlSeconds.' seconds');
        $this->capabilities[$id]=['deploymentId'=>$request->deploymentId,'nodeId'=>$request->nodeId,'databaseId'=>$databaseId,
            'purpose'=>$purpose,'authorityEpoch'=>$request->authorityEpoch,'expiresAt'=>$expires,'redeemed'=>false,'revoked'=>false];
        return ['databaseId'=>$databaseId,'capabilityId'=>$id,'purpose'=>$purpose,'expiresInSeconds'=>$ttlSeconds];
    }
    public function redeem(string $id,string $deploymentId,string $nodeId,int $epoch,string $purpose,?DateTimeImmutable $at=null):array
    {
        $c=$this->capabilities[$id]??null;if($c===null)throw new DistributedProtocolException('capability_invalid',false,false);
        if($c['revoked'])throw new DistributedProtocolException('capability_revoked',false,false);
        if(!hash_equals($c['deploymentId'],$deploymentId)||!hash_equals($c['nodeId'],$nodeId)||!hash_equals($c['purpose'],$purpose)||$c['authorityEpoch']!==$epoch)throw new DistributedProtocolException('capability_audience_mismatch',false,false);
        if(($at??new DateTimeImmutable('now',new DateTimeZone('UTC')))>=$c['expiresAt'])throw new DistributedProtocolException('capability_expired',false,false);
        if($c['redeemed'])throw new DistributedProtocolException('capability_replayed',false,false);
        $this->capabilities[$id]['redeemed']=true;
        return ['deploymentId'=>$c['deploymentId'],'nodeId'=>$c['nodeId'],'databaseId'=>$c['databaseId'],'purpose'=>$c['purpose'],'authorityEpoch'=>$c['authorityEpoch']];
    }
    public function revoke(string $id):void{if(isset($this->capabilities[$id]))$this->capabilities[$id]['revoked']=true;}
}
