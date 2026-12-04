<?php

require_once __DIR__ . '/../../Health/ApplicationHealthOperations.php';
require_once __DIR__ . '/../../Health/ApplicationHealthMonitor.php';
require_once __DIR__ . '/../Runtime/SqliteRuntimePathValidator.php';
require_once __DIR__ . '/../Runtime/SqliteRuntimeValidator.php';
require_once __DIR__ . '/../SqliteConnectionFactory.php';
require_once __DIR__ . '/../InternalSchema.php';

/**
 * Inactive backend-aware health adapter. JSON delegates byte-for-byte to the
 * established monitor; SQLite inspection opens only a read-only connection.
 */
final class BackendAwareHealthMonitor implements ApplicationHealthOperations
{
    private $backupHealth;
    private $maintenanceState;

    public function __construct(
        private readonly string $backend,
        private readonly ApplicationHealthOperations $delegate,
        private readonly ?string $sqlitePath = null,
        private readonly ?DatabaseCredentialEncryption $databaseEncryption = null,
        ?callable $backupHealth = null,
        ?callable $maintenanceState = null
    ) {
        if (!in_array($backend, ['json', 'sqlite'], true)
            || ($backend === 'sqlite' && (!is_string($sqlitePath) || $sqlitePath === ''))) {
            throw new InvalidArgumentException('Backend-aware health configuration is invalid.');
        }
        $this->backupHealth = $backupHealth;
        $this->maintenanceState = $maintenanceState;
    }

    public function detailed(array $processes, ?array $backup = null): array
    {
        if ($this->backend === 'json') return $this->delegate->detailed($processes, $backup);
        $report = $this->delegate->detailed($processes, $backup);
        $internal = $this->internalStorageHealth();
        $report['checks']['configuration'] = [
            'status'=>$internal['status'],
            'category'=>$internal['category'],
            'backend'=>'sqlite',
        ];
        $report['checks']['internalStorage'] = $internal;
        $statuses = array_column(array_filter($report['checks'], static fn (array $check): bool => isset($check['status'])), 'status');
        $report['status'] = in_array('unhealthy', $statuses, true) ? 'unhealthy'
            : (in_array('degraded', $statuses, true) ? 'degraded' : 'healthy');
        return $report;
    }

    public function restoreSafety(): array
    {
        if ($this->backend === 'json') return $this->delegate->restoreSafety();
        $health = $this->internalStorageHealth();
        return [
            'healthy'=>$health['status'] === 'healthy',
            'check'=>'internal_storage.sqlite',
            'errorCode'=>$health['status'] === 'healthy' ? null : 'INTERNAL_STORAGE_UNHEALTHY',
            'reason'=>$health['category'],
        ];
    }

    public function internalStorageHealth(): array
    {
        if ($this->backend === 'json') {
            return ['status'=>'healthy', 'category'=>'json_monitor_delegated', 'backend'=>'json', 'readOnly'=>true];
        }
        $base = ['backend'=>'sqlite', 'readOnly'=>true, 'databaseCreated'=>false, 'checkedAt'=>gmdate(DATE_ATOM)];
        try {
            if (!is_file($this->sqlitePath) || !is_readable($this->sqlitePath)) {
                return $base + ['status'=>'unhealthy', 'category'=>'storage_unavailable'];
            }
            $permissions = @fileperms($this->sqlitePath);
            if (PHP_OS_FAMILY !== 'Windows' && (!is_int($permissions) || ($permissions & 0077) !== 0)) {
                return $base + ['status'=>'unhealthy', 'category'=>'filesystem_permissions_unsafe'];
            }
            $configuration = (new SqliteRuntimePathValidator())->configuration($this->sqlitePath);
            $connection = (new SqliteConnectionFactory($configuration))->openExistingReadOnly();
            $transactions = new SqliteTransactionManager($connection);
            $validated = (new SqliteRuntimeValidator())->validateDomains(
                $connection,
                $transactions,
                'active',
                $this->databaseEncryption
            );
            $integrity = $connection->query('PRAGMA quick_check')->fetchColumn();
            if ($integrity !== 'ok') return $base + ['status'=>'unhealthy', 'category'=>'sqlite_corrupt'];
            $metadata = $validated['metadata'];
            $backup = is_callable($this->backupHealth) ? ($this->backupHealth)() : null;
            $maintenance = is_callable($this->maintenanceState) ? ($this->maintenanceState)() : null;
            $backupReady = is_array($backup) && ($backup['status'] ?? null) === 'healthy';
            $maintenanceValid = is_array($maintenance)
                && in_array($maintenance['state'] ?? null, ['normal', 'draining', 'quiescent'], true);
            $status = $backupReady && $maintenanceValid ? 'healthy' : 'degraded';
            return $base + [
                'status'=>$status,
                'category'=>$status === 'healthy' ? 'sqlite_storage_valid' : 'operational_readiness_incomplete',
                'schemaVersion'=>$metadata->schemaVersion,
                'schemaCompatible'=>$metadata->schemaVersion === InternalSchema::latestVersion(),
                'lifecycle'=>$metadata->state,
                'storageGeneration'=>$metadata->generation,
                'installationIdentityFingerprint'=>hash('sha256', (string) $metadata->installationId),
                'databaseIdentityFingerprint'=>hash('sha256', $metadata->databaseId),
                'filesystemReadable'=>true,
                'filesystemWritable'=>is_writable($this->sqlitePath),
                'sqliteIntegrity'=>'ok',
                'backupReadiness'=>$backup === null ? 'unknown' : ($backup['status'] ?? 'unknown'),
                'maintenanceState'=>$maintenance['state'] ?? 'unknown',
            ];
        } catch (PDOException $exception) {
            $busy = str_contains(strtolower($exception->getMessage()), 'busy')
                || str_contains(strtolower($exception->getMessage()), 'locked');
            return $base + ['status'=>'unhealthy', 'category'=>$busy ? 'sqlite_busy' : 'sqlite_unavailable'];
        } catch (InternalStorageException $exception) {
            return $base + ['status'=>'unhealthy', 'category'=>$exception->reason()];
        } catch (Throwable) {
            return $base + ['status'=>'unhealthy', 'category'=>'sqlite_health_validation_failed'];
        }
    }

    public function forgetDatabaseHealth(?string $databaseId = null): void
    {
        $this->delegate->forgetDatabaseHealth($databaseId);
    }

    public function forgetServerHealth(string $serverId): void
    {
        $this->delegate->forgetServerHealth($serverId);
    }

    public function databaseStatus(?string $databaseId = null): array
    {
        return $this->delegate->databaseStatus($databaseId);
    }

    public function serverStatus(string $serverId, bool $checkDisabled = false): array
    {
        return $this->delegate->serverStatus($serverId, $checkDisabled);
    }
}
