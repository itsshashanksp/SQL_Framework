<?php

require_once __DIR__ . '/../app/Configuration/InternalStorageConfiguration.php';
require_once __DIR__ . '/../app/InternalStorage/InternalStorageException.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteConnectionFactory.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteTransactionManager.php';
require_once __DIR__ . '/../app/InternalStorage/SchemaMigration.php';
require_once __DIR__ . '/../app/InternalStorage/InternalSchema.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteMigrationRunner.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteSchemaValidator.php';
require_once __DIR__ . '/../app/Storage/StorageRepositoryFactory.php';

function sqliteStorageAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function sqliteStorageReason(callable $operation, string $expected): void
{
    try {
        $operation();
    } catch (InternalStorageException $exception) {
        sqliteStorageAssert($exception->reason() === $expected,
            "Expected SQLite failure {$expected}, received {$exception->reason()}.");
        return;
    }
    throw new RuntimeException("Expected SQLite failure {$expected}.");
}

function sqliteStorageAssertProtected(string $path): void
{
    if (!is_file($path) || PHP_OS_FAMILY === 'Windows') return;
    clearstatcache(true, $path);
    sqliteStorageAssert((fileperms($path) & 0777) === 0600,
        'SQLite storage file permissions are not restricted to the service identity.');
}

$root = sys_get_temp_dir() . '/generic-sqlite-storage-' . bin2hex(random_bytes(8));
mkdir($root, 0700, true);
$path = $root . '/runtime.sqlite';
$configuration = static fn (string $databasePath): InternalStorageConfiguration => new InternalStorageConfiguration([
    'GENERIC_INTERNAL_STORAGE' => 'sqlite',
    'GENERIC_INTERNAL_DATABASE_PATH' => $databasePath,
], $root, PHP_OS_FAMILY, []);

$remove = static function (string $directory): void {
    if (!is_dir($directory)) return;
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    @rmdir($directory);
};

try {
    $factory = new SqliteConnectionFactory($configuration($path));
    sqliteStorageReason(fn () => $factory->openExisting(), 'database_missing');
    sqliteStorageAssert(!file_exists($path), 'Ordinary SQLite connection attempt created a database.');

    $jsonPath = $root . '/json-mode.sqlite';
    $jsonFactory = new StorageRepositoryFactory(new InternalStorageConfiguration([
        'GENERIC_INTERNAL_DATABASE_PATH' => $jsonPath,
    ], $root, PHP_OS_FAMILY, []));
    sqliteStorageAssert($jsonFactory->installation($root . '/installation.json') instanceof InstallationStorage,
        'JSON repository compatibility was lost.');
    sqliteStorageAssert(!file_exists($jsonPath), 'JSON repository selection created SQLite storage.');

    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        echo "SQLite internal storage tests skipped: PDO SQLite is unavailable; no database was created.\n";
        $remove($root);
        exit(0);
    }

    $unsupportedPath = $root . '/unsupported.sqlite';
    $unsupported = new SqliteConnectionFactory($configuration($unsupportedPath), static fn (PDO $pdo): string => '3.34.1');
    sqliteStorageReason(fn () => $unsupported->createForInitialization(), 'sqlite_version_unsupported');
    sqliteStorageAssert(!file_exists($unsupportedPath), 'Failed initialization left an unsupported SQLite database behind.');

    $connection = $factory->createForInitialization();
    sqliteStorageAssert(is_file($path), 'Explicit initialization did not create SQLite storage.');
    sqliteStorageAssertProtected($path);
    sqliteStorageAssert((int)$connection->query('PRAGMA foreign_keys')->fetchColumn() === 1, 'Foreign keys are disabled.');
    sqliteStorageAssert(strtolower((string)$connection->query('PRAGMA journal_mode')->fetchColumn()) === 'wal', 'WAL mode is disabled.');
    sqliteStorageAssert((int)$connection->query('PRAGMA synchronous')->fetchColumn() === 2, 'Synchronous FULL is disabled.');
    sqliteStorageAssert((int)$connection->query('PRAGMA busy_timeout')->fetchColumn() === 5000, 'Busy timeout is incorrect.');

    $transactions = new SqliteTransactionManager($connection);
    $connection->exec('CREATE TABLE transaction_probe (id INTEGER PRIMARY KEY, value TEXT NOT NULL)');
    $transactions->transaction(function (PDO $pdo): void {
        $statement = $pdo->prepare('INSERT INTO transaction_probe (value) VALUES (:value)');
        $statement->execute(['value' => 'committed']);
    });
    sqliteStorageAssert((int)$connection->query('SELECT COUNT(*) FROM transaction_probe')->fetchColumn() === 1,
        'Transaction commit failed.');
    $transactions->transaction(function (PDO $pdo) use ($transactions): void {
        $pdo->exec("INSERT INTO transaction_probe (value) VALUES ('outer-success')");
        $transactions->immediate(function (PDO $nested): void {
            $nested->exec("INSERT INTO transaction_probe (value) VALUES ('nested-success')");
        });
    });
    sqliteStorageAssert((int)$connection->query('SELECT COUNT(*) FROM transaction_probe')->fetchColumn() === 3,
        'Nested transaction did not participate in the owner transaction.');
    try {
        $transactions->immediate(function (PDO $pdo): void {
            $pdo->exec("INSERT INTO transaction_probe (value) VALUES ('rolled-back')");
            throw new DomainException('original rollback failure');
        });
    } catch (DomainException $exception) {
        sqliteStorageAssert($exception->getMessage() === 'original rollback failure', 'Rollback replaced the original exception.');
    }
    sqliteStorageAssert((int)$connection->query('SELECT COUNT(*) FROM transaction_probe')->fetchColumn() === 3,
        'Failed transaction was committed.');
    $nestedFailure = null;
    try {
        $transactions->transaction(function (PDO $pdo) use ($transactions): void {
            $pdo->exec("INSERT INTO transaction_probe (value) VALUES ('outer')");
            try {
                $transactions->transaction(function (PDO $nested): void {
                    $nested->exec("INSERT INTO transaction_probe (value) VALUES ('nested')");
                    throw new LogicException('nested failure');
                });
            } catch (LogicException) {
                // Even if a repository catches this, the owner must not commit.
            }
        });
    } catch (LogicException $exception) {
        $nestedFailure = $exception;
    }
    sqliteStorageAssert($nestedFailure?->getMessage() === 'nested failure', 'Nested failure was not preserved.');
    sqliteStorageAssert((int)$connection->query('SELECT COUNT(*) FROM transaction_probe')->fetchColumn() === 3,
        'A failed nested transaction allowed the outer transaction to commit.');
    $connection->exec('DROP TABLE transaction_probe');

    $runner = new SqliteMigrationRunner($connection, $transactions);
    $runner->initialize();
    $versions = array_map('intval', $connection->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
    sqliteStorageAssert($versions === range(1, InternalSchema::latestVersion()), 'Migrations were not applied in order.');
    (new SqliteSchemaValidator($connection, $runner))->validate('initializing');
    foreach ([$path, $path . '-wal', $path . '-shm'] as $protectedPath) {
        sqliteStorageAssertProtected($protectedPath);
    }
    try {
        $connection->exec("INSERT INTO installation (singleton_id, installation_id, initialized, created_at, updated_at) VALUES (1, 'invalid', 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        throw new RuntimeException('Schema constraints accepted an invalid installation identifier.');
    } catch (PDOException) {
        // Expected: identifier formats are enforced by the relational schema.
    }
    try {
        $connection->exec("INSERT INTO role_permissions (role_id, permission) VALUES ('missing-role', 'data.read')");
        throw new RuntimeException('Foreign-key enforcement accepted an unknown role.');
    } catch (PDOException) {
        // Expected: every factory connection enables foreign keys.
    }

    $definitions = InternalSchema::migrations();
    $modified = $definitions;
    $modified[0] = new SchemaMigration(1, $definitions[0]->name, array_merge($definitions[0]->statements, ['SELECT 1']));
    sqliteStorageReason(
        fn () => (new SqliteMigrationRunner($connection, $transactions, $modified))->verifyAppliedMigrations(),
        'migration_checksum_mismatch'
    );

    $futureVersion = InternalSchema::latestVersion() + 1;
    $connection->exec("INSERT INTO schema_migrations (version, name, checksum, applied_at) VALUES ({$futureVersion}, 'future', '" . str_repeat('a', 64) . "', CURRENT_TIMESTAMP)");
    sqliteStorageReason(fn () => $runner->verifyAppliedMigrations(), 'schema_version_unsupported');
    $connection->exec('DELETE FROM schema_migrations WHERE version = ' . $futureVersion);

    $connection->exec("UPDATE storage_metadata SET state = 'initializing'");
    sqliteStorageReason(fn () => (new SqliteSchemaValidator($connection, $runner))->validate(), 'initialization_incomplete');
    $connection->exec("UPDATE storage_metadata SET state = 'initializing'");
    $connection->exec('DROP INDEX idx_users_enabled');
    sqliteStorageReason(fn () => (new SqliteSchemaValidator($connection, $runner))->validate('initializing'), 'required_index_missing');
    $connection->exec('CREATE INDEX idx_users_enabled ON users(enabled)');
    $connection->exec('DROP TABLE cors_methods');
    sqliteStorageReason(fn () => (new SqliteSchemaValidator($connection, $runner))->validate('initializing'), 'required_table_missing');

    unset($connection);
    $corruptPath = $root . '/corrupt.sqlite';
    file_put_contents($corruptPath, 'not a sqlite database');
    chmod($corruptPath, 0600);
    sqliteStorageReason(fn () => (new SqliteConnectionFactory($configuration($corruptPath)))->openExisting(), 'database_header_invalid');

    echo "SQLite internal storage tests passed.\n";
} finally {
    $remove($root);
}
