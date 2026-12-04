<?php

require_once __DIR__ . '/AbstractSqliteRepository.php';
require_once __DIR__ . '/../Contracts/InstallationStorage.php';
require_once __DIR__ . '/../../Repositories/InstallationRepository.php';

final class SqliteInstallationRepository extends AbstractSqliteRepository implements InstallationStorage
{
    public function load(): array
    {
        $row = $this->connection->query('SELECT installation_id, initialized FROM installation WHERE singleton_id = 1')->fetch();
        $configuration = is_array($row) ? [
            'version' => 1,
            'installationId' => (string)$row['installation_id'],
            'initialized' => self::boolean($row['initialized']),
        ] : [];
        $this->validate($configuration);
        return $configuration;
    }

    public function save(array $configuration): void
    {
        $this->validate($configuration);
        $this->transactions->write(function (PDO $connection) use ($configuration): void {
            $statement = $connection->prepare(<<<'SQL'
INSERT INTO installation (singleton_id, installation_id, initialized, created_at, updated_at)
VALUES (1, :installation_id, :initialized, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
ON CONFLICT(singleton_id) DO UPDATE SET installation_id = excluded.installation_id,
initialized = excluded.initialized, updated_at = CURRENT_TIMESTAMP
SQL);
            $statement->execute([
                'installation_id' => $configuration['installationId'],
                'initialized' => self::storedBoolean($configuration['initialized']),
            ]);
            $metadata = $connection->prepare(
                'UPDATE storage_metadata SET installation_id = :installation_id WHERE singleton_id = 1 AND (installation_id IS NULL OR installation_id = :installation_id)'
            );
            $metadata->execute(['installation_id' => $configuration['installationId']]);
            if ($metadata->rowCount() !== 1) throw new InternalStorageException('installation_identity_mismatch');
        });
    }

    public function validate(array $configuration): void
    {
        (new InstallationRepository('/dev/null'))->validate($configuration);
    }
}
