<?php

require_once __DIR__ . '/SyntheticActivationRequest.php';
require_once __DIR__ . '/SyntheticOperatorApproval.php';
require_once __DIR__ . '/ActivationRecoveryInspector.php';
require_once dirname(__DIR__) . '/Migration/OfflineMaintenanceLease.php';
require_once dirname(__DIR__) . '/Migration/OfflineMigrationAttestation.php';
require_once dirname(__DIR__) . '/Authority/ActivationAuthorityPublisher.php';
require_once dirname(__DIR__) . '/Runtime/SqliteRuntimeValidator.php';
require_once dirname(__DIR__) . '/Runtime/SqliteRuntimePathValidator.php';
require_once dirname(__DIR__) . '/Authority/AuthorityFileReader.php';
require_once dirname(__DIR__) . '/SqliteLifecycleManager.php';
require_once dirname(__DIR__) . '/SqliteConnectionFactory.php';

/**
 * Synthetic-only B8A coordinator. Its mandatory temporary-harness capability
 * prevents use against a configured deployment and no production code calls it.
 */
final class SyntheticSqliteActivationCoordinator
{
    /** @var null|callable(string):void */
    private $stageObserver;
    /** @var null|callable(PDO,SqliteTransactionManager,SqliteStorageMetadata,SyntheticActivationRequest):SqliteStorageMetadata */
    private $transitionOverride;
    public function __construct(?callable $stageObserver=null,?callable $transitionOverride=null)
    {$this->stageObserver=$stageObserver;$this->transitionOverride=$transitionOverride;}

    public function activate(SyntheticActivationRequest $request):array
    {
        $request->environment->assertValid();
        $lease=OfflineMaintenanceLease::acquire($request->maintenanceLockPath,$request->maintenanceEvidencePath,$request->maintenanceKey());
        try{
            $this->stage('prerequisites_authenticated');
            $approval=SyntheticOperatorApproval::validateFile($request->operatorApprovalPath,$request->operatorApprovalKey());
            $this->validateApproval($approval,$request,$lease->evidence->fingerprint);
            $metadata=$this->validateDatabase($request);
            $history=$request->journal->readHistory($request->operationId);
            $this->validateHistory($history,$request);
            $this->validateNoConflictingJournal($request);
            $alreadyCommitted=$history!==[]&&$history[array_key_last($history)]->step()==='committed';
            if($metadata->state==='active'&&$history===[])throw new InternalStorageException('activation_resume_evidence_missing');
            $attestation=$this->validateAttestation($request,$metadata,$lease->evidence->sourceFingerprint());
            $registry=$request->externalGeneration->readCurrent($request->deploymentId);
            $this->validateRegistryPosition($registry,$request,$metadata);
            $this->validateExistingAuthority($request,$metadata,$registry);

            $this->stage('before_intent');
            $this->ensureJournalStep($request,'intent');
            $this->stage('after_intent');

            $this->stage('before_sqlite_activation');
            if($metadata->state==='cutover_ready')$metadata=$this->activateDatabase($request,$metadata);
            elseif($metadata->state!=='active'||$metadata->authorityId===null||!hash_equals($metadata->authorityId,$this->authorityId($request))) {
                throw new InternalStorageException('activation_storage_conflict');
            }
            $this->stage('after_sqlite_activation');
            $this->ensureJournalStep($request,'database_active',$metadata->generation);

            $this->stage('before_authority_publication');
            $authority=$this->ensureAuthority($request,$metadata);
            $this->stage('after_authority_publication');
            $this->ensureJournalStep($request,'authority_published',$metadata->generation);

            $this->stage('before_registry_advance');
            $registry=$this->ensureRegistry($request,$metadata,$registry);
            $this->stage('after_registry_advance');
            $this->ensureJournalStep($request,'registry_advanced',$metadata->generation);

            $precommit=$this->inspect($request);
            if($precommit->classification!=='registry_advanced_journal_not_committed') {
                if($precommit->classification!=='fully_committed_activation')throw new InternalStorageException('activation_precommit_state_invalid');
            }
            $this->stage('before_journal_commitment');
            $this->ensureJournalStep($request,'committed',$metadata->generation);
            $this->stage('after_journal_commitment');

            $final=$this->inspect($request);
            if($final->classification!=='fully_committed_activation'||!$final->runtimeEligible)throw new InternalStorageException('activation_commit_validation_failed');
            $history=$request->journal->readHistory($request->operationId);
            (new ActivationSafetyValidator())->validate($metadata,$authority,$registry,$history,$request->deploymentId,
                $this->authorityId($request),$metadata->schemaVersion,$request->authorityKeyVersion);
            return ['syntheticOnly'=>true,'state'=>'committed','runtimeProductionEligible'=>false,
                'storageGeneration'=>$metadata->generation,'registrySequence'=>$registry->sequence(),
                'recoveryClassification'=>$final->classification,'activationPerformed'=>!$alreadyCommitted,
                'operationIdentityFingerprint'=>hash('sha256',$request->operationId),
                'authorityIdentityFingerprint'=>hash('sha256',$this->authorityId($request)),
                'migrationIdentityFingerprint'=>$attestation===null?null:hash('sha256',$attestation['migrationId'])];
        }finally{$lease->release();}
    }

    private function validateDatabase(SyntheticActivationRequest $request):SqliteStorageMetadata
    {
        $configuration=(new SqliteRuntimePathValidator())->configuration($request->databasePath);
        $connection=(new SqliteConnectionFactory($configuration))->openExistingReadOnly();
        $transactions=new SqliteTransactionManager($connection);$metadata=SqliteStorageMetadata::load($connection);
        if(!in_array($metadata->state,['cutover_ready','active'],true))throw new InternalStorageException('activation_storage_state_invalid');
        (new SqliteRuntimeValidator())->validateDomains($connection,$transactions,$metadata->state,$request->databaseEncryption);
        if(!hash_equals($request->databaseId,$metadata->databaseId)||$metadata->installationId===null
            ||!hash_equals($request->installationId,$metadata->installationId))throw new InternalStorageException('activation_storage_identity_mismatch');
        return $metadata;
    }

    private function activateDatabase(SyntheticActivationRequest $request,SqliteStorageMetadata $metadata):SqliteStorageMetadata
    {
        $configuration=(new SqliteRuntimePathValidator())->configuration($request->databasePath);
        $connection=(new SqliteConnectionFactory($configuration))->openExisting();$transactions=new SqliteTransactionManager($connection);
        (new SqliteRuntimeValidator())->validateDomains($connection,$transactions,'cutover_ready',$request->databaseEncryption);
        $transition=$this->transitionOverride;
        $active=$transition===null
            ?(new SqliteLifecycleManager($connection,$transactions))->transition('cutover_ready','active',[
                'authorityId'=>$this->authorityId($request),'installationId'=>$request->installationId,'generation'=>$metadata->generation])
            :$transition($connection,$transactions,$metadata,$request);
        if(!$active instanceof SqliteStorageMetadata)throw new InternalStorageException('activation_transition_result_invalid');
        $connection->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();$connection=null;$transactions=null;gc_collect_cycles();
        $verified=$this->validateDatabase($request);
        if($verified->state!=='active'||$verified->generation!==$metadata->generation+1||$verified->activatedAt===null)throw new InternalStorageException('activation_storage_readback_failed');
        return $verified;
    }

    private function ensureAuthority(SyntheticActivationRequest $request,SqliteStorageMetadata $metadata):ActivationAuthorityRecord
    {
        $values=$this->authorityValues($request,$metadata);
        if(!file_exists($request->authorityDestination)){
            (new ActivationAuthorityPublisher())->publish($request->authorityDestination,$values,$request->authorityKey());
        }
        $record=ActivationAuthorityRecord::parse((new AuthorityFileReader())->read($request->authorityDestination),$request->authorityKey());
        foreach($values as $field=>$value)if($record->value($field)!==$value)throw new InternalStorageException('activation_authority_collision');
        return $record;
    }

    private function ensureRegistry(SyntheticActivationRequest $request,SqliteStorageMetadata $metadata,ExternalGenerationRecord $current):ExternalGenerationRecord
    {
        if($current->sequence()===$request->expectedRegistrySequence){
            $advance=new ExternalGenerationAdvanceRequest($request->deploymentId,$current->sequence(),$current->digest(),
                $request->expectedPredecessorAuthorityId,$metadata->generation,$metadata->databaseId,
                $this->authorityId($request),$request->operationId);
            return $request->externalGeneration->compareAndAdvance($advance,$request->registryWriterAuthorization())->record;
        }
        $this->assertAdvancedRegistry($current,$request,$metadata);return $current;
    }

    private function ensureJournalStep(SyntheticActivationRequest $request,string $step,?int $resultingGeneration=null):void
    {
        $history=$request->journal->readHistory($request->operationId);$target=array_search($step,ActivationJournalAppendRequest::STEPS,true)+1;
        if(count($history)>=$target){if($history[$target-1]->step()!==$step)throw new InternalStorageException('activation_journal_conflict');return;}
        if(count($history)!==$target-1)throw new InternalStorageException('activation_journal_gap');
        $expected=$resultingGeneration===null?$this->readyGeneration($request):$resultingGeneration-1;
        $result=$resultingGeneration??$expected+1;
        $append=new ActivationJournalAppendRequest($request->deploymentId,$request->operationId,$request->databaseId,
            $request->installationId,$request->migrationId,$this->authorityId($request),$request->expectedPredecessorAuthorityId,
            $expected,$result,$step);
        $request->journal->append($append,$request->journalWriterAuthorization());
    }

    private function readyGeneration(SyntheticActivationRequest $request):int
    {
        $configuration=(new SqliteRuntimePathValidator())->configuration($request->databasePath);
        $connection=(new SqliteConnectionFactory($configuration))->openExistingReadOnly();$metadata=SqliteStorageMetadata::load($connection);
        return $metadata->state==='active'?(int)$metadata->activationGeneration-1:$metadata->generation;
    }

    private function validateHistory(array $history,SyntheticActivationRequest $request):void
    {
        foreach($history as $entry){foreach(['deploymentId'=>$request->deploymentId,'operationId'=>$request->operationId,
            'databaseId'=>$request->databaseId,'installationId'=>$request->installationId,'migrationId'=>$request->migrationId,
            'authorityId'=>$this->authorityId($request),'expectedPredecessorAuthorityId'=>$request->expectedPredecessorAuthorityId] as $field=>$value)
            if($entry->value($field)!==$value)throw new InternalStorageException('activation_journal_conflict');}
    }

    private function validateNoConflictingJournal(SyntheticActivationRequest $request):void
    {
        foreach($request->journal->operationIds() as $operationId){
            if(hash_equals($operationId,$request->operationId))continue;
            $history=$request->journal->readHistory($operationId);$first=$history[0]??null;
            if($first!==null&&$first->value('deploymentId')===$request->deploymentId
                &&$first->value('databaseId')===$request->databaseId)throw new InternalStorageException('activation_conflicting_operation');
        }
    }

    private function validateRegistryPosition(ExternalGenerationRecord $record,SyntheticActivationRequest $request,SqliteStorageMetadata $metadata):void
    {
        if(!hash_equals($request->deploymentId,$record->deploymentId()))throw new InternalStorageException('activation_registry_deployment_mismatch');
        if($record->sequence()===$request->expectedRegistrySequence){
            if($record->storageGeneration()!==$request->expectedRegistryStorageGeneration
                ||$record->authorityId()!==$request->expectedPredecessorAuthorityId)throw new InternalStorageException('activation_registry_predecessor_mismatch');
            return;
        }
        $this->assertAdvancedRegistry($record,$request,$metadata);
    }

    private function assertAdvancedRegistry(ExternalGenerationRecord $record,SyntheticActivationRequest $request,SqliteStorageMetadata $metadata):void
    {
        $expectedGeneration=$metadata->state==='active'?$metadata->generation:$metadata->generation+1;
        if($record->sequence()!==$request->expectedRegistrySequence+1||$record->storageGeneration()!==$expectedGeneration
            ||!hash_equals((string)$record->databaseId(),$request->databaseId)
            ||!hash_equals((string)$record->authorityId(),$this->authorityId($request))
            ||!hash_equals((string)$record->operationId(),$request->operationId))throw new InternalStorageException('activation_registry_conflict');
    }

    private function validateExistingAuthority(SyntheticActivationRequest $request,SqliteStorageMetadata $metadata,ExternalGenerationRecord $registry):void
    {
        if(!file_exists($request->authorityDestination))return;
        if($metadata->state!=='active')throw new InternalStorageException('activation_authority_collision');
        $record=ActivationAuthorityRecord::parse((new AuthorityFileReader())->read($request->authorityDestination),$request->authorityKey());
        foreach($this->authorityValues($request,$metadata) as $field=>$value)if($record->value($field)!==$value)throw new InternalStorageException('activation_authority_collision');
    }

    private function validateAttestation(SyntheticActivationRequest $request,SqliteStorageMetadata $metadata,string $maintenanceSource):?array
    {
        if($request->migrationId===null)return null;
        $attestation=OfflineMigrationAttestation::validateFile((string)$request->migrationAttestationPath,(string)$request->attestationKey());
        if(!hash_equals($request->migrationId,$attestation['migrationId'])||!hash_equals($metadata->databaseId,$attestation['databaseId'])
            ||!hash_equals((string)$metadata->installationId,$attestation['installationId'])
            ||!hash_equals($maintenanceSource,$attestation['sourceFingerprint']))throw new InternalStorageException('activation_attestation_mismatch');
        $configuration=(new SqliteRuntimePathValidator())->configuration($request->databasePath);
        $connection=(new SqliteConnectionFactory($configuration))->openExistingReadOnly();
        $statement=$connection->prepare("SELECT source_fingerprint FROM storage_imports WHERE singleton_id=1 AND migration_id=:migration_id AND consistency_status='provisional'");
        $statement->execute(['migration_id'=>$request->migrationId]);$stored=$statement->fetchColumn();
        if(!is_string($stored)||!hash_equals($attestation['sourceFingerprint'],$stored))throw new InternalStorageException('activation_attestation_storage_mismatch');
        return $attestation;
    }

    private function validateApproval(array $approval,SyntheticActivationRequest $request,string $maintenanceFingerprint):void
    {
        foreach(['deploymentId'=>$request->deploymentId,'databaseId'=>$request->databaseId,'installationId'=>$request->installationId,
            'migrationId'=>$request->migrationId,'operationId'=>$request->operationId,'authorityId'=>$this->authorityId($request),
            'previousAuthorityId'=>$request->expectedPredecessorAuthorityId,'registrySequence'=>$request->expectedRegistrySequence,
            'registryStorageGeneration'=>$request->expectedRegistryStorageGeneration,
            'maintenanceEvidenceFingerprint'=>$maintenanceFingerprint] as $field=>$value)
            if($approval[$field]!==$value)throw new InternalStorageException('operator_approval_binding_mismatch');
    }

    private function authorityValues(SyntheticActivationRequest $request,SqliteStorageMetadata $metadata):array
    {return ['deploymentId'=>$request->deploymentId,'activationOperationId'=>$request->operationId,
        'authorityId'=>$this->authorityId($request),'databaseId'=>$metadata->databaseId,'installationId'=>$request->installationId,
        'schemaVersion'=>$metadata->schemaVersion,'minimumStorageGeneration'=>$metadata->generation,
        'registrySequence'=>$request->expectedRegistrySequence+1,'registryStorageGeneration'=>$metadata->generation,
        'activatedAt'=>$metadata->activatedAt,'expectedPredecessorAuthorityId'=>$request->expectedPredecessorAuthorityId,
        'authorityKeyVersion'=>$request->authorityKeyVersion,'state'=>'active'];}

    private function authorityId(SyntheticActivationRequest $request):string{return $request->authorityId;}

    private function inspect(SyntheticActivationRequest $request):RecoveryInspectionResult
    {return (new ActivationRecoveryInspector())->inspect(new RecoveryInspectionRequest($request->databasePath,
        file_exists($request->authorityDestination)?$request->authorityDestination:null,$request->authorityKey(),
        $request->deploymentId,$this->authorityId($request),$request->authorityKeyVersion,$request->operationId,
        $request->externalGeneration,$request->journal,$request->migrationAttestationPath,$request->attestationKey()));}

    private function stage(string $stage):void{if($this->stageObserver!==null)($this->stageObserver)($stage);}
}
