<?php

require_once __DIR__ . '/../app/InternalStorage/Installation/SqliteInstallationInitializer.php';
require_once __DIR__ . '/../app/InternalStorage/Runtime/SqliteRuntimeComposer.php';
require_once __DIR__ . '/../app/InternalStorage/Runtime/SqliteRuntimeInspector.php';
require_once __DIR__ . '/../app/Services/SetupService.php';
require_once __DIR__ . '/../app/Services/AuthorizationService.php';

function runtimeCompositionAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function runtimeCompositionFailure(callable $operation, string|array $reasons): void
{
    try { $operation(); }
    catch (InternalStorageException $exception) {
        $expected = is_array($reasons) ? $reasons : [$reasons];
        runtimeCompositionAssert(in_array($exception->reason(), $expected, true),
            'Unexpected composition failure: ' . $exception->reason());
        return;
    }
    throw new RuntimeException('Expected runtime composition failure.');
}

function runtimeCompositionRequest(string $path): SqliteInstallationRequest
{
    return SqliteInstallationRequest::fromArray([
        'destinationPath'=>$path, 'name'=>'Runtime Synthetic Administrator',
        'username'=>'Runtime.Admin', 'mobile'=>'+15550008001', 'email'=>'runtime@example.test',
        'password'=>'Runtime-Synthetic-Password-1!',
        'passwordConfirmation'=>'Runtime-Synthetic-Password-1!',
    ]);
}

function runtimeCompositionConfiguration(string $path, string $root): InternalStorageConfiguration
{
    return new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE'=>'sqlite', 'GENERIC_INTERNAL_DATABASE_PATH'=>$path,
        'GENERIC_APP_ENV'=>'production',
    ], $root, PHP_OS_FAMILY, []);
}

function runtimeCompositionSignedAuthority(array $values, string $key): string
{
    $values['signature'] = hash_hmac('sha256', AuthorityRecord::canonicalJson($values), $key);
    return json_encode($values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
}

function runtimeCompositionAuthorityValues(SqliteStorageMetadata $metadata, string $authorityId): array
{
    return [
        'formatVersion'=>AuthorityRecord::FORMAT_VERSION, 'authorityId'=>$authorityId,
        'databaseId'=>$metadata->databaseId, 'installationId'=>$metadata->installationId,
        'schemaVersion'=>$metadata->schemaVersion, 'minimumStorageGeneration'=>$metadata->generation,
        'state'=>'active', 'activatedAt'=>$metadata->activatedAt,
        'previousAuthorityId'=>null, 'algorithm'=>AuthorityRecord::ALGORITHM,
    ];
}

function runtimeCompositionActivate(string $path, string $root, string $authorityPath, string $key): array
{
    $connection = (new SqliteConnectionFactory(runtimeCompositionConfiguration($path, $root)))->openExisting();
    $transactions = new SqliteTransactionManager($connection, new ExclusiveSetupWriterAdmission($root), 'setup');
    $before = SqliteStorageMetadata::load($connection);
    $authorityId = bin2hex(random_bytes(16));
    $active = (new SqliteLifecycleManager($connection, $transactions))->transition('cutover_ready', 'active', [
        'authorityId'=>$authorityId, 'installationId'=>$before->installationId, 'generation'=>$before->generation,
    ]);
    $values = runtimeCompositionAuthorityValues($active, $authorityId);
    file_put_contents($authorityPath, runtimeCompositionSignedAuthority($values, $key), LOCK_EX);
    chmod($authorityPath, 0600);
    $connection->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
    unset($transactions, $connection);
    gc_collect_cycles();
    return ['metadata'=>$active, 'authorityId'=>$authorityId, 'values'=>$values];
}

function runtimeCompositionInput(string $path, string $authority, string $key, array $active, ?DatabaseCredentialEncryption $encryption = null): SqliteRuntimeCompositionRequest
{
    return new SqliteRuntimeCompositionRequest($path, $authority, $key,
        $active['metadata']->installationId, $active['authorityId'], $encryption);
}

function runtimeCompositionMutate(string $source, string $target, string $sql): void
{
    copy($source, $target); chmod($target, 0600);
    $pdo = new PDO('sqlite:' . $target, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA ignore_check_constraints=ON');
    $pdo->exec($sql);
    $pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
    $pdo = null; gc_collect_cycles();
}

function runtimeCompositionRemove(string $path): void
{
    if (!is_dir($path)) return;
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    @rmdir($path);
}

$root = sys_get_temp_dir() . '/generic-sqlite-runtime-composition-' . bin2hex(random_bytes(8));
mkdir($root, 0700, true);
$key = random_bytes(32);

try {
    $database = $root . '/runtime.sqlite';
    (new SqliteInstallationInitializer())->initialize(runtimeCompositionRequest($database));

    $beforeHash = hash_file('sha256', $database);
    $inspection = (new SqliteRuntimeInspector())->inspectCutoverReady($database);
    runtimeCompositionAssert($inspection->inspectionReady && !$inspection->operationalReady
        && $inspection->state === 'cutover_ready' && $inspection->storageGeneration === 2,
        'Read-only cutover-ready inspection result is invalid.');
    runtimeCompositionAssert(hash_equals($beforeHash, hash_file('sha256', $database)),
        'Read-only inspection changed the database.');
    runtimeCompositionAssert(!is_file($database . '-wal') && !is_file($database . '-shm'),
        'Read-only inspection created SQLite sidecars.');
    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose(
        new SqliteRuntimeCompositionRequest($database, $root . '/missing-authority.json', $key,
            str_repeat('a', 64), str_repeat('b', 32))
    ), 'initialization_incomplete');

    $authority = $root . '/authority.json';
    $active = runtimeCompositionActivate($database, $root, $authority, $key);
    $input = runtimeCompositionInput($database, $authority, $key, $active);
    $context = (new SqliteRuntimeComposer())->compose($input);
    runtimeCompositionAssert($context instanceof InternalStorageContext
        && $context->installation instanceof InstallationStorage
        && $context->users instanceof UserStorage
        && $context->apiKeys instanceof ApiKeyStorage
        && $context->authorization instanceof AuthorizationStorage
        && $context->adminConfiguration instanceof AdminConfigurationStorage
        && $context->databaseRegistry instanceof DatabaseRegistryStorage
        && $context->databaseAvailability instanceof DatabaseAvailabilityStorage
        && $context->applicationRuntime instanceof ApplicationRuntimeStorage,
        'Runtime composer did not provide all eight interfaces.');
    runtimeCompositionAssert((new SetupService($context->users, $context->installation, null, $root . '/setup.lock'))->status()['initialized']
        && isset((new AuthorizationService($context->authorization))->roles()[RoleModel::SYSTEM_ADMINISTRATOR]),
        'Existing services did not accept the composed dependencies.');
    try { $context->users = $context->users; throw new RuntimeException('Context property was mutable.'); }
    catch (Error) {}
    unset($context); gc_collect_cycles();

    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose(
        new SqliteRuntimeCompositionRequest($root . '/absent.sqlite', $authority, $key,
            $active['metadata']->installationId, $active['authorityId'])
    ), 'database_missing');
    runtimeCompositionAssert(!file_exists($root . '/absent.sqlite'), 'Composition implicitly created a database.');

    $link = $root . '/runtime-link.sqlite';
    if (@symlink($database, $link)) {
        runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose(
            new SqliteRuntimeCompositionRequest($link, $authority, $key,
                $active['metadata']->installationId, $active['authorityId'])
        ), 'unsafe_storage_path');
    }
    $corrupt = $root . '/corrupt.sqlite'; file_put_contents($corrupt, 'not sqlite'); chmod($corrupt, 0600);
    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose(
        new SqliteRuntimeCompositionRequest($corrupt, $authority, $key,
            $active['metadata']->installationId, $active['authorityId'])
    ), 'database_header_invalid');

    $future = $root . '/future.sqlite';
    runtimeCompositionMutate($database, $future, 'UPDATE storage_metadata SET storage_format_version=999');
    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose(runtimeCompositionInput($future, $authority, $key, $active)), 'schema_version_unsupported');
    $checksum = $root . '/checksum.sqlite';
    runtimeCompositionMutate($database, $checksum, "UPDATE schema_migrations SET checksum='" . str_repeat('f', 64) . "' WHERE version=" . InternalSchema::latestVersion());
    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose(runtimeCompositionInput($checksum, $authority, $key, $active)), 'migration_checksum_mismatch');
    $missingMigration = $root . '/missing-migration.sqlite';
    runtimeCompositionMutate($database, $missingMigration, 'DELETE FROM schema_migrations WHERE version=' . InternalSchema::latestVersion());
    $missingHash = hash_file('sha256', $missingMigration);
    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose(runtimeCompositionInput($missingMigration, $authority, $key, $active)), 'migration_history_incomplete');
    runtimeCompositionAssert(hash_equals($missingHash, hash_file('sha256', $missingMigration)), 'Composition automatically migrated an incomplete database.');
    $invalidIdentity = $root . '/invalid-identity.sqlite';
    runtimeCompositionMutate($database, $invalidIdentity, "UPDATE storage_metadata SET database_id='invalid'");
    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose(runtimeCompositionInput($invalidIdentity, $authority, $key, $active)), 'database_identity_invalid');

    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose(
        new SqliteRuntimeCompositionRequest($database, $root . '/does-not-exist.json', $key,
            $active['metadata']->installationId, $active['authorityId'])
    ), 'authority_path_unsafe');
    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose(
        new SqliteRuntimeCompositionRequest($database, $authority, $key,
            str_repeat('d', 64), $active['authorityId'])
    ), 'installation_identity_mismatch');

    $originalAuthority = file_get_contents($authority);
    $invalidSignature = json_decode($originalAuthority, true, 32, JSON_THROW_ON_ERROR);
    $invalidSignature['signature'] = str_repeat('0', 64);
    file_put_contents($authority, json_encode($invalidSignature, JSON_THROW_ON_ERROR)); chmod($authority, 0600);
    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose($input), 'authority_authentication_failed');
    $tampered = json_decode($originalAuthority, true, 32, JSON_THROW_ON_ERROR);
    $tampered['minimumStorageGeneration']++;
    file_put_contents($authority, json_encode($tampered, JSON_THROW_ON_ERROR)); chmod($authority, 0600);
    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose($input), 'authority_authentication_failed');
    $stale = $active['values']; $stale['minimumStorageGeneration'] = $active['metadata']->generation + 1;
    file_put_contents($authority, runtimeCompositionSignedAuthority($stale, $key)); chmod($authority, 0600);
    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose($input), 'storage_generation_stale');
    $wrongDatabase = $active['values']; $wrongDatabase['databaseId'] = str_repeat('c', 64);
    file_put_contents($authority, runtimeCompositionSignedAuthority($wrongDatabase, $key)); chmod($authority, 0600);
    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose($input), 'database_identity_mismatch');
    file_put_contents($authority, $originalAuthority); chmod($authority, 0600);

    foreach (['initializing', 'shadow', 'cutover_ready', 'failed'] as $state) {
        $inactive = $root . '/' . $state . '.sqlite';
        runtimeCompositionMutate($database, $inactive, "UPDATE storage_metadata SET state='{$state}',authority_id=NULL,activation_generation=NULL,activated_at=NULL");
        runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose(runtimeCompositionInput($inactive, $authority, $key, $active)),
            ['initialization_incomplete', 'storage_lifecycle_mismatch']);
    }

    $encryption = new DatabaseCredentialEncryption(base64_encode(str_repeat('r', 32)));
    $encrypted = $root . '/encrypted.sqlite'; copy($database, $encrypted); chmod($encrypted, 0600);
    $encryptedConnection = (new SqliteConnectionFactory(runtimeCompositionConfiguration($encrypted, $root)))->openExisting();
    $encryptedMetadata=SqliteStorageMetadata::load($encryptedConnection);$encryptedDeployment=hash('sha256','runtime-composition-encrypted-deployment');$encryptedHost=hash('sha256','runtime-composition-encrypted-host');
    $encryptedBarrier=DurableWriterAdmissionBarrier::initialize($root.'/encrypted-admission',$encryptedDeployment,$encryptedHost);
    $encryptedTransactions = new SqliteTransactionManager($encryptedConnection, new DurableSqliteWriterAdmission($encryptedBarrier,$encryptedMetadata->databaseId,(string)$encryptedMetadata->installationId), 'admin');
    $encryptedRegistry = new SqliteDatabaseRegistry($encryptedConnection, $encryptedTransactions, $encryption);
    $encryptedRegistry->saveServer('synthetic', 'Synthetic', true, [
        'provider'=>'sqlserver', 'driver'=>'auto', 'server'=>'sql.invalid.test', 'port'=>'1433',
        'authentication'=>'sql', 'username'=>'synthetic', 'password'=>'synthetic-password',
        'options'=>['encrypt'=>true, 'trustServerCertificate'=>false, 'loginTimeoutSeconds'=>2],
    ]);
    $encryptedRegistry->saveDatabase('synthetic', 'Synthetic', 'synthetic', true, 'SyntheticCatalog');
    $encryptedRegistry->setDefaultDatabase('synthetic');
    $encryptedConnection->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
    unset($encryptedRegistry, $encryptedTransactions, $encryptedConnection); gc_collect_cycles();
    runtimeCompositionFailure(fn () => (new SqliteRuntimeComposer())->compose(runtimeCompositionInput($encrypted, $authority, $key, $active)), 'database_encryption_key_required');
    $encryptedContext = (new SqliteRuntimeComposer())->compose(runtimeCompositionInput($encrypted, $authority, $key, $active, $encryption));
    runtimeCompositionAssert($encryptedContext->databaseRegistry->defaultDatabaseId() === 'synthetic', 'Encrypted registry did not compose with its explicit key.');
    unset($encryptedContext); gc_collect_cycles();

    runtimeCompositionAssert(!str_contains((string)file_get_contents(__DIR__ . '/../app/Storage/StorageRepositoryFactory.php'), 'SqliteRuntimeComposer'),
        'Operational JSON factory was changed to route through SQLite composition.');
    foreach (['api/index.php', 'admin/api.php', 'sqlparser/index.php'] as $entry) {
        runtimeCompositionAssert(!str_contains((string)file_get_contents(dirname(__DIR__) . '/' . $entry), 'SqliteRuntimeComposer'),
            'Production routing was changed by inactive composition.');
    }
    runtimeCompositionAssert(!str_contains((string)file_get_contents(__DIR__ . '/../database/drivers/SQLiteDriver.php'), 'InternalStorage'),
        'Application SQLite driver was coupled to internal storage.');

    echo "SQLite runtime composition and inspection tests passed.\n";
} finally {
    runtimeCompositionRemove($root);
}
