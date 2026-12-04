<?php

require_once __DIR__ . '/ExternalGenerationRecord.php';
require_once __DIR__ . '/ActivationJournalEntry.php';
require_once dirname(__DIR__) . '/Authority/ActivationAuthorityRecord.php';
require_once dirname(__DIR__) . '/SqliteStorageMetadata.php';

/** Isolated future runtime gate; no production entry point calls it. */
final class ActivationSafetyValidator
{
    /** @param list<ActivationJournalEntry> $journal */
    public function validate(
        SqliteStorageMetadata $metadata,
        ActivationAuthorityRecord $authority,
        ExternalGenerationRecord $external,
        array $journal,
        string $deploymentId,
        string $expectedAuthorityId,
        int $expectedSchemaVersion,
        string $expectedAuthorityKeyVersion
    ): array {
        if($metadata->state!=='active'||$metadata->activationGeneration===null||$metadata->authorityId===null)throw new InternalStorageException('activation_storage_not_active');
        if(!hash_equals($deploymentId,$authority->deploymentId())||!hash_equals($deploymentId,$external->deploymentId()))throw new InternalStorageException('activation_deployment_mismatch');
        if(!hash_equals($expectedAuthorityId,$authority->authorityId())||!hash_equals($expectedAuthorityId,$metadata->authorityId)
            ||!hash_equals($expectedAuthorityId,(string)$external->authorityId()))throw new InternalStorageException('activation_authority_mismatch');
        if(!hash_equals($metadata->databaseId,$authority->databaseId())||!hash_equals($metadata->databaseId,(string)$external->databaseId()))throw new InternalStorageException('activation_database_mismatch');
        if($metadata->installationId===null||!hash_equals($metadata->installationId,$authority->installationId()))throw new InternalStorageException('activation_installation_mismatch');
        if($metadata->schemaVersion!==$expectedSchemaVersion||$authority->value('schemaVersion')!==$expectedSchemaVersion)throw new InternalStorageException('activation_schema_mismatch');
        if(!hash_equals($expectedAuthorityKeyVersion,(string)$authority->value('authorityKeyVersion')))throw new InternalStorageException('activation_authority_key_version_mismatch');
        if($authority->generation()!==$metadata->activationGeneration||$metadata->generation<$authority->generation()
            ||$external->storageGeneration()!==$authority->generation()||$external->sequence()!==$authority->registrySequence())throw new InternalStorageException('activation_generation_mismatch');
        if(!hash_equals($authority->operationId(),(string)$external->operationId()))throw new InternalStorageException('activation_operation_mismatch');
        if($metadata->activatedAt===null||!hash_equals($metadata->activatedAt,(string)$authority->value('activatedAt')))throw new InternalStorageException('activation_timestamp_mismatch');
        if($journal===[])throw new InternalStorageException('activation_journal_incomplete');
        $last=$journal[array_key_last($journal)];
        if(!$last instanceof ActivationJournalEntry||$last->step()!=='committed'||count($journal)!==count(ActivationJournalAppendRequest::STEPS))throw new InternalStorageException('activation_journal_incomplete');
        foreach($journal as $index=>$entry){if(!$entry instanceof ActivationJournalEntry||$entry->stepNumber()!==$index+1)throw new InternalStorageException('activation_journal_invalid');}
        if(!hash_equals($deploymentId,(string)$last->value('deploymentId'))
            ||!hash_equals($authority->operationId(),(string)$last->value('operationId'))
            ||!hash_equals($metadata->databaseId,(string)$last->value('databaseId'))
            ||!hash_equals((string)$metadata->installationId,(string)$last->value('installationId'))
            ||!hash_equals($expectedAuthorityId,(string)$last->value('authorityId'))
            ||$last->value('expectedPredecessorAuthorityId')!==$authority->value('expectedPredecessorAuthorityId')
            ||$last->value('resultingGeneration')!==$metadata->activationGeneration)throw new InternalStorageException('activation_journal_binding_mismatch');
        return ['validated'=>true,'deploymentIdentityFingerprint'=>hash('sha256',$deploymentId),
            'authorityIdentityFingerprint'=>hash('sha256',$expectedAuthorityId),
            'storageGeneration'=>$metadata->generation,'registrySequence'=>$external->sequence()];
    }
}
