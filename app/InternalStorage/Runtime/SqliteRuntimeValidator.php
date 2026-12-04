<?php

require_once __DIR__ . '/../SqliteMigrationRunner.php';
require_once __DIR__ . '/../SqliteSchemaValidator.php';
require_once __DIR__ . '/../SqliteStorageMetadata.php';
require_once __DIR__ . '/../Authority/AuthorityRecordValidator.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteStorageContextBuilder.php';
require_once __DIR__ . '/../../Configuration/RuntimeConfiguration.php';
require_once __DIR__ . '/../../Authorization/RoleModel.php';

/** Read-only validation shared by preflight, final composition, and inspection. */
final class SqliteRuntimeValidator
{
    public function validateStorage(
        PDO $connection,
        SqliteTransactionManager $transactions,
        string $expectedState
    ): array {
        $migrations = new SqliteMigrationRunner($connection, $transactions);
        (new SqliteSchemaValidator($connection, $migrations))->validate($expectedState);
        $metadata = SqliteStorageMetadata::load($connection);
        return ['metadata' => $metadata, 'schemaVersion' => $migrations->latestVersion()];
    }

    public function validateDomains(
        PDO $connection,
        SqliteTransactionManager $transactions,
        string $expectedState,
        ?DatabaseCredentialEncryption $encryption
    ): array {
        $validated = $this->validateStorage($connection, $transactions, $expectedState);
        $validated['context'] = $this->validateContext(
            $connection, $transactions, $validated['metadata'], $encryption
        );
        return $validated;
    }

    public function validateContext(
        PDO $connection,
        SqliteTransactionManager $transactions,
        SqliteStorageMetadata $metadata,
        ?DatabaseCredentialEncryption $encryption
    ): InternalStorageContext {
        $context = SqliteStorageContextBuilder::build($connection, $transactions, $encryption);
        $installation = $context->installation->load();
        if (!$installation['initialized'] || $metadata->installationId === null
            || !hash_equals($metadata->installationId, $installation['installationId'])) {
            throw new InternalStorageException('installation_incomplete');
        }
        $authorization = $context->authorization->load();
        $requiredRoles = array_keys(RuntimeConfiguration::authorizationDefaults()['roles']);
        if (array_diff($requiredRoles, array_keys($authorization['roles'])) !== []) {
            throw new InternalStorageException('required_authorization_role_missing');
        }
        $users = $context->users->load();
        $hasAdministrator = false;
        foreach ($users['users'] as $user) {
            if ($user['enabled'] && $user['backendRole'] === RoleModel::SYSTEM_ADMINISTRATOR) {
                $hasAdministrator = true;
                break;
            }
        }
        if (!$hasAdministrator) throw new InternalStorageException('initial_administrator_missing');
        $context->apiKeys->load();
        $context->adminConfiguration->load();
        $context->databaseAvailability->exportState();
        $context->applicationRuntime->exportState();
        if ($context->databaseRegistry->requiresEncryptionKey()) {
            if ($encryption === null) throw new InternalStorageException('database_encryption_key_required');
            try { $context->databaseRegistry->verify(); }
            catch (Throwable $exception) { throw new InternalStorageException('database_registry_invalid', $exception); }
        } else {
            $context->databaseRegistry->exportDocument();
        }
        return $context;
    }
}
