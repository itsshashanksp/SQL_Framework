<?php

interface DatabaseAvailabilityStorage
{
    public function status(?string $databaseId = null): array;
    public function available(?string $databaseId = null): bool;
    public function setAvailable(bool $available, ?string $databaseId = null): array;
    public function forget(string $databaseId): void;
}
