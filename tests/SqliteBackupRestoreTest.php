<?php

require_once __DIR__ . '/../app/InternalStorage/Backup/SqliteBackupManager.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteConnectionFactory.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteMigrationRunner.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteTransactionManager.php';
require_once __DIR__ . '/../app/Runtime/SqliteRuntimeCapability.php';
require_once __DIR__ . '/../app/Security/DatabaseCredentialEncryption.php';
require_once __DIR__ . '/../app/Database/DatabaseRegistry.php';

function sqliteBackupAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function sqliteBackupFailure(callable $operation, ?string $reason = null): SqliteBackupException
{
    try { $operation(); }
    catch (SqliteBackupException $exception) {
        if ($reason !== null) sqliteBackupAssert($exception->reason === $reason, "Unexpected backup failure: {$exception->reason}.");
        return $exception;
    }
    throw new RuntimeException('Expected SQLite backup failure did not occur.');
}

function sqliteBackupRemove(string $path): void
{
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $target = $path . DIRECTORY_SEPARATOR . $entry;
        is_dir($target) && !is_link($target) ? sqliteBackupRemove($target) : @unlink($target);
    }
    @rmdir($path);
}

function sqliteBackupCanonical(mixed $value): mixed
{
    if (!is_array($value)) return $value;
    if (!array_is_list($value)) ksort($value, SORT_STRING);
    foreach ($value as $key => $child) $value[$key] = sqliteBackupCanonical($child);
    return $value;
}

function sqliteBackupRepack(string $source, string $target, string $signingKey, callable $operation, bool $resign): void
{
    $entries = SafeZipArchive::read($source);
    $operation($entries);
    if ($resign) {
        $manifest = json_decode($entries['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
        $contents = json_encode(sqliteBackupCanonical($manifest), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
        $entries['manifest.json'] = $contents;
        $entries['signature.json'] = json_encode([
            'version'=>1, 'algorithm'=>'HMAC-SHA256', 'manifestSha256'=>hash('sha256', $contents),
            'signature'=>hash_hmac('sha256', $contents, $signingKey),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
    }
    SafeZipArchive::create($target, $entries);
}

function sqliteBackupUnsafeZip(string $path, string $name, string $contents, int $mode): void
{
    $crcValue = unpack('Nvalue', hash('crc32b', $contents, true));
    $crc = (int)$crcValue['value'];
    $nameLength = strlen($name);
    $size = strlen($contents);
    $local = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $size, $size, $nameLength, 0)
        . $name . $contents;
    $central = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 0x0314, 20, 0, 0, 0, 0, $crc, $size, $size,
        $nameLength, 0, 0, 0, 0, $mode << 16, 0) . $name;
    $archive = $local . $central
        . pack('VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen($central), strlen($local), 0);
    file_put_contents($path, $archive);
}

$root = sys_get_temp_dir() . '/generic-sqlite-backup-' . bin2hex(random_bytes(8));
$databaseDirectory = $root . '/database';
$archiveDirectory = $root . '/archives';
$restoreDirectory = $root . '/restore';
mkdir($databaseDirectory, 0700, true);
mkdir($archiveDirectory, 0700, true);
mkdir($restoreDirectory, 0700, true);
$previousSigningKey = getenv(BackupSigningKey::ENVIRONMENT_VARIABLE);
$signingKey = random_bytes(32);
putenv(BackupSigningKey::ENVIRONMENT_VARIABLE . '=' . base64_encode($signingKey));

try {
    $sourcePath = $databaseDirectory . '/shadow.sqlite';
    $configuration = new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE'=>'sqlite', 'GENERIC_INTERNAL_DATABASE_PATH'=>$sourcePath,
    ], $root, PHP_OS_FAMILY, []);
    $connection = (new SqliteConnectionFactory($configuration))->createForInitialization();
    $transactions = new SqliteTransactionManager($connection);
    $runner = new SqliteMigrationRunner($connection, $transactions);
    $runner->initialize('initializing');
    $migrationId = str_repeat('a', 32);
    $sourceFingerprint = str_repeat('b', 64);
    $domainFingerprints = [
        'installation'=>str_repeat('1', 64), 'users'=>str_repeat('2', 64),
        'apiKeys'=>str_repeat('3', 64), 'authorization'=>str_repeat('4', 64),
        'admin'=>str_repeat('5', 64), 'databaseRegistry'=>str_repeat('6', 64),
        'databaseAvailability'=>str_repeat('7', 64), 'applicationRuntime'=>str_repeat('8', 64),
    ];
    $encryption = new DatabaseCredentialEncryption(base64_encode(str_repeat('q', 32)));
    $envelope = $encryption->encryptBound([
        'provider'=>'sqlserver', 'driver'=>'ODBC Driver 18 for SQL Server', 'server'=>'127.0.0.1',
        'port'=>'1433', 'authentication'=>'sql', 'username'=>'backup_user', 'password'=>'backup-secret',
        'options'=>['encrypt'=>true, 'trustServerCertificate'=>false, 'loginTimeoutSeconds'=>2],
    ], DatabaseRegistry::serverBinding('primary'));
    $catalog = $encryption->encryptBound(['database'=>'BackupCatalog'], DatabaseRegistry::databaseBinding('reporting'));
    $envelopeJson = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $catalogJson = json_encode($catalog, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $transactions->immediate(function (PDO $pdo) use (
        $migrationId, $sourceFingerprint, $domainFingerprints, $envelopeJson, $catalogJson
    ): void {
        $statement = $pdo->prepare(<<<'SQL'
INSERT INTO storage_imports
(singleton_id, migration_id, source_fingerprint, domain_fingerprints_json, consistency_status, completed_at)
VALUES (1, :migration_id, :source_fingerprint, :domain_fingerprints, 'provisional', '2026-11-03T00:00:00+00:00')
SQL);
        $statement->execute(['migration_id'=>$migrationId, 'source_fingerprint'=>$sourceFingerprint,
            'domain_fingerprints'=>json_encode($domainFingerprints, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        $server = $pdo->prepare("INSERT INTO database_server_profiles VALUES ('primary','Primary',1,:envelope,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
        $server->execute(['envelope'=>$envelopeJson]);
        $database = $pdo->prepare("INSERT INTO logical_databases VALUES ('reporting','Reporting','primary',1,:catalog,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
        $database->execute(['catalog'=>$catalogJson]);
        $pdo->exec("INSERT INTO database_registry_settings VALUES (1,'reporting',1,CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO installation VALUES (1,'" . str_repeat('9', 64) . "',1,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
        $pdo->exec("UPDATE storage_metadata SET state='shadow', generation=11, installation_id='" . str_repeat('9', 64)
            . "', lifecycle_updated_at=CURRENT_TIMESTAMP, updated_at=CURRENT_TIMESTAMP WHERE singleton_id=1");
    });
    $sourceDatabaseId = (string)$connection->query('SELECT database_id FROM storage_metadata WHERE singleton_id=1')->fetchColumn();
    sqliteBackupAssert(is_file($sourcePath . '-wal'), 'Synthetic source did not retain WAL state for backup testing.');

    $jsonAuthority = $root . '/authoritative.json';
    file_put_contents($jsonAuthority, "{\"authoritative\":true}\n");
    $jsonHash = hash_file('sha256', $jsonAuthority);
    $sourceMainHash = hash_file('sha256', $sourcePath);
    $sourceWalHash = hash_file('sha256', $sourcePath . '-wal');

    $manager = new SqliteBackupManager($root, null, null, 'test-version');
    $archive = $archiveDirectory . '/shadow-backup.zip';
    $report = $manager->create($sourcePath, $archive, '20261103T010203Z-abcdef123456');
    sqliteBackupAssert(($report['formatVersion'] ?? null) === 5
        && ($report['storageState'] ?? null) === 'shadow'
        && ($report['activation']['performed'] ?? true) === false,
        'SQLite backup report is incomplete or implies activation.');
    sqliteBackupAssert(hash_equals($sourceMainHash, hash_file('sha256', $sourcePath))
        && hash_equals($sourceWalHash, hash_file('sha256', $sourcePath . '-wal')),
        'Online backup checkpointed or modified the WAL source.');
    sqliteBackupAssert(hash_equals($jsonHash, hash_file('sha256', $jsonAuthority)),
        'SQLite backup modified authoritative JSON.');

    $entries = SafeZipArchive::read($archive);
    $manifest = json_decode($entries['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
    sqliteBackupAssert(array_keys($entries) === ['manifest.json','signature.json','storage/internal.sqlite']
        && substr($entries['storage/internal.sqlite'], 0, 16) === "SQLite format 3\0"
        && ($manifest['security']['encrypted'] ?? true) === false,
        'Format-5 archive structure or confidentiality declaration is invalid.');
    $metadataText = $entries['manifest.json'] . $entries['signature.json'] . json_encode($report);
    foreach (['backup-secret', $envelopeJson, $catalogJson] as $secret) {
        sqliteBackupAssert(!str_contains($metadataText, $secret), 'Backup metadata or report exposed secret material.');
    }

    $verified = $manager->verify($archive);
    sqliteBackupAssert($verified['status'] === 'verified' && $verified['migrationId'] === $migrationId,
        'Valid signed SQLite backup did not verify.');

    $staging = $restoreDirectory . '/staged-shadow';
    $staged = $manager->stageRestore($archive, $staging);
    sqliteBackupAssert($staged['ready'] && is_file($staging . '/internal.sqlite')
        && ($staged['activation']['performed'] ?? true) === false,
        'SQLite restore was not staged safely.');
    $restored = new PDO('sqlite:' . $staging . '/internal.sqlite');
    sqliteBackupAssert((string)$restored->query("SELECT state FROM storage_metadata WHERE singleton_id=1")->fetchColumn() === 'shadow'
        && hash_equals($sourceDatabaseId, (string)$restored->query("SELECT database_id FROM storage_metadata WHERE singleton_id=1")->fetchColumn())
        && (string)$restored->query("SELECT migration_id FROM storage_imports WHERE singleton_id=1")->fetchColumn() === $migrationId
        && hash_equals($envelopeJson, (string)$restored->query("SELECT connection_envelope FROM database_server_profiles WHERE id='primary'")->fetchColumn()),
        'Restore did not preserve shadow or migration/envelope metadata.');
    $restored = null;

    $existingStage = $restoreDirectory . '/existing';
    mkdir($existingStage, 0700);
    file_put_contents($existingStage . '/marker', 'keep');
    sqliteBackupFailure(fn () => $manager->stageRestore($archive, $existingStage), 'restore_destination_exists');
    sqliteBackupAssert(file_get_contents($existingStage . '/marker') === 'keep', 'Existing restore destination was modified.');

    $reader = new PDO('sqlite:' . $sourcePath);
    $reader->exec('BEGIN');
    $reader->query('SELECT * FROM storage_metadata')->fetchAll();
    $readArchive = $archiveDirectory . '/concurrent-read.zip';
    $manager->create($sourcePath, $readArchive, '20261103T010204Z-abcdef123457');
    $reader->exec('ROLLBACK');
    $reader = null;
    sqliteBackupAssert($manager->verify($readArchive)['status'] === 'verified', 'Backup failed during a concurrent read.');

    $ready = $root . '/writer.ready';
    $process = proc_open([PHP_BINARY, __DIR__ . '/SqliteBackupConcurrentWriter.php', $sourcePath, $ready],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    sqliteBackupAssert(is_resource($process), 'Concurrent writer could not be started.');
    $readyDeadline = microtime(true) + 5;
    while (!is_file($ready) && microtime(true) < $readyDeadline) usleep(10000);
    sqliteBackupAssert(is_file($ready), 'Concurrent writer did not become ready.');
    $writeArchive = $archiveDirectory . '/concurrent-write.zip';
    $manager->create($sourcePath, $writeArchive, '20261103T010205Z-abcdef123458');
    foreach ($pipes as $pipe) fclose($pipe);
    $writerExit = proc_close($process);
    sqliteBackupAssert($writerExit === 0 && $manager->verify($writeArchive)['status'] === 'verified',
        'Online backup was inconsistent during concurrent commits.');

    $tamperedSignature = $archiveDirectory . '/tampered-signature.zip';
    sqliteBackupRepack($archive, $tamperedSignature, $signingKey, function (array &$value): void {
        $signature = json_decode($value['signature.json'], true, 512, JSON_THROW_ON_ERROR);
        $signature['signature'] = str_repeat('0', 64);
        $value['signature.json'] = json_encode($signature);
    }, false);
    sqliteBackupFailure(fn () => $manager->verify($tamperedSignature), 'signature_invalid');

    $tamperedPayload = $archiveDirectory . '/tampered-payload.zip';
    sqliteBackupRepack($archive, $tamperedPayload, $signingKey, function (array &$value): void {
        $value['storage/internal.sqlite'][100] = chr(ord($value['storage/internal.sqlite'][100]) ^ 1);
    }, false);
    sqliteBackupFailure(fn () => $manager->verify($tamperedPayload), 'payload_checksum_invalid');

    $modifiedManifest = $archiveDirectory . '/modified-manifest.zip';
    sqliteBackupRepack($archive, $modifiedManifest, $signingKey, function (array &$value): void {
        $manifest = json_decode($value['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
        $manifest['createdAt'] = '2026-11-03T09:00:00+00:00';
        $value['manifest.json'] = json_encode($manifest);
    }, false);
    sqliteBackupFailure(fn () => $manager->verify($modifiedManifest), 'signature_invalid');

    $unsupportedFormat = $archiveDirectory . '/unsupported-format.zip';
    sqliteBackupRepack($archive, $unsupportedFormat, $signingKey, function (array &$value): void {
        $manifest = json_decode($value['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
        $manifest['formatVersion'] = 99;
        $value['manifest.json'] = json_encode($manifest);
    }, true);
    sqliteBackupFailure(fn () => $manager->verify($unsupportedFormat), 'manifest_invalid');

    $corruptPayload = $archiveDirectory . '/corrupt-payload.zip';
    sqliteBackupRepack($archive, $corruptPayload, $signingKey, function (array &$value): void {
        $value['storage/internal.sqlite'] = str_repeat('x', 256);
        $manifest = json_decode($value['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
        $manifest['files'][0]['size'] = 256;
        $manifest['files'][0]['sha256'] = hash('sha256', $value['storage/internal.sqlite']);
        $value['manifest.json'] = json_encode($manifest);
    }, true);
    sqliteBackupFailure(fn () => $manager->verify($corruptPayload), 'sqlite_header_invalid');

    $futurePayload = $archiveDirectory . '/future-schema.sqlite';
    file_put_contents($futurePayload, $entries['storage/internal.sqlite']);
    chmod($futurePayload, 0600);
    $future = new PDO('sqlite:' . $futurePayload, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $futureVersion = InternalSchema::latestVersion() + 1;
    $future->exec("INSERT INTO schema_migrations VALUES ({$futureVersion},'future','" . str_repeat('f', 64) . "',CURRENT_TIMESTAMP)");
    $future = null;
    $futureArchive = $archiveDirectory . '/future-schema.zip';
    sqliteBackupRepack($archive, $futureArchive, $signingKey, function (array &$value) use ($futurePayload): void {
        $value['storage/internal.sqlite'] = file_get_contents($futurePayload);
        $manifest = json_decode($value['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
        $manifest['files'][0]['size'] = strlen($value['storage/internal.sqlite']);
        $manifest['files'][0]['sha256'] = hash('sha256', $value['storage/internal.sqlite']);
        $value['manifest.json'] = json_encode($manifest);
    }, true);
    sqliteBackupFailure(fn () => $manager->verify($futureArchive), 'sqlite_backup_database_invalid');

    $traversalArchive = $archiveDirectory . '/traversal.zip';
    sqliteBackupUnsafeZip($traversalArchive, '../escape', 'x', 0100600);
    sqliteBackupFailure(fn () => $manager->verify($traversalArchive), 'archive_structure_invalid');
    sqliteBackupAssert(!file_exists($root . '/escape'), 'Traversal archive escaped its staging area.');

    $symlinkArchive = $archiveDirectory . '/symlink.zip';
    sqliteBackupUnsafeZip($symlinkArchive, 'linked', 'target', 0120777);
    sqliteBackupFailure(fn () => $manager->verify($symlinkArchive), 'archive_structure_invalid');

    $failedStage = $restoreDirectory . '/failed-stage';
    sqliteBackupFailure(fn () => $manager->stageRestore($corruptPayload, $failedStage), 'sqlite_header_invalid');
    sqliteBackupAssert(!file_exists($failedStage)
        && (glob($restoreDirectory . '/.failed-stage.tmp.*') ?: []) === [],
        'Failed restore left staged or temporary resources.');

    $capability = (new SqliteRuntimeCapability())->report(new InternalStorageConfiguration([], $root, PHP_OS_FAMILY, []));
    sqliteBackupAssert($capability['activeBackend'] === 'json' && $capability['sqliteActivationImplemented'] === false,
        'Backup or restore activated SQLite.');
    sqliteBackupAssert(hash_equals($jsonHash, hash_file('sha256', $jsonAuthority)),
        'Backup/restore testing changed authoritative JSON.');

    echo "SQLite backup and staging-only restore tests passed.\n";
} finally {
    $previousSigningKey === false
        ? putenv(BackupSigningKey::ENVIRONMENT_VARIABLE)
        : putenv(BackupSigningKey::ENVIRONMENT_VARIABLE . '=' . $previousSigningKey);
    unset($connection);
    sqliteBackupRemove($root);
}
