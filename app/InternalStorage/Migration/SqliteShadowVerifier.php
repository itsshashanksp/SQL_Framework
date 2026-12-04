<?php

require_once __DIR__ . '/JsonSnapshotCapture.php';
require_once __DIR__ . '/MigrationSourceValidator.php';
require_once __DIR__ . '/SqliteMigrationRepositories.php';
require_once __DIR__ . '/CanonicalMigrationVerifier.php';
require_once __DIR__ . '/../SqliteConnectionFactory.php';
require_once __DIR__ . '/../SqliteMigrationRunner.php';
require_once __DIR__ . '/../SqliteSchemaValidator.php';

/** Read-only comparison of an authorized JSON source and a completed shadow. */
final class SqliteShadowVerifier
{
    public function __construct(
        private readonly MigrationSourceSet $sources,
        private readonly string $databasePath,
        private readonly DatabaseCredentialEncryption $encryption
    ) {}

    public function verify(): array
    {
        $capture = new JsonSnapshotCapture();
        $snapshot = $capture->capture($this->sources);
        $validation = (new MigrationSourceValidator($this->encryption))->validate($snapshot);
        $configuration = new InternalStorageConfiguration([
            InternalStorageConfiguration::MODE_ENVIRONMENT_VARIABLE=>InternalStorageConfiguration::MODE_SQLITE,
            InternalStorageConfiguration::PATH_ENVIRONMENT_VARIABLE=>$this->databasePath,
        ], dirname($this->databasePath), PHP_OS_FAMILY, []);
        try {
            $connection = (new SqliteConnectionFactory($configuration))->openExistingReadOnly();
            $transactions = new SqliteTransactionManager($connection);
            $migrations = new SqliteMigrationRunner($connection, $transactions);
            (new SqliteSchemaValidator($connection, $migrations))->validate('shadow');
            $row = $connection->query('SELECT * FROM storage_imports WHERE singleton_id=1')->fetch();
            if (!is_array($row)) throw new MigrationException('migration_record_missing');
            try {
                $storedFingerprints = json_decode(
                    (string)$row['domain_fingerprints_json'], true, 512, JSON_THROW_ON_ERROR
                );
            } catch (Throwable $exception) {
                throw new MigrationException('migration_record_invalid', $exception);
            }
            if (!is_array($storedFingerprints)
                || !hash_equals((string)$row['source_fingerprint'], $snapshot->sourceFingerprint)
                || $storedFingerprints !== $snapshot->domainFingerprints) {
                throw new MigrationException('shadow_source_mismatch');
            }
            $repositories = new SqliteMigrationRepositories($connection, $transactions, $this->encryption);
            $equivalence = (new CanonicalMigrationVerifier())->compare($snapshot->documents, $repositories->export());
            return [
                'migrationId'=>(string)$row['migration_id'],
                'sourceFingerprint'=>$snapshot->sourceFingerprint,
                'destinationId'=>hash('sha256', $this->databasePath),
                'sqliteSchemaVersion'=>$migrations->latestVersion(),
                'validation'=>$validation,
                'domainEquivalence'=>$equivalence,
                'sourceConsistency'=>[
                    'status'=>'provisional', 'fingerprintRevalidated'=>true,
                    'crossFileAtomicityGuaranteed'=>false, 'sourceChanged'=>false,
                ],
                'verification'=>['completed'=>true, 'readOnly'=>true, 'state'=>'shadow'],
                'activation'=>['eligible'=>false, 'reason'=>'provisional_snapshot_and_activation_not_implemented'],
            ];
        } catch (Throwable $exception) {
            if ($exception instanceof MigrationException) throw $exception;
            throw new MigrationException('shadow_verification_failed', $exception);
        }
    }
}
