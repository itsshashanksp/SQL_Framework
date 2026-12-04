<?php

require_once __DIR__ . '/MigrationSourceSet.php';
require_once __DIR__ . '/MigrationSnapshot.php';

/** Captures all explicitly supplied JSON files while holding their I/O locks. */
final class JsonSnapshotCapture
{
    public function capture(MigrationSourceSet $sources): MigrationSnapshot
    {
        $locks = [];
        $ordered = $sources->paths();
        $lockOrder = $ordered;
        asort($lockOrder, SORT_STRING);
        try {
            foreach ($lockOrder as $path) {
                $directory = dirname($path);
                $lockPath = $path . '.io.lock';
                if (!is_dir($directory) || is_link($directory) || !is_file($path)) throw new MigrationException('source_missing');
                if (is_link($path) || is_link($lockPath)) throw new MigrationException('source_path_unsafe');
                $lock = @fopen($lockPath, 'c');
                if ($lock === false || is_link($lockPath) || !@flock($lock, LOCK_SH)) throw new MigrationException('source_lock_unavailable');
                $locks[] = $lock;
                @chmod($lockPath, 0600);
                if (PHP_OS_FAMILY !== 'Windows') {
                    clearstatcache(true, $lockPath);$permissions = @fileperms($lockPath);$owner = @fileowner($lockPath);
                    if (!is_int($permissions) || ($permissions & 0077) !== 0
                        || (function_exists('posix_geteuid') && $owner !== posix_geteuid())) {
                        throw new MigrationException('source_lock_permissions_unsafe');
                    }
                }
            }

            $documents = [];
            $fingerprints = [];
            foreach ($ordered as $domain => $path) {
                if (is_link($path)) throw new MigrationException('source_path_unsafe');
                $contents = @file_get_contents($path);
                if (!is_string($contents)) throw new MigrationException('source_read_failed');
                try {
                    $value = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
                } catch (Throwable $exception) {
                    throw new MigrationException('source_json_invalid', $exception);
                }
                if (!is_array($value) || array_is_list($value)) throw new MigrationException('source_json_invalid');
                $documents[$domain] = $value;
                $fingerprints[$domain] = hash('sha256', $contents);
            }
            $encoded = json_encode($fingerprints, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            return new MigrationSnapshot($documents, $fingerprints, hash('sha256', $encoded));
        } finally {
            foreach (array_reverse($locks) as $lock) {
                @flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }
}
