<?php

require_once __DIR__ . '/../core/JsonFileStore.php';
require_once __DIR__ . '/../app/Configuration/RuntimeConfiguration.php';
require_once __DIR__ . '/../app/Security/DatabaseCredentialEncryption.php';
require_once __DIR__ . '/../app/Database/DatabaseRegistry.php';
require_once __DIR__ . '/../app/InternalStorage/Migration/JsonToSqliteMigrator.php';
require_once __DIR__ . '/../app/InternalStorage/Migration/SqliteShadowVerifier.php';
require_once __DIR__ . '/../app/Runtime/SqliteRuntimeCapability.php';
require_once __DIR__ . '/../app/Storage/StorageRepositoryFactory.php';

function sqliteMigrationAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function sqliteMigrationRemove(string $path): void
{
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $target = $path . DIRECTORY_SEPARATOR . $entry;
        is_dir($target) ? sqliteMigrationRemove($target) : @unlink($target);
    }
    @rmdir($path);
}

function sqliteMigrationFailure(callable $operation, ?string $reason = null): MigrationException
{
    try {
        $operation();
    } catch (MigrationException $exception) {
        if ($reason !== null) sqliteMigrationAssert($exception->reason === $reason, "Unexpected migration failure: {$exception->reason}.");
        return $exception;
    }
    throw new RuntimeException('Expected migration failure did not occur.');
}

/** @return list<string> */
function sqliteMigrationSidecars(string $path): array
{
    $result = [];
    foreach ([$path, $path . '-wal', $path . '-shm'] as $candidate) if (is_file($candidate)) $result[] = basename($candidate);
    return $result;
}

$root = sys_get_temp_dir() . '/generic-json-sqlite-migration-' . bin2hex(random_bytes(8));
$sourceRoot = $root . '/source';
$destinationRoot = $root . '/destination';
mkdir($sourceRoot, 0700, true);
mkdir($destinationRoot, 0700, true);

try {
    $encryption = new DatabaseCredentialEncryption(base64_encode(str_repeat('m', 32)));
    $passwordHash = password_hash('synthetic-user-password', PASSWORD_DEFAULT);
    $apiKeyHash = password_hash('synthetic-api-key', PASSWORD_DEFAULT);
    $connectionEnvelope = $encryption->encryptBound([
        'provider'=>'sqlserver', 'driver'=>'ODBC Driver 18 for SQL Server', 'server'=>'127.0.0.1',
        'port'=>'1433', 'authentication'=>'sql', 'username'=>'synthetic_user',
        'password'=>'synthetic-database-password',
        'options'=>['encrypt'=>true, 'trustServerCertificate'=>false, 'loginTimeoutSeconds'=>2],
    ], DatabaseRegistry::serverBinding('primary'));
    $catalogEnvelope = $encryption->encryptBound(
        ['database'=>'SyntheticCatalog'], DatabaseRegistry::databaseBinding('reporting')
    );

    $documents = [
        'installation'=>['version'=>1, 'installationId'=>str_repeat('a', 64), 'initialized'=>true],
        'users'=>['version'=>4, 'users'=>[
            ['id'=>str_repeat('b', 32), 'username'=>'Migration.Admin', 'passwordHash'=>$passwordHash,
                'enabled'=>true, 'backendRole'=>'system-administrator', 'frontendAccess'=>true,
                'frontendRole'=>'application-administrator', 'createdAt'=>'2026-01-01T00:00:00+00:00',
                'authVersion'=>7, 'name'=>'Migration Admin', 'mobile'=>'+15551230000', 'email'=>null],
            ['id'=>str_repeat('c', 32), 'username'=>'Optional.Shape', 'passwordHash'=>password_hash('optional-shape', PASSWORD_DEFAULT),
                'enabled'=>true, 'backendRole'=>'read-only', 'frontendAccess'=>false, 'frontendRole'=>null,
                'createdAt'=>'2026-01-02T00:00:00+00:00', 'authVersion'=>1],
        ]],
        'apiKeys'=>['version'=>3, 'keys'=>[
            ['id'=>str_repeat('d', 16), 'name'=>'Synthetic key', 'ownerUserId'=>str_repeat('b', 32),
                'roles'=>['read-only'], 'secretHash'=>$apiKeyHash, 'fingerprint'=>str_repeat('e', 12),
                'enabled'=>true, 'revokedAt'=>null, 'createdAt'=>'2026-01-03T00:00:00+00:00',
                'lastUsedAt'=>'2026-01-04T00:00:00+00:00'],
        ]],
        'authorization'=>RuntimeConfiguration::authorizationDefaults(),
        'admin'=>RuntimeConfiguration::adminDefaults(),
        'databaseRegistry'=>['version'=>DatabaseRegistry::VERSION, 'defaultDatabase'=>'reporting',
            'servers'=>['primary'=>['name'=>'Primary', 'enabled'=>true, 'connection'=>$connectionEnvelope]],
            'databases'=>['reporting'=>['name'=>'Reporting', 'server'=>'primary', 'enabled'=>true, 'catalog'=>$catalogEnvelope]]],
        'databaseAvailability'=>['version'=>2, 'databases'=>[
            'reporting'=>['available'=>true, 'updatedAt'=>'2026-01-05T00:00:00+00:00'],
        ]],
        'applicationRuntime'=>['version'=>1, 'generation'=>9, 'services'=>[
            'api'=>['enabled'=>true, 'updatedAt'=>'2026-01-06T00:00:00+00:00', 'reloadedAt'=>null],
            'sqlParser'=>['enabled'=>false, 'updatedAt'=>'2026-01-07T00:00:00+00:00', 'reloadedAt'=>'2026-01-07T00:00:00+00:00'],
        ]],
    ];
    $paths = [];
    foreach (MigrationSourceSet::DOMAINS as $domain) {
        $path = $sourceRoot . '/' . $domain . '.json';
        JsonFileStore::save($path, $documents[$domain]);
        $paths[$domain] = $path;
    }
    $sources = new MigrationSourceSet($paths);
    $sourceHashes = array_map('hash_file', array_fill(0, count($paths), 'sha256'), array_values($paths));

    $destination = $destinationRoot . '/shadow.sqlite';
    $report = (new JsonToSqliteMigrator($sources, $destination, $encryption))->migrate();
    sqliteMigrationAssert(is_file($destination) && ($report['import']['state'] ?? null) === 'shadow'
        && ($report['sourceConsistency']['status'] ?? null) === 'provisional'
        && ($report['activation']['eligible'] ?? true) === false,
        'A valid migration did not produce a provisional inactive shadow.');
    sqliteMigrationAssert(count($report['domainEquivalence']) === 8
        && count(array_filter($report['domainEquivalence'], fn ($value): bool => $value === 'equal')) === 8,
        'Not all eight domains were canonically equivalent.');
    sqliteMigrationAssert($sourceHashes === array_map('hash_file', array_fill(0, count($paths), 'sha256'), array_values($paths)),
        'Migration modified authoritative JSON source bytes.');

    $configuration = new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE'=>'sqlite', 'GENERIC_INTERNAL_DATABASE_PATH'=>$destination,
    ], $root, PHP_OS_FAMILY, []);
    $connection = (new SqliteConnectionFactory($configuration))->openExistingReadOnly();
    sqliteMigrationAssert((string)$connection->query("SELECT state FROM storage_metadata WHERE singleton_id=1")->fetchColumn() === 'shadow',
        'Migrated database was not marked as shadow state.');
    $identity = $connection->query(
        'SELECT database_id, installation_id FROM storage_metadata WHERE singleton_id=1'
    )->fetch();
    sqliteMigrationAssert(is_array($identity)
        && preg_match('/^[a-f0-9]{64}$/D', (string)$identity['database_id']) === 1
        && hash_equals($documents['installation']['installationId'], (string)$identity['installation_id']),
        'Shadow migration did not preserve installation identity or initialize database identity.');
    sqliteMigrationAssert(hash_equals($passwordHash, (string)$connection->query("SELECT password_hash FROM users WHERE id='" . str_repeat('b', 32) . "'")->fetchColumn())
        && hash_equals($apiKeyHash, (string)$connection->query("SELECT secret_hash FROM api_keys WHERE id='" . str_repeat('d', 16) . "'")->fetchColumn()),
        'Authentication or API-key hashes were changed during import.');
    sqliteMigrationAssert(
        json_decode((string)$connection->query("SELECT connection_envelope FROM database_server_profiles WHERE id='primary'")->fetchColumn(), true) === $connectionEnvelope
        && json_decode((string)$connection->query("SELECT catalog_envelope FROM logical_databases WHERE id='reporting'")->fetchColumn(), true) === $catalogEnvelope,
        'Encrypted registry envelopes were changed during import.');
    $connection = null;

    $databaseHash = hash_file('sha256', $destination);
    $sidecars = sqliteMigrationSidecars($destination);
    $shadowReport = (new SqliteShadowVerifier($sources, $destination, $encryption))->verify();
    sqliteMigrationAssert(($shadowReport['verification']['readOnly'] ?? false) === true
        && count($shadowReport['domainEquivalence']) === 8,
        'Read-only shadow verification failed.');
    sqliteMigrationAssert(hash_equals($databaseHash, hash_file('sha256', $destination))
        && $sidecars === sqliteMigrationSidecars($destination),
        'Shadow verification modified the database or created sidecar files.');

    $encodedReport = json_encode([$report, $shadowReport], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    foreach ([$passwordHash, $apiKeyHash, 'synthetic-database-password', json_encode($connectionEnvelope)] as $secret) {
        sqliteMigrationAssert(!str_contains($encodedReport, (string)$secret), 'Migration report exposed secret material.');
    }

    $conflict = $destinationRoot . '/existing.sqlite';
    file_put_contents($conflict, 'pre-existing-destination');
    sqliteMigrationFailure(fn () => (new JsonToSqliteMigrator($sources, $conflict, $encryption))->migrate());
    sqliteMigrationAssert(file_get_contents($conflict) === 'pre-existing-destination', 'Destination conflict altered a pre-existing file.');

    $interrupted = $destinationRoot . '/interrupted.sqlite';
    sqliteMigrationFailure(
        fn () => (new JsonToSqliteMigrator($sources, $interrupted, $encryption))->migrate(
            null, static fn () => throw new RuntimeException('synthetic import interruption')
        ),
        'migration_failed'
    );
    sqliteMigrationAssert(!is_file($interrupted) && !is_file($interrupted . '-wal') && !is_file($interrupted . '-shm'),
        'Interrupted import left a partial destination.');

    $constraintFailure = $destinationRoot . '/constraint-failure.sqlite';
    sqliteMigrationFailure(
        fn () => (new JsonToSqliteMigrator($sources, $constraintFailure, $encryption))->migrate(
            null,
            static fn (PDO $pdo) => $pdo->exec(
                "INSERT INTO installation (singleton_id, installation_id, initialized, created_at, updated_at) VALUES (2, 'invalid', 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
            )
        ),
        'migration_failed'
    );
    sqliteMigrationAssert(!is_file($constraintFailure), 'SQLite constraint failure left a partial destination.');

    $changed = $destinationRoot . '/changed.sqlite';
    sqliteMigrationFailure(
        fn () => (new JsonToSqliteMigrator($sources, $changed, $encryption))->migrate(function () use ($paths, $documents): void {
            $mutated = $documents['applicationRuntime'];
            $mutated['generation']++;
            JsonFileStore::save($paths['applicationRuntime'], $mutated);
        }),
        'source_changed'
    );
    sqliteMigrationAssert(!is_file($changed), 'A stale migration destination was retained.');
    JsonFileStore::save($paths['applicationRuntime'], $documents['applicationRuntime']);

    $invalidDestination = $destinationRoot . '/invalid-source.sqlite';
    file_put_contents($paths['users'], '{invalid-json');
    sqliteMigrationFailure(fn () => (new JsonToSqliteMigrator($sources, $invalidDestination, $encryption))->migrate(), 'source_json_invalid');
    sqliteMigrationAssert(!is_file($invalidDestination), 'Invalid JSON created a destination.');
    JsonFileStore::save($paths['users'], $documents['users']);

    $unsupported = $documents['users'];
    $unsupported['version'] = 99;
    JsonFileStore::save($paths['users'], $unsupported);
    sqliteMigrationFailure(fn () => (new JsonToSqliteMigrator($sources, $invalidDestination, $encryption))->migrate(), 'source_validation_failed');
    JsonFileStore::save($paths['users'], $documents['users']);

    $duplicates = $documents['users'];
    $duplicates['users'][1]['id'] = $duplicates['users'][0]['id'];
    JsonFileStore::save($paths['users'], $duplicates);
    sqliteMigrationFailure(fn () => (new JsonToSqliteMigrator($sources, $invalidDestination, $encryption))->migrate(), 'source_validation_failed');
    JsonFileStore::save($paths['users'], $documents['users']);

    $brokenKeys = $documents['apiKeys'];
    $brokenKeys['keys'][0]['ownerUserId'] = str_repeat('f', 32);
    JsonFileStore::save($paths['apiKeys'], $brokenKeys);
    sqliteMigrationFailure(fn () => (new JsonToSqliteMigrator($sources, $invalidDestination, $encryption))->migrate(), 'source_validation_failed');
    JsonFileStore::save($paths['apiKeys'], $documents['apiKeys']);

    $unsafeAuthorization = $documents['authorization'];
    $unsafeAuthorization['publicRoles'] = ['system-administrator'];
    JsonFileStore::save($paths['authorization'], $unsafeAuthorization);
    sqliteMigrationFailure(fn () => (new JsonToSqliteMigrator($sources, $invalidDestination, $encryption))->migrate(), 'source_validation_failed');
    JsonFileStore::save($paths['authorization'], $documents['authorization']);

    $invalidDefault = $documents['databaseRegistry'];
    $invalidDefault['defaultDatabase'] = 'missing';
    JsonFileStore::save($paths['databaseRegistry'], $invalidDefault);
    sqliteMigrationFailure(fn () => (new JsonToSqliteMigrator($sources, $invalidDestination, $encryption))->migrate(), 'source_validation_failed');
    JsonFileStore::save($paths['databaseRegistry'], $documents['databaseRegistry']);

    $brokenRegistry = $documents['databaseRegistry'];
    $brokenRegistry['servers']['primary']['connection']['tag'] = 'invalid';
    JsonFileStore::save($paths['databaseRegistry'], $brokenRegistry);
    sqliteMigrationFailure(fn () => (new JsonToSqliteMigrator($sources, $invalidDestination, $encryption))->migrate(), 'source_validation_failed');
    JsonFileStore::save($paths['databaseRegistry'], $documents['databaseRegistry']);

    $missingPath = $paths['admin'];
    @unlink($missingPath);
    sqliteMigrationFailure(fn () => (new JsonToSqliteMigrator($sources, $invalidDestination, $encryption))->migrate(), 'source_missing');
    JsonFileStore::save($missingPath, $documents['admin']);

    if (PHP_OS_FAMILY !== 'Windows') {
        $linkedPath = $paths['admin'];$ownedPath = $linkedPath . '.owned';rename($linkedPath, $ownedPath);symlink($ownedPath, $linkedPath);
        sqliteMigrationFailure(fn () => (new JsonSnapshotCapture())->capture($sources), 'source_path_unsafe');
        unlink($linkedPath);rename($ownedPath, $linkedPath);
        $lockTarget = $sourceRoot . '/lock-target';file_put_contents($lockTarget, 'owned');
        @unlink($paths['admin'] . '.io.lock');
        symlink($lockTarget, $paths['admin'] . '.io.lock');
        sqliteMigrationFailure(fn () => (new JsonSnapshotCapture())->capture($sources), 'source_path_unsafe');
        unlink($paths['admin'] . '.io.lock');unlink($lockTarget);
    }

    $mismatch = $destinationRoot . '/mismatch.sqlite';
    (new JsonToSqliteMigrator($sources, $mismatch, $encryption))->migrate();
    $mismatchConfiguration = new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE'=>'sqlite', 'GENERIC_INTERNAL_DATABASE_PATH'=>$mismatch,
    ], $root, PHP_OS_FAMILY, []);
    $mismatchConnection = (new SqliteConnectionFactory($mismatchConfiguration))->openExisting();
    $mismatchConnection->exec('UPDATE admin_configuration SET admin_port=admin_port+1 WHERE singleton_id=1');
    $mismatchConnection->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    $mismatchConnection = null;
    sqliteMigrationFailure(
        fn () => (new SqliteShadowVerifier($sources, $mismatch, $encryption))->verify(),
        'verification_mismatch_admin'
    );

    $corrupt = $destinationRoot . '/corrupt.sqlite';
    file_put_contents($corrupt, 'not sqlite');
    chmod($corrupt, 0600);
    $corruptHash = hash_file('sha256', $corrupt);
    sqliteMigrationFailure(fn () => (new SqliteShadowVerifier($sources, $corrupt, $encryption))->verify(), 'shadow_verification_failed');
    sqliteMigrationAssert(hash_equals($corruptHash, hash_file('sha256', $corrupt)), 'Corrupt shadow verification modified its destination.');

    $capability = (new SqliteRuntimeCapability())->report(new InternalStorageConfiguration([], $root, PHP_OS_FAMILY, []));
    sqliteMigrationAssert($capability['activeBackend'] === 'json' && $capability['sqliteActivationImplemented'] === false,
        'Migration changed SQLite activation state.');
    sqliteMigrationFailure(function () use ($configuration): void {
        try { (new StorageRepositoryFactory($configuration))->users(); }
        catch (LogicException $exception) { throw new MigrationException('factory_inactive', $exception); }
    }, 'factory_inactive');

    $migrationSource = implode("\n", array_map(
        static fn (string $path): string => (string)file_get_contents($path),
        glob(__DIR__ . '/../app/InternalStorage/Migration/*.php') ?: []
    ));
    sqliteMigrationAssert(!str_contains($migrationSource, 'SQLiteDriver')
        && !str_contains($migrationSource, 'DriverFactory'),
        'Internal SQLite migration was coupled to the application database-driver architecture.');

    echo "SQLite JSON migration and shadow verification tests passed.\n";
} finally {
    sqliteMigrationRemove($root);
}
