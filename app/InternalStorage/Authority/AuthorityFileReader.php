<?php

require_once dirname(__DIR__) . '/InternalStorageException.php';

/** Read-only, local-file authority input. It never creates or modifies files. */
final class AuthorityFileReader
{
    public const MAXIMUM_BYTES = 16384;

    public function read(string $path): string
    {
        if (!$this->absolute($path) || str_contains($path, "\0") || str_contains($path, '://')
            || preg_match('~(^|[\\\\/])\.\.?([\\\\/]|$)~', $path) === 1
            || $this->containsSymlink($path)) {
            throw new InternalStorageException('authority_path_unsafe');
        }
        $resolvedParent = realpath(dirname($path));
        $resolved = realpath($path);
        if ($resolvedParent === false || $resolved === false
            || $resolved !== rtrim($resolvedParent, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($path)
            || is_link($path) || !is_file($resolved)) {
            throw new InternalStorageException('authority_path_unsafe');
        }
        $stat = @lstat($resolved);
        if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000
            || ($stat['size'] ?? -1) < 1 || $stat['size'] > self::MAXIMUM_BYTES) {
            throw new InternalStorageException('authority_record_size_invalid');
        }
        if (PHP_OS_FAMILY !== 'Windows' && (($stat['mode'] ?? 0) & 0077) !== 0) {
            throw new InternalStorageException('authority_permissions_unsafe');
        }
        $handle = @fopen($resolved, 'rb');
        if ($handle === false) throw new InternalStorageException('authority_record_unreadable');
        try {
            $opened = fstat($handle);
            if (!is_array($opened) || ($opened['dev'] ?? null) !== ($stat['dev'] ?? null)
                || ($opened['ino'] ?? null) !== ($stat['ino'] ?? null)) {
                throw new InternalStorageException('authority_path_unsafe');
            }
            if (!flock($handle, LOCK_SH)) throw new InternalStorageException('authority_record_unreadable');
            $contents = stream_get_contents($handle, self::MAXIMUM_BYTES + 1);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
        if (!is_string($contents) || strlen($contents) > self::MAXIMUM_BYTES) {
            throw new InternalStorageException('authority_record_size_invalid');
        }
        return $contents;
    }

    private function absolute(string $path): bool
    {
        return $path !== '' && ($path[0] === '/' || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1);
    }

    private function containsSymlink(string $path): bool
    {
        if (PHP_OS_FAMILY === 'Windows') return is_link($path);
        $current = '';
        foreach (explode('/', trim($path, '/')) as $part) {
            if ($part === '') continue;
            $current .= '/' . $part;
            if (is_link($current)) return true;
        }
        return false;
    }
}
