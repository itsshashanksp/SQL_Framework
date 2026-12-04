<?php

require_once __DIR__ . '/JsonSnapshotCapture.php';
require_once __DIR__ . '/MigrationSourceValidator.php';
require_once __DIR__ . '/SqliteMigrationRepositories.php';
require_once __DIR__ . '/CanonicalMigrationVerifier.php';
require_once __DIR__ . '/../SqliteConnectionFactory.php';
require_once __DIR__ . '/../SqliteMigrationRunner.php';
require_once __DIR__ . '/../SqliteSchemaValidator.php';

/** Explicit JSON-to-SQLite shadow-copy operation. It is not used by startup. */
final class JsonToSqliteMigrator
{
    private JsonSnapshotCapture $capture;
    private MigrationSourceValidator $validator;
    private CanonicalMigrationVerifier $verifier;

    public function __construct(
        private readonly MigrationSourceSet $sources,
        private readonly string $destinationPath,
        private readonly DatabaseCredentialEncryption $encryption
    ) {
        if (!$this->absolute($destinationPath)) throw new MigrationException('destination_path_invalid');
        $this->capture = new JsonSnapshotCapture();
        $this->validator = new MigrationSourceValidator($encryption);
        $this->verifier = new CanonicalMigrationVerifier();
    }

    /**
     * The optional hook exists for deterministic source-change testing. A real
     * operator invocation leaves it null.
     */
    public function migrate(
        ?callable $beforeSourceRevalidation = null,
        ?callable $insideImportTransaction = null
    ): array
    {
        $snapshot = $this->capture->capture($this->sources);
        $validation = $this->validator->validate($snapshot);
        $configuration = $this->configuration();
        $created = false;
        $connection = null;
        $writerAuthority = $this->destinationPath . '.writer-authority';
        try {
            if (!@mkdir($writerAuthority, 0700)) throw new MigrationException('migration_writer_authority_unavailable');
            $factory = new SqliteConnectionFactory($configuration);
            $connection = $factory->createForInitialization();
            $created = true;
            $transactions = new SqliteTransactionManager(
                $connection,
                new ExclusiveSetupWriterAdmission($writerAuthority),
                'migration'
            );
            $migrations = new SqliteMigrationRunner($connection, $transactions);
            $migrations->initialize('initializing');

            $repositories = new SqliteMigrationRepositories($connection, $transactions, $this->encryption);
            $transactions->admitted('migration', function (PDO $pdo) use ($repositories, $snapshot, $insideImportTransaction): void {
                $repositories->import($snapshot->documents);
                if ($insideImportTransaction !== null) $insideImportTransaction($pdo);
            });
            $equivalence = $this->verifier->compare($snapshot->documents, $repositories->export());

            if ($beforeSourceRevalidation !== null) $beforeSourceRevalidation();
            $current = $this->capture->capture($this->sources);
            if (!hash_equals($snapshot->sourceFingerprint, $current->sourceFingerprint)
                || $snapshot->domainFingerprints !== $current->domainFingerprints) {
                throw new MigrationException('source_changed');
            }

            $migrationId = bin2hex(random_bytes(16));
            $completedAt = gmdate(DATE_ATOM);
            $fingerprintsJson = json_encode(
                $snapshot->domainFingerprints, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );
            $transactions->write(function (PDO $pdo) use (
                $migrationId, $snapshot, $completedAt, $fingerprintsJson
            ): void {
                $statement = $pdo->prepare(<<<'SQL'
INSERT INTO storage_imports
(singleton_id, migration_id, source_fingerprint, domain_fingerprints_json, consistency_status, completed_at)
VALUES (1, :migration_id, :source_fingerprint, :domain_fingerprints, 'provisional', :completed_at)
SQL);
                $statement->execute(['migration_id'=>$migrationId, 'source_fingerprint'=>$snapshot->sourceFingerprint,
                    'domain_fingerprints'=>$fingerprintsJson, 'completed_at'=>$completedAt]);
                $updated = $pdo->exec(
                    "UPDATE storage_metadata SET state='shadow', lifecycle_updated_at=CURRENT_TIMESTAMP, updated_at=CURRENT_TIMESTAMP WHERE singleton_id=1 AND state='initializing'"
                );
                if ($updated !== 1) throw new MigrationException('migration_state_invalid');
            });
            (new SqliteSchemaValidator($connection, $migrations))->validate('shadow');
            $connection->exec('PRAGMA wal_checkpoint(TRUNCATE)');

            $report = $this->report($migrationId, $snapshot, $validation, $equivalence, $completedAt, $migrations->latestVersion());
            @rmdir($writerAuthority);
            return $report;
        } catch (Throwable $exception) {
            unset($repositories, $transactions, $migrations, $factory);
            $connection = null;
            gc_collect_cycles();
            if ($created) $this->removeCreatedDestination();
            @rmdir($writerAuthority);
            if ($exception instanceof MigrationException) throw $exception;
            throw new MigrationException('migration_failed', $exception);
        }
    }

    private function report(
        string $migrationId,
        MigrationSnapshot $snapshot,
        array $validation,
        array $equivalence,
        string $completedAt,
        int $schemaVersion
    ): array {
        $d = $snapshot->documents;
        return [
            'migrationId'=>$migrationId,
            'sourceFingerprint'=>$snapshot->sourceFingerprint,
            'destinationId'=>hash('sha256', $this->destinationPath),
            'sqliteSchemaVersion'=>$schemaVersion,
            'domainFingerprints'=>$snapshot->domainFingerprints,
            'importedDomainCounts'=>[
                'installation'=>1, 'users'=>count($d['users']['users']), 'apiKeys'=>count($d['apiKeys']['keys']),
                'authorization'=>count($d['authorization']['roles']), 'admin'=>1,
                'databaseRegistry'=>count($d['databaseRegistry']['servers']) + count($d['databaseRegistry']['databases']),
                'databaseAvailability'=>count($d['databaseAvailability']['databases']),
                'applicationRuntime'=>count($d['applicationRuntime']['services']),
            ],
            'validation'=>$validation,
            'domainEquivalence'=>$equivalence,
            'sourceConsistency'=>[
                'status'=>'provisional', 'fingerprintRevalidated'=>true,
                'crossFileAtomicityGuaranteed'=>false, 'sourceChanged'=>false,
            ],
            'import'=>['completed'=>true, 'state'=>'shadow', 'completedAt'=>$completedAt],
            'activation'=>['eligible'=>false, 'reason'=>'provisional_snapshot_and_activation_not_implemented'],
        ];
    }

    private function configuration(): InternalStorageConfiguration
    {
        return new InternalStorageConfiguration([
            InternalStorageConfiguration::MODE_ENVIRONMENT_VARIABLE=>InternalStorageConfiguration::MODE_SQLITE,
            InternalStorageConfiguration::PATH_ENVIRONMENT_VARIABLE=>$this->destinationPath,
        ], dirname($this->destinationPath), PHP_OS_FAMILY, []);
    }

    private function removeCreatedDestination(): void
    {
        foreach ([$this->destinationPath . '-wal', $this->destinationPath . '-shm', $this->destinationPath] as $path) {
            if (is_file($path)) @unlink($path);
        }
    }

    private function absolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
