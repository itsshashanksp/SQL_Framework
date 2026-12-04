<?php

interface AdminConfigurationStorage
{
    public function load(): array;
    public function save(array $configuration): void;
    public function update(callable $operation);
    public function validate(array $configuration): void;
}
