<?php

require_once __DIR__ . '/../app/Configuration/InternalStorageConfiguration.php';
require_once __DIR__ . '/../app/Runtime/SqliteRuntimeCapability.php';
require_once __DIR__ . '/../app/Runtime/RuntimeDetector.php';
require_once __DIR__ . '/../app/Deployment/ProductionValidator.php';

function internalStorageAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function internalStorageThrows(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException($message);
}

$fixture = sys_get_temp_dir() . '/generic-internal-storage-' . bin2hex(random_bytes(8));
$symlinkFixture = null;
$defaultDatabase = $fixture . '/storage/database/runtime.sqlite';

try {
    $json = new InternalStorageConfiguration([], $fixture, 'Linux', [$fixture . '/api', $fixture . '/admin']);
    internalStorageAssert($json->mode() === 'json', 'JSON was not the default internal storage mode.');
    internalStorageAssert($json->databasePath() === $defaultDatabase, 'Development SQLite path did not use the documented default.');
    internalStorageAssert(!file_exists($defaultDatabase) && !is_dir(dirname($defaultDatabase)),
        'Path resolution created SQLite storage implicitly.');

    $sqlite = new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE' => 'sqlite',
        'GENERIC_INTERNAL_DATABASE_PATH' => '/var/lib/framework/runtime.sqlite',
    ], $fixture, 'Linux', ['/srv/framework/public']);
    internalStorageAssert($sqlite->mode() === 'sqlite'
        && $sqlite->databasePath() === '/var/lib/framework/runtime.sqlite',
        'Valid SQLite mode or Linux path was rejected.');

    $upperCase = new InternalStorageConfiguration(['GENERIC_INTERNAL_STORAGE' => ' JSON '], $fixture, 'Linux', []);
    internalStorageAssert($upperCase->mode() === 'json', 'Storage mode normalization is inconsistent.');
    internalStorageThrows(
        fn () => (new InternalStorageConfiguration(['GENERIC_INTERNAL_STORAGE' => 'mysql'], $fixture, 'Linux', []))->mode(),
        'An unsupported internal storage mode was accepted.'
    );

    $productionMissing = new InternalStorageConfiguration(['GENERIC_APP_ENV' => 'production'], $fixture, 'Linux', []);
    internalStorageThrows(fn () => $productionMissing->databasePath(),
        'Production accepted an implicit internal database path.');
    internalStorageAssert($productionMissing->pathReport()['reason'] === 'explicit_absolute_path_required',
        'Missing production path did not produce a safe reason code.');
    internalStorageThrows(
        fn () => (new InternalStorageConfiguration([
            'GENERIC_APP_ENV' => 'production',
            'GENERIC_INTERNAL_DATABASE_PATH' => 'storage/database/runtime.sqlite',
        ], $fixture, 'Linux', []))->databasePath(),
        'Production accepted a relative internal database path.'
    );

    $windows = new InternalStorageConfiguration([
        'GENERIC_INTERNAL_DATABASE_PATH' => 'C:\\FrameworkData\\runtime.sqlite',
    ], 'C:\\Framework', 'Windows', ['C:\\inetpub\\wwwroot']);
    internalStorageAssert($windows->databasePath() === 'C:\\FrameworkData\\runtime.sqlite',
        'A valid Windows drive path was not normalized correctly.');
    foreach (['\\\\server\\share\\runtime.sqlite', '//server/share/runtime.sqlite'] as $networkPath) {
        internalStorageThrows(
            fn () => (new InternalStorageConfiguration(['GENERIC_INTERNAL_DATABASE_PATH' => $networkPath],
                'C:\\Framework', 'Windows', []))->databasePath(),
            'A Windows network-share path was accepted.'
        );
    }
    internalStorageThrows(
        fn () => (new InternalStorageConfiguration(['GENERIC_INTERNAL_DATABASE_PATH' => 'C:\\data\\..\\runtime.sqlite'],
            'C:\\Framework', 'Windows', []))->databasePath(),
        'Windows path traversal was accepted.'
    );
    internalStorageThrows(
        fn () => (new InternalStorageConfiguration(['GENERIC_INTERNAL_DATABASE_PATH' => '/srv/data/../runtime.sqlite'],
            $fixture, 'Linux', []))->databasePath(),
        'Linux path traversal was accepted.'
    );

    foreach ([
        ['/srv/framework/public/runtime.sqlite', ['/srv/framework/public'], 'Linux', '/srv/framework'],
        ['C:\\inetpub\\wwwroot\\runtime.sqlite', ['C:\\inetpub\\wwwroot'], 'Windows', 'C:\\Framework'],
    ] as [$path, $roots, $family, $root]) {
        $configuration = new InternalStorageConfiguration(['GENERIC_INTERNAL_DATABASE_PATH' => $path], $root, $family, $roots);
        internalStorageAssert($configuration->pathReport()['reason'] === 'web_accessible_path_rejected',
            "A web-served {$family} path was accepted.");
    }

    $symlinkFixture = sys_get_temp_dir() . '/generic-internal-storage-link-' . bin2hex(random_bytes(6));
    mkdir($symlinkFixture . '/public', 0700, true);
    if (function_exists('symlink') && @symlink($symlinkFixture . '/public', $symlinkFixture . '/alias')) {
        $symlinkPath = new InternalStorageConfiguration([
            'GENERIC_INTERNAL_DATABASE_PATH' => $symlinkFixture . '/alias/runtime.sqlite',
        ], $fixture, 'Linux', [$symlinkFixture . '/public']);
        internalStorageAssert($symlinkPath->pathReport()['reason'] === 'web_accessible_path_rejected',
            'A symlink into a web-served path bypassed storage path validation.');
        @unlink($symlinkFixture . '/alias');
    }
    @rmdir($symlinkFixture . '/public');
    @rmdir($symlinkFixture);

    $missingSqlite = new SqliteRuntimeCapability(
        static fn (string $name): bool => $name === 'PDO',
        static fn (): array => ['odbc'],
        static fn (): ?string => null
    );
    $missingReport = $missingSqlite->report($json);
    internalStorageAssert($missingReport['pdoAvailable'] === true
        && $missingReport['pdoSqliteAvailable'] === false
        && $missingReport['sqliteRuntimeVersion'] === null
        && $missingReport['sqliteRuntimeCompatible'] === null
        && $missingReport['activeBackend'] === 'json'
        && $missingReport['operational'] === true,
        'Missing PDO SQLite incorrectly broke JSON compatibility.');

    $availableSqlite = new SqliteRuntimeCapability(
        static fn (string $name): bool => in_array($name, ['PDO', 'pdo_sqlite'], true),
        static fn (): array => ['sqlite'],
        static fn (): ?string => '3.45.0'
    );
    $sqliteReport = $availableSqlite->report($sqlite);
    internalStorageAssert($sqliteReport['sqliteCapable'] === true
        && $sqliteReport['sqliteRuntimeCompatible'] === true
        && $sqliteReport['sqliteActivationImplemented'] === false
        && $sqliteReport['activeBackend'] === 'json'
        && $sqliteReport['operational'] === false
        && $sqliteReport['reason'] === 'sqlite_activation_not_implemented',
        'SQLite selection became active or silently fell back without reporting its inactive status.');
    $unsupportedRuntime = new SqliteRuntimeCapability(
        static fn (string $name): bool => in_array($name, ['PDO', 'pdo_sqlite'], true),
        static fn (): array => ['sqlite'],
        static fn (): ?string => '3.34.1'
    );
    $unsupportedRuntimeReport = $unsupportedRuntime->report($sqlite);
    internalStorageAssert($unsupportedRuntimeReport['sqliteRuntimeCompatible'] === false
        && $unsupportedRuntimeReport['sqliteCapable'] === false,
        'Capability detection accepted an unsupported SQLite runtime.');
    internalStorageAssert(!array_key_exists('databasePath', $sqliteReport)
        && !array_key_exists('value', $sqliteReport['path']),
        'Runtime capability reporting exposed the internal storage path.');

    $invalidReport = $availableSqlite->report(new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE' => 'postgresql',
    ], $fixture, 'Linux', []));
    internalStorageAssert($invalidReport['modeValid'] === false
        && $invalidReport['reason'] === 'invalid_storage_mode'
        && $invalidReport['activeBackend'] === 'json',
        'Invalid storage mode reporting was unsafe.');

    $detector = new RuntimeDetector($missingSqlite, $json);
    internalStorageAssert($detector->information()['internalStorage'] === $missingReport,
        'Runtime diagnostics did not include the safe internal storage capability report.');

    internalStorageAssert(!file_exists($defaultDatabase) && !is_dir(dirname($defaultDatabase)),
        'Capability detection created a database or storage directory.');

    echo "Internal storage foundation tests passed.\n";
} finally {
    if (is_string($symlinkFixture)) {
        @unlink($symlinkFixture . '/alias');
        @rmdir($symlinkFixture . '/public');
        @rmdir($symlinkFixture);
    }
    if (is_file($defaultDatabase)) @unlink($defaultDatabase);
    @rmdir(dirname($defaultDatabase));
    @rmdir(dirname(dirname($defaultDatabase)));
    @rmdir($fixture);
}
