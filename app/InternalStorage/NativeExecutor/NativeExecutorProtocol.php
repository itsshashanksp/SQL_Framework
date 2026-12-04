<?php

require_once __DIR__ . '/../Maintenance/HostCommandExecution.php';
require_once __DIR__ . '/../Authority/AuthorityRecord.php';

interface NativeExecutorTransport
{
    public function exchange(string $request, int $timeoutMilliseconds, int $maximumResponseBytes): string;
}

interface NativeExecutorReplayGuard
{
    public function claim(string $requestId, DateTimeImmutable $expiresAt): void;
}

interface NativeExecutorAuditSink
{
    public function record(array $record): void;
}

interface NativeExecutorOperationHandler
{
    public function execute(HostMaintenanceCommand $command, int $timeoutMilliseconds): HostMaintenanceResult;
}

final class NativeExecutorTargetPolicy
{
    private const CORE = ['databaseId', 'databasePath', 'deploymentId', 'hostId', 'installationId'];

    public function __construct(
        private readonly string $platform,
        private readonly array $allowed
    ) {
        if (!in_array($platform, ['windows', 'linux'], true)
            || $allowed === []
            || array_is_list($allowed)) {
            throw new InternalStorageException('native_executor_target_policy_invalid');
        }
        foreach ($allowed as $key => $value) {
            if (!is_string($key) || (!is_string($value) && !is_int($value))) {
                throw new InternalStorageException('native_executor_target_policy_invalid');
            }
        }
    }

    public function authorize(HostMaintenanceCommand $command): void
    {
        if ($command->platform !== $this->platform) {
            throw new InternalStorageException('native_executor_platform_mismatch');
        }
        foreach (self::CORE as $key) {
            $this->exact($command, $key);
        }
        foreach (array_keys($command->arguments) as $key) {
            if ($key === 'paths') {
                $database = (string)$this->allowedValue('databasePath');
                $expected = [$database, $database . '-wal', $database . '-shm'];
                if (($command->arguments[$key] ?? null) !== $expected) {
                    throw new InternalStorageException('native_executor_target_not_allowed');
                }
                continue;
            }
            if ($key === 'processId') {
                if (!is_int($command->arguments[$key] ?? null) || $command->arguments[$key] < 1) {
                    throw new InternalStorageException('native_executor_target_not_allowed');
                }
                continue;
            }
            if ($key === 'workerClass') {
                $workers = ['api', 'admin', 'sqlParser', 'cli', 'scheduler', 'backup', 'background'];
                if (!in_array($command->arguments[$key] ?? null, $workers, true)) {
                    throw new InternalStorageException('native_executor_target_not_allowed');
                }
                continue;
            }
            if (!in_array($key, self::CORE, true)) {
                $this->exact($command, $key);
            }
        }
    }

    private function exact(HostMaintenanceCommand $command, string $key): void
    {
        $expected = $this->allowedValue($key);
        if (!array_key_exists($key, $command->arguments)
            || (string)$command->arguments[$key] !== (string)$expected) {
            throw new InternalStorageException('native_executor_target_not_allowed');
        }
    }

    private function allowedValue(string $key): string|int
    {
        if (!array_key_exists($key, $this->allowed)) {
            throw new InternalStorageException('native_executor_target_policy_incomplete');
        }
        return $this->allowed[$key];
    }
}

final class FileNativeExecutorReplayGuard implements NativeExecutorReplayGuard
{
    public function __construct(private readonly string $path)
    {
        $absolute = str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#D', $path) === 1;
        $parent = dirname($path);
        if (!$absolute
            || preg_match('#^(?:\\\\|//)#D', $path) === 1
            || is_link($path)
            || (!is_dir($parent) && !@mkdir($parent, 0700, true))) {
            throw new InternalStorageException('native_executor_replay_store_unavailable');
        }
        @chmod($parent, 0700);
        $this->validatePath($parent, true);
    }

    public function claim(string $requestId, DateTimeImmutable $expiresAt): void
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $requestId) !== 1) {
            throw new InternalStorageException('native_executor_request_invalid');
        }
        $this->validatePath(dirname($this->path), true);
        $handle = @fopen($this->path, 'c+b');
        if ($handle === false || is_link($this->path)) {
            throw new InternalStorageException('native_executor_replay_store_unavailable');
        }
        @chmod($this->path, 0600);
        $this->validatePath($this->path, false);
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new InternalStorageException('native_executor_replay_store_unavailable');
            }
            rewind($handle);
            $raw = stream_get_contents($handle);
            try {
                $values = $raw === '' ? [] : json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            } catch (Throwable $exception) {
                throw new InternalStorageException('native_executor_replay_store_corrupt', $exception);
            }
            if (!is_array($values) || ($values !== [] && array_is_list($values))) {
                throw new InternalStorageException('native_executor_replay_store_corrupt');
            }
            $now = time();
            foreach ($values as $id => $expiry) {
                if (!is_int($expiry) || $expiry < $now) {
                    unset($values[$id]);
                }
            }
            if (isset($values[$requestId])) {
                throw new InternalStorageException('native_executor_request_replayed');
            }
            $values[$requestId] = $expiresAt->getTimestamp();
            $json = json_encode($values, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            rewind($handle);
            if (!ftruncate($handle, 0)) {
                throw new InternalStorageException('native_executor_replay_store_unavailable');
            }
            $offset = 0;
            while ($offset < strlen($json)) {
                $written = fwrite($handle, substr($json, $offset));
                if ($written === false || $written === 0) {
                    throw new InternalStorageException('native_executor_replay_store_unavailable');
                }
                $offset += $written;
            }
            if (!fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
                throw new InternalStorageException('native_executor_replay_store_unavailable');
            }
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }

    private function validatePath(string $path, bool $directory): void
    {
        if (($directory ? !is_dir($path) : !is_file($path)) || is_link($path)) {
            throw new InternalStorageException('native_executor_replay_store_unavailable');
        }
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        clearstatcache(true, $path);
        $permissions = @fileperms($path);
        $owner = @fileowner($path);
        if (!is_int($permissions)
            || ($permissions & 0077) !== 0
            || (function_exists('posix_geteuid') && $owner !== posix_geteuid())) {
            throw new InternalStorageException('native_executor_replay_store_permissions_unsafe');
        }
    }
}

final class NativeExecutorProtocolEndpoint
{
    public const VERSION = 1;
    public const MAXIMUM_FRAME_BYTES = 65536;

    private $authorizer;
    private $maintenanceVerifier;

    public function __construct(
        private readonly string $platform,
        private readonly string $deploymentId,
        private readonly string $installationId,
        private readonly string $databaseId,
        private readonly string $hostId,
        private readonly string $key,
        private readonly NativeExecutorTargetPolicy $targets,
        private readonly NativeExecutorReplayGuard $replay,
        private readonly NativeExecutorOperationHandler $handler,
        private readonly NativeExecutorAuditSink $audit,
        callable $authorizer,
        callable $maintenanceVerifier
    ) {
        foreach ([$deploymentId, $installationId, $databaseId, $hostId] as $id) {
            if (preg_match('/^[a-f0-9]{64}$/D', $id) !== 1) {
                throw new InternalStorageException('native_executor_identity_invalid');
            }
        }
        if (strlen($key) < 32) {
            throw new InternalStorageException('native_executor_key_invalid');
        }
        $this->authorizer = $authorizer;
        $this->maintenanceVerifier = $maintenanceVerifier;
    }

    public function handle(string $frame): string
    {
        if (strlen($frame) > self::MAXIMUM_FRAME_BYTES) {
            throw new InternalStorageException('native_executor_request_too_large');
        }
        $request = $this->decode($frame);
        $requestId = is_string($request['requestId'] ?? null) ? $request['requestId'] : null;
        $operation = is_string($request['operation'] ?? null) ? $request['operation'] : null;
        try {
            $this->validateRequest($request);
            $this->replay->claim($request['requestId'], new DateTimeImmutable($request['expiresAt']));
            $command = new HostMaintenanceCommand(
                $request['platform'],
                $request['operation'],
                $request['parameters']
            );
            $this->targets->authorize($command);
            if (($this->authorizer)($request['authorizationContext'], $command, $request) !== true) {
                throw new InternalStorageException('native_executor_unauthorized');
            }
            if (($this->maintenanceVerifier)(
                $request['maintenanceRequestId'],
                $request['maintenanceGeneration'],
                $request
            ) !== true) {
                throw new InternalStorageException('native_executor_stale_maintenance_generation');
            }
            $started = microtime(true);
            $result = $this->handler->execute($command, 5000);
            $elapsed = (int)round((microtime(true) - $started) * 1000);
            if ($elapsed > 5000) {
                throw new InternalStorageException('native_executor_timeout');
            }
            $code = $result->successful ? 'operation_succeeded' : 'operation_failed';
            $this->audit($request, $code, $elapsed);
            return $this->response($request, $result, $code, null);
        } catch (InternalStorageException $exception) {
            if ($requestId !== null && $operation !== null
                && preg_match('/^[a-f0-9]{32}$/D', $requestId) === 1) {
                $this->audit($request, $exception->reason(), 0);
                return $this->response(
                    $request,
                    new HostMaintenanceResult(false, true, []),
                    $exception->reason(),
                    $exception->reason()
                );
            }
            throw $exception;
        }
    }

    private function validateRequest(array $request): void
    {
        $fields = [
            'authorizationContext', 'databaseId', 'deploymentId', 'expiresAt', 'hostId',
            'installationId', 'issuedAt', 'maintenanceGeneration', 'maintenanceRequestId',
            'operation', 'parameters', 'platform', 'protocolVersion', 'requestId', 'signature',
        ];
        $keys = array_keys($request);
        sort($keys);
        sort($fields);
        if ($keys !== $fields
            || $request['protocolVersion'] !== self::VERSION
            || $request['platform'] !== $this->platform
            || !self::id($request['requestId'] ?? null, 32)
            || !self::id($request['maintenanceRequestId'] ?? null, 32)
            || !is_int($request['maintenanceGeneration'] ?? null)
            || $request['maintenanceGeneration'] < 1
            || !is_array($request['authorizationContext'] ?? null)
            || !is_array($request['parameters'] ?? null)) {
            throw new InternalStorageException('native_executor_request_invalid');
        }
        foreach (['deploymentId', 'installationId', 'databaseId', 'hostId'] as $field) {
            if (!is_string($request[$field] ?? null)
                || !hash_equals($this->{$field}, $request[$field])) {
                throw new InternalStorageException('native_executor_identity_mismatch');
            }
        }
        $authorizationKeys = array_keys($request['authorizationContext']);
        sort($authorizationKeys);
        if ($authorizationKeys !== ['approvalId', 'operatorId', 'scope']
            || !self::id($request['authorizationContext']['approvalId'] ?? null, 32)
            || !self::id($request['authorizationContext']['operatorId'] ?? null, 64)
            || $request['authorizationContext']['scope'] !== 'host_maintenance') {
            throw new InternalStorageException('native_executor_unauthorized');
        }
        try {
            $issued = new DateTimeImmutable($request['issuedAt']);
            $expires = new DateTimeImmutable($request['expiresAt']);
        } catch (Throwable) {
            throw new InternalStorageException('native_executor_request_invalid');
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($issued > $now || $expires <= $now
            || $expires->getTimestamp() - $issued->getTimestamp() > 120) {
            throw new InternalStorageException('native_executor_request_expired');
        }
        $signature = $request['signature'];
        if (!self::id($signature, 64)) {
            throw new InternalStorageException('native_executor_authentication_failed');
        }
        unset($request['signature']);
        $expected = hash_hmac('sha256', AuthorityRecord::canonicalJson($request), $this->key);
        if (!hash_equals($expected, $signature)) {
            throw new InternalStorageException('native_executor_authentication_failed');
        }
    }

    private function response(
        array $request,
        HostMaintenanceResult $result,
        string $code,
        ?string $diagnostic
    ): string {
        $values = [
            'protocolVersion'=>self::VERSION,
            'requestId'=>$request['requestId'],
            'operation'=>$request['operation'],
            'executionStatus'=>$result->successful ? 'success' : 'failure',
            'resultCode'=>$code,
            'hostId'=>$this->hostId,
            'observedState'=>$result->evidence,
            'evidenceReference'=>hash('sha256', AuthorityRecord::canonicalJson($result->evidence)),
            'timestamp'=>gmdate(DATE_ATOM),
            'redactedDiagnostic'=>$diagnostic,
        ];
        $values['signature'] = hash_hmac('sha256', AuthorityRecord::canonicalJson($values), $this->key);
        $json = json_encode($values, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAXIMUM_FRAME_BYTES) {
            throw new InternalStorageException('native_executor_response_too_large');
        }
        return $json;
    }

    private function decode(string $frame): array
    {
        try {
            $value = json_decode($frame, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            throw new InternalStorageException('native_executor_request_malformed', $exception);
        }
        if (!is_array($value) || array_is_list($value)) {
            throw new InternalStorageException('native_executor_request_malformed');
        }
        return $value;
    }

    private function audit(array $request, string $resultCode, int $elapsed): void
    {
        $this->audit->record([
            'timestamp'=>gmdate(DATE_ATOM),
            'requestId'=>$request['requestId'] ?? null,
            'operation'=>$request['operation'] ?? null,
            'hostId'=>$this->hostId,
            'deploymentFingerprint'=>hash('sha256', $this->deploymentId),
            'resultCode'=>$resultCode,
            'elapsedMilliseconds'=>$elapsed,
        ]);
    }

    private static function id(mixed $value, int $length): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{' . $length . '}$/D', $value) === 1;
    }
}

class AuthenticatedNativeExecutor implements MaintenanceBoundCommandExecutor
{
    private ?string $maintenanceRequestId = null;
    private ?int $maintenanceGeneration = null;

    public function __construct(
        private readonly string $platform,
        private readonly string $classification,
        private readonly string $deploymentId,
        private readonly string $installationId,
        private readonly string $databaseId,
        private readonly string $hostId,
        private readonly string $key,
        private readonly array $authorizationContext,
        private readonly NativeExecutorTransport $transport,
        private readonly int $timeoutMilliseconds = 3000
    ) {
        if (!in_array($platform, ['windows', 'linux'], true)
            || !in_array($classification, ['synthetic', 'native_disposable', 'production'], true)
            || strlen($key) < 32
            || $timeoutMilliseconds < 100
            || $timeoutMilliseconds > 5000) {
            throw new InternalStorageException('native_executor_client_invalid');
        }
    }

    public function bindMaintenance(string $requestId, int $generation): void
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $requestId) !== 1 || $generation < 1) {
            throw new InternalStorageException('native_executor_maintenance_binding_invalid');
        }
        $this->maintenanceRequestId = $requestId;
        $this->maintenanceGeneration = $generation;
    }

    public function evidenceClassification(): string
    {
        return $this->classification;
    }

    public function execute(HostMaintenanceCommand $command): HostMaintenanceResult
    {
        if ($command->platform !== $this->platform
            || $this->maintenanceRequestId === null
            || $this->maintenanceGeneration === null) {
            throw new InternalStorageException('native_executor_maintenance_unbound');
        }
        $issued = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $request = [
            'protocolVersion'=>NativeExecutorProtocolEndpoint::VERSION,
            'requestId'=>bin2hex(random_bytes(16)),
            'operation'=>$command->operation,
            'deploymentId'=>$this->deploymentId,
            'installationId'=>$this->installationId,
            'databaseId'=>$this->databaseId,
            'hostId'=>$this->hostId,
            'maintenanceRequestId'=>$this->maintenanceRequestId,
            'maintenanceGeneration'=>$this->maintenanceGeneration,
            'authorizationContext'=>$this->authorizationContext,
            'issuedAt'=>$issued->format(DATE_ATOM),
            'expiresAt'=>$issued->modify('+30 seconds')->format(DATE_ATOM),
            'parameters'=>$command->arguments,
            'platform'=>$this->platform,
        ];
        $request['signature'] = hash_hmac('sha256', AuthorityRecord::canonicalJson($request), $this->key);
        $frame = json_encode($request, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $responseFrame = $this->transport->exchange(
            $frame,
            $this->timeoutMilliseconds,
            NativeExecutorProtocolEndpoint::MAXIMUM_FRAME_BYTES
        );
        if (strlen($responseFrame) > NativeExecutorProtocolEndpoint::MAXIMUM_FRAME_BYTES) {
            throw new InternalStorageException('native_executor_response_too_large');
        }
        try {
            $response = json_decode($responseFrame, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            throw new InternalStorageException('native_executor_response_malformed', $exception);
        }
        $this->validateResponse($response, $request);
        return new HostMaintenanceResult(
            $response['executionStatus'] === 'success',
            true,
            $response['observedState']
        );
    }

    private function validateResponse(array $response, array $request): void
    {
        $fields = [
            'evidenceReference', 'executionStatus', 'hostId', 'observedState', 'operation',
            'protocolVersion', 'redactedDiagnostic', 'requestId', 'resultCode', 'signature', 'timestamp',
        ];
        $keys = array_keys($response);
        sort($keys);
        sort($fields);
        if ($keys !== $fields
            || $response['protocolVersion'] !== NativeExecutorProtocolEndpoint::VERSION
            || !hash_equals($request['requestId'], (string)$response['requestId'])
            || !hash_equals($request['operation'], (string)$response['operation'])
            || !hash_equals($this->hostId, (string)$response['hostId'])
            || !in_array($response['executionStatus'], ['success', 'failure'], true)
            || !is_array($response['observedState'])
            || !is_string($response['resultCode'])
            || preg_match('/^[a-z0-9_]{2,96}$/D', $response['resultCode']) !== 1) {
            throw new InternalStorageException('native_executor_response_invalid');
        }
        $signature = $response['signature'];
        unset($response['signature']);
        $expected = hash_hmac('sha256', AuthorityRecord::canonicalJson($response), $this->key);
        if (!is_string($signature) || !hash_equals($expected, $signature)) {
            throw new InternalStorageException('native_executor_response_authentication_failed');
        }
        if ($response['executionStatus'] !== 'success') {
            throw new InternalStorageException($response['resultCode']);
        }
    }
}

final class WindowsNativeExecutor extends AuthenticatedNativeExecutor
{
    public function __construct(
        string $classification,
        string $deploymentId,
        string $installationId,
        string $databaseId,
        string $hostId,
        string $key,
        array $authorizationContext,
        NativeExecutorTransport $transport,
        int $timeoutMilliseconds = 3000
    ) {
        parent::__construct('windows', $classification, $deploymentId, $installationId, $databaseId,
            $hostId, $key, $authorizationContext, $transport, $timeoutMilliseconds);
    }
}

final class LinuxNativeExecutor extends AuthenticatedNativeExecutor
{
    public function __construct(
        string $classification,
        string $deploymentId,
        string $installationId,
        string $databaseId,
        string $hostId,
        string $key,
        array $authorizationContext,
        NativeExecutorTransport $transport,
        int $timeoutMilliseconds = 3000
    ) {
        parent::__construct('linux', $classification, $deploymentId, $installationId, $databaseId,
            $hostId, $key, $authorizationContext, $transport, $timeoutMilliseconds);
    }
}
