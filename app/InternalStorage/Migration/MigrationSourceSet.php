<?php

require_once __DIR__ . '/MigrationException.php';

final class MigrationSourceSet
{
    public const DOMAINS = [
        'installation', 'users', 'apiKeys', 'authorization', 'admin',
        'databaseRegistry', 'databaseAvailability', 'applicationRuntime',
    ];

    /** @param array<string,string> $paths */
    public function __construct(private readonly array $paths)
    {
        if (array_keys($paths) !== self::DOMAINS || count(array_unique($paths)) !== count(self::DOMAINS)) {
            throw new MigrationException('source_set_invalid');
        }
        foreach ($paths as $path) {
            if (!is_string($path) || !$this->absolute($path) || str_contains($path, "\0")) {
                throw new MigrationException('source_path_invalid');
            }
        }
    }

    /** @return array<string,string> */
    public function paths(): array
    {
        return $this->paths;
    }

    private function absolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
