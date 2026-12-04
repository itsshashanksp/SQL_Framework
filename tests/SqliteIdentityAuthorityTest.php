<?php

require_once __DIR__ . '/../app/Configuration/InternalStorageConfiguration.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteConnectionFactory.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteTransactionManager.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteMigrationRunner.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteSchemaValidator.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteStorageMetadata.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteLifecycleManager.php';
require_once __DIR__ . '/../app/InternalStorage/Authority/AuthorityRecordValidator.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteInstallationRepository.php';
require_once __DIR__ . '/../app/Runtime/SqliteRuntimeCapability.php';

function identityAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function identityFailure(callable $operation, string $reason): void
{
    try { $operation(); }
    catch (InternalStorageException $exception) {
        identityAssert($exception->reason() === $reason,
            "Expected {$reason}; received {$exception->reason()}.");
        return;
    }
    throw new RuntimeException("Expected internal storage failure {$reason}.");
}

function identityRemove(string $path): void
{
    if (!is_dir($path)) return;
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    @rmdir($path);
}

function authorityValues(SqliteStorageMetadata $metadata, string $authorityId, int $minimum): array
{
    return [
        'formatVersion'=>AuthorityRecord::FORMAT_VERSION,
        'authorityId'=>$authorityId,
        'databaseId'=>$metadata->databaseId,
        'installationId'=>$metadata->installationId,
        'schemaVersion'=>$metadata->schemaVersion,
        'minimumStorageGeneration'=>$minimum,
        'state'=>'active',
        'activatedAt'=>$metadata->activatedAt,
        'previousAuthorityId'=>null,
        'algorithm'=>AuthorityRecord::ALGORITHM,
    ];
}

function signedAuthority(array $values, string $key): string
{
    $values['signature'] = hash_hmac('sha256', AuthorityRecord::canonicalJson($values), $key);
    return json_encode($values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
}

$root = sys_get_temp_dir() . '/generic-sqlite-identity-' . bin2hex(random_bytes(8));
mkdir($root, 0700, true);
$path = $root . '/identity.sqlite';
$configurationFor = static fn (string $target): InternalStorageConfiguration => new InternalStorageConfiguration([
    'GENERIC_INTERNAL_STORAGE'=>'sqlite', 'GENERIC_INTERNAL_DATABASE_PATH'=>$target,
], $root, PHP_OS_FAMILY, []);

try {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('PDO SQLite is required for Phase 3.7B-2 verification.');
    }
    $connection = (new SqliteConnectionFactory($configurationFor($path)))->createForInitialization();
    $transactions = new SqliteTransactionManager($connection, new ExclusiveSetupWriterAdmission($root), 'setup');
    $runner = new SqliteMigrationRunner($connection, $transactions);
    $runner->initialize('initializing');
    $metadata = SqliteStorageMetadata::load($connection);
    identityAssert($metadata->schemaVersion === InternalSchema::latestVersion() && $metadata->generation === 0
        && preg_match('/^[a-f0-9]{64}$/D', $metadata->databaseId) === 1
        && $metadata->databaseId !== str_repeat('0', 64),
        'Database identity or deterministic generation initialization is invalid.');
    $databaseId = $metadata->databaseId;
    $connection = null;
    $connection = (new SqliteConnectionFactory($configurationFor($path)))->openExisting();
    $transactions = new SqliteTransactionManager($connection, new ExclusiveSetupWriterAdmission($root), 'setup');
    identityAssert(hash_equals($databaseId, SqliteStorageMetadata::load($connection)->databaseId),
        'Database identity did not persist across reopen.');
    identityFailure(fn () => SqliteStorageMetadata::load($connection, str_repeat('f', 64)), 'database_identity_mismatch');

    $connection->exec('BEGIN');
    $connection->exec('DELETE FROM storage_metadata');
    identityFailure(fn () => SqliteStorageMetadata::load($connection), 'storage_identity_missing_or_duplicated');
    $connection->exec('ROLLBACK');
    $connection->exec('BEGIN');
    $connection->exec('ALTER TABLE storage_metadata RENAME TO storage_metadata_original');
    $connection->exec('CREATE TABLE storage_metadata AS SELECT * FROM storage_metadata_original');
    $connection->exec('INSERT INTO storage_metadata SELECT * FROM storage_metadata_original');
    identityFailure(fn () => SqliteStorageMetadata::load($connection), 'storage_identity_missing_or_duplicated');
    $connection->exec('ROLLBACK');
    $connection->exec('PRAGMA ignore_check_constraints = ON');
    $connection->exec("UPDATE storage_metadata SET database_id='malformed'");
    identityFailure(fn () => SqliteStorageMetadata::load($connection), 'database_identity_invalid');
    $connection->exec("UPDATE storage_metadata SET database_id='" . $databaseId . "'");
    $connection->exec('PRAGMA ignore_check_constraints = OFF');

    $connection->exec('CREATE TABLE generation_probe (singleton_id INTEGER PRIMARY KEY, value INTEGER NOT NULL)');
    $connection->exec('INSERT INTO generation_probe VALUES (1, 0)');
    $generation = static fn (): int => (int)$connection->query('SELECT generation FROM storage_metadata')->fetchColumn();
    $before = $generation();
    $transactions->transaction(static fn (PDO $pdo) => $pdo->query('SELECT value FROM generation_probe')->fetchColumn());
    $transactions->immediate(static fn (PDO $pdo) => null);
    identityAssert($generation() === $before, 'Read-only or no-op transaction advanced generation.');
    $transactions->write(static fn (PDO $pdo) => $pdo->exec('UPDATE generation_probe SET value=value+1'));
    identityAssert($generation() === $before + 1, 'Single successful write did not advance generation once.');
    $before = $generation();
    $transactions->admitted('setup', function (PDO $pdo) use ($transactions): void {
        $transactions->write(static fn (PDO $inner) => $inner->exec('UPDATE generation_probe SET value=value+1'));
        $transactions->write(static fn (PDO $inner) => $inner->exec('UPDATE generation_probe SET value=value+1'));
    });
    identityAssert($generation() === $before + 1, 'Multiple nested writes advanced generation more than once.');

    foreach (['outer', 'nested', 'failed'] as $case) {
        $before = $generation();
        $valueBefore = (int)$connection->query('SELECT value FROM generation_probe')->fetchColumn();
        try {
            if ($case === 'nested') {
                $transactions->admitted('setup', function (PDO $pdo) use ($transactions): void {
                    try {
                        $transactions->write(static function (PDO $inner): void {
                            $inner->exec('UPDATE generation_probe SET value=value+1');
                            throw new DomainException('nested failure');
                        });
                    } catch (DomainException) {}
                });
            } else {
                $transactions->write(static function (PDO $pdo) use ($case): void {
                    $pdo->exec('UPDATE generation_probe SET value=value+1');
                    throw new DomainException($case . ' failure');
                });
            }
        } catch (DomainException) {}
        identityAssert($generation() === $before
            && (int)$connection->query('SELECT value FROM generation_probe')->fetchColumn() === $valueBefore,
            ucfirst($case) . ' rollback advanced generation or retained data.');
    }

    $before = $generation();
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/SqliteGenerationConcurrentWriter.php')
        . ' ' . escapeshellarg($path) . ' 12';
    $processes = [proc_open($command, [1=>['pipe','w'], 2=>['pipe','w']], $pipesOne),
        proc_open($command, [1=>['pipe','w'], 2=>['pipe','w']], $pipesTwo)];
    foreach ([[$processes[0], $pipesOne], [$processes[1], $pipesTwo]] as [$process, $pipes]) {
        identityAssert(is_resource($process), 'Concurrent writer could not start.');
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        identityAssert(proc_close($process) === 0, 'Concurrent writer failed: ' . $output);
    }
    identityAssert($generation() === $before + 24, 'Concurrent committed writes lost or duplicated generations.');

    $connection->exec('UPDATE storage_metadata SET generation=' . PHP_INT_MAX);
    $probeBefore = (int)$connection->query('SELECT value FROM generation_probe')->fetchColumn();
    identityFailure(fn () => $transactions->write(static fn (PDO $pdo) => $pdo->exec('UPDATE generation_probe SET value=value+1')),
        'storage_generation_overflow');
    identityAssert($generation() === PHP_INT_MAX
        && (int)$connection->query('SELECT value FROM generation_probe')->fetchColumn() === $probeBefore,
        'Generation overflow did not roll back atomically.');
    $connection->exec('UPDATE storage_metadata SET generation=100');

    $installationId = str_repeat('a', 64);
    (new SqliteInstallationRepository($connection, $transactions))->save([
        'version'=>1, 'installationId'=>$installationId, 'initialized'=>true,
    ]);
    $lifecycle = new SqliteLifecycleManager($connection, $transactions);
    $ready = $lifecycle->transition('initializing', 'cutover_ready');
    identityAssert($ready->state === 'cutover_ready', 'Valid cutover-ready transition failed.');
    identityFailure(fn () => $lifecycle->transition('cutover_ready', 'shadow'), 'storage_lifecycle_transition_invalid');
    identityFailure(fn () => $ready->requireOperational(), 'initialization_incomplete');
    $authorityId = str_repeat('b', 32);
    $active = $lifecycle->transition('cutover_ready', 'active', [
        'authorityId'=>$authorityId, 'installationId'=>$installationId, 'generation'=>$ready->generation,
    ]);
    identityAssert($active->state === 'active' && $active->generation === $ready->generation + 1,
        'Active lifecycle transition did not advance generation once.');
    $active->requireOperational();
    (new SqliteSchemaValidator($connection, new SqliteMigrationRunner($connection, $transactions)))->validate('active');

    $key = random_bytes(32);
    $recordPath = $root . '/authority.json';
    $values = authorityValues($active, $authorityId, $active->generation);
    file_put_contents($recordPath, signedAuthority($values, $key), LOCK_EX);
    chmod($recordPath, 0600);
    $validator = new AuthorityRecordValidator();
    $validator->validateFile($recordPath, $key, $active, $installationId, $authorityId, InternalSchema::latestVersion());

    $tampered = json_decode(file_get_contents($recordPath), true, 32, JSON_THROW_ON_ERROR);
    $tampered['minimumStorageGeneration']--;
    file_put_contents($recordPath, json_encode($tampered, JSON_THROW_ON_ERROR));
    identityFailure(fn () => $validator->validateFile($recordPath, $key, $active, $installationId, $authorityId, InternalSchema::latestVersion()),
        'authority_authentication_failed');
    $cases = [
        ['databaseId'=>str_repeat('c', 64), 'reason'=>'database_identity_mismatch'],
        ['installationId'=>str_repeat('d', 64), 'reason'=>'installation_identity_mismatch'],
        ['minimumStorageGeneration'=>$active->generation + 1, 'reason'=>'storage_generation_stale'],
        ['minimumStorageGeneration'=>max(0, $active->activationGeneration - 1), 'reason'=>'authority_generation_policy_stale'],
    ];
    foreach ($cases as $case) {
        $candidate = $values;
        $reason = $case['reason']; unset($case['reason']);
        foreach ($case as $field => $value) $candidate[$field] = $value;
        file_put_contents($recordPath, signedAuthority($candidate, $key));
        identityFailure(fn () => $validator->validateFile($recordPath, $key, $active, $installationId, $authorityId, InternalSchema::latestVersion()), $reason);
    }
    file_put_contents($recordPath, signedAuthority($values, $key));
    identityFailure(fn () => $validator->validateFile($recordPath, '', $active, $installationId, $authorityId, InternalSchema::latestVersion()), 'authority_key_invalid');
    identityFailure(fn () => $validator->validateFile($recordPath, $key, $active, $installationId, str_repeat('e', 32), 6), 'authority_identity_mismatch');
    $unsupported = $values; $unsupported['formatVersion'] = 2;
    file_put_contents($recordPath, signedAuthority($unsupported, $key));
    identityFailure(fn () => AuthorityRecord::parse(file_get_contents($recordPath)), 'authority_record_version_unsupported');
    $unsupported = $values; $unsupported['algorithm'] = 'HMAC-SHA512';
    file_put_contents($recordPath, signedAuthority($unsupported, $key));
    identityFailure(fn () => AuthorityRecord::parse(file_get_contents($recordPath)), 'authority_algorithm_unsupported');
    $unsupported = $values; $unsupported['state'] = 'shadow';
    file_put_contents($recordPath, signedAuthority($unsupported, $key));
    identityFailure(fn () => AuthorityRecord::parse(file_get_contents($recordPath)), 'authority_record_invalid');
    $duplicate = signedAuthority($values, $key);
    $duplicate = preg_replace('/"authorityId"\s*:/', '"authorityId":"' . $authorityId . '","authorityId":', $duplicate, 1);
    identityFailure(fn () => AuthorityRecord::parse((string)$duplicate), 'authority_record_ambiguous');
    file_put_contents($recordPath, signedAuthority($values + ['unexpected'=>true], $key));
    identityFailure(fn () => AuthorityRecord::parse(file_get_contents($recordPath)), 'authority_record_fields_invalid');
    file_put_contents($recordPath, '{malformed');
    identityFailure(fn () => AuthorityRecord::parse(file_get_contents($recordPath)), 'authority_record_malformed');
    file_put_contents($recordPath, str_repeat('x', AuthorityFileReader::MAXIMUM_BYTES + 1));
    identityFailure(fn () => (new AuthorityFileReader())->read($recordPath), 'authority_record_size_invalid');
    file_put_contents($recordPath, signedAuthority($values, $key)); chmod($recordPath, 0600);
    if (PHP_OS_FAMILY !== 'Windows') {
        chmod($recordPath, 0644);
        identityFailure(fn () => (new AuthorityFileReader())->read($recordPath), 'authority_permissions_unsafe');
        chmod($recordPath, 0600);
    }
    $link = $root . '/authority-link.json';
    if (@symlink($recordPath, $link)) {
        identityFailure(fn () => (new AuthorityFileReader())->read($link), 'authority_path_unsafe');
    }

    $shadowPath = $root . '/legacy-shadow.sqlite';
    $shadow = (new SqliteConnectionFactory($configurationFor($shadowPath)))->createForInitialization();
    $shadowTransactions = new SqliteTransactionManager($shadow, new ExclusiveSetupWriterAdmission($root), 'migration');
    $definitions = array_slice(InternalSchema::migrations(), 0, 5);
    (new SqliteMigrationRunner($shadow, $shadowTransactions, $definitions))->initialize('initializing');
    $shadow->exec("INSERT INTO installation VALUES (1,'" . str_repeat('f', 64) . "',1,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
    $legacyMigrationId = str_repeat('1', 32);
    $legacySourceFingerprint = str_repeat('2', 64);
    $legacyFingerprints = json_encode(array_fill_keys([
        'installation', 'users', 'apiKeys', 'authorization', 'admin',
        'databaseRegistry', 'databaseAvailability', 'applicationRuntime',
    ], str_repeat('3', 64)), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $legacyImport = $shadow->prepare(<<<'SQL'
INSERT INTO storage_imports
(singleton_id, migration_id, source_fingerprint, domain_fingerprints_json, consistency_status, completed_at)
VALUES (1, :migration_id, :source_fingerprint, :fingerprints, 'provisional', '2026-11-10T00:00:00+00:00')
SQL);
    $legacyImport->execute(['migration_id'=>$legacyMigrationId,
        'source_fingerprint'=>$legacySourceFingerprint, 'fingerprints'=>$legacyFingerprints]);
    $shadow->exec("UPDATE storage_metadata SET state='shadow',generation=7");
    $fullRunner = new SqliteMigrationRunner($shadow, $shadowTransactions);
    $fullRunner->applyPending();
    $upgraded = SqliteStorageMetadata::load($shadow);
    identityAssert($upgraded->state === 'shadow' && $upgraded->generation === 7
        && $upgraded->installationId === str_repeat('f', 64)
        && preg_match('/^[a-f0-9]{64}$/D', $upgraded->databaseId) === 1,
        'Explicit v5 shadow upgrade did not preserve lifecycle, generation, or installation identity.');
    $preservedImport = $shadow->query('SELECT * FROM storage_imports WHERE singleton_id=1')->fetch();
    identityAssert(is_array($preservedImport)
        && hash_equals($legacyMigrationId, (string)$preservedImport['migration_id'])
        && hash_equals($legacySourceFingerprint, (string)$preservedImport['source_fingerprint'])
        && hash_equals($legacyFingerprints, (string)$preservedImport['domain_fingerprints_json'])
        && $preservedImport['consistency_status'] === 'provisional',
        'Schema-v6 upgrade changed shadow migration identity, fingerprints, or classification.');
    identityFailure(fn () => $upgraded->requireOperational(), 'storage_not_operational');
    (new SqliteSchemaValidator($shadow, $fullRunner))->validate('shadow');

    $capability = (new SqliteRuntimeCapability())->report(new InternalStorageConfiguration([], $root, PHP_OS_FAMILY, []));
    identityAssert($capability['activeBackend'] === 'json' && $capability['sqliteActivationImplemented'] === false,
        'Phase 3.7B-2 changed storage authority or enabled SQLite activation.');
    foreach (['database/drivers/DatabaseDriverInterface.php', 'database/drivers/SQLiteDriver.php'] as $driver) {
        identityAssert(!str_contains((string)file_get_contents(dirname(__DIR__) . '/' . $driver), 'InternalStorage'),
            'Application database-driver architecture was coupled to internal SQLite storage.');
    }

    echo "SQLite identity, generation, lifecycle, and authority tests passed.\n";
} finally {
    unset($shadow, $connection);
    identityRemove($root);
}
