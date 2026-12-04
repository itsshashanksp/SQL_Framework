<?php

require_once __DIR__ . '/../app/InternalStorage/Installation/SqliteInstallationInitializer.php';
require_once __DIR__ . '/../app/InternalStorage/Qualification/StandaloneSqliteReadiness.php';
require_once __DIR__ . '/../app/Services/ApiKeyService.php';
require_once __DIR__ . '/../app/Runtime/SqliteRuntimeCapability.php';

function standaloneAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function standaloneRemove(string $path): void
{
    if (!is_dir($path)) return;
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    @rmdir($path);
}

function standaloneConfiguration(string $path, string $root): InternalStorageConfiguration
{
    return new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE'=>'sqlite', 'GENERIC_INTERNAL_DATABASE_PATH'=>$path,
        'GENERIC_APP_ENV'=>'production',
    ], $root, PHP_OS_FAMILY, []);
}

$root = sys_get_temp_dir() . '/generic-standalone-readiness-' . bin2hex(random_bytes(8));
mkdir($root, 0700, true);

try {
    // Upgrade compatibility: a complete version-6 database receives only the
    // reviewed version-7 migration and preserves legacy non-expiring keys.
    $upgradePath = $root . '/upgrade.sqlite';
    $upgrade = (new SqliteConnectionFactory(standaloneConfiguration($upgradePath, $root)))->createForInitialization();
    $upgradeTransactions = new SqliteTransactionManager($upgrade, new ExclusiveSetupWriterAdmission($root), 'setup');
    $legacyMigrations = array_slice(InternalSchema::migrations(), 0, 6);
    (new SqliteMigrationRunner($upgrade, $upgradeTransactions, $legacyMigrations))->initialize();
    $now = gmdate(DATE_ATOM);
    $upgrade->prepare("INSERT INTO users(id,username,username_canonical,password_hash,backend_role_id,frontend_access,frontend_role_id,enabled,auth_version,created_at,updated_at) VALUES(:id,'legacy','legacy','hash','read-only',0,NULL,1,1,:at,:at)")
        ->execute(['id'=>str_repeat('a', 32), 'at'=>$now]);
    $upgrade->prepare("INSERT INTO api_keys(id,owner_user_id,name,secret_hash,fingerprint,enabled,created_at) VALUES(:id,:owner,'legacy','hash-value',:fingerprint,1,:at)")
        ->execute(['id'=>str_repeat('b', 16), 'owner'=>str_repeat('a', 32), 'fingerprint'=>str_repeat('c', 12), 'at'=>$now]);
    (new SqliteMigrationRunner($upgrade, $upgradeTransactions))->applyPending();
    standaloneAssert(InternalSchema::latestVersion() === 7
        && (int)$upgrade->query('SELECT storage_format_version FROM storage_metadata')->fetchColumn() === 7
        && $upgrade->query("SELECT expires_at FROM api_keys WHERE id='" . str_repeat('b', 16) . "'")->fetchColumn() === null,
        'Version-6 API-key migration compatibility failed.');

    // Fresh initialization publishes all eight domains with schema 7 and no
    // plaintext administrator password in the database bytes.
    $path = $root . '/fresh.sqlite';
    $password = 'Standalone-Readiness-Password-1!';
    $request = SqliteInstallationRequest::fromArray([
        'destinationPath'=>$path, 'name'=>'Standalone Administrator', 'username'=>'Standalone.Admin',
        'mobile'=>'+15550001701', 'email'=>'standalone@example.test', 'password'=>$password,
        'passwordConfirmation'=>$password,
    ]);
    $result = (new SqliteInstallationInitializer())->initialize($request);
    standaloneAssert($result->schemaVersion === 7 && $result->state === 'cutover_ready'
        && !str_contains((string)file_get_contents($path), $password),
        'Fresh standalone initialization or password protection failed.');

    $connection = (new SqliteConnectionFactory(standaloneConfiguration($path, $root)))->openExisting();
    $transactions = new SqliteTransactionManager($connection, new ExclusiveSetupWriterAdmission($root), 'setup');
    $context = SqliteStorageContextBuilder::build($connection, $transactions);
    foreach (['installation','users','apiKeys','authorization','adminConfiguration',
        'databaseRegistry','databaseAvailability','applicationRuntime'] as $domain) {
        standaloneAssert(isset($context->{$domain}), 'Missing SQLite repository domain: ' . $domain);
    }

    // Expiration is UTC-only, exact-boundary expiration is fail-closed, and
    // revocation remains independently authoritative.
    $boundary = new DateTimeImmutable('2026-11-13T00:00:00+00:00');
    standaloneAssert(ApiKeyExpirationPolicy::expired($boundary->format(DATE_ATOM), $boundary),
        'API-key exact expiration boundary was not closed.');
    foreach (['', '2026-11-13T00:00:00Z', '2026-11-13T00:00:00-05:00', 'not-a-time'] as $invalid) {
        standaloneAssert(!ApiKeyExpirationPolicy::valid($invalid), 'Invalid expiration was accepted: ' . $invalid);
    }

    $owner = $context->users->load()['users'][0];
    $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $id = bin2hex(random_bytes(8));
    $raw = 'gsk_' . $id . '_' . $secret;
    $expired = $boundary->modify('-1 second')->format(DATE_ATOM);
    $context->apiKeys->update(function (array &$document) use ($id, $owner, $secret, $raw, $expired): void {
        $document['keys'][] = [
            'id'=>$id, 'name'=>'Expired key', 'ownerUserId'=>$owner['id'], 'roles'=>['read-only'],
            'secretHash'=>password_hash($secret, PASSWORD_DEFAULT), 'fingerprint'=>substr(hash('sha256', $raw), 0, 12),
            'enabled'=>true, 'revokedAt'=>null, 'createdAt'=>'2026-11-12T00:00:00+00:00',
            'lastUsedAt'=>null, 'expiresAt'=>$expired,
        ];
    });
    $service = new ApiKeyService($context->apiKeys, $context->users,
        new AuthorizationService($context->authorization, new Logger($root . '/logs')), new Logger($root . '/logs'));
    standaloneAssert($service->authenticate($raw) === null, 'Expired SQLite API key authenticated.');
    $futureExpiry = (new DateTimeImmutable('+1 day', new DateTimeZone('UTC')))->format(DATE_ATOM);
    $created = $service->create('Future key', $owner['username'], ['read-only'], $futureExpiry);
    $authenticated = $service->authenticate($created['apiKey']);
    standaloneAssert($authenticated !== null && ($authenticated['key']['expiresAt'] ?? null) === $futureExpiry,
        'Unexpired SQLite API key did not authenticate.');
    $service->revoke($created['id']);
    standaloneAssert($service->authenticate($created['apiKey']) === null,
        'Revocation did not override a future API-key expiration.');

    $metadata = SqliteStorageMetadata::load($connection);
    $fingerprint = str_repeat('d', 64);
    $evidence = [
        'deploymentProfile'=>StandaloneSqliteReadiness::DEPLOYMENT_PROFILE,
        'sourceType'=>StandaloneSqliteReadiness::SOURCE_FRESH_INSTALL,
        'schemaValidated'=>true, 'domainsValidated'=>true, 'credentialsValidated'=>true,
        'writerDrainEvidenceFingerprint'=>$fingerprint,
        'backupRecoveryEvidenceFingerprint'=>$fingerprint,
        'operatorApprovalFingerprint'=>$fingerprint,
        'conflictingActivation'=>false,
    ];
    $readiness = new StandaloneSqliteReadiness();
    standaloneAssert($readiness->evaluate($metadata, $evidence)['eligible'], 'Valid fresh-install readiness evidence was rejected.');
    $unsupported = $readiness->evaluate($metadata, [...$evidence, 'deploymentProfile'=>'multi_server_sqlite']);
    standaloneAssert(!$unsupported['eligible'] && in_array('deployment_profile_unsupported', $unsupported['blockers'], true),
        'Unsupported multi-server SQLite profile was accepted.');
    $migration = $readiness->evaluate($metadata, [...$evidence,
        'sourceType'=>StandaloneSqliteReadiness::SOURCE_JSON_MIGRATION]);
    standaloneAssert(!$migration['eligible']
        && in_array('source_snapshot_fingerprint_invalid', $migration['blockers'], true)
        && in_array('migration_attestation_fingerprint_invalid', $migration['blockers'], true),
        'Migration readiness omitted source or attestation evidence.');

    $capability = (new SqliteRuntimeCapability())->report(new InternalStorageConfiguration([], $root, PHP_OS_FAMILY, []));
    standaloneAssert($capability['activeBackend'] === 'json' && !$capability['sqliteActivationImplemented'],
        'Standalone readiness work activated SQLite.');
    standaloneAssert(!str_contains((string)file_get_contents(__DIR__ . '/../app/Storage/StorageRepositoryFactory.php'), 'StandaloneSqliteReadiness')
        && !str_contains((string)file_get_contents(__DIR__ . '/../database/drivers/SQLiteDriver.php'), 'InternalStorage'),
        'Inactive readiness was coupled to production composition or the application SQLite driver.');

    echo "Standalone SQLite production-readiness tests passed.\n";
} finally {
    standaloneRemove($root);
}
