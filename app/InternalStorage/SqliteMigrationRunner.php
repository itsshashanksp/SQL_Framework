<?php

require_once __DIR__ . '/InternalStorageException.php';
require_once __DIR__ . '/SchemaMigration.php';
require_once __DIR__ . '/InternalSchema.php';
require_once __DIR__ . '/SqliteTransactionManager.php';

/** Explicit-only schema initializer and verifier; no request path calls it. */
final class SqliteMigrationRunner
{
    /** @var list<SchemaMigration> */
    private array $migrations;

    /** @param null|list<SchemaMigration> $migrations */
    public function __construct(
        private readonly PDO $connection,
        private readonly SqliteTransactionManager $transactions,
        ?array $migrations = null
    ) {
        $this->migrations = $migrations ?? InternalSchema::migrations();
        $this->assertSequentialDefinitions();
    }

    /** Initialize only a newly and explicitly created empty SQLite file. */
    public function initialize(string $finalState = 'initializing'): void
    {
        if ($finalState !== 'initializing') {
            throw new InvalidArgumentException('Unsupported SQLite initialization state.');
        }
        if ($this->applicationTables() !== []) {
            throw new InternalStorageException('initialization_requires_empty_database');
        }
        $this->applyPending();
        $this->transactions->immediate(function (PDO $connection) use ($finalState): void {
            $statement = $connection->prepare(
                "UPDATE storage_metadata SET state = :state, storage_format_version = :version, initialized_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE singleton_id = 1 AND state = 'initializing'"
            );
            $statement->execute(['state' => $finalState, 'version' => $this->latestVersion()]);
            if ($statement->rowCount() !== 1) throw new InternalStorageException('initialization_state_invalid');
        });
    }

    /** Explicit upgrade hook for future operator workflows; never invoked automatically. */
    public function applyPending(): void
    {
        $this->verifyAppliedMigrations();
        $applied = $this->appliedVersions();
        foreach ($this->migrations as $migration) {
            if (isset($applied[$migration->version])) continue;
            $expected = $applied === [] ? 1 : max(array_keys($applied)) + 1;
            if ($migration->version !== $expected) throw new InternalStorageException('migration_sequence_invalid');
            $this->transactions->immediate(function (PDO $connection) use ($migration): void {
                foreach ($migration->statements as $sql) $connection->exec($sql);
                if ($migration->version === 6) $this->initializeDatabaseIdentity($connection);
                $statement = $connection->prepare(
                    'INSERT INTO schema_migrations (version, name, checksum, applied_at) VALUES (:version, :name, :checksum, CURRENT_TIMESTAMP)'
                );
                $statement->execute([
                    'version' => $migration->version,
                    'name' => $migration->name,
                    'checksum' => $migration->checksum(),
                ]);
                $metadata = $connection->prepare(
                    'UPDATE storage_metadata SET storage_format_version = :version, updated_at = CURRENT_TIMESTAMP WHERE singleton_id = 1'
                );
                $metadata->execute(['version' => $migration->version]);
                if ($metadata->rowCount() !== 1) throw new InternalStorageException('storage_metadata_missing');
            });
            $applied[$migration->version] = $migration->checksum();
        }
    }

    public function verifyAppliedMigrations(): void
    {
        if (!$this->tableExists('schema_migrations')) {
            if ($this->applicationTables() === []) return;
            throw new InternalStorageException('migration_history_missing');
        }
        $definitions = [];
        foreach ($this->migrations as $migration) $definitions[$migration->version] = $migration;
        $rows = $this->connection->query('SELECT version, name, checksum FROM schema_migrations ORDER BY version')->fetchAll();
        $expected = 1;
        foreach ($rows as $row) {
            $version = (int)$row['version'];
            if ($version !== $expected) throw new InternalStorageException('migration_history_incomplete');
            if (!isset($definitions[$version])) throw new InternalStorageException('schema_version_unsupported');
            if (!hash_equals($definitions[$version]->checksum(), (string)$row['checksum'])
                || !hash_equals($definitions[$version]->name, (string)$row['name'])) {
                throw new InternalStorageException('migration_checksum_mismatch');
            }
            $expected++;
        }
    }

    /** Runtime validation requires the complete current history, not a valid prefix. */
    public function verifyCompleteMigrationHistory(): void
    {
        $this->verifyAppliedMigrations();
        $applied = $this->appliedVersions();
        if (count($applied) !== count($this->migrations)
            || ($applied === [] ? 0 : max(array_keys($applied))) !== $this->latestVersion()) {
            throw new InternalStorageException('migration_history_incomplete');
        }
    }

    public function latestVersion(): int
    {
        return $this->migrations[array_key_last($this->migrations)]->version;
    }

    /** @return array<int,string> */
    private function appliedVersions(): array
    {
        if (!$this->tableExists('schema_migrations')) return [];
        $result = [];
        foreach ($this->connection->query('SELECT version, checksum FROM schema_migrations')->fetchAll() as $row) {
            $result[(int)$row['version']] = (string)$row['checksum'];
        }
        return $result;
    }

    /** @return list<string> */
    private function applicationTables(): array
    {
        $statement = $this->connection->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        $statement->execute();
        return array_map(static fn (array $row): string => (string)$row['name'], $statement->fetchAll());
    }

    private function tableExists(string $name): bool
    {
        $statement = $this->connection->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :name");
        $statement->execute(['name' => $name]);
        return $statement->fetchColumn() !== false;
    }

    private function assertSequentialDefinitions(): void
    {
        $expected = 1;
        foreach ($this->migrations as $migration) {
            if (!$migration instanceof SchemaMigration || $migration->version !== $expected) {
                throw new InvalidArgumentException('SQLite schema migrations must be sequential from version 1.');
            }
            $expected++;
        }
        if ($this->migrations === []) throw new InvalidArgumentException('At least one SQLite schema migration is required.');
    }

    private function initializeDatabaseIdentity(PDO $connection): void
    {
        $databaseId = bin2hex(random_bytes(32));
        $statement = $connection->prepare(<<<'SQL'
UPDATE storage_metadata
SET database_id = :database_id,
    installation_id = COALESCE(installation_id, (SELECT installation_id FROM installation WHERE singleton_id = 1)),
    lifecycle_updated_at = CURRENT_TIMESTAMP,
    updated_at = CURRENT_TIMESTAMP
WHERE singleton_id = 1
  AND database_id = '0000000000000000000000000000000000000000000000000000000000000000'
SQL);
        $statement->execute(['database_id' => $databaseId]);
        if ($statement->rowCount() !== 1) throw new InternalStorageException('database_identity_initialization_failed');
    }
}
