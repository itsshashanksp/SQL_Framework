<?php

interface AuthorizationStorage
{
    public function load(): array;
    public function save(array $value): void;
    public function roleIds(): array;
    public function validate(array $value): void;
}
