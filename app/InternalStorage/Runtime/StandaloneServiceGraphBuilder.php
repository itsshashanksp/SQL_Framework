<?php

require_once __DIR__ . '/StandaloneServiceGraph.php';
require_once __DIR__ . '/../SqliteStorageMetadata.php';
require_once __DIR__ . '/../../Services/SetupService.php';
require_once __DIR__ . '/../../Services/AuthService.php';
require_once __DIR__ . '/../../Services/ApiKeyService.php';
require_once __DIR__ . '/../../Services/AuthorizationService.php';
require_once __DIR__ . '/../../Services/UserManagementService.php';
require_once __DIR__ . '/../../Services/DatabaseAdministrationService.php';
require_once __DIR__ . '/../../Database/DatabaseDirectory.php';
require_once __DIR__ . '/../../Database/DatabaseContextResolver.php';
require_once __DIR__ . '/../../Middleware/AuthenticationMiddleware.php';
require_once __DIR__ . '/../../Middleware/ApplicationRuntimeMiddleware.php';
require_once __DIR__ . '/../../Middleware/DatabaseAvailabilityMiddleware.php';
require_once __DIR__ . '/../../Health/ApplicationHealthMonitor.php';
require_once __DIR__ . '/../../Security/LoginRateLimiter.php';
require_once __DIR__ . '/../../Security/ApiRateLimiter.php';
require_once __DIR__ . '/../../Security/SecurityConfiguration.php';

/** Builds real services around an already validated, explicitly supplied context. */
final class StandaloneServiceGraphBuilder
{
    public function build(
        InternalStorageContext $context,
        SqliteStorageMetadata $metadata,
        string $deploymentProfile,
        string $temporaryDirectory,
        ?string $writerClass = null
    ): StandaloneServiceGraph {
        if (!is_dir($temporaryDirectory) || !is_writable($temporaryDirectory)) {
            throw new InternalStorageException('standalone_service_temporary_storage_unavailable');
        }
        $logDirectory = $temporaryDirectory . DIRECTORY_SEPARATOR . 'logs';
        $securityDirectory = $temporaryDirectory . DIRECTORY_SEPARATOR . 'security';
        foreach ([$logDirectory, $securityDirectory] as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new InternalStorageException('standalone_service_temporary_storage_unavailable');
            }
        }
        $logger = new Logger($logDirectory);
        $authorization = new AuthorizationService($context->authorization, $logger);
        $apiKeys = new ApiKeyService($context->apiKeys, $context->users, $authorization, $logger);
        $session = new AuthSessionService(
            'generic_standalone_candidate',
            SecurityConfiguration::sessionOptions($context->adminConfiguration),
            $logger
        );
        $auth = new AuthService($context->users, new PasswordHasher(), $session,
            new LoginRateLimiter(
                $securityDirectory . '/login',
                SecurityConfiguration::loginRateLimitOptions($context->adminConfiguration)
            ), $logger);
        $users = new UserManagementService($context->users, new PasswordHasher(), $logger);
        $setup = new SetupService($context->users, $context->installation, new PasswordHasher(),
            $securityDirectory . '/installation.lock');
        $resolver = new DatabaseContextResolver($context->databaseRegistry, $context->databaseAvailability);
        $directory = new DatabaseDirectory($context->databaseRegistry, $context->databaseAvailability);
        $health = new ApplicationHealthMonitor([
            'registry'=>$context->databaseRegistry,
            'databaseAvailable'=>fn (?string $id=null):bool=>$context->databaseAvailability->available($id),
            'databaseTester'=>null, 'serverInspector'=>null,
            'runtimeDirectory'=>$temporaryDirectory,
            'logDirectory'=>$logDirectory,
            'databaseCachePath'=>$temporaryDirectory . '/database-health.json',
            'production'=>true,
            'configurationHealth'=>static function () use ($context): array {
                $context->installation->load();
                $context->users->load();
                $context->apiKeys->load();
                $context->authorization->load();
                $context->adminConfiguration->load();
                $context->databaseRegistry->metadata();
                $context->databaseAvailability->status();
                $context->applicationRuntime->status('api');
                $context->applicationRuntime->status('sqlParser');
                return [
                    'status'=>'healthy',
                    'category'=>'sqlite_operational_state_valid',
                    'backend'=>'sqlite',
                ];
            },
            'applicationReadiness'=>static function () use ($context): array {
                $enabled = $context->applicationRuntime->enabled('api');
                return [
                    'status'=>$enabled ? 'healthy' : 'unhealthy',
                    'category'=>$enabled ? 'api_enabled' : 'api_disabled',
                    'backend'=>'sqlite',
                ];
            },
        ]);
        $databaseAdministration = new DatabaseAdministrationService(
            $context->databaseRegistry,
            $context->databaseAvailability,
            $health,
            static fn (string $id):array=>['database'=>$id, 'tested'=>false, 'reason'=>'dry_run_external_connection_blocked'],
            static fn (string $operation,string $id):array=>['database'=>$id, 'operation'=>$operation, 'performed'=>false],
            $logger
        );
        $authentication = new AuthenticationMiddleware(true, [], $session, $context->users,
            new ApiKeyAuthenticator(), $authorization, $apiKeys, $logger,
            new ApiRateLimiter(
                $securityDirectory . '/api',
                SecurityConfiguration::apiRateLimitOptions($context->adminConfiguration)
            ),
            $context->adminConfiguration
        );

        $identity = [
            'deploymentProfile'=>$deploymentProfile,
            'backend'=>'sqlite',
            'schemaVersion'=>$metadata->schemaVersion,
            'storageGeneration'=>$metadata->generation,
            'installationIdentityFingerprint'=>hash('sha256', (string) $metadata->installationId),
            'databaseIdentityFingerprint'=>hash('sha256', $metadata->databaseId),
            'lifecycle'=>$metadata->state,
            'writerClass'=>$writerClass,
        ];
        $api = [
            'authentication'=>$authentication,
            'authorization'=>$authorization,
            'apiKeys'=>$apiKeys,
            'databaseDirectory'=>$directory,
            'databaseResolver'=>$resolver,
            'availabilityMiddleware'=>new DatabaseAvailabilityMiddleware($context->databaseAvailability, $resolver),
            'runtimeMiddleware'=>new ApplicationRuntimeMiddleware('api', $context->applicationRuntime),
        ];
        $admin = [
            'authentication'=>$auth,
            'setup'=>$setup,
            'users'=>$users,
            'apiKeys'=>$apiKeys,
            'authorization'=>$authorization,
            'databaseAdministration'=>$databaseAdministration,
            'databaseDirectory'=>$directory,
            'runtime'=>$context->applicationRuntime,
            'configuration'=>$context->adminConfiguration,
            'health'=>$health,
        ];
        $sqlParser = [
            'authorization'=>$authorization,
            'databaseDirectory'=>$directory,
            'databaseResolver'=>$resolver,
            'runtimeMiddleware'=>new ApplicationRuntimeMiddleware('sqlParser', $context->applicationRuntime),
        ];

        if ($writerClass !== null) {
            $api = $writerClass === 'api' ? $api : [];
            $admin = $writerClass === 'admin' ? $admin : [];
            $sqlParser = $writerClass === 'sqlParser' ? $sqlParser : [];
        }

        return new StandaloneServiceGraph($context, $api, $admin, $sqlParser, $identity);
    }
}
