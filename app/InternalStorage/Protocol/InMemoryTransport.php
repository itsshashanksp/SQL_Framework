<?php

require_once __DIR__ . '/InMemoryStorageOwner.php';

final class InMemoryProtocolTransport
{
    /** @var array<string,string> */
    private array $faults = [];
    public function __construct(private readonly InMemoryStorageOwner $owner) {}

    public function failBeforeOnce(string $operation): void { $this->faults[$operation] = 'before'; }
    public function failAfterCommitOnce(string $operation): void { $this->faults[$operation] = 'after'; }

    public function exchange(DistributedStorageRequest $request): DistributedStorageResponse
    {
        $key = $request->domain . '.' . $request->operation;
        $fault = $this->faults[$key] ?? null;
        if ($fault === 'before') {
            unset($this->faults[$key]);
            throw new SyntheticTransportException(false);
        }
        $response = $this->owner->dispatch($request);
        if ($fault === 'after' && $response->success) {
            unset($this->faults[$key]);
            throw new SyntheticTransportException(true);
        }
        return $response;
    }
}

final class InMemoryProtocolClient
{
    public function __construct(
        private readonly InMemoryProtocolTransport $transport,
        private readonly InMemoryStorageOwner $owner,
        private readonly SyntheticProtocolIdentity $identity,
        private readonly string $deploymentId,
        private readonly SyntheticFencingProvider $fencing
    ) {}

    public function request(string $domain, string $operation, array $payload = [], ?string $idempotencyKey = null, array $overrides = []): DistributedStorageRequest
    {
        $definition = DistributedOperationCatalog::resolve($domain, $operation);
        $values = [
            'protocolVersion'=>DistributedProtocolVersion::CURRENT,
            'requestId'=>hash('sha256','request-'.bin2hex(random_bytes(16))),
            'deploymentId'=>$this->deploymentId,
            'nodeId'=>$this->identity->nodeId,
            'storageOwnerId'=>$this->fencing->ownerId(),
            'authorityEpoch'=>$this->fencing->authorityEpoch(),
            'fencingToken'=>$this->fencing->fencingToken(),
            'domain'=>$domain,'operation'=>$operation,'payload'=>$payload,
            'expectedRevision'=>$definition->mutation?$this->owner->revision($domain):null,
            'expectedGeneration'=>$definition->mutation?$this->owner->generation():null,
            'idempotencyKey'=>$definition->mutation?($idempotencyKey??hash('sha256','idempotency-'.bin2hex(random_bytes(16)))):null,
            'correlationId'=>hash('sha256','correlation-'.bin2hex(random_bytes(16))),
        ];
        foreach ($overrides as $field=>$value) {
            if (!array_key_exists($field,$values)) throw new InvalidArgumentException('Unknown protocol request override.');
            $values[$field]=$value;
        }
        return new DistributedStorageRequest(...array_values($values));
    }

    public function send(DistributedStorageRequest $request): DistributedStorageResponse
    {
        try { return $this->transport->exchange($request); }
        catch (SyntheticTransportException $exception) {
            return new DistributedStorageResponse($request->requestId,false,[],$this->fencing->authorityEpoch(),$this->owner->generation(),
                null,$exception->outcomeAmbiguous?'mutation_outcome_unknown':'transport_unavailable',true,$exception->outcomeAmbiguous);
        }
    }

    public function reconcile(string $idempotencyKey): ?DistributedStorageResponse
    {
        return $this->owner->reconcile($this->identity,$idempotencyKey);
    }
}

/** Synthetic cache metadata only; no production caching is introduced. */
final class ProtocolRevisionCache
{
    /** @var array<string,array{epoch:int,revision:int,value:array}> */
    private array $entries=[];

    public function put(string $key,int $epoch,int $revision,array $value):void
    {
        if($epoch<0||$revision<0||preg_match('/^[a-z0-9_.:-]{1,128}$/D',$key)!==1)throw new InvalidArgumentException('Invalid cache entry.');
        $this->entries[$key]=['epoch'=>$epoch,'revision'=>$revision,'value'=>$value];
    }

    public function get(string $key,int $currentEpoch,int $currentRevision,bool $authorityAvailable):?array
    {
        if(!$authorityAvailable)return null;
        $entry=$this->entries[$key]??null;
        if($entry===null||$entry['epoch']!==$currentEpoch||$entry['revision']!==$currentRevision){unset($this->entries[$key]);return null;}
        return $entry['value'];
    }

    public function invalidateAll():void{$this->entries=[];}
}
