<?php

require_once __DIR__ . '/OperationCatalog.php';

final class SyntheticProtocolIdentity
{
    /** @param list<string> $roles */
    public function __construct(public readonly string $nodeId, public readonly array $roles)
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $nodeId) !== 1 || $roles === []
            || array_diff($roles, DistributedOperationCatalog::ROLES) !== []) {
            throw new DistributedProtocolException('node_identity_invalid', false, false);
        }
    }

    public function permits(string $requiredRole): bool
    {
        if (in_array('operator', $this->roles, true)) return true;
        if ($requiredRole === 'runtime') return $this->roles !== [];
        return in_array($requiredRole, $this->roles, true);
    }
}

/** Synthetic evidence provider only; it never acquires a real lease. */
final class SyntheticFencingProvider
{
    private bool $trustAvailable = true;
    private bool $leaseValid = true;
    private bool $conflictingOwner = false;

    public function __construct(
        private readonly string $deploymentId,
        private string $ownerId,
        private int $authorityEpoch,
        private string $fencingToken
    ) {
        $this->assertIdentifier($deploymentId);
        $this->assertIdentifier($ownerId);
        $this->assertIdentifier($fencingToken);
        if ($authorityEpoch < 0) throw new DistributedProtocolException('authority_epoch_invalid', false, false);
    }

    public function validate(DistributedStorageRequest $request): void
    {
        if (!$this->trustAvailable) throw new DistributedProtocolException('external_trust_unavailable', true, false);
        if ($this->conflictingOwner) throw new DistributedProtocolException('conflicting_storage_owners', false, false);
        if (!$this->leaseValid) throw new DistributedProtocolException('storage_owner_lease_expired', false, false);
        if (!hash_equals($this->deploymentId, $request->deploymentId)) throw new DistributedProtocolException('deployment_identity_mismatch', false, false);
        if (!hash_equals($this->ownerId, $request->storageOwnerId)) throw new DistributedProtocolException('storage_owner_identity_mismatch', false, false);
        if ($this->authorityEpoch !== $request->authorityEpoch) throw new DistributedProtocolException('authority_epoch_stale', false, false);
        if (!hash_equals($this->fencingToken, $request->fencingToken)) throw new DistributedProtocolException('fencing_token_stale', false, false);
    }

    public function ownerId(): string { return $this->ownerId; }
    public function authorityEpoch(): int { return $this->authorityEpoch; }
    public function fencingToken(): string { return $this->fencingToken; }
    public function trustAvailable(): bool { return $this->trustAvailable; }

    public function expireLease(): void { $this->leaseValid = false; }
    public function setTrustAvailable(bool $available): void { $this->trustAvailable = $available; }
    public function setConflictingOwner(bool $conflicting): void { $this->conflictingOwner = $conflicting; }

    public function replaceOwner(string $ownerId, int $authorityEpoch, string $fencingToken): void
    {
        $this->assertIdentifier($ownerId);
        $this->assertIdentifier($fencingToken);
        if ($authorityEpoch <= $this->authorityEpoch) throw new DistributedProtocolException('authority_epoch_not_advanced', false, false);
        $this->ownerId = $ownerId;
        $this->authorityEpoch = $authorityEpoch;
        $this->fencingToken = $fencingToken;
        $this->leaseValid = true;
        $this->conflictingOwner = false;
    }

    private function assertIdentifier(string $value): void
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $value) !== 1) throw new DistributedProtocolException('authority_identifier_invalid', false, false);
    }
}
