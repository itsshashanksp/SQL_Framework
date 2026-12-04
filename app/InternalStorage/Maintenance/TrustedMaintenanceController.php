<?php

interface TrustedMaintenanceController
{
    public function request(string $requestId): array;
    public function admitWriter(string $workerClass): string;
    public function completeWriter(string $token): void;
    public function observeWorkerClass(string $workerClass, int $active, bool $handlesReleased, bool $stale = false): void;
    public function issueDrainEvidence(array $bindings, string $authenticationKey, DateTimeImmutable $expiresAt): string;
    public function resume(string $requestId): array;
    public function report(): array;
}
