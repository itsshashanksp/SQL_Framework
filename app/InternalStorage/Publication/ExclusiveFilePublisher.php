<?php

require_once __DIR__ . '/../InternalStorageException.php';

/** Exclusive, same-directory publication for authenticated control documents. */
final class ExclusiveFilePublisher
{
    public function publish(string $destination, string $contents): array
    {
        $this->validateDestination($destination);
        $temporary = dirname($destination) . DIRECTORY_SEPARATOR . '.' . basename($destination)
            . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $published = false;
        try {
            $handle = @fopen($temporary, 'x+b');
            if ($handle === false) throw new InternalStorageException('publication_staging_failed');
            @chmod($temporary, 0600);
            try {
                $offset = 0;
                while ($offset < strlen($contents)) {
                    $written = fwrite($handle, substr($contents, $offset));
                    if (!is_int($written) || $written < 1) throw new InternalStorageException('publication_write_failed');
                    $offset += $written;
                }
                if (!fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
                    throw new InternalStorageException('publication_sync_failed');
                }
            } finally { fclose($handle); }
            if (!@link($temporary, $destination)) {
                throw new InternalStorageException(file_exists($destination) || is_link($destination)
                    ? 'publication_destination_exists' : 'publication_link_failed');
            }
            $published = true;
            @chmod($destination, 0600);
            $directorySynced = $this->syncDirectory(dirname($destination));
            @unlink($temporary);
            return [
                'fingerprint'=>hash('sha256', $contents),
                'directorySynced'=>$directorySynced,
                'published'=>true,
            ];
        } catch (Throwable $exception) {
            @unlink($temporary);
            if ($published) @unlink($destination);
            if ($exception instanceof InternalStorageException) throw $exception;
            throw new InternalStorageException('publication_failed', $exception);
        }
    }

    private function validateDestination(string $path): void
    {
        $absolute = PHP_OS_FAMILY === 'Windows'
            ? preg_match('/^[A-Za-z]:[\\\\\/]/D', $path) === 1
            : str_starts_with($path, '/');
        if (!$absolute || str_contains($path, "\0") || str_contains($path, '://')
            || preg_match('~(^|[\\\\/])\.\.?([\\\\/]|$)~', $path) === 1
            || file_exists($path) || is_link($path)) {
            throw new InternalStorageException(file_exists($path) || is_link($path)
                ? 'publication_destination_exists' : 'publication_path_unsafe');
        }
        $parent = dirname($path);
        if (!is_dir($parent) || !is_writable($parent) || $this->containsSymlink($parent)) {
            throw new InternalStorageException('publication_path_unsafe');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            $permissions = @fileperms($parent);
            if (!is_int($permissions) || ($permissions & 0077) !== 0) {
                throw new InternalStorageException('publication_permissions_unsafe');
            }
        }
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

    private function syncDirectory(string $directory): ?bool
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('fsync')) return null;
        $handle = @fopen($directory, 'rb');
        if ($handle === false) throw new InternalStorageException('publication_directory_sync_unavailable');
        try {
            if (!@fsync($handle)) throw new InternalStorageException('publication_directory_sync_failed');
        } finally { fclose($handle); }
        return true;
    }
}
