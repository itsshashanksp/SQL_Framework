<?php

/** Machine-readable inventory for inactive internal SQLite mutation paths. */
final class SqliteMutationInventory
{
    public const DOMAINS = [
        'installation'=>['class'=>'SqliteInstallationRepository','classification'=>'setup-only mutation'],
        'users'=>['class'=>'SqliteUserRepository','classification'=>'normal runtime mutation'],
        'apiKeys'=>['class'=>'SqliteApiKeyRepository','classification'=>'normal runtime mutation'],
        'authorization'=>['class'=>'SqliteAuthorizationRepository','classification'=>'normal runtime mutation'],
        'adminConfiguration'=>['class'=>'SqliteAdminConfigurationRepository','classification'=>'normal runtime mutation'],
        'databaseRegistry'=>['class'=>'SqliteDatabaseRegistry','classification'=>'normal runtime mutation'],
        'databaseAvailability'=>['class'=>'SqliteDatabaseAvailabilityManager','classification'=>'normal runtime mutation'],
        'applicationRuntime'=>['class'=>'SqliteApplicationRuntimeManager','classification'=>'normal runtime mutation'],
    ];

    public const SYSTEM_PATHS = [
        'installationInitializer'=>['classification'=>'setup-only mutation','authority'=>'exclusive_setup'],
        'jsonMigration'=>['classification'=>'maintenance-only mutation','authority'=>'offline_maintenance'],
        'lifecycleTransition'=>['classification'=>'maintenance-only mutation','authority'=>'maintenance'],
        'backupSnapshot'=>['classification'=>'read-only operation','authority'=>'none'],
        'backupMetadata'=>['classification'=>'normal runtime mutation','authority'=>'backup'],
        'restoreStaging'=>['classification'=>'recovery-only mutation','authority'=>'recovery'],
        'restorePublication'=>['classification'=>'disabled','authority'=>'not_implemented'],
        'cliAdministration'=>['classification'=>'normal runtime mutation','authority'=>'cli'],
        'scheduler'=>['classification'=>'normal runtime mutation','authority'=>'scheduler'],
        'healthInspection'=>['classification'=>'read-only operation','authority'=>'none'],
    ];

    public static function document(): array
    {
        return ['formatVersion'=>1, 'domains'=>self::DOMAINS, 'systemPaths'=>self::SYSTEM_PATHS];
    }
}
