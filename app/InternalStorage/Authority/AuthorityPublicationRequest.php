<?php

require_once __DIR__ . '/../InternalStorageException.php';

/** Explicit planned activation values; no database transition is performed. */
final class AuthorityPublicationRequest
{
    public function __construct(
        public readonly string $destinationPath,
        private readonly string $authenticationKey,
        public readonly string $deploymentInstallationId,
        public readonly string $databaseId,
        public readonly string $installationId,
        public readonly string $activationIdentity,
        public readonly int $schemaVersion,
        public readonly int $minimumStorageGeneration,
        public readonly string $activatedAt,
        public readonly ?string $previousAuthorityId = null
    ) {
        if ($authenticationKey === '' || !hash_equals($deploymentInstallationId, $installationId)) {
            throw new InternalStorageException('authority_publication_input_invalid');
        }
    }

    public function authenticationKey(): string { return $this->authenticationKey; }
}
