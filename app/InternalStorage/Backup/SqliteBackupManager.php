<?php

require_once __DIR__ . '/SqliteBackupException.php';
require_once __DIR__ . '/SqliteOnlineBackup.php';
require_once __DIR__ . '/../SqliteConnectionFactory.php';
require_once __DIR__ . '/../SqliteMigrationRunner.php';
require_once __DIR__ . '/../SqliteSchemaValidator.php';
require_once __DIR__ . '/../../Backup/SafeZipArchive.php';
require_once __DIR__ . '/../../Backup/BackupSigningKey.php';

/** Explicit, inactive backup and staging-only restore for internal SQLite shadows. */
final class SqliteBackupManager
{
    public const FORMAT_VERSION = 5;
    public const MANIFEST_ENTRY = 'manifest.json';
    public const SIGNATURE_ENTRY = 'signature.json';
    public const DATABASE_ENTRY = 'storage/internal.sqlite';
    private const DOMAINS = [
        'installation', 'users', 'apiKeys', 'authorization', 'admin',
        'databaseRegistry', 'databaseAvailability', 'applicationRuntime',
    ];

    private BackupSigningKey $signingKey;
    private SqliteOnlineBackup $onlineBackup;

    public function __construct(
        private readonly string $applicationRoot,
        ?BackupSigningKey $signingKey = null,
        ?SqliteOnlineBackup $onlineBackup = null,
        private readonly string $applicationVersion = 'unknown'
    ) {
        $this->signingKey = $signingKey ?? new BackupSigningKey($applicationRoot);
        $this->onlineBackup = $onlineBackup ?? new SqliteOnlineBackup();
    }

    public function create(string $sourcePath, string $archivePath, ?string $backupId = null): array
    {
        $sourcePath = $this->existingAbsoluteFile($sourcePath, 'backup_source_unavailable');
        $archivePath = $this->newAbsoluteTarget($archivePath, 'backup_destination_exists');
        $backupId ??= gmdate('Ymd\\THis\\Z') . '-' . bin2hex(random_bytes(6));
        if (preg_match('/^[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}$/', $backupId) !== 1) {
            throw new SqliteBackupException('backup_identifier_invalid');
        }

        $temporaryRoot = $this->privateTemporaryDirectory(dirname($archivePath), '.sqlite-backup-');
        $snapshotPath = $temporaryRoot . DIRECTORY_SEPARATOR . 'snapshot.sqlite';
        $temporaryArchive = dirname($archivePath) . DIRECTORY_SEPARATOR . '.' . basename($archivePath) . '.tmp.' . bin2hex(random_bytes(8));
        $complete = false;
        try {
            $this->onlineBackup->snapshot($sourcePath, $snapshotPath);
            $metadata = $this->validateDatabase($snapshotPath);
            $payload = @file_get_contents($snapshotPath);
            if (!is_string($payload)) throw new SqliteBackupException('snapshot_read_failed');
            $createdAt = gmdate(DATE_ATOM);
            $manifest = $this->manifest($backupId, $createdAt, $metadata, $payload);
            $manifestContents = $this->encodeJson($manifest, true);
            $signature = $this->signature($manifestContents, true);
            SafeZipArchive::create($temporaryArchive, [
                self::MANIFEST_ENTRY=>$manifestContents,
                self::SIGNATURE_ENTRY=>$this->encodeJson($signature),
                self::DATABASE_ENTRY=>$payload,
            ]);
            $verified = $this->verify($temporaryArchive);
            if (!hash_equals($backupId, $verified['backupId'])) throw new SqliteBackupException('backup_self_verification_failed');
            if (!@rename($temporaryArchive, $archivePath)) throw new SqliteBackupException('backup_finalize_failed');
            @chmod($archivePath, 0600);
            $complete = true;
            return $this->publicReport($manifest, $archivePath, 'created');
        } catch (SqliteBackupException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new SqliteBackupException('backup_creation_failed', $exception);
        } finally {
            if (!$complete) @unlink($temporaryArchive);
            $this->removeDirectory($temporaryRoot);
        }
    }

    public function verify(string $archivePath): array
    {
        $archivePath = $this->existingAbsoluteFile($archivePath, 'backup_archive_missing');
        $temporaryRoot = $this->privateTemporaryDirectory(sys_get_temp_dir(), 'sqlite-backup-verify-');
        try {
            [$manifest, $payload] = $this->verifiedArchive($archivePath);
            $databasePath = $temporaryRoot . DIRECTORY_SEPARATOR . 'internal.sqlite';
            $this->writePrivateFile($databasePath, $payload);
            $metadata = $this->validateDatabase($databasePath);
            $this->assertManifestMetadata($manifest, $metadata);
            return $this->publicReport($manifest, $archivePath, 'verified');
        } catch (SqliteBackupException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new SqliteBackupException('backup_verification_failed', $exception);
        } finally {
            $this->removeDirectory($temporaryRoot);
        }
    }

    /** Stage a verified shadow in a new directory. Never replaces operational storage. */
    public function stageRestore(string $archivePath, string $stagingDirectory): array
    {
        $archivePath = $this->existingAbsoluteFile($archivePath, 'backup_archive_missing');
        $stagingDirectory = $this->newAbsoluteTarget($stagingDirectory, 'restore_destination_exists');
        [$manifest, $payload] = $this->verifiedArchive($archivePath);
        $temporaryDirectory = dirname($stagingDirectory) . DIRECTORY_SEPARATOR
            . '.' . basename($stagingDirectory) . '.tmp.' . bin2hex(random_bytes(8));
        if (!@mkdir($temporaryDirectory, 0700)) throw new SqliteBackupException('restore_staging_unavailable');
        @chmod($temporaryDirectory, 0700);
        $complete = false;
        try {
            $databasePath = $temporaryDirectory . DIRECTORY_SEPARATOR . 'internal.sqlite';
            $this->writePrivateFile($databasePath, $payload);
            $metadata = $this->validateDatabase($databasePath);
            $this->assertManifestMetadata($manifest, $metadata);
            if (file_exists($stagingDirectory) || !@rename($temporaryDirectory, $stagingDirectory)) {
                throw new SqliteBackupException('restore_finalize_failed');
            }
            $complete = true;
            return [
                ...$this->publicReport($manifest, $stagingDirectory, 'staged'),
                'ready'=>true,
                'stagingId'=>hash('sha256', $stagingDirectory),
                'databaseFile'=>'internal.sqlite',
                'activation'=>['performed'=>false, 'eligible'=>false],
            ];
        } finally {
            if (!$complete) $this->removeDirectory($temporaryDirectory);
        }
    }

    /** @return array{0:array,1:string} */
    private function verifiedArchive(string $archivePath): array
    {
        try { $entries = SafeZipArchive::read($archivePath); }
        catch (Throwable $exception) { throw new SqliteBackupException('archive_structure_invalid', $exception); }
        if (array_keys($entries) !== [self::MANIFEST_ENTRY, self::SIGNATURE_ENTRY, self::DATABASE_ENTRY]) {
            throw new SqliteBackupException('archive_entries_invalid');
        }
        $manifest = $this->decodeJson($entries[self::MANIFEST_ENTRY], 'manifest_invalid');
        $this->validateManifest($manifest);
        $signature = $this->decodeJson($entries[self::SIGNATURE_ENTRY], 'signature_invalid');
        $expectedSignature = $this->signature($entries[self::MANIFEST_ENTRY], false);
        if ($signature !== $expectedSignature) throw new SqliteBackupException('signature_invalid');
        $payload = $entries[self::DATABASE_ENTRY];
        $file = $manifest['files'][0];
        if (strlen($payload) !== $file['size'] || !hash_equals(hash('sha256', $payload), $file['sha256'])) {
            throw new SqliteBackupException('payload_checksum_invalid');
        }
        if (substr($payload, 0, 16) !== "SQLite format 3\0") throw new SqliteBackupException('sqlite_header_invalid');
        return [$manifest, $payload];
    }

    private function validateDatabase(string $path): array
    {
        $configuration = new InternalStorageConfiguration([
            InternalStorageConfiguration::MODE_ENVIRONMENT_VARIABLE=>InternalStorageConfiguration::MODE_SQLITE,
            InternalStorageConfiguration::PATH_ENVIRONMENT_VARIABLE=>$path,
        ], dirname($path), PHP_OS_FAMILY, []);
        try {
            $connection = (new SqliteConnectionFactory($configuration))->openExistingReadOnly();
            $migrations = new SqliteMigrationRunner($connection, new SqliteTransactionManager($connection));
            (new SqliteSchemaValidator($connection, $migrations))->validate('shadow');
            $storage = $connection->query(
                'SELECT storage_format_version, state, generation, initialized_at FROM storage_metadata WHERE singleton_id=1'
            )->fetch();
            $import = $connection->query('SELECT * FROM storage_imports WHERE singleton_id=1')->fetch();
            if (!is_array($storage) || !is_array($import)) throw new SqliteBackupException('backup_metadata_missing');
            $fingerprints = json_decode((string)$import['domain_fingerprints_json'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($fingerprints) || !$this->sameKeys($fingerprints, self::DOMAINS)
                || preg_match('/^[a-f0-9]{32}$/', (string)$import['migration_id']) !== 1
                || preg_match('/^[a-f0-9]{64}$/', (string)$import['source_fingerprint']) !== 1
                || (string)$import['consistency_status'] !== 'provisional') {
                throw new SqliteBackupException('backup_metadata_invalid');
            }
            return [
                'schemaVersion'=>$migrations->latestVersion(),
                'storageState'=>(string)$storage['state'],
                'storageGeneration'=>(int)$storage['generation'],
                'migration'=>[
                    'migrationId'=>(string)$import['migration_id'],
                    'sourceFingerprint'=>(string)$import['source_fingerprint'],
                    'domainFingerprints'=>$fingerprints,
                    'consistencyStatus'=>(string)$import['consistency_status'],
                    'completedAt'=>(string)$import['completed_at'],
                ],
            ];
        } catch (SqliteBackupException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new SqliteBackupException('sqlite_backup_database_invalid', $exception);
        }
    }

    private function manifest(string $backupId, string $createdAt, array $metadata, string $payload): array
    {
        return [
            'formatVersion'=>self::FORMAT_VERSION,
            'backupId'=>$backupId,
            'createdAt'=>$createdAt,
            'application'=>['name'=>'Generic SQL API Framework', 'version'=>$this->applicationVersion],
            'scope'=>'internal-sqlite-shadow',
            'storageBackend'=>'sqlite',
            'sqliteSchemaVersion'=>$metadata['schemaVersion'],
            'storageState'=>$metadata['storageState'],
            'storageGeneration'=>$metadata['storageGeneration'],
            'migration'=>$metadata['migration'],
            'files'=>[['path'=>self::DATABASE_ENTRY, 'size'=>strlen($payload), 'sha256'=>hash('sha256', $payload)]],
            'security'=>['signature'=>'HMAC-SHA256', 'encrypted'=>false],
            'excluded'=>['encryption_key', 'backup_signing_key', 'sql_server_data', 'sessions', 'logs'],
        ];
    }

    private function validateManifest(array $manifest): void
    {
        $expected = ['formatVersion','backupId','createdAt','application','scope','storageBackend',
            'sqliteSchemaVersion','storageState','storageGeneration','migration','files','security','excluded'];
        $migrationKeys = ['migrationId','sourceFingerprint','domainFingerprints','consistencyStatus','completedAt'];
        $file = is_array($manifest['files'] ?? null) && count($manifest['files']) === 1 ? $manifest['files'][0] : null;
        if (!$this->sameKeys($manifest, $expected)
            || ($manifest['formatVersion'] ?? null) !== self::FORMAT_VERSION
            || preg_match('/^[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}$/', $manifest['backupId'] ?? '') !== 1
            || !is_string($manifest['createdAt'] ?? null) || strtotime($manifest['createdAt']) === false
            || !is_array($manifest['application'] ?? null)
            || !$this->sameKeys($manifest['application'], ['name','version'])
            || ($manifest['application']['name'] ?? null) !== 'Generic SQL API Framework'
            || !is_string($manifest['application']['version'] ?? null)
            || ($manifest['scope'] ?? null) !== 'internal-sqlite-shadow'
            || ($manifest['storageBackend'] ?? null) !== 'sqlite'
            || !is_int($manifest['sqliteSchemaVersion'] ?? null) || $manifest['sqliteSchemaVersion'] < 1
            || ($manifest['storageState'] ?? null) !== 'shadow'
            || !is_int($manifest['storageGeneration'] ?? null) || $manifest['storageGeneration'] < 0
            || !is_array($manifest['migration'] ?? null) || !$this->sameKeys($manifest['migration'], $migrationKeys)
            || preg_match('/^[a-f0-9]{32}$/', $manifest['migration']['migrationId'] ?? '') !== 1
            || preg_match('/^[a-f0-9]{64}$/', $manifest['migration']['sourceFingerprint'] ?? '') !== 1
            || !is_array($manifest['migration']['domainFingerprints'] ?? null)
            || !$this->sameKeys($manifest['migration']['domainFingerprints'], self::DOMAINS)
            || ($manifest['migration']['consistencyStatus'] ?? null) !== 'provisional'
            || !is_string($manifest['migration']['completedAt'] ?? null)
            || strtotime($manifest['migration']['completedAt']) === false
            || !is_array($file) || !$this->sameKeys($file, ['path','size','sha256'])
            || ($file['path'] ?? null) !== self::DATABASE_ENTRY
            || !is_int($file['size'] ?? null) || $file['size'] < 100 || $file['size'] > SafeZipArchive::MAX_ENTRY_BYTES
            || preg_match('/^[a-f0-9]{64}$/', $file['sha256'] ?? '') !== 1
            || !is_array($manifest['security'] ?? null)
            || !$this->sameKeys($manifest['security'], ['signature','encrypted'])
            || ($manifest['security']['signature'] ?? null) !== 'HMAC-SHA256'
            || ($manifest['security']['encrypted'] ?? null) !== false
            || ($manifest['excluded'] ?? null) !== ['encryption_key','backup_signing_key','sql_server_data','sessions','logs']) {
            throw new SqliteBackupException('manifest_invalid');
        }
        foreach ($manifest['migration']['domainFingerprints'] as $domain => $fingerprint) {
            if (!is_string($domain) || preg_match('/^[a-f0-9]{64}$/', $fingerprint) !== 1) {
                throw new SqliteBackupException('manifest_invalid');
            }
        }
    }

    private function assertManifestMetadata(array $manifest, array $metadata): void
    {
        if ($manifest['sqliteSchemaVersion'] !== $metadata['schemaVersion']
            || $manifest['storageState'] !== $metadata['storageState']
            || $manifest['storageGeneration'] !== $metadata['storageGeneration']
            || $this->canonical($manifest['migration']) !== $this->canonical($metadata['migration'])) {
            throw new SqliteBackupException('manifest_database_mismatch');
        }
    }

    private function signature(string $manifest, bool $createKey): array
    {
        $hash = hash('sha256', $manifest);
        return ['version'=>1, 'algorithm'=>'HMAC-SHA256', 'manifestSha256'=>$hash,
            'signature'=>hash_hmac('sha256', $manifest, $this->signingKey->load($createKey))];
    }

    private function publicReport(array $manifest, string $target, string $status): array
    {
        return [
            'backupId'=>$manifest['backupId'], 'createdAt'=>$manifest['createdAt'],
            'formatVersion'=>$manifest['formatVersion'], 'storageBackend'=>'sqlite',
            'sqliteSchemaVersion'=>$manifest['sqliteSchemaVersion'], 'storageState'=>$manifest['storageState'],
            'migrationId'=>$manifest['migration']['migrationId'], 'status'=>$status,
            'targetId'=>hash('sha256', $target),
            'security'=>['authenticity'=>'HMAC-SHA256', 'integrity'=>'SHA-256', 'encrypted'=>false],
            'activation'=>['performed'=>false, 'eligible'=>false],
        ];
    }

    private function encodeJson(array $value, bool $canonical = false): string
    {
        if ($canonical) $value = $this->canonical($value);
        try {
            return json_encode($value, ($canonical ? 0 : JSON_PRETTY_PRINT) | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
        } catch (Throwable $exception) {
            throw new SqliteBackupException('backup_json_invalid', $exception);
        }
    }

    private function decodeJson(string $contents, string $reason): array
    {
        try { $value = json_decode($contents, true, 512, JSON_THROW_ON_ERROR); }
        catch (Throwable $exception) { throw new SqliteBackupException($reason, $exception); }
        if (!is_array($value) || array_is_list($value)) throw new SqliteBackupException($reason);
        return $value;
    }

    private function canonical(mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        foreach ($value as $key => $child) $value[$key] = $this->canonical($child);
        return $value;
    }

    private function sameKeys(array $value, array $expected): bool
    {
        $actual = array_keys($value);
        sort($actual, SORT_STRING);
        sort($expected, SORT_STRING);
        return $actual === $expected;
    }

    private function existingAbsoluteFile(string $path, string $reason): string
    {
        if (!$this->absolute($path)) throw new SqliteBackupException($reason);
        $resolved = realpath($path);
        if ($resolved === false || !is_file($resolved)) throw new SqliteBackupException($reason);
        return $resolved;
    }

    private function newAbsoluteTarget(string $path, string $existsReason): string
    {
        if (!$this->absolute($path) || str_contains($path, "\0")) throw new SqliteBackupException('target_path_invalid');
        if (file_exists($path)) throw new SqliteBackupException($existsReason);
        $parent = realpath(dirname($path));
        if ($parent === false || !is_dir($parent) || !is_writable($parent)) {
            throw new SqliteBackupException('target_parent_unavailable');
        }
        return rtrim($parent, '/\\') . DIRECTORY_SEPARATOR . basename($path);
    }

    private function privateTemporaryDirectory(string $parent, string $prefix): string
    {
        $parent = realpath($parent) ?: $parent;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $path = rtrim($parent, '/\\') . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
            if (@mkdir($path, 0700)) { @chmod($path, 0700); return $path; }
        }
        throw new SqliteBackupException('temporary_directory_unavailable');
    }

    private function writePrivateFile(string $path, string $contents): void
    {
        $stream = @fopen($path, 'x+b');
        if ($stream === false) throw new SqliteBackupException('staging_write_failed');
        $complete = false;
        try {
            @chmod($path, 0600);
            $written = 0;
            while ($written < strlen($contents)) {
                $bytes = fwrite($stream, substr($contents, $written));
                if ($bytes === false || $bytes === 0) throw new SqliteBackupException('staging_write_failed');
                $written += $bytes;
            }
            if (!fflush($stream)) throw new SqliteBackupException('staging_write_failed');
            $complete = true;
        } finally {
            fclose($stream);
            if (!$complete) @unlink($path);
        }
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) return;
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $target = $path . DIRECTORY_SEPARATOR . $entry;
            is_dir($target) && !is_link($target) ? $this->removeDirectory($target) : @unlink($target);
        }
        @rmdir($path);
    }

    private function absolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
