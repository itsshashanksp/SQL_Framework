<?php

require_once __DIR__ . '/AbstractSqliteRepository.php';
require_once __DIR__ . '/../Contracts/ApplicationRuntimeStorage.php';
require_once __DIR__ . '/../../Runtime/ApplicationRuntimeManager.php';

final class SqliteApplicationRuntimeManager extends AbstractSqliteRepository implements ApplicationRuntimeStorage
{
    private const SERVICES = ['api', 'sqlParser'];

    public function status(string $service): array
    {
        $this->assertService($service);
        $statement = $this->connection->prepare('SELECT enabled, updated_at, reloaded_at FROM application_services WHERE service_id = :service');
        $statement->execute(['service'=>$service]);
        $row = $statement->fetch();
        if (!is_array($row)) throw new RuntimeException('Invalid application runtime state.');
        return $this->publicStatus($service, self::boolean($row['enabled']), $row['updated_at'], $row['reloaded_at']);
    }

    public function control(string $service, string $operation): array
    {
        $this->assertService($service);
        if (!in_array($operation, ['start', 'stop', 'restart'], true)) {
            throw new InvalidArgumentException('Unsupported application runtime operation.');
        }
        return $this->transactions->write(function (PDO $connection) use ($service, $operation): array {
            $now = gmdate(DATE_ATOM);
            $enabled = $operation !== 'stop';
            $statement = $connection->prepare(<<<'SQL'
UPDATE application_services SET enabled=:enabled, updated_at=:updated_at,
reloaded_at=CASE WHEN :restart = 1 THEN :reloaded_at ELSE reloaded_at END
WHERE service_id=:service
SQL);
            $statement->execute(['enabled'=>self::storedBoolean($enabled), 'updated_at'=>$now,
                'restart'=>$operation === 'restart' ? 1 : 0, 'reloaded_at'=>$now, 'service'=>$service]);
            if ($statement->rowCount() !== 1) throw new RuntimeException('Invalid application runtime state.');
            $connection->exec('UPDATE application_runtime SET generation=generation+1, updated_at=CURRENT_TIMESTAMP WHERE singleton_id=1');
            return $this->status($service);
        });
    }

    public function enabled(string $service): bool
    {
        return $this->status($service)['applicationRuntime']['enabled'];
    }

    public function importState(array $state): void
    {
        ApplicationRuntimeManager::validateState($state);
        $this->transactions->write(function (PDO $connection) use ($state): void {
            $runtime = $connection->prepare(
                'UPDATE application_runtime SET generation=:generation, updated_at=:updated_at WHERE singleton_id=1'
            );
            $updatedAt = null;
            foreach ($state['services'] as $value) {
                if ($value['updatedAt'] !== null && ($updatedAt === null || strcmp($value['updatedAt'], $updatedAt) > 0)) {
                    $updatedAt = $value['updatedAt'];
                }
            }
            $runtime->execute(['generation'=>$state['generation'], 'updated_at'=>$updatedAt ?? gmdate(DATE_ATOM)]);
            $service = $connection->prepare(
                'UPDATE application_services SET enabled=:enabled, updated_at=:updated_at, reloaded_at=:reloaded_at WHERE service_id=:service'
            );
            foreach ($state['services'] as $id => $value) {
                $service->execute(['enabled'=>self::storedBoolean($value['enabled']), 'updated_at'=>$value['updatedAt'],
                    'reloaded_at'=>$value['reloadedAt'], 'service'=>$id]);
            }
        });
    }

    public function exportState(): array
    {
        $generation = (int)$this->connection->query(
            'SELECT generation FROM application_runtime WHERE singleton_id=1'
        )->fetchColumn();
        $services = [];
        foreach (self::SERVICES as $id) {
            $statement = $this->connection->prepare(
                'SELECT enabled, updated_at, reloaded_at FROM application_services WHERE service_id=:service'
            );
            $statement->execute(['service'=>$id]);
            $row = $statement->fetch();
            if (!is_array($row)) throw new RuntimeException('Invalid application runtime state.');
            $services[$id] = ['enabled'=>self::boolean($row['enabled']),
                'updatedAt'=>$row['updated_at'], 'reloadedAt'=>$row['reloaded_at']];
        }
        return ['version'=>1, 'generation'=>$generation, 'services'=>$services];
    }

    private function publicStatus(string $service, bool $enabled, ?string $updatedAt, ?string $reloadedAt): array
    {
        return [
            'running'=>$enabled, 'service'=>$service === 'sqlParser' ? 'sqlparser' : $service,
            'healthy'=>$enabled, 'status'=>$enabled ? 'enabled' : 'disabled',
            'lifecycleManaged'=>true, 'controlMode'=>'application',
            'infrastructure'=>['managedExternally'=>true, 'status'=>'externally managed', 'healthy'=>null],
            'applicationRuntime'=>['enabled'=>$enabled, 'status'=>$enabled ? 'enabled' : 'disabled',
                'updatedAt'=>$updatedAt, 'reloadedAt'=>$reloadedAt],
            'port'=>null, 'pid'=>null, 'startedAt'=>null, 'uptimeSeconds'=>null, 'version'=>null,
        ];
    }

    private function assertService(string $service): void
    {
        if (!in_array($service, self::SERVICES, true)) throw new InvalidArgumentException('Unsupported application runtime service.');
    }
}
