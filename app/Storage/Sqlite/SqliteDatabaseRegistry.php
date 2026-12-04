<?php

require_once __DIR__ . '/AbstractSqliteRepository.php';
require_once __DIR__ . '/../Contracts/DatabaseRegistryStorage.php';
require_once __DIR__ . '/../../Database/DatabaseRegistry.php';
require_once __DIR__ . '/../../Database/DatabaseRegistryMigrator.php';
require_once __DIR__ . '/../../Security/DatabaseConfigurationResolver.php';

final class SqliteDatabaseRegistry extends AbstractSqliteRepository implements DatabaseRegistryStorage
{
    private ?DatabaseCredentialEncryption $encryption;

    public function __construct(PDO $connection, ?SqliteTransactionManager $transactions = null, ?DatabaseCredentialEncryption $encryption = null)
    {
        parent::__construct($connection, $transactions);
        $this->encryption = $encryption;
    }

    public function source(): string
    {
        $count = (int)$this->connection->query(
            'SELECT (SELECT COUNT(*) FROM database_server_profiles) + (SELECT COUNT(*) FROM logical_databases) + (SELECT COUNT(*) FROM database_registry_settings)'
        )->fetchColumn();
        return $count > 0 ? DatabaseRegistry::SOURCE_REGISTRY : DatabaseRegistry::SOURCE_NONE;
    }

    public function fingerprint(): ?string
    {
        if ($this->source() === DatabaseRegistry::SOURCE_NONE) return null;
        return DatabaseRegistry::SOURCE_REGISTRY . ':' . hash('sha256', self::encode($this->document()));
    }

    public function metadata(): array
    {
        if ($this->source() === DatabaseRegistry::SOURCE_NONE) {
            return ['source' => DatabaseRegistry::SOURCE_NONE, 'defaultDatabase' => null, 'servers' => [], 'databases' => []];
        }
        $document = $this->document();
        $servers = [];
        foreach ($document['servers'] as $id => $server) $servers[$id] = ['name'=>$server['name'], 'enabled'=>$server['enabled']];
        $databases = [];
        foreach ($document['databases'] as $id => $database) $databases[$id] = ['name'=>$database['name'], 'server'=>$database['server'], 'enabled'=>$database['enabled']];
        return ['source'=>DatabaseRegistry::SOURCE_REGISTRY, 'defaultDatabase'=>$document['defaultDatabase'], 'servers'=>$servers, 'databases'=>$databases];
    }

    public function defaultDatabaseId(): ?string
    {
        try { return $this->metadata()['defaultDatabase']; }
        catch (Throwable) { return null; }
    }

    public function serverConnection(string $serverId): array
    {
        $document = $this->document();
        if (!isset($document['servers'][$serverId])) throw new DatabaseCredentialException('Database server profile is not configured.');
        $value = $this->encryption()->decryptBound($document['servers'][$serverId]['connection'], DatabaseRegistry::serverBinding($serverId));
        DatabaseRegistry::validateConnection($value);
        return $value;
    }

    public function databaseCatalog(string $databaseId): string
    {
        $document = $this->document();
        if (!isset($document['databases'][$databaseId])) throw new DatabaseCredentialException('Database is not configured.');
        $value = $this->encryption()->decryptBound($document['databases'][$databaseId]['catalog'], DatabaseRegistry::databaseBinding($databaseId));
        if (array_keys($value) !== ['database']) throw new DatabaseCredentialException('Invalid database configuration.');
        DatabaseRegistry::validatePhysicalName($value['database']);
        return $value['database'];
    }

    public function connectionConfiguration(?string $databaseId = null): array
    {
        $document = $this->document();
        $databaseId ??= $document['defaultDatabase'];
        if ($databaseId === null || !isset($document['databases'][$databaseId])) {
            throw new DatabaseCredentialException('Database is not configured.');
        }
        return DatabaseRegistry::mergeConnection(
            $this->serverConnection($document['databases'][$databaseId]['server']),
            $this->databaseCatalog($databaseId)
        );
    }

    public function requiresEncryptionKey(): bool
    {
        return (int)$this->connection->query(
            'SELECT (SELECT COUNT(*) FROM database_server_profiles) + (SELECT COUNT(*) FROM logical_databases)'
        )->fetchColumn() > 0;
    }

    public function usesEncryption(): bool
    {
        return $this->source() === DatabaseRegistry::SOURCE_REGISTRY;
    }

    public function configurationState(): string
    {
        if ($this->source() === DatabaseRegistry::SOURCE_NONE) return 'configuration_missing';
        try { $this->connectionConfiguration(); return 'configured'; }
        catch (Throwable) {}
        try { if ($this->document()['defaultDatabase'] === null) return 'configuration_missing'; }
        catch (Throwable) { return 'configuration_invalid'; }
        return $this->requiresEncryptionKey() && !DatabaseConfigurationResolver::encryptionKeyIsAvailable()
            ? 'encryption_key_missing' : 'configuration_invalid';
    }

    public function verify(): void
    {
        if ($this->source() === DatabaseRegistry::SOURCE_NONE) throw new DatabaseCredentialException('Database configuration has not been saved.');
        $this->verifyImportDocument($this->document());
    }

    /** Phase 3.5 exact-envelope import; ordinary runtime callers do not use it. */
    public function importDocument(array $document): void
    {
        $this->verifyImportDocument($document);
        $this->transactions->write(fn (PDO $connection) => $this->persist($connection, $document));
    }

    /** Phase 3.5 canonical verification view, including unchanged envelopes. */
    public function exportDocument(): array
    {
        return $this->document();
    }

    public function saveServer(string $id, string $name, bool $enabled, array $connection): void
    {
        $this->assertId($id, 'server');
        $name = $this->validName($name);
        DatabaseRegistry::validateConnection($connection);
        $this->mutate(function (array $document) use ($id, $name, $enabled, $connection): array {
            $document['servers'][$id] = ['name'=>$name, 'enabled'=>$enabled,
                'connection'=>$this->encryption()->encryptBound($connection, DatabaseRegistry::serverBinding($id))];
            return $document;
        });
    }

    public function saveDatabase(string $id, string $name, string $serverId, bool $enabled, string $catalog): void
    {
        $this->assertId($id, 'database');
        $name = $this->validName($name);
        DatabaseRegistry::validatePhysicalName($catalog);
        $this->mutate(function (array $document) use ($id, $name, $serverId, $enabled, $catalog): array {
            if (!isset($document['servers'][$serverId])) throw new InvalidArgumentException('The database references an unknown server profile.');
            $document['databases'][$id] = ['name'=>$name, 'server'=>$serverId, 'enabled'=>$enabled,
                'catalog'=>$this->encryption()->encryptBound(['database'=>$catalog], DatabaseRegistry::databaseBinding($id))];
            if ($document['defaultDatabase'] === null && $enabled) $document['defaultDatabase'] = $id;
            return $document;
        });
    }

    public function deleteServer(string $id): void
    {
        $this->mutate(function (array $document) use ($id): array {
            if (!isset($document['servers'][$id])) throw new InvalidArgumentException('The server profile does not exist.');
            foreach ($document['databases'] as $database) if ($database['server'] === $id) {
                throw new InvalidArgumentException('A server profile that still hosts databases cannot be deleted.');
            }
            unset($document['servers'][$id]);
            return $document;
        });
    }

    public function deleteDatabase(string $id): void
    {
        $this->mutate(function (array $document) use ($id): array {
            if (!isset($document['databases'][$id])) throw new InvalidArgumentException('The database does not exist.');
            if ($document['defaultDatabase'] === $id) throw new InvalidArgumentException('The default database cannot be deleted.');
            unset($document['databases'][$id]);
            return $document;
        });
    }

    public function setDefaultDatabase(string $id): void
    {
        $this->mutate(function (array $document) use ($id): array {
            if (!isset($document['databases'][$id])) throw new InvalidArgumentException('The database does not exist.');
            $document['defaultDatabase'] = $id;
            return $document;
        });
    }

    public function saveDefaultConnection(array $configuration): void
    {
        $split = DatabaseRegistryMigrator::splitLegacyConfiguration($configuration);
        DatabaseRegistry::validateConnection($split['connection']);
        DatabaseRegistry::validatePhysicalName($split['catalog']);
        $this->mutate(function (array $document) use ($split): array {
            $databaseId = $document['defaultDatabase'] ?? DatabaseRegistry::DEFAULT_ID;
            $database = $document['databases'][$databaseId] ?? null;
            $serverId = $database['server'] ?? DatabaseRegistry::DEFAULT_ID;
            $server = $document['servers'][$serverId] ?? null;
            $document['servers'][$serverId] = ['name'=>$server['name'] ?? 'Default', 'enabled'=>$server['enabled'] ?? true,
                'connection'=>$this->encryption()->encryptBound($split['connection'], DatabaseRegistry::serverBinding($serverId))];
            $document['databases'][$databaseId] = ['name'=>$database['name'] ?? 'Default', 'server'=>$serverId,
                'enabled'=>$database['enabled'] ?? true,
                'catalog'=>$this->encryption()->encryptBound(['database'=>$split['catalog']], DatabaseRegistry::databaseBinding($databaseId))];
            $document['defaultDatabase'] = $databaseId;
            return $document;
        });
    }

    private function mutate(callable $operation): void
    {
        $this->transactions->write(function (PDO $connection) use ($operation): void {
            $document = $this->source() === DatabaseRegistry::SOURCE_NONE ? DatabaseRegistry::emptyDocument() : $this->document();
            $this->persist($connection, $operation($document));
        });
    }

    private function document(): array
    {
        $servers = [];
        foreach ($this->connection->query('SELECT * FROM database_server_profiles ORDER BY rowid')->fetchAll() as $row) {
            $servers[(string)$row['id']] = ['name'=>(string)$row['name'], 'enabled'=>self::boolean($row['enabled']),
                'connection'=>self::decode((string)$row['connection_envelope'])];
        }
        $databases = [];
        foreach ($this->connection->query('SELECT * FROM logical_databases ORDER BY rowid')->fetchAll() as $row) {
            $databases[(string)$row['id']] = ['name'=>(string)$row['name'], 'server'=>(string)$row['server_id'],
                'enabled'=>self::boolean($row['enabled']), 'catalog'=>self::decode((string)$row['catalog_envelope'])];
        }
        $default = $this->connection->query('SELECT default_database_id FROM database_registry_settings WHERE singleton_id = 1')->fetchColumn();
        $document = ['version'=>DatabaseRegistry::VERSION, 'defaultDatabase'=>$default === false ? null : $default,
            'servers'=>$servers, 'databases'=>$databases];
        DatabaseRegistry::validateDocument($document);
        return $document;
    }

    private function persist(PDO $connection, array $document): void
    {
        $this->verifyImportDocument($document);
        $server = $connection->prepare(<<<'SQL'
INSERT INTO database_server_profiles (id, name, enabled, connection_envelope, created_at, updated_at)
VALUES (:id, :name, :enabled, :envelope, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
ON CONFLICT(id) DO UPDATE SET name=excluded.name, enabled=excluded.enabled,
connection_envelope=excluded.connection_envelope, updated_at=CURRENT_TIMESTAMP
SQL);
        foreach ($document['servers'] as $id => $value) $server->execute(['id'=>$id, 'name'=>$value['name'],
            'enabled'=>self::storedBoolean($value['enabled']), 'envelope'=>self::encode($value['connection'])]);
        $database = $connection->prepare(<<<'SQL'
INSERT INTO logical_databases (id, name, server_id, enabled, catalog_envelope, created_at, updated_at)
VALUES (:id, :name, :server, :enabled, :envelope, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
ON CONFLICT(id) DO UPDATE SET name=excluded.name, server_id=excluded.server_id,
enabled=excluded.enabled, catalog_envelope=excluded.catalog_envelope, updated_at=CURRENT_TIMESTAMP
SQL);
        foreach ($document['databases'] as $id => $value) $database->execute(['id'=>$id, 'name'=>$value['name'],
            'server'=>$value['server'], 'enabled'=>self::storedBoolean($value['enabled']), 'envelope'=>self::encode($value['catalog'])]);
        foreach ($connection->query('SELECT id FROM logical_databases')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (!array_key_exists($id, $document['databases'])) $connection->prepare('DELETE FROM logical_databases WHERE id=:id')->execute(['id'=>$id]);
        }
        foreach ($connection->query('SELECT id FROM database_server_profiles')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (!array_key_exists($id, $document['servers'])) $connection->prepare('DELETE FROM database_server_profiles WHERE id=:id')->execute(['id'=>$id]);
        }
        $settings = $connection->prepare(<<<'SQL'
INSERT INTO database_registry_settings (singleton_id, default_database_id, generation, updated_at)
VALUES (1, :default_id, 1, CURRENT_TIMESTAMP)
ON CONFLICT(singleton_id) DO UPDATE SET default_database_id=excluded.default_database_id,
generation=database_registry_settings.generation+1, updated_at=CURRENT_TIMESTAMP
SQL);
        $settings->execute(['default_id'=>$document['defaultDatabase']]);
    }

    private function encryption(): DatabaseCredentialEncryption
    {
        return $this->encryption ??= new DatabaseCredentialEncryption();
    }

    private function verifyImportDocument(array $document): void
    {
        // A fresh installation has no credential envelopes to decrypt. Requiring
        // an encryption key for that exact empty state would invent a setup
        // prerequisite and encourage creation of a synthetic business database.
        if ($document === DatabaseRegistry::emptyDocument()) {
            DatabaseRegistry::validateDocument($document);
            return;
        }
        DatabaseRegistry::verifyDocument($document, $this->encryption());
    }

    private function assertId(string $id, string $kind): void
    {
        if (!DatabaseRegistry::isValidId($id)) throw new InvalidArgumentException("Invalid database {$kind} id.");
    }

    private function validName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || strlen($name) > 128) throw new InvalidArgumentException('Database display name is required and must not exceed 128 characters.');
        return $name;
    }
}
