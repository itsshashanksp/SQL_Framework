<?php

final class SchemaMigration
{
    /** @param list<string> $statements */
    public function __construct(
        public readonly int $version,
        public readonly string $name,
        public readonly array $statements
    ) {
        if ($version < 1 || trim($name) === '' || $statements === []) {
            throw new InvalidArgumentException('Invalid SQLite schema migration.');
        }
    }

    public function checksum(): string
    {
        $payload = json_encode([$this->version, $this->name, $this->statements], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return hash('sha256', $payload);
    }
}
