<?php

require_once __DIR__ . '/../../InternalStorage/SqliteTransactionManager.php';

abstract class AbstractSqliteRepository
{
    protected readonly SqliteTransactionManager $transactions;

    public function __construct(
        protected readonly PDO $connection,
        ?SqliteTransactionManager $transactions = null
    ) {
        $this->transactions = $transactions ?? new SqliteTransactionManager($connection);
    }

    protected static function boolean(mixed $value): bool
    {
        return (int)$value === 1;
    }

    protected static function storedBoolean(bool $value): int
    {
        return $value ? 1 : 0;
    }

    protected static function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    protected static function decode(string $value): array
    {
        $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new RuntimeException('Invalid SQLite repository document.');
        }
        return $decoded;
    }
}
