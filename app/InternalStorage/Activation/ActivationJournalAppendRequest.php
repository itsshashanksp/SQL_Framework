<?php

require_once dirname(__DIR__) . '/InternalStorageException.php';

final class ActivationJournalAppendRequest
{
    public const STEPS = ['intent','database_active','authority_published','registry_advanced','committed'];

    public function __construct(
        public readonly string $deploymentId,
        public readonly string $operationId,
        public readonly string $databaseId,
        public readonly string $installationId,
        public readonly ?string $migrationId,
        public readonly string $authorityId,
        public readonly ?string $expectedPredecessorAuthorityId,
        public readonly int $expectedGeneration,
        public readonly int $resultingGeneration,
        public readonly string $step
    ) {
        if (!self::id($deploymentId,64)||!self::id($operationId,32)||!self::id($databaseId,64)
            ||!self::id($installationId,64)||($migrationId!==null&&!self::id($migrationId,32))
            ||!self::id($authorityId,32)||($expectedPredecessorAuthorityId!==null&&!self::id($expectedPredecessorAuthorityId,32))
            ||$expectedGeneration<0||$resultingGeneration<$expectedGeneration
            ||!in_array($step,self::STEPS,true)) {
            throw new InternalStorageException('activation_journal_request_invalid');
        }
    }

    private static function id(string $value,int $length): bool
    { return preg_match('/^[a-f0-9]{'.$length.'}$/D',$value)===1; }
}
