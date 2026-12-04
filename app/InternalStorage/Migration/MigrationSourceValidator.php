<?php

require_once __DIR__ . '/MigrationSnapshot.php';
require_once __DIR__ . '/MigrationException.php';
require_once __DIR__ . '/../../Repositories/InstallationRepository.php';
require_once __DIR__ . '/../../Repositories/AuthRepository.php';
require_once __DIR__ . '/../../Repositories/ApiKeyRepository.php';
require_once __DIR__ . '/../../Repositories/AuthorizationRepository.php';
require_once __DIR__ . '/../../Repositories/AdminConfigurationRepository.php';
require_once __DIR__ . '/../../Database/DatabaseRegistry.php';
require_once __DIR__ . '/../../Runtime/DatabaseAvailabilityManager.php';
require_once __DIR__ . '/../../Runtime/ApplicationRuntimeManager.php';

final class MigrationSourceValidator
{
    public function __construct(private readonly DatabaseCredentialEncryption $encryption) {}

    /** @return array<string,string> */
    public function validate(MigrationSnapshot $snapshot): array
    {
        $d = $snapshot->documents;
        try {
            (new InstallationRepository('/dev/null'))->validate($d['installation']);
            (new AuthRepository('/dev/null'))->validate($d['users']);
            (new ApiKeyRepository('/dev/null'))->validate($d['apiKeys']);
            (new AuthorizationRepository('/dev/null'))->validate($d['authorization']);
            (new AdminConfigurationRepository('/dev/null'))->validate($d['admin']);
            DatabaseRegistry::verifyDocument($d['databaseRegistry'], $this->encryption);
            if (!DatabaseAvailabilityManager::isValidState($d['databaseAvailability'])
                || $d['databaseAvailability']['version'] !== DatabaseAvailabilityManager::VERSION) {
                throw new RuntimeException('Invalid database availability state.');
            }
            ApplicationRuntimeManager::validateState($d['applicationRuntime']);
            $this->crossDomain($d);
        } catch (Throwable $exception) {
            throw new MigrationException('source_validation_failed', $exception);
        }
        return array_fill_keys(MigrationSourceSet::DOMAINS, 'valid');
    }

    private function crossDomain(array $documents): void
    {
        $users = [];
        foreach ($documents['users']['users'] as $user) $users[$user['id']] = true;
        $roles = $documents['authorization']['roles'];
        foreach ($documents['apiKeys']['keys'] as $key) {
            if (!isset($users[$key['ownerUserId']]) || !isset($roles[$key['roles'][0]])) {
                throw new RuntimeException('Invalid API key relationship.');
            }
        }
        foreach ($documents['users']['users'] as $user) {
            if (($user['backendRole'] !== null && !isset($roles[$user['backendRole']]))
                || ($user['frontendRole'] !== null && !isset($roles[$user['frontendRole']]))) {
                throw new RuntimeException('Invalid user role relationship.');
            }
        }
        $databases = $documents['databaseRegistry']['databases'];
        foreach (array_keys($documents['databaseAvailability']['databases']) as $databaseId) {
            if (!isset($databases[$databaseId])) throw new RuntimeException('Invalid database availability relationship.');
        }
    }
}
