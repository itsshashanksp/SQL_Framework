<?php

require_once dirname(__DIR__) . '/InternalStorageException.php';

final class ExternalGenerationAdvanceRequest
{
    public function __construct(
        public readonly string $deploymentId,
        public readonly int $expectedSequence,
        public readonly string $expectedRecordDigest,
        public readonly ?string $expectedAuthorityId,
        public readonly int $nextStorageGeneration,
        public readonly string $databaseId,
        public readonly string $authorityId,
        public readonly string $operationId
    ) {
        if (!self::id($deploymentId, 64) || $expectedSequence < 0
            || !self::id($expectedRecordDigest, 64)
            || ($expectedAuthorityId !== null && !self::id($expectedAuthorityId, 32))
            || $nextStorageGeneration < 1 || !self::id($databaseId, 64)
            || !self::id($authorityId, 32) || !self::id($operationId, 32)) {
            throw new InternalStorageException('external_generation_request_invalid');
        }
    }

    private static function id(string $value, int $length): bool
    {
        return preg_match('/^[a-f0-9]{' . $length . '}$/D', $value) === 1;
    }
}
