<?php

require_once __DIR__ . '/StandalonePreflightRequest.php';
require_once __DIR__ . '/../Runtime/SqliteRuntimePathValidator.php';
require_once __DIR__ . '/../Runtime/SqliteRuntimeValidator.php';
require_once __DIR__ . '/../SqliteConnectionFactory.php';
require_once __DIR__ . '/../Maintenance/StandaloneWriterDrainEvidence.php';
require_once __DIR__ . '/../Authority/AuthorityRecordValidator.php';
require_once __DIR__ . '/../Runtime/StandaloneServiceGraphBuilder.php';
require_once __DIR__ . '/../../Runtime/SqliteRuntimeCapability.php';

/** Offline read-only preflight. It never creates, migrates, or activates storage. */
final class StandalonePreflight
{
    public function inspect(StandalonePreflightRequest $request):array
    {
        $checks=[];$metadata=null;$context=null;$serviceGraphConstructed=false;
        $add=static function(string$id,string$status,string$reason,string$action,string$classification='observed')use(&$checks):void{
            $checks[]=['id'=>$id,'status'=>$status,'reasonCode'=>$reason,'requiredOperatorAction'=>$action,'evidenceClassification'=>$classification,'timestamp'=>gmdate(DATE_ATOM)];
        };
        if($request->deploymentProfile===StandaloneSqliteReadiness::DEPLOYMENT_PROFILE)$add('deployment_profile','PASS','standalone_profile_supported','none');
        else $add('deployment_profile','FAIL','deployment_profile_unsupported','select the approved single_server_sqlite profile');
        $capability=(new SqliteRuntimeCapability())->report();
        if($capability['pdoSqliteAvailable']&&$capability['sqliteRuntimeCompatible']!==false)$add('sqlite_runtime','PASS','sqlite_runtime_compatible','none');
        else $add('sqlite_runtime','FAIL','sqlite_runtime_unavailable_or_unsupported','install and qualify PDO SQLite');
        if(!is_file($request->databasePath))$add('database_presence','FAIL','database_missing','supply an existing qualified SQLite database');
        else $add('database_presence','PASS','database_present','none');
        try{
            $configuration=(new SqliteRuntimePathValidator())->configuration($request->databasePath);
            $connection=(new SqliteConnectionFactory($configuration))->openExistingReadOnly();
            $transactions=new SqliteTransactionManager($connection);$validator=new SqliteRuntimeValidator();
            $validated=$validator->validateStorage($connection,$transactions,$request->expectedState);$metadata=$validated['metadata'];
            $add('schema_identity','PASS','schema_and_identity_valid','none');
            try{$context=$validator->validateContext($connection,$transactions,$metadata,$request->databaseEncryption);$add('repository_composition','PASS','all_domains_readable','none');$add('credential_key','PASS','credential_boundary_valid','none');}
            catch(InternalStorageException$e){$add('repository_composition','FAIL',$e->reason(),'provide required credential key or repair domain state');$add('credential_key',$e->reason()==='database_encryption_key_required'?'FAIL':'BLOCKED',$e->reason()==='database_encryption_key_required'?$e->reason():'credential_validation_not_completed',$e->reason()==='database_encryption_key_required'?'provide the independently protected registry key':'repair repository composition first');}
            if($metadata->state==='active'){
                if($request->authorityPath===null||$request->authorityKey()===null||$request->expectedInstallationId===null||$request->expectedAuthorityId===null)$add('authority_binding','BLOCKED','authority_evidence_missing','provide authenticated authority evidence','missing');
                else try{(new AuthorityRecordValidator())->validateFile($request->authorityPath,$request->authorityKey(),$metadata,$request->expectedInstallationId,$request->expectedAuthorityId,$validated['schemaVersion']);$add('authority_binding','PASS','authority_binding_valid','none');}
                catch(InternalStorageException$e){$add('authority_binding','FAIL',$e->reason(),'repair authority binding');}
            }else $add('authority_binding','NOT_APPLICABLE','storage_not_active','authority is published only during activation');
        }catch(InternalStorageException$e){$add('schema_identity','FAIL',$e->reason(),'repair or replace the candidate; preflight never migrates it');}
        catch(Throwable){$add('schema_identity','FAIL','preflight_storage_validation_failed','inspect the candidate offline');}

        if($request->dryRun){
            if($context===null)$add('service_graph','BLOCKED','repository_composition_unavailable','repair repository composition before dry run');
            elseif($request->temporaryDirectory===null)$add('service_graph','FAIL','dry_run_temporary_directory_missing','supply an isolated writable temporary directory');
            else try{$graph=(new StandaloneServiceGraphBuilder())->build($context,$metadata,$request->deploymentProfile,$request->temporaryDirectory);$graph->admin['setup']->status();$graph->admin['users']->listUsers();$graph->admin['apiKeys']->list();$graph->admin['authorization']->roles();$graph->api['databaseDirectory']->databases();$graph->admin['runtime']->exportState();$graph->admin['configuration']->load();$serviceGraphConstructed=true;$add('service_graph','PASS','inactive_service_graph_readable','none','dry_run');}
            catch(Throwable){$add('service_graph','FAIL','inactive_service_graph_validation_failed','inspect the candidate service dependencies','dry_run');}
        }else $add('service_graph','NOT_APPLICABLE','dry_run_not_requested','rerun with explicit dry-run inputs when service validation is required');
        if($request->writerDrainEvidenceJson===null||$request->writerDrainKey()===null)$add('writer_drain','BLOCKED','writer_drain_evidence_missing','obtain authenticated host-controller evidence','missing');
        else try{
            $evidence=StandaloneWriterDrainEvidence::validate($request->writerDrainEvidenceJson,$request->writerDrainKey(),$request->writerDrainExpectedBindings,$request->requireProductionEvidence);
            $add('writer_drain','PASS','writer_drain_verified','none',$evidence->classification);
        }catch(InternalStorageException$e){$status=$e->reason()==='writer_drain_evidence_synthetic'?'BLOCKED':'FAIL';$add('writer_drain',$status,$e->reason(),'obtain current production host-controller evidence',$status==='BLOCKED'?'synthetic':'invalid');}
        $add('backup_readiness',$request->backupReady?'PASS':'BLOCKED',$request->backupReady?'backup_readiness_verified':'backup_readiness_missing',$request->backupReady?'none':'verify encrypted backup creation and retention',$request->backupReady?'operator':'missing');
        $add('recovery_readiness',$request->recoveryReady?'PASS':'BLOCKED',$request->recoveryReady?'recovery_readiness_verified':'recovery_readiness_missing',$request->recoveryReady?'none':'complete a staged restore and recovery drill',$request->recoveryReady?'operator':'missing');
        $blocking=array_values(array_filter($checks,static fn(array$c):bool=>in_array($c['status'],['FAIL','BLOCKED'],true)));
        $identity=$metadata===null?null:['schemaVersion'=>$metadata->schemaVersion,'storageGeneration'=>$metadata->generation,'lifecycle'=>$metadata->state,
            'installationIdentityFingerprint'=>$metadata->installationId===null?null:hash('sha256',$metadata->installationId),'databaseIdentityFingerprint'=>hash('sha256',$metadata->databaseId)];
        return ['profile'=>$request->deploymentProfile,'readOnly'=>true,'dryRunRequested'=>$request->dryRun,'serviceGraphConstructed'=>$serviceGraphConstructed,'databaseCreated'=>false,'migrationPerformed'=>false,'activationPerformed'=>false,
            'sqlServerConnectionAttempted'=>false,'checks'=>$checks,'identity'=>$identity,
            'overallReadiness'=>$blocking===[]?'PASS':(array_filter($blocking,static fn(array$c):bool=>$c['status']==='FAIL')!==[]?'FAIL':'BLOCKED'),
            'activationEligible'=>$blocking===[]&&$metadata?->state==='cutover_ready','generatedAt'=>gmdate(DATE_ATOM)];
    }
}
