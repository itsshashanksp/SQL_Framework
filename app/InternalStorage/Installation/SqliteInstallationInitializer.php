<?php

require_once __DIR__ . '/SqliteInstallationException.php';
require_once __DIR__ . '/SqliteInstallationRequest.php';
require_once __DIR__ . '/SqliteInstallationResult.php';
require_once __DIR__ . '/../../Configuration/InternalStorageConfiguration.php';
require_once __DIR__ . '/../../Configuration/RuntimeConfiguration.php';
require_once __DIR__ . '/../../Database/DatabaseRegistry.php';
require_once __DIR__ . '/../../Authorization/RoleModel.php';
require_once __DIR__ . '/../../Security/PasswordHasher.php';
require_once __DIR__ . '/../SqliteConnectionFactory.php';
require_once __DIR__ . '/../SqliteMigrationRunner.php';
require_once __DIR__ . '/../SqliteSchemaValidator.php';
require_once __DIR__ . '/../SqliteStorageMetadata.php';
require_once __DIR__ . '/../SqliteLifecycleManager.php';
require_once __DIR__ . '/../../Storage/InternalStorageContext.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteInstallationRepository.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteUserRepository.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteApiKeyRepository.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteAuthorizationRepository.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteAdminConfigurationRepository.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteDatabaseRegistry.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteDatabaseAvailabilityManager.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteApplicationRuntimeManager.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteStorageContextBuilder.php';

/**
 * Explicit-only fresh-install workflow. It has no startup or repository-factory
 * integration and publishes only a fully validated cutover_ready database.
 */
final class SqliteInstallationInitializer
{
    /** @var null|callable(string):void Test/CLI observer; receives no secrets or paths. */
    private $stageObserver;

    public function __construct(?callable $stageObserver = null, private readonly ?PasswordHasher $passwordHasher = null)
    {
        $this->stageObserver = $stageObserver;
    }

    public function initialize(SqliteInstallationRequest $request): SqliteInstallationResult
    {
        $destination = $this->validateDestination($request->destinationPath);
        $this->stage('destination_validated');
        $staging = dirname($destination) . DIRECTORY_SEPARATOR . '.' . basename($destination) . '.initializing';
        $candidate = $staging . DIRECTORY_SEPARATOR . 'candidate.sqlite';
        $ownsStaging = false;
        $published = false;
        $connection = null;

        try {
            if (!@mkdir($staging, 0700)) {
                throw new SqliteInstallationException(is_dir($staging)
                    ? 'initialization_in_progress' : 'initialization_lock_unavailable');
            }
            $ownsStaging = true;
            @chmod($staging, 0700);
            $this->stage('lock_acquired');

            $configuration = $this->configuration($candidate);
            $connection = (new SqliteConnectionFactory($configuration))->createForInitialization();
            $transactions = new SqliteTransactionManager(
                $connection,
                new ExclusiveSetupWriterAdmission($staging),
                'setup'
            );
            $migrations = new SqliteMigrationRunner($connection, $transactions);
            $migrations->initialize('initializing');
            $migrations->verifyAppliedMigrations();
            $this->stage('schema_initialized');

            $metadata = SqliteStorageMetadata::load($connection);
            if ($metadata->generation !== 0 || $metadata->installationId !== null) {
                throw new SqliteInstallationException('identity_initialization_invalid');
            }
            $databaseId = $metadata->databaseId;
            $this->stage('identity_created');

            $context = $this->context($connection, $transactions);
            $installation = RuntimeConfiguration::installationDefaults();
            $admin = $this->administrator($request);
            $transactions->admitted('setup', function () use ($context, $installation, $admin): void {
                $context->installation->save($installation);
                $context->users->save(RuntimeConfiguration::authDefaults());
                $context->apiKeys->update(static function (array &$value): void {
                    $value = RuntimeConfiguration::apiKeyDefaults();
                });
                $context->authorization->save(RuntimeConfiguration::authorizationDefaults());
                $context->adminConfiguration->save(RuntimeConfiguration::adminDefaults());
                $context->databaseRegistry->importDocument(DatabaseRegistry::emptyDocument());
                $context->databaseAvailability->importState(RuntimeConfiguration::databaseAvailabilityDefaults());
                $context->applicationRuntime->importState(RuntimeConfiguration::applicationRuntimeDefaults());
                $this->stage('domains_seeded');

                $context->users->save(['version' => 4, 'users' => [$admin]]);
                $this->stage('administrator_created');
                $context->installation->save([...$installation, 'initialized' => true]);
                $this->stage('installation_completed');
            });

            $metadata = SqliteStorageMetadata::load($connection, $databaseId);
            if ($metadata->generation !== 1 || $metadata->installationId !== $installation['installationId']) {
                throw new SqliteInstallationException('storage_generation_invalid');
            }
            $this->verifyDomains($context, $installation, $request);
            (new SqliteSchemaValidator($connection, $migrations))->validate('initializing');
            $metadata = $transactions->withAdmission('setup', fn () =>
                (new SqliteLifecycleManager($connection, $transactions))
                    ->transition('initializing', 'cutover_ready')
            );
            if ($metadata->generation !== 2 || $metadata->state !== 'cutover_ready') {
                throw new SqliteInstallationException('storage_lifecycle_invalid');
            }
            (new SqliteSchemaValidator($connection, $migrations))->validate('cutover_ready');
            $this->stage('final_validated');

            $connection->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
            unset($context, $migrations, $transactions);
            $connection = null;
            gc_collect_cycles();
            $this->flushFile($candidate);
            if (is_file($candidate . '-wal') || is_file($candidate . '-shm')) {
                throw new SqliteInstallationException('database_finalization_failed');
            }

            $this->stage('before_publication');
            // A hard link is an atomic, no-replace publication on the same filesystem.
            if (!@link($candidate, $destination)) {
                throw new SqliteInstallationException(file_exists($destination) || is_link($destination)
                    ? 'destination_already_exists' : 'database_publication_failed');
            }
            $published = true;
            @chmod($destination, 0600);
            @unlink($candidate);
            $this->stage('published');

            $this->verifyPublished($destination, $databaseId, $installation, $request);
            $this->removeOwnedDirectory($staging);
            $ownsStaging = false;
            return new SqliteInstallationResult('cutover_ready', $metadata->schemaVersion,
                $metadata->generation, hash('sha256', $destination));
        } catch (Throwable $exception) {
            $connection = null;
            gc_collect_cycles();
            if ($published) $this->removeOwnedFile($destination);
            if ($ownsStaging) $this->removeOwnedDirectory($staging);
            if ($exception instanceof SqliteInstallationException) throw $exception;
            throw new SqliteInstallationException('initialization_failed', $exception);
        }
    }

    private function validateDestination(string $requested): string
    {
        $isAbsolute = PHP_OS_FAMILY === 'Windows'
            ? preg_match('/^[A-Za-z]:[\\\\\/]/D', $requested) === 1
            : str_starts_with($requested, DIRECTORY_SEPARATOR);
        if (!$isAbsolute) throw new SqliteInstallationException('destination_unsafe');
        try { $path = $this->configuration($requested)->databasePath(); }
        catch (Throwable $exception) { throw new SqliteInstallationException('destination_unsafe', $exception); }
        if (file_exists($path) || is_link($path)) throw new SqliteInstallationException('destination_already_exists');
        $parent = dirname($path);
        if (!is_dir($parent) || !is_writable($parent) || $this->containsSymlink($parent)) {
            throw new SqliteInstallationException('destination_unsafe');
        }
        if ($this->isNetworkFilesystem($parent)) {
            throw new SqliteInstallationException('network_filesystem_unsupported');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            $permissions = @fileperms($parent);
            if (!is_int($permissions) || ($permissions & 0077) !== 0) {
                throw new SqliteInstallationException('destination_permissions_unsafe');
            }
            if (function_exists('posix_geteuid') && @fileowner($parent) !== posix_geteuid()) {
                throw new SqliteInstallationException('destination_owner_unsafe');
            }
        }
        return $path;
    }

    private function configuration(string $path): InternalStorageConfiguration
    {
        return new InternalStorageConfiguration([
            InternalStorageConfiguration::MODE_ENVIRONMENT_VARIABLE => InternalStorageConfiguration::MODE_SQLITE,
            InternalStorageConfiguration::PATH_ENVIRONMENT_VARIABLE => $path,
            'GENERIC_APP_ENV' => 'production',
        ]);
    }

    private function context(PDO $connection, SqliteTransactionManager $transactions): InternalStorageContext
    {
        return SqliteStorageContextBuilder::build($connection, $transactions);
    }

    private function administrator(SqliteInstallationRequest $request): array
    {
        return [
            'id' => bin2hex(random_bytes(16)), 'name' => $request->name,
            'username' => $request->username, 'mobile' => $request->mobile, 'email' => $request->email,
            'passwordHash' => ($this->passwordHasher ?? new PasswordHasher())->hash($request->password()),
            'enabled' => true, 'backendRole' => RoleModel::SYSTEM_ADMINISTRATOR,
            'frontendAccess' => true, 'frontendRole' => RoleModel::APPLICATION_ADMINISTRATOR,
            'createdAt' => gmdate(DATE_ATOM), 'authVersion' => 1,
        ];
    }

    private function verifyDomains(InternalStorageContext $context, array $installation, SqliteInstallationRequest $request): void
    {
        $storedInstallation = $context->installation->load();
        $users = $context->users->load();
        $user = $users['users'][0] ?? null;
        if ($storedInstallation !== [...$installation, 'initialized' => true]
            || count($users['users']) !== 1 || !is_array($user)
            || $user['username'] !== $request->username
            || !($this->passwordHasher ?? new PasswordHasher())->verify($request->password(), $user['passwordHash'])
            || $user['backendRole'] !== RoleModel::SYSTEM_ADMINISTRATOR
            || $user['frontendRole'] !== RoleModel::APPLICATION_ADMINISTRATOR
            || $context->apiKeys->load() !== RuntimeConfiguration::apiKeyDefaults()
            || $context->authorization->load() !== RuntimeConfiguration::authorizationDefaults()
            || $context->adminConfiguration->load() !== RuntimeConfiguration::adminDefaults()
            || $context->databaseRegistry->exportDocument() !== DatabaseRegistry::emptyDocument()
            || $context->databaseAvailability->exportState() !== RuntimeConfiguration::databaseAvailabilityDefaults()
            || $context->applicationRuntime->exportState() !== RuntimeConfiguration::applicationRuntimeDefaults()) {
            throw new SqliteInstallationException('domain_verification_failed');
        }
    }

    private function verifyPublished(string $path, string $databaseId, array $installation, SqliteInstallationRequest $request): void
    {
        $connection = (new SqliteConnectionFactory($this->configuration($path)))->openExistingImmutableReadOnly();
        $transactions = new SqliteTransactionManager($connection);
        $migrations = new SqliteMigrationRunner($connection, $transactions);
        (new SqliteSchemaValidator($connection, $migrations))->validate('cutover_ready');
        $metadata = SqliteStorageMetadata::load($connection, $databaseId);
        if ($metadata->generation !== 2) throw new SqliteInstallationException('published_generation_invalid');
        $this->verifyDomains($this->context($connection, $transactions), $installation, $request);
    }

    private function stage(string $stage): void
    {
        if ($this->stageObserver !== null) ($this->stageObserver)($stage);
    }

    private function containsSymlink(string $path): bool
    {
        $current = $path;
        while ($current !== dirname($current)) {
            if (is_link($current)) return true;
            $current = dirname($current);
        }
        return is_link($current);
    }

    private function isNetworkFilesystem(string $path): bool
    {
        if (PHP_OS_FAMILY === 'Windows') return str_starts_with($path, '\\\\');
        $mounts = @file('/proc/mounts', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($mounts)) return false;
        $resolved = realpath($path);
        if ($resolved === false) return true;
        $bestLength = -1;
        $bestType = null;
        foreach ($mounts as $line) {
            $parts = preg_split('/\s+/', $line);
            if (!is_array($parts) || count($parts) < 3) continue;
            $mount = str_replace(['\\040', '\\011', '\\134'], [' ', "\t", '\\'], $parts[1]);
            if ($resolved !== $mount && !str_starts_with($resolved, rtrim($mount, '/') . '/')) continue;
            if (strlen($mount) > $bestLength) { $bestLength = strlen($mount); $bestType = strtolower($parts[2]); }
        }
        return in_array($bestType, ['nfs', 'nfs4', 'cifs', 'smbfs', 'smb3', '9p', 'ceph', 'glusterfs', 'fuse.sshfs'], true);
    }

    private function flushFile(string $path): void
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) throw new SqliteInstallationException('database_finalization_failed');
        try { if (function_exists('fsync') && !fsync($handle)) throw new SqliteInstallationException('database_finalization_failed'); }
        finally { fclose($handle); }
    }

    private function removeOwnedFile(string $path): void
    {
        foreach ([$path . '-wal', $path . '-shm', $path] as $file) if (is_file($file) || is_link($file)) @unlink($file);
    }

    private function removeOwnedDirectory(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) return;
        foreach (scandir($directory) ?: [] as $name) {
            if ($name === '.' || $name === '..') continue;
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            if (is_file($path) || is_link($path)) @unlink($path);
        }
        @rmdir($directory);
    }
}
