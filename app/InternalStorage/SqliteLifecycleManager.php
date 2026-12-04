<?php

require_once __DIR__ . '/InternalStorageException.php';
require_once __DIR__ . '/SqliteStorageMetadata.php';
require_once __DIR__ . '/SqliteTransactionManager.php';

/** Explicit compare-and-set lifecycle transitions; never called by startup. */
final class SqliteLifecycleManager
{
    private const TRANSITIONS = [
        'initializing' => ['shadow', 'cutover_ready', 'failed'],
        'cutover_ready' => ['active', 'failed'],
        'shadow' => ['failed'],
        'active' => [],
        'failed' => [],
    ];

    public function __construct(
        private readonly PDO $connection,
        private readonly SqliteTransactionManager $transactions
    ) {}

    public function transition(string $from, string $to, array $activation = []): SqliteStorageMetadata
    {
        if (!isset(self::TRANSITIONS[$from]) || !in_array($to, self::TRANSITIONS[$from], true)) {
            throw new InternalStorageException('storage_lifecycle_transition_invalid');
        }
        if ($this->transactions->hasActiveTransaction()) {
            throw new InternalStorageException('storage_lifecycle_requires_outer_ownership');
        }
        $this->transactions->immediate(function (PDO $connection) use ($from, $to, $activation): void {
            $current = SqliteStorageMetadata::load($connection);
            if ($current->state !== $from) throw new InternalStorageException('storage_lifecycle_precondition_failed');
            if ($current->generation === SqliteTransactionManager::MAXIMUM_GENERATION) {
                throw new InternalStorageException('storage_generation_overflow');
            }
            if ($to !== 'active' && $activation !== []) throw new InternalStorageException('activation_metadata_invalid');
            $nextGeneration = $current->generation + 1;
            $sets = ['state = :to', 'generation = :next_generation',
                'lifecycle_updated_at = :now', 'updated_at = :now'];
            $parameters = ['from' => $from, 'to' => $to, 'now' => gmdate(DATE_ATOM),
                'expected_generation' => $current->generation, 'next_generation' => $nextGeneration];
            if ($to === 'active') {
                if (array_diff(array_keys($activation), ['authorityId', 'installationId', 'generation']) !== []
                    || array_diff(['authorityId', 'installationId', 'generation'], array_keys($activation)) !== []) {
                    throw new InternalStorageException('activation_metadata_invalid');
                }
                $authorityId = $activation['authorityId'] ?? null;
                $installationId = $activation['installationId'] ?? null;
                $generation = $activation['generation'] ?? null;
                if (!is_string($authorityId) || preg_match('/^[a-f0-9]{32}$/D', $authorityId) !== 1
                    || !is_string($installationId) || preg_match('/^[a-f0-9]{64}$/D', $installationId) !== 1
                    || !is_int($generation) || $generation !== $current->generation
                    || $current->installationId === null
                    || !hash_equals($current->installationId, $installationId)) {
                    throw new InternalStorageException('activation_metadata_invalid');
                }
                $sets[] = 'authority_id = :authority_id';
                $sets[] = 'installation_id = :installation_id';
                $sets[] = 'activation_generation = :activation_generation';
                $sets[] = 'activated_at = :activated_at';
                $parameters += ['authority_id' => $authorityId, 'installation_id' => $installationId,
                    'activation_generation' => $nextGeneration, 'activated_at' => $parameters['now']];
            }
            $statement = $connection->prepare('UPDATE storage_metadata SET ' . implode(', ', $sets)
                . ' WHERE singleton_id = 1 AND state = :from AND generation = :expected_generation');
            $statement->execute($parameters);
            if ($statement->rowCount() !== 1) throw new InternalStorageException('storage_lifecycle_precondition_failed');
        });
        return SqliteStorageMetadata::load($this->connection);
    }

    /**
     * Explicit offline-migration preparation after an external signed
     * attestation has been validated. This is not a normal lifecycle edge.
     */
    public function prepareOfflineMigration(string $migrationId, string $sourceFingerprint): SqliteStorageMetadata
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $migrationId) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $sourceFingerprint) !== 1
            || $this->transactions->hasActiveTransaction()) {
            throw new InternalStorageException('offline_migration_precondition_failed');
        }
        $this->transactions->immediate(function (PDO $connection) use ($migrationId, $sourceFingerprint): void {
            $metadata = SqliteStorageMetadata::load($connection);
            if ($metadata->state !== 'shadow' || $metadata->installationId === null
                || $metadata->generation === SqliteTransactionManager::MAXIMUM_GENERATION) {
                throw new InternalStorageException('offline_migration_precondition_failed');
            }
            $import = $connection->prepare(
                "SELECT 1 FROM storage_imports WHERE singleton_id=1 AND migration_id=:migration_id AND source_fingerprint=:source_fingerprint AND consistency_status='provisional'"
            );
            $import->execute(['migration_id'=>$migrationId, 'source_fingerprint'=>$sourceFingerprint]);
            if ($import->fetchColumn() === false) throw new InternalStorageException('offline_migration_record_mismatch');
            $statement = $connection->prepare(<<<'SQL'
UPDATE storage_metadata
SET state='cutover_ready', generation=generation+1,
    lifecycle_updated_at=:now, updated_at=:now
WHERE singleton_id=1 AND state='shadow' AND generation=:generation
SQL);
            $statement->execute(['now'=>gmdate(DATE_ATOM), 'generation'=>$metadata->generation]);
            if ($statement->rowCount() !== 1) throw new InternalStorageException('offline_migration_precondition_failed');
        });
        return SqliteStorageMetadata::load($this->connection);
    }
}
