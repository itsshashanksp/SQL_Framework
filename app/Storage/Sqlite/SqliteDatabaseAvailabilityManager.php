<?php

require_once __DIR__ . '/AbstractSqliteRepository.php';
require_once __DIR__ . '/../Contracts/DatabaseAvailabilityStorage.php';
require_once __DIR__ . '/../Contracts/DatabaseRegistryStorage.php';
require_once __DIR__ . '/../../Database/DatabaseRegistry.php';
require_once __DIR__ . '/../../Runtime/DatabaseAvailabilityManager.php';

final class SqliteDatabaseAvailabilityManager extends AbstractSqliteRepository implements DatabaseAvailabilityStorage
{
    public function __construct(PDO $connection, ?SqliteTransactionManager $transactions = null, private readonly ?DatabaseRegistryStorage $registry = null)
    {
        parent::__construct($connection, $transactions);
    }

    public function status(?string $databaseId = null): array
    {
        $databaseId = $this->databaseId($databaseId);
        $statement = $this->connection->prepare('SELECT available, updated_at FROM database_availability WHERE database_id = :id');
        $statement->execute(['id'=>$databaseId]);
        $row = $statement->fetch();
        return ['version'=>DatabaseAvailabilityManager::VERSION, 'database'=>$databaseId,
            'available'=>is_array($row) && self::boolean($row['available']),
            'updatedAt'=>is_array($row) ? $row['updated_at'] : null];
    }

    public function available(?string $databaseId = null): bool
    {
        return $this->status($databaseId)['available'];
    }

    public function setAvailable(bool $available, ?string $databaseId = null): array
    {
        $databaseId = $this->databaseId($databaseId);
        return $this->transactions->write(function (PDO $connection) use ($available, $databaseId): array {
            $now = gmdate(DATE_ATOM);
            $statement = $connection->prepare(<<<'SQL'
INSERT INTO database_availability (database_id, available, updated_at)
VALUES (:id, :available, :updated_at)
ON CONFLICT(database_id) DO UPDATE SET available=excluded.available, updated_at=excluded.updated_at
SQL);
            $statement->execute(['id'=>$databaseId, 'available'=>self::storedBoolean($available), 'updated_at'=>$now]);
            return ['version'=>DatabaseAvailabilityManager::VERSION, 'database'=>$databaseId,
                'available'=>$available, 'updatedAt'=>$now];
        });
    }

    public function forget(string $databaseId): void
    {
        if (!DatabaseRegistry::isValidId($databaseId)) throw new InvalidArgumentException('Invalid database id.');
        $this->transactions->write(function (PDO $connection) use ($databaseId): void {
            $statement = $connection->prepare('DELETE FROM database_availability WHERE database_id = :id');
            $statement->execute(['id'=>$databaseId]);
        });
    }

    public function importState(array $state): void
    {
        if (!DatabaseAvailabilityManager::isValidState($state) || $state['version'] !== DatabaseAvailabilityManager::VERSION) {
            throw new RuntimeException('Invalid database availability state.');
        }
        $this->transactions->write(function (PDO $connection) use ($state): void {
            $connection->exec('DELETE FROM database_availability');
            $statement = $connection->prepare(
                'INSERT INTO database_availability (database_id, available, updated_at) VALUES (:id, :available, :updated_at)'
            );
            foreach ($state['databases'] as $id => $value) {
                $statement->execute(['id'=>$id, 'available'=>self::storedBoolean($value['available']), 'updated_at'=>$value['updatedAt']]);
            }
        });
    }

    public function exportState(): array
    {
        $databases = [];
        foreach ($this->connection->query('SELECT database_id, available, updated_at FROM database_availability ORDER BY rowid')->fetchAll() as $row) {
            $databases[(string)$row['database_id']] = [
                'available'=>self::boolean($row['available']), 'updatedAt'=>$row['updated_at'],
            ];
        }
        return ['version'=>DatabaseAvailabilityManager::VERSION, 'databases'=>$databases];
    }

    private function databaseId(?string $databaseId): string
    {
        if ($databaseId === null) return $this->registry?->defaultDatabaseId() ?? DatabaseRegistry::DEFAULT_ID;
        if (!DatabaseRegistry::isValidId($databaseId)) throw new InvalidArgumentException('Invalid database id.');
        return $databaseId;
    }
}
