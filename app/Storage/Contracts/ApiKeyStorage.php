<?php

interface ApiKeyStorage
{
    public function load(): array;
    public function update(callable $operation);
    public function findById(string $id): ?array;
    public function validate(array $value): void;
}
