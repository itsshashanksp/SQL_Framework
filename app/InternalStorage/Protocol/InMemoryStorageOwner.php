<?php

require_once __DIR__ . '/ProtocolEnvelope.php';
require_once __DIR__ . '/OperationCatalog.php';
require_once __DIR__ . '/SyntheticAuthority.php';
require_once __DIR__ . '/ProtocolDomainStateMachine.php';

/**
 * Deterministic conformance harness. It is not a repository implementation,
 * durable store, production dispatcher, or network service.
 */
final class InMemoryStorageOwner
{
    private int $generation = 0;
    /** @var array<string,int> */
    private array $revisions = [];
    /** @var array<string,array{digest:string,response:DistributedStorageResponse}> */
    private array $idempotency = [];
    /** @var list<array<string,mixed>> */
    private array $audit = [];
    /** @var array<string,bool> */
    private array $faults = [];
    private array $state;

    /** @param array<string,SyntheticProtocolIdentity> $identities */
    public function __construct(private readonly SyntheticFencingProvider $fencing, private readonly array $identities)
    {
        foreach ($identities as $id => $identity) {
            if (!$identity instanceof SyntheticProtocolIdentity || !hash_equals($id, $identity->nodeId)) {
                throw new DistributedProtocolException('node_identity_invalid', false, false);
            }
        }
        foreach (DistributedOperationCatalog::DOMAINS as $domain) $this->revisions[$domain] = 0;
        $this->state = [
            'installation' => ['initialized' => false, 'installationId' => null],
            'users' => [], 'api_keys' => [],
            'authorization' => ['roles' => [], 'assignments' => []],
            'admin_configuration' => [],
            'database_registry' => ['servers' => [], 'databases' => [], 'defaultDatabaseId' => null],
            'database_availability' => [],
            'application_runtime' => [],
        ];
    }

    public function dispatch(DistributedStorageRequest $request): DistributedStorageResponse
    {
        $definition = null;
        try {
            $definition = DistributedOperationCatalog::resolve($request->domain, $request->operation);
            DistributedProtocolVersion::assertCompatible($request->protocolVersion, $definition->mutation);
            $definition->validatePayload($request->payload);
            $identity = $this->identities[$request->nodeId] ?? null;
            if ($identity === null || !$identity->permits($definition->requiredRole)) {
                throw new DistributedProtocolException('operation_unauthorized', false, false);
            }
            $this->fencing->validate($request);
            if ($definition->mutation) return $this->mutate($request, $definition, $identity);
            return $this->read($request, $definition, $identity);
        } catch (DistributedProtocolException $exception) {
            $this->recordAudit($request, $definition, false, $exception->errorCode);
            return new DistributedStorageResponse($request->requestId, false, [], $this->fencing->authorityEpoch(), $this->generation,
                isset($this->revisions[$request->domain]) ? $this->revisions[$request->domain] : null,
                $exception->errorCode, $exception->retryable, $exception->ambiguous);
        } catch (Throwable $exception) {
            $this->recordAudit($request, $definition, false, 'internal_operation_failed');
            return new DistributedStorageResponse($request->requestId, false, [], $this->fencing->authorityEpoch(), $this->generation,
                isset($this->revisions[$request->domain]) ? $this->revisions[$request->domain] : null,
                'internal_operation_failed', false, false);
        }
    }

    public function reconcile(SyntheticProtocolIdentity $identity, string $idempotencyKey): ?DistributedStorageResponse
    {
        if (!$this->fencing->trustAvailable()) throw new DistributedProtocolException('external_trust_unavailable', true, false);
        if (!isset($this->identities[$identity->nodeId]) || preg_match('/^[a-f0-9]{64}$/D', $idempotencyKey) !== 1) {
            throw new DistributedProtocolException('operation_unauthorized', false, false);
        }
        return $this->idempotency[$identity->nodeId . ':' . $idempotencyKey]['response'] ?? null;
    }

    public function injectFailureOnce(string $operation): void { $this->faults[$operation] = true; }
    public function generation(): int { return $this->generation; }
    public function revision(string $domain): int { return $this->revisions[$domain] ?? throw new InvalidArgumentException('Unknown domain.'); }
    public function auditEvents(): array { return $this->audit; }

    private function mutate(DistributedStorageRequest $request, DistributedOperation $definition, SyntheticProtocolIdentity $identity): DistributedStorageResponse
    {
        if ($request->idempotencyKey === null) throw new DistributedProtocolException('idempotency_key_required', false, false);
        $idempotencyIndex = $identity->nodeId . ':' . $request->idempotencyKey;
        $existing = $this->idempotency[$idempotencyIndex] ?? null;
        if ($existing !== null) {
            if (!hash_equals($existing['digest'], $request->digest())) throw new DistributedProtocolException('idempotency_key_conflict', false, false);
            return $existing['response'];
        }
        if ($request->expectedGeneration === null || $request->expectedGeneration !== $this->generation) {
            throw new DistributedProtocolException('storage_generation_conflict', false, false);
        }
        if ($request->expectedRevision === null || $request->expectedRevision !== $this->revisions[$definition->domain]) {
            throw new DistributedProtocolException('resource_revision_conflict', false, false);
        }

        $state = $this->state;
        $revisions = $this->revisions;
        $generation = $this->generation;
        try {
            $result = $this->execute($definition, $request->payload);
            $this->generation++;
            foreach ($this->affectedDomains($definition) as $domain) $this->revisions[$domain]++;
            $response = new DistributedStorageResponse($request->requestId, true, $this->redact($result),
                $this->fencing->authorityEpoch(), $this->generation, $this->revisions[$definition->domain], null, false, false);
            // In a durable implementation this record and domain mutation must commit atomically.
            $this->idempotency[$idempotencyIndex] = ['digest' => $request->digest(), 'response' => $response];
            $this->recordAudit($request, $definition, true, null);
            return $response;
        } catch (Throwable $exception) {
            $this->state = $state;
            $this->revisions = $revisions;
            $this->generation = $generation;
            if ($exception instanceof DistributedProtocolException) throw $exception;
            throw new DistributedProtocolException('transaction_rolled_back', false, false, $exception);
        }
    }

    private function read(DistributedStorageRequest $request, DistributedOperation $definition, SyntheticProtocolIdentity $identity): DistributedStorageResponse
    {
        if ($request->idempotencyKey !== null) throw new DistributedProtocolException('idempotency_key_read_forbidden', false, false);
        $result = $this->execute($definition, $request->payload);
        $response = new DistributedStorageResponse($request->requestId, true, $this->redact($result),
            $this->fencing->authorityEpoch(), $this->generation, $this->revisions[$definition->domain], null, false, false);
        $this->recordAudit($request, $definition, true, null);
        return $response;
    }

    private function execute(DistributedOperation $definition, array $payload): array
    {
        return (new ProtocolDomainStateMachine())->execute($this->state,$definition,$payload,fn(string $operation)=>$this->failIfRequested($operation));
    }

    private function initialize(array $payload, string $operation): array
    {
        if ($this->state['installation']['initialized']) throw new DistributedProtocolException('installation_already_initialized', false, false);
        $this->state['installation'] = ['initialized' => true, 'installationId' => $payload['installationId']];
        $this->failIfRequested($operation);
        $this->state['users'][$payload['username']] = ['id' => hash('sha256', $payload['username']), 'username' => $payload['username'],
            'passwordHash' => $payload['passwordHash'], 'enabled' => true, 'systemAdministrator' => true];
        return ['initialized' => true, 'administratorCreated' => true];
    }

    private function createUser(array $payload): array
    {
        if (isset($this->state['users'][$payload['username']])) throw new DistributedProtocolException('user_conflict', false, false);
        $this->state['users'][$payload['username']] = $payload;
        return ['id' => $payload['id'], 'username' => $payload['username'], 'enabled' => $payload['enabled']];
    }

    private function findUser(string $field, string $value, bool $enabledOnly): array
    {
        foreach ($this->state['users'] as $user) {
            if (($user[$field] ?? null) === $value && (!$enabledOnly || ($user['enabled'] ?? false))) return $user;
        }
        return [];
    }

    private function setUserEnabled(array $payload): array
    {
        foreach ($this->state['users'] as &$user) if (($user['id'] ?? null) === $payload['id']) {
            $user['enabled'] = $payload['enabled']; return ['id' => $payload['id'], 'enabled' => $payload['enabled']];
        }
        throw new DistributedProtocolException('user_not_found', false, false);
    }

    private function replacePasswordHash(array $payload): array
    {
        foreach ($this->state['users'] as &$user) if (($user['id'] ?? null) === $payload['id']) {
            if (!hash_equals((string)$user['passwordHash'], $payload['expectedHash'])) return ['replaced' => false];
            $user['passwordHash'] = $payload['newHash']; return ['replaced' => true];
        }
        return ['replaced' => false];
    }

    private function disableUserAndKeys(array $payload, string $operation): array
    {
        $this->setUserEnabled(['id' => $payload['id'], 'enabled' => false]);
        $this->failIfRequested($operation);
        $count = 0;
        foreach ($this->state['api_keys'] as &$key) if ($key['ownerId'] === $payload['id'] && !$key['revoked']) { $key['revoked'] = true; $count++; }
        return ['id' => $payload['id'], 'revokedApiKeys' => $count];
    }

    private function createApiKey(array $payload): array
    {
        if (isset($this->state['api_keys'][$payload['id']])) throw new DistributedProtocolException('api_key_conflict', false, false);
        $this->state['api_keys'][$payload['id']] = $payload + ['revoked' => false];
        return ['id' => $payload['id'], 'ownerId' => $payload['ownerId'], 'revoked' => false];
    }
    private function findApiKey(string $id): array { return $this->state['api_keys'][$id] ?? []; }
    private function revokeApiKey(string $id): array
    { if (!isset($this->state['api_keys'][$id])) throw new DistributedProtocolException('api_key_not_found', false, false); $this->state['api_keys'][$id]['revoked'] = true; return ['id' => $id, 'revoked' => true]; }
    private function replaceAuthorization(array $payload): array
    { $this->state['authorization'] = $payload; return ['updated' => true]; }
    private function updateAdmin(array $changes): array
    { $this->state['admin_configuration'] = array_replace($this->state['admin_configuration'], $changes); return $this->state['admin_configuration']; }
    private function saveServer(array $payload): array
    { $id = $payload['id']; $this->state['database_registry']['servers'][$id] = $payload; return ['id' => $id, 'saved' => true]; }
    private function saveDatabase(array $payload): array
    { if (!isset($this->state['database_registry']['servers'][$payload['serverId']])) throw new DistributedProtocolException('database_server_not_found', false, false); $id=$payload['id']; $this->state['database_registry']['databases'][$id]=$payload; return ['id'=>$id,'saved'=>true]; }
    private function setDefaultDatabase(string $id): array
    { if (!isset($this->state['database_registry']['databases'][$id])) throw new DistributedProtocolException('database_not_found', false, false); $this->state['database_registry']['defaultDatabaseId']=$id; return ['id'=>$id,'default'=>true]; }
    private function deleteDatabase(string $id, string $operation): array
    { unset($this->state['database_registry']['databases'][$id]); $this->failIfRequested($operation); unset($this->state['database_availability'][$id]); if($this->state['database_registry']['defaultDatabaseId']===$id)$this->state['database_registry']['defaultDatabaseId']=null; return ['id'=>$id,'deleted'=>true]; }
    private function connectionCapability(?string $id): array
    { $id ??= $this->state['database_registry']['defaultDatabaseId']; if($id===null||!isset($this->state['database_registry']['databases'][$id]))throw new DistributedProtocolException('database_not_found',false,false); return ['databaseId'=>$id,'capabilityId'=>hash('sha256','synthetic-capability-'.$id),'expiresInSeconds'=>30]; }
    private function availabilityStatus(?string $id): array
    { return $id===null ? $this->state['database_availability'] : ['databaseId'=>$id,'available'=>$this->state['database_availability'][$id]??false]; }
    private function setAvailability(?string $id, bool $available): array
    { $id ??= $this->state['database_registry']['defaultDatabaseId']; if($id===null)throw new DistributedProtocolException('database_not_found',false,false); $this->state['database_availability'][$id]=$available; return ['databaseId'=>$id,'available'=>$available]; }
    private function forgetAvailability(string $id): array
    { unset($this->state['database_availability'][$id]); return ['databaseId'=>$id,'forgotten'=>true]; }
    private function runtimeStatus(string $service): array
    { return ['service'=>$service,'enabled'=>$this->state['application_runtime'][$service]??false]; }
    private function runtimeControl(string $service, string $command): array
    { if(!in_array($command,['start','stop','restart'],true))throw new DistributedProtocolException('runtime_command_invalid',false,false); $this->state['application_runtime'][$service]=$command!=='stop'; return $this->runtimeStatus($service); }

    private function affectedDomains(DistributedOperation $definition): array
    {
        return (new ProtocolDomainStateMachine())->affectedDomains($definition);
    }

    private function failIfRequested(string $operation): void
    {
        if (!($this->faults[$operation] ?? false)) return;
        unset($this->faults[$operation]);
        throw new RuntimeException('synthetic_composite_failure');
    }

    private function redact(mixed $value): mixed
    {
        return (new ProtocolDomainStateMachine())->redact($value);
    }

    private function recordAudit(DistributedStorageRequest $request, ?DistributedOperation $definition, bool $success, ?string $error): void
    {
        $this->audit[] = ['requestId'=>$request->requestId,'correlationId'=>$request->correlationId,'nodeId'=>$request->nodeId,
            'domain'=>$request->domain,'operation'=>$request->operation,'mutation'=>$definition?->mutation,'success'=>$success,
            'errorCode'=>$error,'authorityEpoch'=>$this->fencing->authorityEpoch(),'storageGeneration'=>$this->generation];
    }
}
