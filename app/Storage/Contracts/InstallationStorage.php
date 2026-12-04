<?php

interface InstallationStorage
{
    public function load(): array;
    public function save(array $configuration): void;
    public function validate(array $configuration): void;
}
