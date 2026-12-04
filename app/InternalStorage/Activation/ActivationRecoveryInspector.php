<?php

require_once __DIR__ . '/RecoveryInspectionRequest.php';
require_once __DIR__ . '/RecoveryInspectionResult.php';
require_once __DIR__ . '/ActivationSafetyValidator.php';
require_once dirname(__DIR__) . '/Authority/AuthorityFileReader.php';
require_once dirname(__DIR__) . '/Runtime/SqliteRuntimePathValidator.php';
require_once dirname(__DIR__) . '/SqliteConnectionFactory.php';
require_once dirname(__DIR__) . '/Migration/OfflineMigrationAttestation.php';

/** Read-only correlation only. It performs no repair, transition, or fallback. */
final class ActivationRecoveryInspector
{
    public function inspect(RecoveryInspectionRequest $request): RecoveryInspectionResult
    {
        $issues=[];$observations=[];
        try{
            $config=(new SqliteRuntimePathValidator())->configuration($request->databasePath);
            $connection=(new SqliteConnectionFactory($config))->openExistingReadOnly();
            $metadata=SqliteStorageMetadata::load($connection);$connection=null;
            $observations=['sqliteLifecycle'=>$metadata->state,'storageGeneration'=>$metadata->generation,
                'databaseIdentityFingerprint'=>hash('sha256',$metadata->databaseId),
                'installationIdentityFingerprint'=>$metadata->installationId===null?null:hash('sha256',$metadata->installationId)];
        }catch(Throwable $e){return $this->result('missing_trusted_state',false,true,['sqlite_unavailable'],$observations);}

        try{$history=$request->journal->readHistory($request->operationId);}
        catch(InternalStorageException $e){return $this->result('tampered_journal',false,true,[$e->reason()],$observations);}
        $last=$history===[]?null:$history[array_key_last($history)];
        $observations['journalStep']=$last?->step();

        try{$external=$request->externalGeneration->readCurrent($request->deploymentId);}
        catch(InternalStorageException $e){return $this->result('missing_trusted_state',false,true,[$e->reason()],$observations);}
        $observations['registrySequence']=$external->sequence();$observations['registryStorageGeneration']=$external->storageGeneration();

        if($request->authorityPath===null||!is_file($request->authorityPath)){
            if($metadata->state==='cutover_ready')return $this->result($history===[]?'prepared_not_activated':'activation_intent_recorded',false,false,[],$observations);
            if($metadata->state==='active')return $this->result('sqlite_active_without_authority',false,true,['authority_missing'],$observations);
            return $this->result('ambiguous_recovery',false,true,['authority_missing'],$observations);
        }
        try{$authority=ActivationAuthorityRecord::parse((new AuthorityFileReader())->read($request->authorityPath),$request->authorityKey());}
        catch(InternalStorageException $e){return $this->result('stale_authority',false,true,[$e->reason()],$observations);}
        $observations['authorityIdentityFingerprint']=hash('sha256',$authority->authorityId());

        if(!hash_equals($request->deploymentId,$authority->deploymentId())
            ||!hash_equals($request->expectedAuthorityId,$authority->authorityId())
            ||!hash_equals($metadata->databaseId,$authority->databaseId())
            ||$metadata->installationId===null||!hash_equals($metadata->installationId,$authority->installationId())
            ||!hash_equals($request->operationId,$authority->operationId())) {
            return $this->result('conflicting_activation',false,true,['identity_binding_mismatch'],$observations);
        }
        if($external->storageGeneration()>$metadata->generation)return $this->result('stale_database',false,true,['database_generation_behind_registry'],$observations);
        if($external->authorityId()!==null&&!hash_equals((string)$external->authorityId(),$authority->authorityId()))return $this->result('stale_authority',false,true,['authority_behind_registry'],$observations);
        if($external->authorityId()===null||$external->storageGeneration()<$authority->generation())return $this->result('authority_published_registry_not_advanced',false,true,[],$observations);
        if(!hash_equals((string)$external->operationId(),$request->operationId))return $this->result('conflicting_activation',false,true,['registry_operation_mismatch'],$observations);
        if($last===null||$last->step()!=='committed')return $this->result('registry_advanced_journal_not_committed',false,true,[],$observations);

        if($request->migrationAttestationPath!==null){
            try{$attestation=OfflineMigrationAttestation::validateFile($request->migrationAttestationPath,(string)$request->attestationKey());}
            catch(Throwable $e){return $this->result('missing_trusted_state',false,true,['migration_attestation_invalid'],$observations);}
            if(!hash_equals($metadata->databaseId,$attestation['databaseId'])||!hash_equals((string)$metadata->installationId,$attestation['installationId'])
                ||($last->value('migrationId')!==null&&!hash_equals((string)$last->value('migrationId'),$attestation['migrationId']))) {
                return $this->result('conflicting_activation',false,true,['migration_attestation_mismatch'],$observations);
            }
            $observations['migrationIdentityFingerprint']=hash('sha256',$attestation['migrationId']);
        }elseif($last->value('migrationId')!==null){
            return $this->result('missing_trusted_state',false,true,['migration_attestation_missing'],$observations);
        }

        try{(new ActivationSafetyValidator())->validate($metadata,$authority,$external,$history,
            $request->deploymentId,$request->expectedAuthorityId,$metadata->schemaVersion,$request->expectedAuthorityKeyVersion);}
        catch(InternalStorageException $e){return $this->result('ambiguous_recovery',false,true,[$e->reason()],$observations);}
        return $this->result('fully_committed_activation',true,false,[],$observations);
    }

    private function result(string $state,bool $eligible,bool $required,array $issues,array $observations): RecoveryInspectionResult
    {return new RecoveryInspectionResult($state,$eligible,$required,$issues,$observations);}
}
