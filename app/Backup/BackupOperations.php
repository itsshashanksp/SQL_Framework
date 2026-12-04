<?php

interface BackupOperations
{
    public function create(string $trigger = 'manual', string $createdBy = 'user'): array;
    public function history(): array;
    public function download(string $recoveryPointId): array;
    public function previewUpload(string $filename, string $encodedArchive): array;
    public function restore(string $uploadToken, bool $confirmed): array;
    public function health(): array;
    public function scheduleInformation(): array;
}
