<?php

require_once __DIR__ . '/SyntheticActivationRequest.php';
require_once __DIR__ . '/SyntheticOperatorApproval.php';
require_once __DIR__ . '/ActivationRecoveryInspector.php';
require_once dirname(__DIR__) . '/Migration/OfflineMaintenanceLease.php';

/** Read-only, operator-approved synthetic recovery planning. */
final class SyntheticActivationRecoveryPlanner
{
    public function plan(SyntheticActivationRequest $request):array
    {
        $request->environment->assertValid();
        $lease=OfflineMaintenanceLease::acquire($request->maintenanceLockPath,$request->maintenanceEvidencePath,$request->maintenanceKey());
        try{
            $approval=SyntheticOperatorApproval::validateFile($request->operatorApprovalPath,$request->operatorApprovalKey());
            foreach(['deploymentId'=>$request->deploymentId,'databaseId'=>$request->databaseId,
                'installationId'=>$request->installationId,'migrationId'=>$request->migrationId,
                'operationId'=>$request->operationId,'authorityId'=>$request->authorityId,
                'previousAuthorityId'=>$request->expectedPredecessorAuthorityId,
                'registrySequence'=>$request->expectedRegistrySequence,
                'registryStorageGeneration'=>$request->expectedRegistryStorageGeneration,
                'maintenanceEvidenceFingerprint'=>$lease->evidence->fingerprint] as $field=>$value)
                if($approval[$field]!==$value)throw new InternalStorageException('operator_approval_binding_mismatch');
            $inspection=(new ActivationRecoveryInspector())->inspect(new RecoveryInspectionRequest($request->databasePath,
                file_exists($request->authorityDestination)?$request->authorityDestination:null,$request->authorityKey(),
                $request->deploymentId,$request->authorityId,$request->authorityKeyVersion,$request->operationId,
                $request->externalGeneration,$request->journal,$request->migrationAttestationPath,$request->attestationKey()));
            $action=match($inspection->classification){
                'prepared_not_activated'=>'begin_approved_activation',
                'activation_intent_recorded'=>'resume_exact_sqlite_transition',
                'sqlite_active_without_authority'=>'publish_exact_planned_authority',
                'authority_published_registry_not_advanced'=>'compare_and_advance_exact_registry',
                'registry_advanced_journal_not_committed'=>'validate_and_append_exact_commit',
                'fully_committed_activation'=>'no_action',
                default=>'manual_reconciliation_required',
            };
            return ['syntheticOnly'=>true,'readOnly'=>true,'classification'=>$inspection->classification,
                'proposedAction'=>$action,'automaticActionPerformed'=>false,'jsonFallbackPermitted'=>false,
                'generationReductionPermitted'=>false,'issues'=>$inspection->issues];
        }finally{$lease->release();}
    }
}
