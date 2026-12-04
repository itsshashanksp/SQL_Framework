<?php

require_once __DIR__ . '/QualificationResult.php';

/** Secret-free evidence describing one application or storage-service node. */
final class ClusterNodeEvidence
{
    public const PLATFORMS = ['linux_php_fpm', 'windows_iis', 'storage_owner'];

    public function __construct(
        public readonly string $nodeId,
        public readonly string $platform,
        public readonly string $deploymentId,
        public readonly string $authorityId,
        public readonly int $authorityEpoch,
        public readonly string $protocolVersion,
        public readonly bool $identityAuthenticated,
        public readonly bool $reachable,
        public readonly bool $admissionBlocked,
        public readonly bool $writersDrained
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $nodeId) !== 1
            || !in_array($platform, self::PLATFORMS, true)
            || preg_match('/^[a-f0-9]{64}$/D', $deploymentId) !== 1
            || preg_match('/^[a-f0-9]{32,64}$/D', $authorityId) !== 1
            || $authorityEpoch < 0
            || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $protocolVersion) !== 1) {
            throw new InternalStorageException('cluster_node_evidence_invalid');
        }
    }
}

/** Evidence for a candidate single SQLite owner; it grants no lease or write capability. */
final class StorageOwnerEvidence
{
    public function __construct(
        public readonly string $nodeId,
        public readonly string $deploymentId,
        public readonly string $databaseId,
        public readonly string $authorityId,
        public readonly int $authorityEpoch,
        public readonly string $fencingTokenDigest,
        public readonly bool $qualifiedLocalFilesystem,
        public readonly bool $exclusiveExternalLease,
        public readonly bool $externalRegistryMatched,
        public readonly bool $domainProtocolQualified,
        public readonly bool $arbitrarySqlExposed
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $nodeId) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $deploymentId) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $databaseId) !== 1
            || preg_match('/^[a-f0-9]{32,64}$/D', $authorityId) !== 1
            || $authorityEpoch < 0
            || preg_match('/^[a-f0-9]{64}$/D', $fencingTokenDigest) !== 1) {
            throw new InternalStorageException('storage_owner_evidence_invalid');
        }
    }
}

final class MultiServerQualificationRequest
{
    /**
     * @param list<ClusterNodeEvidence> $nodes
     * @param list<StorageOwnerEvidence> $storageOwners
     */
    public function __construct(
        public readonly string $deploymentId,
        public readonly string $databaseId,
        public readonly string $authorityId,
        public readonly int $authorityEpoch,
        public readonly string $protocolVersion,
        public readonly array $nodes,
        public readonly array $storageOwners,
        public readonly bool $maintenanceRequired = false
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $deploymentId) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $databaseId) !== 1
            || preg_match('/^[a-f0-9]{32,64}$/D', $authorityId) !== 1
            || $authorityEpoch < 0
            || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $protocolVersion) !== 1
            || $nodes === [] || $storageOwners === []) {
            throw new InternalStorageException('multi_server_qualification_request_invalid');
        }
        foreach ($nodes as $node) {
            if (!$node instanceof ClusterNodeEvidence) {
                throw new InternalStorageException('cluster_node_evidence_invalid');
            }
        }
        foreach ($storageOwners as $owner) {
            if (!$owner instanceof StorageOwnerEvidence) {
                throw new InternalStorageException('storage_owner_evidence_invalid');
            }
        }
    }
}

/**
 * Read-only topology evaluator. It does not discover nodes, acquire fencing,
 * contact a registry, drain workers, or create a remote storage service.
 */
final class MultiServerTopologyQualifier
{
    public function qualify(MultiServerQualificationRequest $request): QualificationResult
    {
        $checks = [];
        $ownerIds = array_values(array_unique(array_map(
            static fn (StorageOwnerEvidence $owner): string => $owner->nodeId,
            $request->storageOwners
        )));
        $singleOwner = count($ownerIds) === 1 && count($request->storageOwners) === 1;
        $checks[] = new QualificationCheck(
            'cluster.storage_owner_uniqueness',
            $singleOwner ? QualificationCheck::VERIFIED : QualificationCheck::BLOCKED,
            $singleOwner ? 'single_storage_owner_verified' : 'conflicting_storage_owners_detected'
        );

        $owner = $request->storageOwners[0];
        $ownerBinding = hash_equals($request->deploymentId, $owner->deploymentId)
            && hash_equals($request->databaseId, $owner->databaseId)
            && hash_equals($request->authorityId, $owner->authorityId)
            && $request->authorityEpoch === $owner->authorityEpoch;
        $checks[] = new QualificationCheck('cluster.storage_owner_binding', $ownerBinding ? QualificationCheck::VERIFIED : QualificationCheck::BLOCKED,
            $ownerBinding ? 'storage_owner_binding_verified' : 'storage_owner_binding_mismatch');
        $checks[] = $this->booleanCheck('cluster.storage_owner_local_filesystem', $owner->qualifiedLocalFilesystem,
            'qualified_local_filesystem_verified', 'qualified_local_filesystem_missing');
        $checks[] = $this->booleanCheck('cluster.storage_owner_fencing', $owner->exclusiveExternalLease && $owner->externalRegistryMatched,
            'external_fencing_verified', 'external_fencing_missing');
        $checks[] = $this->booleanCheck('cluster.domain_protocol', $owner->domainProtocolQualified && !$owner->arbitrarySqlExposed,
            'domain_protocol_verified', $owner->arbitrarySqlExposed ? 'arbitrary_sql_exposure_unsupported' : 'remote_transaction_semantics_unqualified');

        $seen = [];
        foreach ($request->nodes as $node) {
            $id = substr($node->nodeId, 0, 16);
            if (isset($seen[$node->nodeId])) {
                $checks[] = new QualificationCheck('cluster.node.' . $id . '.identity', QualificationCheck::BLOCKED, 'duplicate_node_identity');
                continue;
            }
            $seen[$node->nodeId] = true;
            $identity = $node->identityAuthenticated && hash_equals($request->deploymentId, $node->deploymentId);
            $checks[] = new QualificationCheck('cluster.node.' . $id . '.identity', $identity ? QualificationCheck::VERIFIED : QualificationCheck::BLOCKED,
                $identity ? 'node_identity_verified' : 'node_identity_invalid');
            $epoch = hash_equals($request->authorityId, $node->authorityId) && $node->authorityEpoch === $request->authorityEpoch;
            $checks[] = new QualificationCheck('cluster.node.' . $id . '.authority_epoch', $epoch ? QualificationCheck::VERIFIED : QualificationCheck::BLOCKED,
                $epoch ? 'authority_epoch_verified' : 'stale_authority_epoch');
            $version = hash_equals($request->protocolVersion, $node->protocolVersion);
            $checks[] = new QualificationCheck('cluster.node.' . $id . '.protocol_version', $version ? QualificationCheck::VERIFIED : QualificationCheck::BLOCKED,
                $version ? 'protocol_version_verified' : 'protocol_version_unsupported');
            $checks[] = new QualificationCheck('cluster.node.' . $id . '.reachability', $node->reachable ? QualificationCheck::VERIFIED : QualificationCheck::BLOCKED,
                $node->reachable ? 'node_reachable' : 'node_unreachable');
            if ($request->maintenanceRequired) {
                $drained = $node->admissionBlocked && $node->writersDrained;
                $checks[] = new QualificationCheck('cluster.node.' . $id . '.maintenance', $drained ? QualificationCheck::VERIFIED : QualificationCheck::BLOCKED,
                    $drained ? 'maintenance_acknowledgement_verified' : 'maintenance_acknowledgement_missing');
            }
        }
        $ownerPresent = isset($seen[$owner->nodeId]);
        $checks[] = new QualificationCheck('cluster.storage_owner_membership', $ownerPresent ? QualificationCheck::VERIFIED : QualificationCheck::BLOCKED,
            $ownerPresent ? 'storage_owner_membership_verified' : 'storage_owner_node_missing');
        return new QualificationResult($checks);
    }

    private function booleanCheck(string $id, bool $value, string $success, string $failure): QualificationCheck
    {
        return new QualificationCheck($id, $value ? QualificationCheck::VERIFIED : QualificationCheck::BLOCKED, $value ? $success : $failure);
    }
}
