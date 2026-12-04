<?php

require_once __DIR__ . '/../Configuration/InternalStorageConfiguration.php';
require_once __DIR__ . '/InternalStorageException.php';

/**
 * Creates only the future internal-control-store connection. It is deliberately
 * independent of DatabaseConnectionManager and every business SQL connection.
 */
final class SqliteConnectionFactory
{
    public const MINIMUM_VERSION = '3.35.0';
    public const BUSY_TIMEOUT_MILLISECONDS = 5000;

    /** @var null|callable(PDO):string */
    private $versionResolver;

    public function __construct(
        private readonly InternalStorageConfiguration $configuration,
        ?callable $versionResolver = null
    ) {
        $this->versionResolver = $versionResolver;
    }

    /** Open an already initialized file. This method never creates a file. */
    public function openExisting(): PDO
    {
        $path = $this->validatedSqlitePath();
        if (!is_file($path) || !is_readable($path)) {
            throw new InternalStorageException('database_missing');
        }
        $this->protectFiles($path);
        $this->assertSqliteHeader($path);
        return $this->connect($path, false);
    }

    /** Open an existing database without changing it or creating sidecar files. */
    public function openExistingReadOnly(): PDO
    {
        $path = $this->validatedSqlitePath();
        if (!is_file($path) || !is_readable($path)) {
            throw new InternalStorageException('database_missing');
        }
        $this->assertProtectedFiles($path);
        $this->assertSqliteHeader($path);
        return $this->connectReadOnly($path, false);
    }

    /** Quiescent inspection mode: never creates WAL shared-memory sidecars. */
    public function openExistingImmutableReadOnly(): PDO
    {
        $path = $this->validatedSqlitePath();
        if (!is_file($path) || !is_readable($path)) {
            throw new InternalStorageException('database_missing');
        }
        $this->assertProtectedFiles($path);
        $this->assertSqliteHeader($path);
        if (is_file($path . '-wal') || is_file($path . '-shm')) {
            throw new InternalStorageException('immutable_inspection_requires_checkpoint');
        }
        return $this->connectReadOnly($path, true);
    }

    /**
     * Explicit initialization entry point. Its name and exclusive-create check
     * make database creation an operator-owned action, never a read side effect.
     */
    public function createForInitialization(): PDO
    {
        $path = $this->validatedSqlitePath();
        $parent = dirname($path);
        if (file_exists($path)) throw new InternalStorageException('database_already_exists');
        if (!is_dir($parent) || !is_writable($parent)) {
            throw new InternalStorageException('storage_parent_unavailable');
        }

        $reservation = @fopen($path, 'x+b');
        if ($reservation === false) throw new InternalStorageException('database_create_failed');
        fclose($reservation);
        @chmod($path, 0600);

        try {
            $pdo = $this->connect($path, true);
            $this->protectFiles($path);
            return $pdo;
        } catch (Throwable $exception) {
            @unlink($path . '-wal');
            @unlink($path . '-shm');
            @unlink($path);
            throw $exception;
        }
    }

    private function validatedSqlitePath(): string
    {
        if ($this->configuration->mode() !== InternalStorageConfiguration::MODE_SQLITE) {
            throw new InternalStorageException('sqlite_not_selected');
        }
        try {
            return $this->configuration->databasePath();
        } catch (InvalidArgumentException $exception) {
            throw new InternalStorageException('unsafe_storage_path', $exception);
        }
    }

    private function connect(string $path, bool $newDatabase): PDO
    {
        if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new InternalStorageException('pdo_sqlite_unavailable');
        }
        try {
            $pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $resolver = $this->versionResolver;
            $version = $resolver === null
                ? (string)$pdo->query('SELECT sqlite_version()')->fetchColumn()
                : (string)$resolver($pdo);
            if (!preg_match('/^\d+\.\d+\.\d+/', $version)
                || version_compare($version, self::MINIMUM_VERSION, '<')) {
                throw new InternalStorageException('sqlite_version_unsupported');
            }

            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = ' . self::BUSY_TIMEOUT_MILLISECONDS);
            $pdo->exec('PRAGMA trusted_schema = OFF');
            $journal = strtolower((string)$pdo->query('PRAGMA journal_mode = WAL')->fetchColumn());
            if ($journal !== 'wal') throw new InternalStorageException('wal_unavailable');
            $pdo->exec('PRAGMA synchronous = FULL');

            if ((int)$pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1
                || (int)$pdo->query('PRAGMA busy_timeout')->fetchColumn() !== self::BUSY_TIMEOUT_MILLISECONDS
                || (int)$pdo->query('PRAGMA synchronous')->fetchColumn() !== 2) {
                throw new InternalStorageException('sqlite_connection_policy_failed');
            }
            $this->protectFiles($path);
            return $pdo;
        } catch (InternalStorageException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new InternalStorageException($newDatabase ? 'database_initialization_failed' : 'database_open_failed', $exception);
        }
    }

    private function connectReadOnly(string $path, bool $immutable): PDO
    {
        if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new InternalStorageException('pdo_sqlite_unavailable');
        }
        $uriPath = str_replace(['%2F', '%3A'], ['/', ':'], rawurlencode(str_replace('\\', '/', $path)));
        try {
            $pdo = new PDO('sqlite:file:' . $uriPath . '?mode=ro' . ($immutable ? '&immutable=1' : ''), null, null, [
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec('PRAGMA query_only = ON');
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = ' . self::BUSY_TIMEOUT_MILLISECONDS);
            if ((int)$pdo->query('PRAGMA query_only')->fetchColumn() !== 1) {
                throw new InternalStorageException('sqlite_read_only_policy_failed');
            }
            return $pdo;
        } catch (InternalStorageException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new InternalStorageException('database_open_failed', $exception);
        }
    }

    private function assertSqliteHeader(string $path): void
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) throw new InternalStorageException('database_unreadable');
        try {
            $header = fread($handle, 16);
        } finally {
            fclose($handle);
        }
        if ($header !== "SQLite format 3\0") throw new InternalStorageException('database_header_invalid');
    }

    private function protectFiles(string $path): void
    {
        foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
            if (!is_file($file)) continue;
            @chmod($file, 0600);
            if (PHP_OS_FAMILY !== 'Windows') {
                clearstatcache(true, $file);
                $permissions = @fileperms($file);
                if (!is_int($permissions) || ($permissions & 0077) !== 0) {
                    throw new InternalStorageException('storage_permissions_unsafe');
                }
            }
        }
    }

    private function assertProtectedFiles(string $path): void
    {
        if (PHP_OS_FAMILY === 'Windows') return;
        foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
            if (!is_file($file)) continue;
            clearstatcache(true, $file);
            $permissions = @fileperms($file);
            if (!is_int($permissions) || ($permissions & 0077) !== 0) {
                throw new InternalStorageException('storage_permissions_unsafe');
            }
        }
    }
}
