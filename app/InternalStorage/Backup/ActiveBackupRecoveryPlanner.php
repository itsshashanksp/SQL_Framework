<?php

require_once __DIR__ . '/../Activation/ExternalGenerationRecord.php';
require_once __DIR__ . '/../Authority/ActivationAuthorityRecord.php';
require_once __DIR__ . '/../SqliteStorageMetadata.php';

/** Read-only classification. It never mutates authority, registry, journal, or storage. */
final class ActiveBackupRecoveryPlanner
{
    public function plan(array $manifest,SqliteStorageMetadata $candidate,?ActivationAuthorityRecord $currentAuthority,
        ?ExternalGenerationRecord $currentRegistry,?string $currentJournalHead):array
    {
        $classification='candidate_requiring_manual_operator_approval';$issues=[];
        $ids=$manifest['identities'];
        if(!hash_equals($ids['databaseId'],$candidate->databaseId)
            ||!hash_equals($ids['installationId'],(string)$candidate->installationId)
            ||!hash_equals($ids['authorityId'],(string)$candidate->authorityId)){
            $classification='candidate_with_conflicting_identity';$issues[]='candidate_manifest_identity_mismatch';
        }elseif($currentRegistry===null||$currentAuthority===null){
            $classification='candidate_with_missing_trusted_state';$issues[]='trusted_state_missing';
        }elseif(!hash_equals($ids['deploymentId'],$currentAuthority->deploymentId())
            ||!hash_equals($ids['databaseId'],$currentAuthority->databaseId())
            ||!hash_equals($ids['installationId'],$currentAuthority->installationId())){
            $classification='candidate_with_conflicting_identity';$issues[]='current_authority_identity_conflict';
        }elseif($candidate->generation<$currentRegistry->storageGeneration()){
            $classification='candidate_older_than_trusted_generation';$issues[]='candidate_generation_behind_registry';
        }elseif(!hash_equals($ids['authorityId'],$currentAuthority->authorityId())){
            $classification='candidate_requiring_authority_reconciliation';$issues[]='backup_authority_not_current';
        }elseif($currentRegistry->authorityId()===null||!hash_equals($ids['authorityId'],(string)$currentRegistry->authorityId())){
            $classification='candidate_requiring_registry_reanchoring';$issues[]='registry_authority_binding_missing';
        }elseif($currentJournalHead===null){
            $classification='candidate_with_missing_trusted_state';$issues[]='journal_head_missing';
        }elseif(!hash_equals($manifest['activationJournal']['headDigest'],$currentJournalHead)){
            $classification='candidate_requiring_authority_reconciliation';$issues[]='journal_head_not_current';
        }else{$classification='candidate_consistent_with_current_authority';}
        return ['classification'=>$classification,'issues'=>$issues,'readOnly'=>true,'operationalRecoveryPerformed'=>false,
            'manualOperatorApprovalRequired'=>true,
            'registryMutationPerformed'=>false,'authorityPublicationPerformed'=>false,'runtimeSwitchPerformed'=>false,
            'jsonFallbackPermitted'=>false,'candidateGeneration'=>$candidate->generation,
            'trustedGeneration'=>$currentRegistry?->storageGeneration()];
    }
}
