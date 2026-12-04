<?php

require_once __DIR__ . '/../Configuration/InternalStorageConfiguration.php';

/** Detect future SQLite support without opening or creating a database. */
final class SqliteRuntimeCapability
{
    public const MINIMUM_VERSION = '3.35.0';
    private $extensionLoaded;
    private $pdoDrivers;
    private $sqliteVersion;

    public function __construct(?callable $extensionLoaded = null, ?callable $pdoDrivers = null, ?callable $sqliteVersion = null)
    {
        $this->extensionLoaded = $extensionLoaded ?? static fn (string $name): bool => extension_loaded($name);
        $this->pdoDrivers = $pdoDrivers ?? static fn (): array => class_exists('PDO', false) ? PDO::getAvailableDrivers() : [];
        $this->sqliteVersion = $sqliteVersion ?? static function (): ?string {
            if (!class_exists('SQLite3', false) || !method_exists('SQLite3', 'version')) return null;
            $version = SQLite3::version();
            return is_array($version) && is_string($version['versionString'] ?? null)
                ? $version['versionString'] : null;
        };
    }

    public function report(?InternalStorageConfiguration $configuration = null): array
    {
        $configuration ??= new InternalStorageConfiguration();
        try {
            $mode = $configuration->mode();
            $modeValid = true;
        } catch (InvalidArgumentException) {
            $mode = 'invalid';
            $modeValid = false;
        }
        $pdo = ($this->extensionLoaded)('PDO') || class_exists('PDO', false);
        $drivers = $pdo ? (array)($this->pdoDrivers)() : [];
        $pdoSqlite = $pdo && in_array('sqlite', $drivers, true);
        $path = $configuration->pathReport();

        $runtimeVersion = ($this->sqliteVersion)();
        $runtimeCompatible = $runtimeVersion === null
            ? null
            : (preg_match('/^\d+\.\d+\.\d+/', $runtimeVersion) === 1
                && version_compare($runtimeVersion, self::MINIMUM_VERSION, '>='));

        return [
            'configuredMode' => $mode,
            'modeValid' => $modeValid,
            'activeBackend' => InternalStorageConfiguration::MODE_JSON,
            'sqliteActivationImplemented' => false,
            'pdoAvailable' => $pdo,
            'pdoSqliteAvailable' => $pdoSqlite,
            'sqliteRuntimeVersion' => $runtimeVersion,
            'sqliteRuntimeCompatible' => $runtimeCompatible,
            'path' => $path,
            'sqliteCapable' => $modeValid && $pdoSqlite && $runtimeCompatible !== false
                && $path['valid'] && $path['supportedLocation'],
            'operational' => $modeValid && $mode === InternalStorageConfiguration::MODE_JSON,
            'reason' => !$modeValid ? 'invalid_storage_mode'
                : ($mode === InternalStorageConfiguration::MODE_SQLITE ? 'sqlite_activation_not_implemented' : null),
        ];
    }
}
