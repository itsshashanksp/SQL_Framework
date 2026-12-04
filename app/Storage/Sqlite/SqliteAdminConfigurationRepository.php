<?php

require_once __DIR__ . '/AbstractSqliteRepository.php';
require_once __DIR__ . '/../Contracts/AdminConfigurationStorage.php';
require_once __DIR__ . '/../../Repositories/AdminConfigurationRepository.php';

final class SqliteAdminConfigurationRepository extends AbstractSqliteRepository implements AdminConfigurationStorage
{
    public function load(): array
    {
        $row = $this->connection->query('SELECT * FROM admin_configuration WHERE singleton_id = 1')->fetch();
        $cors = $this->connection->query('SELECT credentials_enabled FROM cors_configuration WHERE singleton_id = 1')->fetch();
        if (!is_array($row) || !is_array($cors)) {
            throw new RuntimeException('Invalid admin configuration.');
        }
        $configuration = [
            'version' => 6,
            'server' => [
                'apiPortMinimum' => (int)$row['api_port_minimum'], 'apiPortMaximum' => (int)$row['api_port_maximum'],
                'parserPortMinimum' => (int)$row['parser_port_minimum'], 'parserPortMaximum' => (int)$row['parser_port_maximum'],
                'adminPort' => (int)$row['admin_port'], 'bindAddress' => (string)$row['bind_address'],
            ],
            'cors' => [
                'allowedOrigins' => array_map('strval', $this->connection->query('SELECT origin FROM cors_origins ORDER BY position')->fetchAll(PDO::FETCH_COLUMN)),
                'credentialsEnabled' => self::boolean($cors['credentials_enabled']),
                'allowedMethods' => array_map('strval', $this->connection->query('SELECT method FROM cors_methods ORDER BY position')->fetchAll(PDO::FETCH_COLUMN)),
            ],
            'authentication' => ['mode' => (string)$row['authentication_mode']],
            'runtime' => [
                'query' => ['timeoutSeconds' => (int)$row['query_timeout_seconds']],
                'rateLimit' => [
                    'api' => ['enabled' => self::boolean($row['api_rate_limit_enabled']), 'requests' => (int)$row['api_rate_limit_requests'], 'windowSeconds' => (int)$row['api_rate_limit_window_seconds']],
                    'login' => ['enabled' => self::boolean($row['login_rate_limit_enabled']), 'maximumAttempts' => (int)$row['login_maximum_attempts'], 'windowSeconds' => (int)$row['login_window_seconds'], 'lockoutSeconds' => (int)$row['login_lockout_seconds']],
                ],
                'session' => ['idleTimeoutSeconds' => (int)$row['session_idle_timeout_seconds'], 'absoluteTimeoutSeconds' => (int)$row['session_absolute_timeout_seconds']],
                'request' => ['maxBodyBytes' => (int)$row['request_max_body_bytes'], 'defaultPageSize' => (int)$row['request_default_page_size'], 'maxPageSize' => (int)$row['request_max_page_size']],
            ],
            'backup' => ['enabled' => self::boolean($row['backup_enabled']), 'frequency' => (string)$row['backup_frequency'], 'time' => (string)$row['backup_time'], 'retention' => (int)$row['backup_retention']],
        ];
        $this->validate($configuration);
        return $configuration;
    }

    public function save(array $configuration): void
    {
        $this->validate($configuration);
        $this->transactions->write(fn (PDO $connection) => $this->persist($connection, $configuration));
    }

    public function update(callable $operation)
    {
        return $this->transactions->write(function (PDO $connection) use ($operation) {
            $configuration = $this->load();
            $result = $operation($configuration);
            $this->validate($configuration);
            $this->persist($connection, $configuration);
            return $result;
        });
    }

    public function validate(array $configuration): void
    {
        (new AdminConfigurationRepository('/dev/null'))->validate($configuration);
    }

    private function persist(PDO $connection, array $c): void
    {
        $s = $c['server']; $r = $c['runtime']; $b = $c['backup'];
        $statement = $connection->prepare(<<<'SQL'
INSERT INTO admin_configuration VALUES (1, :api_min, :api_max, :parser_min, :parser_max,
:admin_port, :bind, :auth, :query_timeout, :api_enabled, :api_requests, :api_window,
:login_enabled, :login_attempts, :login_window, :login_lockout, :session_idle,
:session_absolute, :body_bytes, :default_page, :max_page, :backup_enabled,
:backup_frequency, :backup_time, :backup_retention, CURRENT_TIMESTAMP)
ON CONFLICT(singleton_id) DO UPDATE SET api_port_minimum=excluded.api_port_minimum,
api_port_maximum=excluded.api_port_maximum, parser_port_minimum=excluded.parser_port_minimum,
parser_port_maximum=excluded.parser_port_maximum, admin_port=excluded.admin_port,
bind_address=excluded.bind_address, authentication_mode=excluded.authentication_mode,
query_timeout_seconds=excluded.query_timeout_seconds, api_rate_limit_enabled=excluded.api_rate_limit_enabled,
api_rate_limit_requests=excluded.api_rate_limit_requests, api_rate_limit_window_seconds=excluded.api_rate_limit_window_seconds,
login_rate_limit_enabled=excluded.login_rate_limit_enabled, login_maximum_attempts=excluded.login_maximum_attempts,
login_window_seconds=excluded.login_window_seconds, login_lockout_seconds=excluded.login_lockout_seconds,
session_idle_timeout_seconds=excluded.session_idle_timeout_seconds, session_absolute_timeout_seconds=excluded.session_absolute_timeout_seconds,
request_max_body_bytes=excluded.request_max_body_bytes, request_default_page_size=excluded.request_default_page_size,
request_max_page_size=excluded.request_max_page_size, backup_enabled=excluded.backup_enabled,
backup_frequency=excluded.backup_frequency, backup_time=excluded.backup_time,
backup_retention=excluded.backup_retention, updated_at=CURRENT_TIMESTAMP
SQL);
        $statement->execute([
            'api_min'=>$s['apiPortMinimum'], 'api_max'=>$s['apiPortMaximum'], 'parser_min'=>$s['parserPortMinimum'],
            'parser_max'=>$s['parserPortMaximum'], 'admin_port'=>$s['adminPort'], 'bind'=>$s['bindAddress'],
            'auth'=>$c['authentication']['mode'], 'query_timeout'=>$r['query']['timeoutSeconds'],
            'api_enabled'=>self::storedBoolean($r['rateLimit']['api']['enabled']), 'api_requests'=>$r['rateLimit']['api']['requests'],
            'api_window'=>$r['rateLimit']['api']['windowSeconds'], 'login_enabled'=>self::storedBoolean($r['rateLimit']['login']['enabled']),
            'login_attempts'=>$r['rateLimit']['login']['maximumAttempts'], 'login_window'=>$r['rateLimit']['login']['windowSeconds'],
            'login_lockout'=>$r['rateLimit']['login']['lockoutSeconds'], 'session_idle'=>$r['session']['idleTimeoutSeconds'],
            'session_absolute'=>$r['session']['absoluteTimeoutSeconds'], 'body_bytes'=>$r['request']['maxBodyBytes'],
            'default_page'=>$r['request']['defaultPageSize'], 'max_page'=>$r['request']['maxPageSize'],
            'backup_enabled'=>self::storedBoolean($b['enabled']), 'backup_frequency'=>$b['frequency'],
            'backup_time'=>$b['time'], 'backup_retention'=>$b['retention'],
        ]);
        $cors = $connection->prepare("INSERT INTO cors_configuration (singleton_id, credentials_enabled, updated_at) VALUES (1, :enabled, CURRENT_TIMESTAMP) ON CONFLICT(singleton_id) DO UPDATE SET credentials_enabled=excluded.credentials_enabled, updated_at=CURRENT_TIMESTAMP");
        $cors->execute(['enabled' => self::storedBoolean($c['cors']['credentialsEnabled'])]);
        $connection->exec('DELETE FROM cors_origins');
        $connection->exec('DELETE FROM cors_methods');
        $origin = $connection->prepare('INSERT INTO cors_origins (origin, position) VALUES (:value, :position)');
        foreach ($c['cors']['allowedOrigins'] as $position => $value) $origin->execute(['value'=>$value, 'position'=>$position]);
        $method = $connection->prepare('INSERT INTO cors_methods (method, position) VALUES (:value, :position)');
        foreach ($c['cors']['allowedMethods'] as $position => $value) $method->execute(['value'=>$value, 'position'=>$position]);
    }
}
