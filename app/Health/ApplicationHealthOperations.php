<?php

interface ApplicationHealthOperations
{
    public function detailed(array $processes, ?array $backup = null): array;
    public function restoreSafety(): array;
    public function forgetDatabaseHealth(?string $databaseId = null): void;
    public function forgetServerHealth(string $serverId): void;
    public function databaseStatus(?string $databaseId = null): array;
    public function serverStatus(string $serverId, bool $checkDisabled = false): array;
}
