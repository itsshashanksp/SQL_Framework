<?php

require_once __DIR__ . '/../../config/constants.php';

/**
 * Configuration and path policy for the future internal SQLite store.
 *
 * Phase 3.1 is diagnostic only: this class never creates a directory, opens a
 * SQLite connection, or changes the active JSON repository implementation.
 */
final class InternalStorageConfiguration
{
    public const MODE_ENVIRONMENT_VARIABLE = 'GENERIC_INTERNAL_STORAGE';
    public const PATH_ENVIRONMENT_VARIABLE = 'GENERIC_INTERNAL_DATABASE_PATH';
    public const MODE_JSON = 'json';
    public const MODE_SQLITE = 'sqlite';
    public const DEFAULT_RELATIVE_PATH = 'storage/database/runtime.sqlite';

    private array $environment;
    private string $root;
    private string $operatingSystem;
    private array $publicRoots;

    public function __construct(
        ?array $environment = null,
        ?string $root = null,
        ?string $operatingSystem = null,
        ?array $publicRoots = null
    ) {
        $this->environment = $environment ?? self::environment();
        $this->root = rtrim($root ?? ROOT_PATH, '/\\');
        $this->operatingSystem = $operatingSystem ?? PHP_OS_FAMILY;
        $this->publicRoots = $publicRoots ?? $this->defaultPublicRoots();
    }

    public function mode(): string
    {
        $configured = trim((string)($this->environment[self::MODE_ENVIRONMENT_VARIABLE] ?? ''));
        $mode = $configured === '' ? self::MODE_JSON : strtolower($configured);
        if (!in_array($mode, [self::MODE_JSON, self::MODE_SQLITE], true)) {
            throw new InvalidArgumentException('Internal storage mode must be json or sqlite.');
        }
        return $mode;
    }

    public function isProduction(): bool
    {
        return strtolower(trim((string)($this->environment['GENERIC_APP_ENV'] ?? 'development'))) === 'production';
    }

    public function pathIsExplicit(): bool
    {
        return trim((string)($this->environment[self::PATH_ENVIRONMENT_VARIABLE] ?? '')) !== '';
    }

    /** Resolve and validate the future SQLite path without creating it. */
    public function databasePath(): string
    {
        $configured = trim((string)($this->environment[self::PATH_ENVIRONMENT_VARIABLE] ?? ''));
        if ($configured === '') {
            if ($this->isProduction()) {
                throw new InvalidArgumentException('Production SQLite storage requires an explicit absolute database path.');
            }
            $configured = $this->root . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, self::DEFAULT_RELATIVE_PATH);
        }

        $normalized = $this->normalizeAbsolutePath($configured);
        $this->assertSafeTarget($normalized);
        return $normalized;
    }

    /**
     * A path report safe for runtime/API diagnostics. It deliberately omits
     * the configured path and exposes only capability booleans and reason codes.
     */
    public function pathReport(): array
    {
        $explicit = $this->pathIsExplicit();
        if (!$explicit && $this->isProduction()) {
            return [
                'configured' => false,
                'valid' => false,
                'supportedLocation' => false,
                'parentExists' => null,
                'parentWritable' => null,
                'reason' => 'explicit_absolute_path_required',
            ];
        }
        try {
            $path = $this->databasePath();
            $parent = dirname($path);
            $parentExists = is_dir($parent);
            return [
                'configured' => $explicit,
                'valid' => true,
                'supportedLocation' => true,
                'parentExists' => $parentExists,
                'parentWritable' => $parentExists ? is_writable($parent) : null,
                'reason' => null,
            ];
        } catch (InvalidArgumentException $exception) {
            return [
                'configured' => $explicit,
                'valid' => false,
                'supportedLocation' => false,
                'parentExists' => null,
                'parentWritable' => null,
                'reason' => self::pathFailureReason($exception->getMessage()),
            ];
        }
    }

    private static function environment(): array
    {
        $values = [];
        foreach ([self::MODE_ENVIRONMENT_VARIABLE, self::PATH_ENVIRONMENT_VARIABLE, 'GENERIC_APP_ENV'] as $name) {
            $value = getenv($name);
            if ($value !== false) $values[$name] = $value;
        }
        return $values;
    }

    private function normalizeAbsolutePath(string $path): string
    {
        if ($path === '' || str_contains($path, "\0") || preg_match('#^[a-z][a-z0-9+.-]*://#i', $path) === 1) {
            throw new InvalidArgumentException('Internal database path is unsafe.');
        }
        if (preg_match('#^(?:\\\\|//)#', $path) === 1) {
            throw new InvalidArgumentException('Network-share SQLite storage is unsupported.');
        }

        if ($this->operatingSystem === 'Windows') {
            if (preg_match('#^[A-Za-z]:[\\\\/]#', $path) !== 1) {
                throw new InvalidArgumentException('Internal database path must be absolute.');
            }
            $path = str_replace('/', '\\', $path);
            $drive = strtoupper(substr($path, 0, 2));
            $segments = explode('\\', substr($path, 3));
            $this->assertSafeSegments($segments, true);
            return $drive . '\\' . implode('\\', $segments);
        }

        if (!str_starts_with($path, '/') || str_contains($path, '\\')) {
            throw new InvalidArgumentException('Internal database path must be absolute.');
        }
        $segments = explode('/', substr($path, 1));
        $this->assertSafeSegments($segments, false);
        return '/' . implode('/', $segments);
    }

    private function assertSafeSegments(array $segments, bool $windows): void
    {
        if ($segments === [] || end($segments) === '') {
            throw new InvalidArgumentException('Internal database path must identify a file.');
        }
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('Internal database path traversal is not allowed.');
            }
            if ($windows) {
                if (str_contains($segment, ':') || preg_match('/[<>"|?*]/', $segment) === 1) {
                    throw new InvalidArgumentException('Internal database path is unsafe.');
                }
                $base = strtoupper((string)preg_replace('/\..*$/', '', rtrim($segment, ' .')));
                if (preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$/', $base) === 1) {
                    throw new InvalidArgumentException('Internal database path is unsafe.');
                }
            }
        }
    }

    private function assertSafeTarget(string $path): void
    {
        if (is_dir($path)) {
            throw new InvalidArgumentException('Internal database path must identify a file.');
        }
        $comparisonPath = $this->canonicalPathForComparison($path);
        foreach ($this->publicRoots as $root) {
            if (!is_string($root) || trim($root) === '') continue;
            try {
                $normalizedRoot = $this->canonicalPathForComparison(
                    $this->normalizeAbsolutePathForComparison($root)
                );
            } catch (InvalidArgumentException) {
                continue;
            }
            if ($this->pathIsInside($comparisonPath, $normalizedRoot)) {
                throw new InvalidArgumentException('Internal database path must not be web-accessible.');
            }
        }
    }

    /** Resolve an existing ancestor so a symlink cannot bypass web-root checks. */
    private function canonicalPathForComparison(string $path): string
    {
        if ($this->operatingSystem !== PHP_OS_FAMILY) return $path;
        $remaining = [];
        $probe = $path;
        while (!file_exists($probe) && !is_link($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) return $path;
            array_unshift($remaining, basename($probe));
            $probe = $parent;
        }
        $resolved = realpath($probe);
        if ($resolved === false) return $path;
        return $remaining === [] ? $resolved
            : rtrim($resolved, '/\\') . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $remaining);
    }

    private function normalizeAbsolutePathForComparison(string $path): string
    {
        $separator = $this->operatingSystem === 'Windows' ? '\\' : '/';
        $suffix = $separator . '__root__';
        $normalized = $this->normalizeAbsolutePath(rtrim($path, '/\\') . $suffix);
        return substr($normalized, 0, -strlen($suffix));
    }

    private function pathIsInside(string $path, string $directory): bool
    {
        $separator = $this->operatingSystem === 'Windows' ? '\\' : '/';
        $path = rtrim($path, '/\\');
        $directory = rtrim($directory, '/\\');
        if ($this->operatingSystem === 'Windows') {
            $path = strtolower($path);
            $directory = strtolower($directory);
        }
        return $path === $directory || str_starts_with($path, $directory . $separator);
    }

    private function defaultPublicRoots(): array
    {
        $roots = [
            $this->root . DIRECTORY_SEPARATOR . 'api',
            $this->root . DIRECTORY_SEPARATOR . 'admin',
            $this->root . DIRECTORY_SEPARATOR . 'sqlparser',
        ];
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        if (is_string($documentRoot) && trim($documentRoot) !== '') $roots[] = trim($documentRoot);
        return array_values(array_unique($roots));
    }

    private static function pathFailureReason(string $message): string
    {
        return match ($message) {
            'Production SQLite storage requires an explicit absolute database path.' => 'explicit_absolute_path_required',
            'Internal database path must be absolute.' => 'absolute_path_required',
            'Network-share SQLite storage is unsupported.' => 'network_share_unsupported',
            'Internal database path must not be web-accessible.' => 'web_accessible_path_rejected',
            'Internal database path traversal is not allowed.' => 'path_traversal_rejected',
            'Internal database path must identify a file.' => 'file_path_required',
            default => 'unsafe_path_rejected',
        };
    }
}
