<?php

require_once __DIR__ . '/../../Configuration/InternalStorageConfiguration.php';
require_once __DIR__ . '/../InternalStorageException.php';

/** Strict existing-file path policy shared by runtime composition and inspection. */
final class SqliteRuntimePathValidator
{
    public function configuration(string $requested): InternalStorageConfiguration
    {
        $configuration = new InternalStorageConfiguration([
            InternalStorageConfiguration::MODE_ENVIRONMENT_VARIABLE => InternalStorageConfiguration::MODE_SQLITE,
            InternalStorageConfiguration::PATH_ENVIRONMENT_VARIABLE => $requested,
            'GENERIC_APP_ENV' => 'production',
        ]);
        try { $path = $configuration->databasePath(); }
        catch (Throwable $exception) { throw new InternalStorageException('unsafe_storage_path', $exception); }
        if (!file_exists($path)) throw new InternalStorageException('database_missing');
        if (is_link($path) || !is_file($path) || $this->containsSymlink(dirname($path))) {
            throw new InternalStorageException('unsafe_storage_path');
        }
        $resolved = realpath($path);
        if ($resolved === false || $resolved !== $path) throw new InternalStorageException('unsafe_storage_path');
        if (PHP_OS_FAMILY !== 'Windows') {
            $parentPermissions = @fileperms(dirname($path));
            if (!is_int($parentPermissions) || ($parentPermissions & 0077) !== 0) {
                throw new InternalStorageException('storage_permissions_unsafe');
            }
        }
        return $configuration;
    }

    private function containsSymlink(string $path): bool
    {
        $current = $path;
        while ($current !== dirname($current)) {
            if (is_link($current)) return true;
            $current = dirname($current);
        }
        return is_link($current);
    }
}
