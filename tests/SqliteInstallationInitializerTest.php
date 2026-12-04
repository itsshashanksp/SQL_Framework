<?php

require_once __DIR__ . '/../app/InternalStorage/Installation/SqliteInstallationInitializer.php';
require_once __DIR__ . '/../app/Storage/StorageRepositoryFactory.php';

function installerAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function installerRequest(string $path): SqliteInstallationRequest
{
    return SqliteInstallationRequest::fromArray([
        'destinationPath' => $path,
        'name' => 'Synthetic Initial Administrator',
        'username' => 'Synthetic.Admin',
        'mobile' => '+15550007001',
        'email' => 'initial-admin@example.test',
        'password' => 'Synthetic-Installer-Password-1!',
        'passwordConfirmation' => 'Synthetic-Installer-Password-1!',
    ]);
}

function installerFailure(callable $operation, string $reason): void
{
    try { $operation(); }
    catch (SqliteInstallationException $exception) {
        installerAssert($exception->reason === $reason,
            "Expected installer reason {$reason}; received {$exception->reason}.");
        installerAssert(!str_contains($exception->getMessage(), 'Synthetic-Installer-Password'),
            'Installer error exposed the plaintext password.');
        return;
    }
    throw new RuntimeException("Expected installer failure {$reason}.");
}

function installerRemove(string $path): void
{
    if (!is_dir($path)) { @unlink($path); return; }
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    @rmdir($path);
}

$root = sys_get_temp_dir() . '/generic-sqlite-installer-' . bin2hex(random_bytes(8));
mkdir($root, 0700, true);

try {
    installerAssert(in_array('sqlite', PDO::getAvailableDrivers(), true), 'PDO SQLite is required.');
    $path = $root . '/fresh.sqlite';
    $result = (new SqliteInstallationInitializer())->initialize(installerRequest($path));
    installerAssert(is_file($path) && ($result->toArray()['state'] ?? null) === 'cutover_ready'
        && $result->schemaVersion === InternalSchema::latestVersion() && $result->storageGeneration === 2,
        'Fresh installation result or publication is invalid.');
    installerAssert(!isset($result->toArray()['passwordHash'], $result->toArray()['installationId'], $result->toArray()['databaseId']),
        'Installer result exposed internal identity or credential data.');

    $configuration = new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE' => 'sqlite', 'GENERIC_INTERNAL_DATABASE_PATH' => $path,
        'GENERIC_APP_ENV' => 'production',
    ], $root, PHP_OS_FAMILY, []);
    $connection = (new SqliteConnectionFactory($configuration))->openExistingReadOnly();
    $transactions = new SqliteTransactionManager($connection);
    (new SqliteSchemaValidator($connection, new SqliteMigrationRunner($connection, $transactions)))->validate('cutover_ready');
    $metadata = SqliteStorageMetadata::load($connection);
    installerAssert($metadata->generation === 2 && $metadata->installationId !== null
        && $metadata->authorityId === null && $metadata->activationGeneration === null,
        'Identity, generation, or inactive authority metadata is invalid.');
    $contextMethod = new ReflectionMethod(SqliteInstallationInitializer::class, 'context');
    $contextMethod->setAccessible(true);
    /** @var InternalStorageContext $context */
    $context = $contextMethod->invoke(new SqliteInstallationInitializer(), $connection, $transactions);
    installerAssert($context->installation->load()['initialized'] === true
        && count($context->users->load()['users']) === 1
        && (new PasswordHasher())->verify('Synthetic-Installer-Password-1!', $context->users->load()['users'][0]['passwordHash'])
        && $context->apiKeys->load() === RuntimeConfiguration::apiKeyDefaults()
        && $context->authorization->load() === RuntimeConfiguration::authorizationDefaults()
        && $context->adminConfiguration->load() === RuntimeConfiguration::adminDefaults()
        && $context->databaseRegistry->exportDocument() === DatabaseRegistry::emptyDocument()
        && $context->databaseAvailability->exportState() === RuntimeConfiguration::databaseAvailabilityDefaults()
        && $context->applicationRuntime->exportState() === RuntimeConfiguration::applicationRuntimeDefaults(),
        'One or more of the eight domain defaults did not persist.');
    installerAssert($context->users->load()['users'][0]['backendRole'] === RoleModel::SYSTEM_ADMINISTRATOR
        && isset($context->authorization->load()['roles'][RoleModel::SYSTEM_ADMINISTRATOR]),
        'Initial administrator roles were not seeded consistently.');
    try { $metadata->requireOperational(); throw new RuntimeException('cutover_ready was accepted as active.'); }
    catch (InternalStorageException $exception) { installerAssert($exception->reason() === 'initialization_incomplete', 'Unexpected operational rejection.'); }
    $databaseId = $metadata->databaseId;
    $connection = $transactions = $context = null;
    gc_collect_cycles();
    $reopened = (new SqliteConnectionFactory($configuration))->openExistingReadOnly();
    installerAssert(SqliteStorageMetadata::load($reopened, $databaseId)->state === 'cutover_ready',
        'Published installation did not persist across restart.');
    $reopened = null;

    installerFailure(fn () => (new SqliteInstallationInitializer())->initialize(installerRequest($path)), 'destination_already_exists');

    $existing = $root . '/existing.sqlite';
    file_put_contents($existing, 'preserve-me'); chmod($existing, 0600);
    installerFailure(fn () => (new SqliteInstallationInitializer())->initialize(installerRequest($existing)), 'destination_already_exists');
    installerAssert(file_get_contents($existing) === 'preserve-me', 'Existing destination was modified.');

    if (function_exists('symlink')) {
        $symlink = $root . '/symlink.sqlite';
        symlink($existing, $symlink);
        installerFailure(fn () => (new SqliteInstallationInitializer())->initialize(installerRequest($symlink)), 'destination_already_exists');
    }
    if (PHP_OS_FAMILY !== 'Windows') {
        $unsafe = $root . '/unsafe'; mkdir($unsafe, 0777); chmod($unsafe, 0777);
        installerFailure(fn () => (new SqliteInstallationInitializer())->initialize(installerRequest($unsafe . '/runtime.sqlite')), 'destination_permissions_unsafe');
    }
    installerFailure(fn () => (new SqliteInstallationInitializer())->initialize(installerRequest('relative.sqlite')), 'destination_unsafe');

    $concurrentPath = $root . '/concurrent.sqlite';
    $secondRejected = false;
    $observer = function (string $stage) use ($concurrentPath, &$secondRejected): void {
        if ($stage !== 'lock_acquired') return;
        try { (new SqliteInstallationInitializer())->initialize(installerRequest($concurrentPath)); }
        catch (SqliteInstallationException $exception) { $secondRejected = $exception->reason === 'initialization_in_progress'; }
    };
    (new SqliteInstallationInitializer($observer))->initialize(installerRequest($concurrentPath));
    installerAssert($secondRejected, 'Concurrent initialization did not reject the second owner.');

    foreach (['schema_initialized', 'identity_created', 'domains_seeded', 'administrator_created', 'installation_completed', 'final_validated'] as $stage) {
        $failedPath = $root . '/failure-' . str_replace('_', '-', $stage) . '.sqlite';
        $failing = new SqliteInstallationInitializer(static function (string $current) use ($stage): void {
            if ($current === $stage) throw new RuntimeException('injected failure');
        });
        installerFailure(fn () => $failing->initialize(installerRequest($failedPath)), 'initialization_failed');
        installerAssert(!file_exists($failedPath)
            && !is_dir(dirname($failedPath) . '/.' . basename($failedPath) . '.initializing'),
            "Failure at {$stage} left an operation-owned artifact.");
    }

    $publicationPath = $root . '/publication.sqlite';
    $publication = new SqliteInstallationInitializer(static function (string $stage) use ($publicationPath): void {
        if ($stage === 'before_publication') file_put_contents($publicationPath, 'concurrent-owner');
    });
    installerFailure(fn () => $publication->initialize(installerRequest($publicationPath)), 'destination_already_exists');
    installerAssert(file_get_contents($publicationPath) === 'concurrent-owner', 'Publication failure deleted another owner\'s file.');

    $defaults = new InternalStorageConfiguration([], $root, PHP_OS_FAMILY, []);
    installerAssert($defaults->mode() === InternalStorageConfiguration::MODE_JSON,
        'SQLite activation changed the default operational backend.');
    $factorySource = file_get_contents(__DIR__ . '/../app/Storage/StorageRepositoryFactory.php');
    installerAssert(!str_contains($factorySource, 'SqliteInstallationInitializer'),
        'Operational repository factory was coupled to the installer.');
    $driverSource = file_get_contents(__DIR__ . '/../database/drivers/SQLiteDriver.php');
    installerAssert(!str_contains($driverSource, 'InternalStorage'),
        'Application SQLite driver was coupled to internal storage.');

    echo "SQLite installation initializer tests passed.\n";
} finally {
    installerRemove($root);
}
