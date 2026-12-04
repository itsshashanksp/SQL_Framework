<?php

require_once __DIR__ . '/OfflineMigrationRequest.php';
require_once __DIR__ . '/OfflineMaintenanceLease.php';
require_once __DIR__ . '/OfflineMigrationAttestation.php';
require_once __DIR__ . '/JsonToSqliteMigrator.php';
require_once __DIR__ . '/SqliteShadowVerifier.php';
require_once __DIR__ . '/../SqliteLifecycleManager.php';
require_once __DIR__ . '/../Runtime/SqliteRuntimeInspector.php';

/** Explicit offline coordinator; it neither enters maintenance nor activates runtime. */
final class OfflineMigrationCoordinator
{
    /** @var null|callable(string):void */
    private $stageObserver;

    public function __construct(?callable $stageObserver = null) { $this->stageObserver = $stageObserver; }

    public function migrate(OfflineMigrationRequest $request): array
    {
        $lease = OfflineMaintenanceLease::acquire(
            $request->maintenanceLockPath, $request->maintenanceEvidencePath, $request->maintenanceKey()
        );
        try {
            $this->stage('maintenance_acquired');
            $snapshot = (new JsonSnapshotCapture())->capture($request->sources);
            if (!hash_equals($lease->evidence->sourceFingerprint(), $snapshot->sourceFingerprint)) {
                throw new MigrationException('maintenance_source_fingerprint_mismatch');
            }
            (new MigrationSourceValidator($request->databaseEncryption))->validate($snapshot);
            $this->stage('source_verified');

            $migration = (new JsonToSqliteMigrator(
                $request->sources, $request->destinationPath, $request->databaseEncryption
            ))->migrate(null, fn () => $this->stage('inside_import'));
            $this->stage('migration_completed');
            $verification = (new SqliteShadowVerifier(
                $request->sources, $request->destinationPath, $request->databaseEncryption
            ))->verify();
            if (!hash_equals($migration['migrationId'], $verification['migrationId'])
                || !hash_equals($snapshot->sourceFingerprint, $verification['sourceFingerprint'])) {
                throw new MigrationException('offline_destination_verification_mismatch');
            }
            $this->stage('destination_verified');

            $configuration = $this->configuration($request->destinationPath);
            $connection = (new SqliteConnectionFactory($configuration))->openExistingReadOnly();
            $metadata = SqliteStorageMetadata::load($connection);
            if ($metadata->state !== 'shadow' || $metadata->installationId === null) {
                throw new MigrationException('offline_destination_state_invalid');
            }
            $connection = null; gc_collect_cycles();
            $attestationValues = [
                'migrationId'=>$migration['migrationId'],
                'sourceFingerprint'=>$snapshot->sourceFingerprint,
                'domainFingerprints'=>$snapshot->domainFingerprints,
                'databaseId'=>$metadata->databaseId,
                'installationId'=>$metadata->installationId,
                'maintenanceEvidenceFingerprint'=>$lease->evidence->fingerprint,
                'sourceVerification'=>'verified', 'destinationVerification'=>'verified',
                'completedAt'=>gmdate(DATE_ATOM),
            ];
            $publication = OfflineMigrationAttestation::publish(
                $request->attestationPath, $attestationValues, $request->attestationKey()
            );
            $attestation = OfflineMigrationAttestation::validateFile(
                $request->attestationPath, $request->attestationKey()
            );
            $this->stage('attestation_published');

            $connection = (new SqliteConnectionFactory($configuration))->openExisting();
            $transactions = new SqliteTransactionManager($connection);
            (new SqliteSchemaValidator($connection, new SqliteMigrationRunner($connection, $transactions)))->validate('shadow');
            $ready = (new SqliteLifecycleManager($connection, $transactions))->prepareOfflineMigration(
                $attestation['migrationId'], $attestation['sourceFingerprint']
            );
            $connection->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
            unset($transactions, $connection); gc_collect_cycles();
            $this->stage('cutover_ready');
            $inspection = (new SqliteRuntimeInspector())->inspectCutoverReady(
                $request->destinationPath, $request->databaseEncryption
            );
            return [
                'migrationId'=>$migration['migrationId'],
                'sourceFingerprint'=>$snapshot->sourceFingerprint,
                'databaseIdentityFingerprint'=>hash('sha256', $metadata->databaseId),
                'installationIdentityFingerprint'=>hash('sha256', $metadata->installationId),
                'maintenanceEvidenceFingerprint'=>$lease->evidence->fingerprint,
                'attestationFingerprint'=>$publication['fingerprint'],
                'state'=>$ready->state, 'storageGeneration'=>$ready->generation,
                'inspection'=>$inspection->toArray(),
                'activation'=>['performed'=>false, 'eligible'=>false, 'reason'=>'authority_and_activation_not_committed'],
            ];
        } catch (MigrationException $exception) { throw $exception; }
        catch (InternalStorageException $exception) { throw new MigrationException($exception->reason(), $exception); }
        catch (Throwable $exception) { throw new MigrationException('offline_migration_failed', $exception); }
        finally { $lease->release(); }
    }

    private function stage(string $stage): void { if ($this->stageObserver !== null) ($this->stageObserver)($stage); }

    private function configuration(string $path): InternalStorageConfiguration
    {
        return new InternalStorageConfiguration([
            'GENERIC_INTERNAL_STORAGE'=>'sqlite', 'GENERIC_INTERNAL_DATABASE_PATH'=>$path,
        ], dirname($path), PHP_OS_FAMILY, []);
    }
}
