<?php

require_once __DIR__ . '/OfflineMaintenanceEvidence.php';

/** Holds the caller-provided exclusive maintenance lock for the whole operation. */
final class OfflineMaintenanceLease
{
    private function __construct(private $handle, public readonly OfflineMaintenanceEvidence $evidence) {}

    public static function acquire(string $lockPath, string $evidencePath, string $key): self
    {
        $absolute = PHP_OS_FAMILY === 'Windows'
            ? preg_match('/^[A-Za-z]:[\\\\\/]/D', $lockPath) === 1
            : str_starts_with($lockPath, '/');
        if (!$absolute || str_contains($lockPath, "\0") || str_contains($lockPath, '://')
            || preg_match('~(^|[\\\\/])\.\.?([\\\\/]|$)~', $lockPath) === 1
            || !is_file($lockPath) || is_link($lockPath) || self::containsSymlink(dirname($lockPath))) {
            throw new MigrationException('maintenance_lock_invalid');
        }
        $stat = @lstat($lockPath);
        if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
            throw new MigrationException('maintenance_lock_invalid');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            if ((($stat['mode'] ?? 0) & 0077) !== 0) throw new MigrationException('maintenance_lock_permissions_unsafe');
        }
        $handle = @fopen($lockPath, 'rb');
        $opened = is_resource($handle) ? fstat($handle) : false;
        if ($handle === false || !is_array($opened)
            || ($opened['dev'] ?? null) !== ($stat['dev'] ?? null)
            || ($opened['ino'] ?? null) !== ($stat['ino'] ?? null)
            || !@flock($handle, LOCK_EX | LOCK_NB)) {
            if (is_resource($handle)) fclose($handle);
            throw new MigrationException('maintenance_ownership_unavailable');
        }
        try {
            $contents = stream_get_contents($handle);
            if (!is_string($contents) || preg_match('/^[a-f0-9]{32}\n?$/D', $contents) !== 1) {
                throw new MigrationException('maintenance_lock_invalid');
            }
            $evidence = OfflineMaintenanceEvidence::read($evidencePath, $key, $contents);
            if (!hash_equals(trim($contents), $evidence->ownershipId())) {
                throw new MigrationException('maintenance_ownership_mismatch');
            }
            return new self($handle, $evidence);
        } catch (Throwable $exception) {
            flock($handle, LOCK_UN); fclose($handle);
            throw $exception;
        }
    }

    public function release(): void
    {
        if (!is_resource($this->handle)) return;
        @flock($this->handle, LOCK_UN); fclose($this->handle); $this->handle = null;
    }

    public function __destruct() { $this->release(); }

    private static function containsSymlink(string $path): bool
    {
        $current=$path;
        while($current!==dirname($current)){if(is_link($current))return true;$current=dirname($current);}
        return is_link($current);
    }
}
