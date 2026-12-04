<?php

require_once __DIR__ . '/SqliteBackupException.php';

/** Creates a committed, transactionally consistent snapshot without checkpointing the source. */
final class SqliteOnlineBackup
{
    public function snapshot(string $sourcePath, string $destinationPath): void
    {
        if (!class_exists('SQLite3') || !method_exists('SQLite3', 'backup')) {
            throw new SqliteBackupException('sqlite_online_backup_unavailable');
        }
        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new SqliteBackupException('backup_source_unavailable');
        }
        if (file_exists($destinationPath)) throw new SqliteBackupException('snapshot_destination_exists');
        $parent = dirname($destinationPath);
        if (!is_dir($parent) || !is_writable($parent)) throw new SqliteBackupException('snapshot_parent_unavailable');

        $source = null;
        $destination = null;
        $complete = false;
        try {
            $source = new SQLite3($sourcePath, SQLITE3_OPEN_READONLY);
            $source->enableExceptions(true);
            $source->busyTimeout(5000);
            $destination = new SQLite3($destinationPath, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
            $destination->enableExceptions(true);
            $destination->busyTimeout(5000);
            @chmod($destinationPath, 0600);
            if (!$source->backup($destination)) throw new SqliteBackupException('sqlite_online_backup_failed');
            $destination->close();
            $destination = null;
            $source->close();
            $source = null;
            @chmod($destinationPath, 0600);
            if (PHP_OS_FAMILY !== 'Windows') {
                clearstatcache(true, $destinationPath);
                if ((@fileperms($destinationPath) & 0077) !== 0) {
                    throw new SqliteBackupException('snapshot_permissions_unsafe');
                }
            }
            $complete = true;
        } catch (SqliteBackupException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new SqliteBackupException('sqlite_online_backup_failed', $exception);
        } finally {
            if ($destination instanceof SQLite3) $destination->close();
            if ($source instanceof SQLite3) $source->close();
            if (!$complete) @unlink($destinationPath);
        }
    }
}
