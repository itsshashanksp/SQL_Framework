<?php

require_once __DIR__ . '/../../Database/DatabaseRegistryReader.php';

interface DatabaseRegistryStorage extends DatabaseRegistryReader
{
    public function source(): string;
    public function fingerprint(): ?string;
    public function defaultDatabaseId(): ?string;
    public function connectionConfiguration(?string $databaseId = null): array;
    public function requiresEncryptionKey(): bool;
    public function usesEncryption(): bool;
    public function configurationState(): string;
    public function verify(): void;
    public function saveServer(string $id, string $name, bool $enabled, array $connection): void;
    public function saveDatabase(string $id, string $name, string $serverId, bool $enabled, string $catalog): void;
    public function deleteServer(string $id): void;
    public function deleteDatabase(string $id): void;
    public function setDefaultDatabase(string $id): void;
    public function saveDefaultConnection(array $configuration): void;
}
