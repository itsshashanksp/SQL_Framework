<?php

require_once __DIR__ . '/NativeExecutorProtocol.php';

final class LocalIpcFrame
{
    public static function write($stream, string $payload, int $maximumBytes): void
    {
        if (strlen($payload) < 1 || strlen($payload) > $maximumBytes) {
            throw new InternalStorageException('native_executor_frame_too_large');
        }
        $frame = pack('N', strlen($payload)) . $payload;
        for ($offset = 0; $offset < strlen($frame); $offset += $written) {
            $written = @fwrite($stream, substr($frame, $offset));
            if (!is_int($written) || $written < 1) throw new InternalStorageException('native_executor_ipc_disconnected');
        }
        if (!@fflush($stream)) throw new InternalStorageException('native_executor_ipc_disconnected');
    }

    public static function read($stream, int $maximumBytes): string
    {
        $header = self::readExact($stream, 4);
        $length = unpack('Nlength', $header)['length'] ?? 0;
        if (!is_int($length) || $length < 1 || $length > $maximumBytes) {
            throw new InternalStorageException('native_executor_frame_too_large');
        }
        return self::readExact($stream, $length);
    }

    private static function readExact($stream, int $length): string
    {
        $value = '';
        while (strlen($value) < $length) {
            $chunk = @fread($stream, $length - strlen($value));
            if (!is_string($chunk) || $chunk === '') {
                $metadata = @stream_get_meta_data($stream);
                throw new InternalStorageException(($metadata['timed_out'] ?? false)
                    ? 'native_executor_ipc_timeout' : 'native_executor_ipc_truncated');
            }
            $value .= $chunk;
        }
        return $value;
    }
}

final class UnixDomainSocketNativeExecutorTransport implements NativeExecutorTransport
{
    public function __construct(private readonly string $socketPath, private readonly int $expectedServerUid)
    {
        self::validatePath($socketPath, true);
    }

    public function exchange(string $request, int $timeoutMilliseconds, int $maximumResponseBytes): string
    {
        if (PHP_OS_FAMILY === 'Windows') throw new InternalStorageException('native_unix_socket_unavailable');
        self::validatePath($this->socketPath, false, $this->expectedServerUid);
        $seconds = $timeoutMilliseconds / 1000;
        $stream = @stream_socket_client('unix://' . $this->socketPath, $error, $message, $seconds,
            STREAM_CLIENT_CONNECT);
        if (!is_resource($stream)) throw new InternalStorageException('native_executor_ipc_unavailable');
        try {
            stream_set_timeout($stream, intdiv($timeoutMilliseconds, 1000), ($timeoutMilliseconds % 1000) * 1000);
            self::verifyPeer($stream, $this->expectedServerUid, 'native_executor_server_identity_mismatch');
            LocalIpcFrame::write($stream, $request, NativeExecutorProtocolEndpoint::MAXIMUM_FRAME_BYTES);
            return LocalIpcFrame::read($stream, $maximumResponseBytes);
        } finally { fclose($stream); }
    }

    public static function validatePath(string $path, bool $allowMissingSocket, ?int $expectedSocketUid = null): void
    {
        if (!str_starts_with($path, '/') || strlen($path) > 100 || is_link($path) || is_link(dirname($path))) {
            throw new InternalStorageException('native_executor_socket_path_unsafe');
        }
        $directory = dirname($path);
        $permissions = @fileperms($directory);
        if (!is_dir($directory) || !is_int($permissions) || ($permissions & 0022) !== 0) {
            throw new InternalStorageException('native_executor_socket_path_unsafe');
        }
        if (PHP_OS_FAMILY === 'Linux' && function_exists('posix_geteuid') && @fileowner($directory) !== posix_geteuid()) {
            throw new InternalStorageException('native_executor_socket_path_unsafe');
        }
        if (!$allowMissingSocket) {
            if (!file_exists($path)) throw new InternalStorageException('native_executor_ipc_unavailable');
            clearstatcache(true, $path);
            $permissions = @fileperms($path);$owner = @fileowner($path);
            if (is_link($path) || @filetype($path) !== 'socket' || !is_int($permissions) || ($permissions & 0077) !== 0
                || ($expectedSocketUid !== null && $owner !== $expectedSocketUid)) {
                throw new InternalStorageException('native_executor_socket_path_unsafe');
            }
        }
    }

    public static function verifyPeer($stream, int $expectedUid, string $reason): void
    {
        if (!function_exists('socket_import_stream')) throw new InternalStorageException('native_executor_peer_credentials_unavailable');
        $socket = @socket_import_stream($stream);
        // Linux SO_PEERCRED is 17. It is intentionally used only on Linux.
        $credentials = $socket === false || PHP_OS_FAMILY !== 'Linux'
            ? false : @socket_get_option($socket, SOL_SOCKET, 17);
        $uid = is_array($credentials) && isset($credentials['uid']) ? (int)$credentials['uid'] : null;
        // PHP builds that do not expose SO_PEERCRED's struct return its first
        // field (PID). Resolve that PID through procfs and still fail closed.
        if (is_int($credentials) && $credentials > 0) {
            $status = @file('/proc/'.$credentials.'/status', FILE_IGNORE_NEW_LINES);
            if (is_array($status)) foreach ($status as $line) {
                if (preg_match('/^Uid:\s+(\d+)\b/D', $line, $match) === 1) { $uid = (int)$match[1]; break; }
            }
        }
        if ($uid === null || $uid !== $expectedUid) {
            throw new InternalStorageException($reason);
        }
    }
}

/** Test-owned/unprivileged dispatcher. Privileged handlers are not installed. */
final class UnixDomainSocketExecutorAgent
{
    private $server = null;
    private bool $ownsSocket = false;

    public function __construct(
        private readonly string $socketPath,
        private readonly int $allowedClientUid,
        private readonly NativeExecutorProtocolEndpoint $endpoint
    ) {}

    public function listen(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') throw new InternalStorageException('native_unix_socket_unavailable');
        UnixDomainSocketNativeExecutorTransport::validatePath($this->socketPath, true);
        if (file_exists($this->socketPath)) throw new InternalStorageException('native_executor_socket_stale');
        $this->server = @stream_socket_server('unix://' . $this->socketPath, $error, $message,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
        if (!is_resource($this->server)) throw new InternalStorageException('native_executor_ipc_unavailable');
        @chmod($this->socketPath, 0600);
        UnixDomainSocketNativeExecutorTransport::validatePath($this->socketPath, false,
            function_exists('posix_geteuid') ? posix_geteuid() : null);
        $this->ownsSocket = true;
    }

    public function serveOnce(int $timeoutMilliseconds = 3000): void
    {
        if (!is_resource($this->server)) throw new InternalStorageException('native_executor_ipc_unavailable');
        $client = @stream_socket_accept($this->server, $timeoutMilliseconds / 1000);
        if (!is_resource($client)) throw new InternalStorageException('native_executor_ipc_timeout');
        try {
            stream_set_timeout($client, intdiv($timeoutMilliseconds, 1000), ($timeoutMilliseconds % 1000) * 1000);
            UnixDomainSocketNativeExecutorTransport::verifyPeer(
                $client, $this->allowedClientUid, 'native_executor_client_identity_mismatch'
            );
            $request = LocalIpcFrame::read($client, NativeExecutorProtocolEndpoint::MAXIMUM_FRAME_BYTES);
            $response = $this->endpoint->handle($request);
            LocalIpcFrame::write($client, $response, NativeExecutorProtocolEndpoint::MAXIMUM_FRAME_BYTES);
        } finally { fclose($client); }
    }

    public function close(): void
    {
        if (is_resource($this->server)) fclose($this->server);
        $this->server = null;
        if ($this->ownsSocket && (file_exists($this->socketPath) || is_link($this->socketPath))) @unlink($this->socketPath);
        $this->ownsSocket = false;
    }

    public function __destruct() { $this->close(); }
}

/**
 * Native Windows client boundary. A Windows service agent and its pipe ACL
 * must be independently installed/qualified; this class never creates one.
 */
final class WindowsNamedPipeNativeExecutorTransport implements NativeExecutorTransport
{
    public function __construct(private readonly string $pipeName)
    {
        if (preg_match('/^GenericReporting-[A-Za-z0-9._-]{1,64}$/D', $pipeName) !== 1) {
            throw new InternalStorageException('native_executor_pipe_name_unsafe');
        }
    }

    public function exchange(string $request, int $timeoutMilliseconds, int $maximumResponseBytes): string
    {
        if (PHP_OS_FAMILY !== 'Windows') throw new InternalStorageException('native_windows_named_pipe_unavailable');
        $path = '\\\\.\\pipe\\' . $this->pipeName;
        $deadline = microtime(true) + ($timeoutMilliseconds / 1000);
        do { $stream = @fopen($path, 'r+b'); if (is_resource($stream)) break; usleep(10000); }
        while (microtime(true) < $deadline);
        if (!is_resource($stream ?? null)) throw new InternalStorageException('native_executor_ipc_timeout');
        try {
            stream_set_timeout($stream, intdiv($timeoutMilliseconds, 1000), ($timeoutMilliseconds % 1000) * 1000);
            LocalIpcFrame::write($stream, $request, NativeExecutorProtocolEndpoint::MAXIMUM_FRAME_BYTES);
            return LocalIpcFrame::read($stream, $maximumResponseBytes);
        } finally { fclose($stream); }
    }
}
