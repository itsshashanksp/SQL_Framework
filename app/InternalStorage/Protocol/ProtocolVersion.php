<?php

require_once dirname(__DIR__) . '/InternalStorageException.php';

final class DistributedProtocolVersion
{
    public const CURRENT = '1.0';
    public const SUPPORTED_MAJOR = 1;
    public const SUPPORTED_MINOR = 0;

    public static function assertCompatible(string $version, bool $mutation): void
    {
        if (preg_match('/^(\d+)\.(\d+)$/D', $version, $matches) !== 1) {
            throw new DistributedProtocolException('protocol_version_invalid', false, false);
        }
        $major = (int)$matches[1];
        $minor = (int)$matches[2];
        if ($major !== self::SUPPORTED_MAJOR || ($mutation && $minor > self::SUPPORTED_MINOR)) {
            throw new DistributedProtocolException('protocol_version_unsupported', false, false);
        }
    }
}

final class DistributedProtocolException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly bool $retryable,
        public readonly bool $ambiguous,
        ?Throwable $previous = null
    ) {
        if (preg_match('/^[a-z0-9_]{1,96}$/D', $errorCode) !== 1) {
            throw new InvalidArgumentException('Invalid distributed protocol error code.');
        }
        parent::__construct($errorCode, 0, $previous);
    }
}

final class SyntheticTransportException extends RuntimeException
{
    public function __construct(public readonly bool $outcomeAmbiguous)
    {
        parent::__construct($outcomeAmbiguous ? 'transport_outcome_unknown' : 'transport_unavailable');
    }
}
