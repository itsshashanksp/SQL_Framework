<?php

/**
 * Static guard for the eight mutable internal-storage domains.
 *
 * The allowlist contains only current JSON adapters, explicit legacy/migration
 * code, and operational JSON that is not one of the eight domains. A new
 * direct construction or file access must be routed through storage contracts
 * or receive an explicit, reviewed entry here with a reason.
 */

function internalStorageBypassAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = dirname(__DIR__);
$scanRoots = ['app', 'api', 'admin', 'sqlparser', 'scripts'];

$allow = [
    'concrete_repository' => [
        'app/Storage/StorageRepositoryFactory.php' => 'The JSON-only operational composition boundary.',
        'app/InternalStorage/Migration/MigrationSourceValidator.php' => 'Explicit legacy import validation.',
        'app/Health/ApplicationHealthMonitor.php' => 'JSON production default; SQLite composition injects authoritative backend probes.',
        'app/Backup/ApplicationBackupManager.php' => 'Legacy JSON backup and restore implementation.',
        'app/Runtime/DatabaseAvailabilityManager.php' => 'JSON adapter compatibility fallback when no registry reader is injected.',
        'scripts/prepare-local-encryption-key.php' => 'Pre-runtime legacy registry key-safety check.',
        'scripts/migrate-database-registry.php' => 'Explicit legacy registry migration command.',
    ],
    'json_file_io' => [
        'app/Repositories/InstallationRepository.php' => 'Installation JSON adapter.',
        'app/Repositories/AuthRepository.php' => 'User JSON adapter.',
        'app/Repositories/ApiKeyRepository.php' => 'API-key JSON adapter.',
        'app/Repositories/AuthorizationRepository.php' => 'Authorization JSON adapter.',
        'app/Repositories/AdminConfigurationRepository.php' => 'Admin configuration JSON adapter.',
        'app/Database/DatabaseRegistry.php' => 'Database-registry JSON adapter.',
        'app/Runtime/DatabaseAvailabilityManager.php' => 'Database-availability JSON adapter.',
        'app/Runtime/ApplicationRuntimeManager.php' => 'Application-runtime JSON adapter.',
        'app/Configuration/RuntimeConfiguration.php' => 'Legacy JSON bootstrap retained until retirement.',
        'app/Health/ApplicationHealthMonitor.php' => 'JSON production default; SQLite composition injects authoritative backend probes.',
        'app/Backup/ApplicationBackupManager.php' => 'Legacy JSON backup and restore implementation.',
        'app/Security/DatabaseConfigurationMigrator.php' => 'Legacy application-database configuration migration.',
        'app/Security/DatabaseConfigurationResolver.php' => 'Legacy application-database configuration reader.',
        'app/Security/ApiRateLimiter.php' => 'Legitimate ephemeral rate-limit state, not an internal domain.',
        'app/Security/LoginRateLimiter.php' => 'Legitimate ephemeral rate-limit state, not an internal domain.',
        'app/Runtime/ApiProcessManager.php' => 'Legitimate process PID/state, not an internal domain.',
        'app/Services/ChartConfigurationService.php' => 'Legitimate deployment-owned dashboard JSON.',
        'app/Backup/BackupRecoveryService.php' => 'Legitimate backup operational status, not an internal domain.',
    ],
    'runtime_domain_path' => [
        'app/Repositories/InstallationRepository.php' => 'Installation JSON adapter.',
        'app/Repositories/AuthRepository.php' => 'User JSON adapter.',
        'app/Repositories/ApiKeyRepository.php' => 'API-key JSON adapter.',
        'app/Repositories/AuthorizationRepository.php' => 'Authorization JSON adapter.',
        'app/Repositories/AdminConfigurationRepository.php' => 'Admin configuration JSON adapter.',
        'app/Runtime/DatabaseAvailabilityManager.php' => 'Database-availability JSON adapter.',
        'app/Runtime/ApplicationRuntimeManager.php' => 'Application-runtime JSON adapter.',
        'app/Backup/ApplicationBackupManager.php' => 'Legacy JSON backup and restore implementation.',
        'scripts/bootstrap-runtime-configuration.php' => 'Explicit legacy JSON bootstrap command.',
        'scripts/validate-access-scopes.php' => 'Read-only legacy subject inventory pending SQLite runtime composition.',
    ],
    'domain_literal_file_io' => [
        'scripts/validate-access-scopes.php' => 'Read-only legacy subject inventory pending SQLite runtime composition.',
    ],
];

$sqliteValidatorPrefix = 'app/Storage/Sqlite/';
$concrete = '(?:InstallationRepository|AuthRepository|ApiKeyRepository|AuthorizationRepository|AdminConfigurationRepository|DatabaseRegistry|DatabaseAvailabilityManager|ApplicationRuntimeManager)';
$runtimeConstants = '(?:AUTH_FILE|INSTALLATION_FILE|ADMIN_FILE|AUTHORIZATION_FILE|API_KEYS_FILE|DATABASE_STATE_FILE|APPLICATION_RUNTIME_STATE_FILE)';
$domainFiles = '(?:auth|installation|admin|authorization|api-keys|database-state|application-runtime-state)\\.json';
$findings = [];

foreach ($scanRoots as $scanRoot) {
    $directory = $root . DIRECTORY_SEPARATOR . $scanRoot;
    if (!is_dir($directory)) continue;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') continue;
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        $lines = file($file->getPathname());
        if (!is_array($lines)) throw new RuntimeException("Unable to scan {$relative}.");
        foreach ($lines as $index => $line) {
            $kinds = [];
            if (preg_match('/\\bnew\\s+' . $concrete . '\\s*\\(/', $line) === 1) {
                $kinds[] = 'concrete_repository';
            }
            if (preg_match('/\\bJsonFileStore::(?:load|save)\\s*\\(/', $line) === 1) {
                $kinds[] = 'json_file_io';
            }
            if (str_contains($line, 'RuntimeConfiguration::ensure(')
                || preg_match('/RuntimeConfiguration::path\\s*\\(\\s*RuntimeConfiguration::' . $runtimeConstants . '/', $line) === 1) {
                $kinds[] = 'runtime_domain_path';
            }
            if (preg_match('/\\b(?:file_get_contents|file_put_contents|fopen|unlink|rename)\\s*\\([^;]*' . $domainFiles . '/i', $line) === 1) {
                $kinds[] = 'domain_literal_file_io';
            }

            foreach (array_unique($kinds) as $kind) {
                $approved = isset($allow[$kind][$relative])
                    || ($kind === 'concrete_repository' && str_starts_with($relative, $sqliteValidatorPrefix));
                if (!$approved) {
                    $findings[] = sprintf('%s:%d [%s] %s', $relative, $index + 1, $kind, trim($line));
                }
            }
        }
    }
}

internalStorageBypassAssert(
    $findings === [],
    "Unauthorized internal-storage bypasses detected:\n - " . implode("\n - ", $findings)
);

// Access scopes are deployment-owned policy and must not be classified as one
// of the eight mutable domains by this guard.
$source = (string)file_get_contents(__FILE__);
internalStorageBypassAssert(!str_contains($domainFiles, 'access-scopes'),
    'access-scopes.json was incorrectly classified as an internal domain.');
internalStorageBypassAssert(str_contains($source, 'Legitimate deployment-owned dashboard JSON'),
    'The bypass allowlist lost its non-storage JSON classification.');

echo "Internal storage bypass tests passed.\n";
