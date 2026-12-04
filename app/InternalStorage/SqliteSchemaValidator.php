<?php

require_once __DIR__ . '/InternalStorageException.php';
require_once __DIR__ . '/InternalSchema.php';
require_once __DIR__ . '/SqliteMigrationRunner.php';
require_once __DIR__ . '/SqliteStorageMetadata.php';

/** Performs explicit, read-only schema and integrity verification. */
final class SqliteSchemaValidator
{
    public function __construct(
        private readonly PDO $connection,
        private readonly SqliteMigrationRunner $migrations
    ) {}

    public function validate(string $expectedState = 'active'): void
    {
        if (!in_array($expectedState, SqliteStorageMetadata::STATES, true)) {
            throw new InvalidArgumentException('Unsupported SQLite validation state.');
        }
        try {
            $this->migrations->verifyCompleteMigrationHistory();
            $this->validateTablesAndColumns();
            $this->validateIndexes();
            $this->validateMetadata($expectedState);
            if ($this->connection->query('PRAGMA foreign_key_check')->fetch() !== false) {
                throw new InternalStorageException('foreign_key_integrity_failed');
            }
            $quick = strtolower((string)$this->connection->query('PRAGMA quick_check')->fetchColumn());
            if ($quick !== 'ok') throw new InternalStorageException('database_integrity_failed');
        } catch (InternalStorageException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new InternalStorageException('schema_validation_failed', $exception);
        }
    }

    private function validateTablesAndColumns(): void
    {
        $statement = $this->connection->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :name");
        foreach (InternalSchema::requiredColumns() as $table => $requiredColumns) {
            $statement->execute(['name' => $table]);
            if ($statement->fetchColumn() === false) throw new InternalStorageException('required_table_missing');
            $actual = [];
            foreach ($this->connection->query('PRAGMA table_info("' . $table . '")')->fetchAll() as $column) {
                $actual[] = (string)$column['name'];
            }
            if (array_diff($requiredColumns, $actual) !== []) {
                throw new InternalStorageException('required_column_missing');
            }
        }
    }

    private function validateIndexes(): void
    {
        $statement = $this->connection->prepare("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = :name");
        foreach (InternalSchema::requiredIndexes() as $index) {
            $statement->execute(['name' => $index]);
            if ($statement->fetchColumn() === false) throw new InternalStorageException('required_index_missing');
        }
    }

    private function validateMetadata(string $expectedState): void
    {
        $metadata = SqliteStorageMetadata::load($this->connection);
        if ($metadata->state !== $expectedState) throw new InternalStorageException(
            $expectedState === 'active' ? 'initialization_incomplete' : 'storage_lifecycle_mismatch'
        );
        $version = $metadata->schemaVersion;
        if ($version > $this->migrations->latestVersion()) throw new InternalStorageException('schema_version_unsupported');
        if ($version !== $this->migrations->latestVersion()) throw new InternalStorageException('schema_version_incomplete');
    }
}
