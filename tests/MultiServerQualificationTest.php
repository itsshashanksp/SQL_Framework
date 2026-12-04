<?php

require_once __DIR__ . '/../app/InternalStorage/Qualification/MultiServerQualification.php';
require_once __DIR__ . '/../app/Configuration/InternalStorageConfiguration.php';
require_once __DIR__ . '/../app/Runtime/SqliteRuntimeCapability.php';

function multiServerAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function multiServerHas(QualificationResult $result, string $id, string $status, string $reason): bool
{
    foreach ($result->checks as $check) {
        if ($check->id === $id && $check->status === $status && $check->reason === $reason) return true;
    }
    return false;
}

$deploymentId = hash('sha256', 'multi-server-deployment');
$databaseId = hash('sha256', 'multi-server-database');
$authorityId = hash('sha256', 'multi-server-authority');
$ownerId = hash('sha256', 'storage-owner-1');
$linuxId = hash('sha256', 'linux-node-1');
$windowsId = hash('sha256', 'windows-node-1');
$epoch = 7;
$version = 'storage-v1';

$node = static fn (string $id, string $platform, int $nodeEpoch = 7, string $nodeVersion = 'storage-v1',
    bool $authenticated = true, bool $reachable = true, bool $blocked = true, bool $drained = true): ClusterNodeEvidence =>
    new ClusterNodeEvidence($id, $platform, $deploymentId, $authorityId, $nodeEpoch, $nodeVersion,
        $authenticated, $reachable, $blocked, $drained);
$owner = static fn (string $id = '', bool $fenced = true, bool $protocol = true, bool $arbitrarySql = false): StorageOwnerEvidence =>
    new StorageOwnerEvidence($id === '' ? $ownerId : $id, $deploymentId, $databaseId, $authorityId, $epoch,
        hash('sha256', 'fence-' . ($id === '' ? $ownerId : $id)), true, $fenced, $fenced, $protocol, $arbitrarySql);
$request = static fn (array $nodes, array $owners, bool $maintenance = true): MultiServerQualificationRequest =>
    new MultiServerQualificationRequest($deploymentId, $databaseId, $authorityId, $epoch, $version, $nodes, $owners, $maintenance);

$qualifier = new MultiServerTopologyQualifier();
$complete = $qualifier->qualify($request([
    $node($ownerId, 'storage_owner'),
    $node($linuxId, 'linux_php_fpm'),
    $node($windowsId, 'windows_iis'),
], [$owner()]));
multiServerAssert($complete->status() === 'ready', 'Complete synthetic topology evidence did not qualify.');

$secondOwnerId = hash('sha256', 'storage-owner-2');
$splitBrain = $qualifier->qualify($request([
    $node($ownerId, 'storage_owner'), $node($secondOwnerId, 'storage_owner'),
], [$owner(), $owner($secondOwnerId)]));
multiServerAssert(multiServerHas($splitBrain, 'cluster.storage_owner_uniqueness', 'blocked', 'conflicting_storage_owners_detected'),
    'Conflicting storage owners were not blocked.');

$stale = $qualifier->qualify($request([$node($ownerId, 'storage_owner'), $node($linuxId, 'linux_php_fpm', $epoch - 1)], [$owner()]));
multiServerAssert(multiServerHas($stale, 'cluster.node.' . substr($linuxId, 0, 16) . '.authority_epoch', 'blocked', 'stale_authority_epoch'),
    'A stale authority epoch was not blocked.');

$invalidIdentity = $qualifier->qualify($request([$node($ownerId, 'storage_owner'), $node($linuxId, 'linux_php_fpm', $epoch, $version, false)], [$owner()]));
multiServerAssert(multiServerHas($invalidIdentity, 'cluster.node.' . substr($linuxId, 0, 16) . '.identity', 'blocked', 'node_identity_invalid'),
    'An unauthenticated node identity was not blocked.');

$missingDrain = $qualifier->qualify($request([$node($ownerId, 'storage_owner'), $node($linuxId, 'linux_php_fpm', $epoch, $version, true, true, true, false)], [$owner()]));
multiServerAssert(multiServerHas($missingDrain, 'cluster.node.' . substr($linuxId, 0, 16) . '.maintenance', 'blocked', 'maintenance_acknowledgement_missing'),
    'Incomplete distributed maintenance evidence was not blocked.');

$unreachable = $qualifier->qualify($request([$node($ownerId, 'storage_owner'), $node($windowsId, 'windows_iis', $epoch, $version, true, false)], [$owner()]));
multiServerAssert(multiServerHas($unreachable, 'cluster.node.' . substr($windowsId, 0, 16) . '.reachability', 'blocked', 'node_unreachable'),
    'An unreachable node was not blocked.');

$unfenced = $qualifier->qualify($request([$node($ownerId, 'storage_owner')], [$owner('', false)]));
multiServerAssert(multiServerHas($unfenced, 'cluster.storage_owner_fencing', 'blocked', 'external_fencing_missing'),
    'Missing storage-owner fencing was not blocked.');

$genericProxy = $qualifier->qualify($request([$node($ownerId, 'storage_owner')], [$owner('', true, false, true)]));
multiServerAssert(multiServerHas($genericProxy, 'cluster.domain_protocol', 'blocked', 'arbitrary_sql_exposure_unsupported'),
    'Arbitrary remote SQL exposure was not rejected.');

$oldVersion = $qualifier->qualify($request([$node($ownerId, 'storage_owner'), $node($linuxId, 'linux_php_fpm', $epoch, 'storage-v0')], [$owner()]));
multiServerAssert(multiServerHas($oldVersion, 'cluster.node.' . substr($linuxId, 0, 16) . '.protocol_version', 'blocked', 'protocol_version_unsupported'),
    'An incompatible node protocol version was not blocked.');

$root = sys_get_temp_dir() . '/generic-multi-server-qualification-' . bin2hex(random_bytes(8));
mkdir($root, 0700, true);
try {
    $capability = (new SqliteRuntimeCapability())->report(new InternalStorageConfiguration([], $root, PHP_OS_FAMILY, []));
    multiServerAssert($capability['activeBackend'] === 'json' && !$capability['sqliteActivationImplemented'],
        'Multi-server qualification enabled SQLite.');
    foreach (['api/index.php', 'admin/api.php', 'sqlparser/index.php', 'app/Storage/StorageRepositoryFactory.php'] as $file) {
        multiServerAssert(!str_contains((string)file_get_contents(dirname(__DIR__) . '/' . $file), 'MultiServerTopologyQualifier'),
            'Production routing references multi-server qualification tooling.');
    }
} finally {
    @rmdir($root);
}

echo "SQLite multi-server qualification tests passed.\n";
