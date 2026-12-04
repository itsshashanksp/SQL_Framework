<?php

require_once __DIR__ . '/../InternalStorageException.php';
require_once __DIR__ . '/../../Security/DatabaseCredentialEncryption.php';

/** Explicit secret-bearing input. It is deliberately not serializable. */
final class SqliteRuntimeCompositionRequest
{
    public function __construct(
        public readonly string $databasePath,
        public readonly string $authorityPath,
        private readonly string $authorityAuthenticationKey,
        public readonly string $deploymentInstallationId,
        public readonly string $expectedAuthorityId,
        public readonly ?DatabaseCredentialEncryption $databaseEncryption = null,
        public readonly ?string $writerAdmissionDirectory = null,
        public readonly ?string $deploymentId = null,
        public readonly ?string $hostId = null,
        public readonly ?string $writerClass = null
    ) {
        if ($databasePath === '' || $authorityPath === '' || $authorityAuthenticationKey === '') {
            throw new InternalStorageException('runtime_composition_input_invalid');
        }
        $admission = [$writerAdmissionDirectory, $deploymentId, $hostId, $writerClass];
        if (count(array_filter($admission, static fn ($value): bool => $value !== null)) !== 0
            && count(array_filter($admission, static fn ($value): bool => $value !== null)) !== 4) {
            throw new InternalStorageException('runtime_writer_admission_input_incomplete');
        }
    }

    public function authenticationKey(): string { return $this->authorityAuthenticationKey; }
    public function databaseEncryption(): ?DatabaseCredentialEncryption { return $this->databaseEncryption; }
}
