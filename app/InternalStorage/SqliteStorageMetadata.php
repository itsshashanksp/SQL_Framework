<?php

require_once __DIR__ . '/InternalStorageException.php';

/** Validated, secret-free identity and lifecycle metadata for one store. */
final class SqliteStorageMetadata
{
    public const STATES = ['initializing', 'shadow', 'cutover_ready', 'active', 'failed'];

    public function __construct(
        public readonly int $schemaVersion,
        public readonly string $state,
        public readonly int $generation,
        public readonly string $databaseId,
        public readonly ?string $installationId,
        public readonly ?string $authorityId,
        public readonly ?int $activationGeneration,
        public readonly ?string $activatedAt
    ) {}

    public static function load(PDO $connection, ?string $expectedDatabaseId = null): self
    {
        $rows = $connection->query(<<<'SQL'
SELECT storage_format_version, state, generation, database_id, installation_id,
       authority_id, activation_generation, activated_at
FROM storage_metadata
SQL)->fetchAll();
        if (count($rows) !== 1) throw new InternalStorageException('storage_identity_missing_or_duplicated');
        $row = $rows[0];
        $databaseId = (string)($row['database_id'] ?? '');
        if (!self::hexIdentifier($databaseId, 64)) throw new InternalStorageException('database_identity_invalid');
        if ($expectedDatabaseId !== null && (!self::hexIdentifier($expectedDatabaseId, 64)
            || !hash_equals($expectedDatabaseId, $databaseId))) {
            throw new InternalStorageException('database_identity_mismatch');
        }
        $schemaVersion = self::integer($row['storage_format_version'] ?? null, 'storage_schema_version_invalid');
        if ($schemaVersion < 1) throw new InternalStorageException('storage_schema_version_invalid');
        $state = (string)($row['state'] ?? '');
        if (!in_array($state, self::STATES, true)) throw new InternalStorageException('storage_lifecycle_invalid');
        $generation = self::integer($row['generation'] ?? null, 'storage_generation_invalid');
        if ($generation < 0) throw new InternalStorageException('storage_generation_invalid');
        $installationId = self::optionalIdentifier($row['installation_id'] ?? null, 64, 'installation_identity_invalid');
        $authorityId = self::optionalIdentifier($row['authority_id'] ?? null, 32, 'authority_identity_invalid');
        $activationGeneration = $row['activation_generation'] === null
            ? null : self::integer($row['activation_generation'], 'activation_generation_invalid');
        if ($activationGeneration !== null && ($activationGeneration < 0 || $activationGeneration > $generation)) {
            throw new InternalStorageException('activation_generation_invalid');
        }
        $activatedAt = $row['activated_at'] === null ? null : (string)$row['activated_at'];
        if ($activatedAt !== null && !self::timestamp($activatedAt)) {
            throw new InternalStorageException('activation_timestamp_invalid');
        }
        if ($state === 'active' && ($installationId === null || $authorityId === null
            || $activationGeneration === null || $activatedAt === null)) {
            throw new InternalStorageException('activation_metadata_incomplete');
        }
        if ($state !== 'active' && ($authorityId !== null || $activationGeneration !== null || $activatedAt !== null)) {
            throw new InternalStorageException('activation_metadata_unexpected');
        }
        if (in_array($state, ['shadow', 'cutover_ready', 'active'], true) && $installationId === null) {
            throw new InternalStorageException('installation_identity_missing');
        }
        return new self($schemaVersion, $state, $generation, $databaseId,
            $installationId, $authorityId, $activationGeneration, $activatedAt);
    }

    public function requireOperational(): void
    {
        if ($this->state !== 'active') throw new InternalStorageException(
            in_array($this->state, ['initializing', 'cutover_ready'], true)
                ? 'initialization_incomplete' : 'storage_not_operational'
        );
    }

    private static function optionalIdentifier(mixed $value, int $length, string $reason): ?string
    {
        if ($value === null) return null;
        $value = (string)$value;
        if (!self::hexIdentifier($value, $length)) throw new InternalStorageException($reason);
        return $value;
    }

    private static function hexIdentifier(string $value, int $length): bool
    {
        return strlen($value) === $length && preg_match('/^[a-f0-9]+$/D', $value) === 1;
    }

    private static function integer(mixed $value, string $reason): int
    {
        if (is_int($value)) return $value;
        if (!is_string($value) || preg_match('/^(0|[1-9][0-9]*)$/D', $value) !== 1
            || strlen($value) > strlen((string)PHP_INT_MAX)
            || (strlen($value) === strlen((string)PHP_INT_MAX) && strcmp($value, (string)PHP_INT_MAX) > 0)) {
            throw new InternalStorageException($reason);
        }
        return (int)$value;
    }

    private static function timestamp(?string $value): bool
    {
        if ($value === null || $value === '') return false;
        try { return (new DateTimeImmutable($value))->format(DATE_ATOM) === $value; }
        catch (Throwable) { return false; }
    }
}
