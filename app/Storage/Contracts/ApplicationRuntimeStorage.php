<?php

interface ApplicationRuntimeStorage
{
    public function status(string $service): array;
    public function control(string $service, string $operation): array;
    public function enabled(string $service): bool;
}
