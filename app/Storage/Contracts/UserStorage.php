<?php

interface UserStorage
{
    public function load(): array;
    public function save(array $configuration): void;
    public function findEnabledUser(string $username): ?array;
    public function findUser(string $username): ?array;
    public function findUserById(string $id): ?array;
    public function replacePasswordHash(string $username, string $expectedHash, string $newHash): bool;
    public function update(callable $operation);
    public function validate(array $configuration): void;
}
