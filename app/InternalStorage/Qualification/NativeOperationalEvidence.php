<?php

require_once dirname(__DIR__) . '/InternalStorageException.php';

/** Static readiness check for the separately built Windows native pipe helper. */
final class WindowsNamedPipeServerReadiness
{
    public const REQUIRED_CAPABILITIES=['create_named_pipe_w','reject_remote_clients','restricted_dacl',
        'client_sid_validation','server_identity_verification','client_impersonation','client_token_validation',
        'client_process_validation','bounded_frames','io_timeouts','cancel_io_ex','safe_disconnect',
        'replay_protection','maintenance_generation_validation','secure_endpoint_lifecycle'];

    public function evaluate(?array $manifest):array
    {
        if($manifest===null)return $this->blocked('native_helper_not_implemented');
        $missing=[];foreach(self::REQUIRED_CAPABILITIES as$capability)if(($manifest['capabilities'][$capability]??null)!==true)$missing[]=$capability;
        $metadataValid=is_string($manifest['sourceRevision']??null)&&preg_match('/^[a-f0-9]{40,64}$/D',$manifest['sourceRevision'])===1
            &&is_string($manifest['binaryDigest']??null)&&preg_match('/^[a-f0-9]{64}$/D',$manifest['binaryDigest'])===1
            &&is_string($manifest['signingIdentity']??null)&&trim($manifest['signingIdentity'])!==''
            &&($manifest['securityReviewApproved']??null)===true&&($manifest['nativeWindowsTestsPassed']??null)===true;
        if(!$metadataValid||$missing!==[])return ['status'=>'BLOCKED','reason'=>'native_helper_unqualified',
            'missingCapabilities'=>$missing,'productionInstallationAuthorized'=>false];
        return ['status'=>'PASS','reason'=>'qualified_native_helper_manifest','missingCapabilities'=>[],
            'productionInstallationAuthorized'=>false];
    }
    private function blocked(string$reason):array{return['status'=>'BLOCKED','reason'=>$reason,
        'missingCapabilities'=>self::REQUIRED_CAPABILITIES,'productionInstallationAuthorized'=>false];}
}

/** Purpose separation and lifecycle evidence; this never creates or loads keys. */
final class NativeKeyCustodyReadinessAudit
{
    public const PURPOSES=['sql_server_credentials','sqlite_backup','maintenance_evidence'];
    public const CONTROLS=['provider','keyIdentity','owner','generation','accessControl','rotation','revocation','recovery','escrow',
        'hostReplacement','backupRestoration','auditEvidence','approvalEvidence'];
    public function evaluate(array$evidence):array
    {
        $checks=[];$blockers=[];$providers=[];
        foreach(self::PURPOSES as$purpose){$value=$evidence[$purpose]??null;$missing=[];
            foreach(self::CONTROLS as$control)if(!is_array($value)||!is_string($value[$control]??null)||trim($value[$control])==='')$missing[]=$control;
            $approved=$missing===[]&&($value['status']??null)==='approved';
            $checks[$purpose]=['status'=>$approved?'PASS':'BLOCKED','missing'=>$missing,
                'reason'=>$approved?'approved_key_custody_evidence':'approval_or_control_evidence_missing'];
            if($approved)$providers[$purpose]=$value['keyIdentity'];else$blockers[]=$purpose;
        }
        if(count(array_unique($providers))<count($providers)){$blockers[]='purpose_separation';$checks['purpose_separation']=['status'=>'BLOCKED','reason'=>'key_identity_reused_across_purposes'];}
        return ['status'=>$blockers===[]?'PASS':'BLOCKED','checks'=>$checks,'blockers'=>array_values(array_unique($blockers)),
            'productionSecretsCreated'=>false,'productionActivationAuthorized'=>false];
    }
}

abstract class NativeOwnedCapabilityAudit
{
    /** @return list<string> */ abstract protected function subjects():array;
    /** @return list<string> */ abstract protected function requiredFields():array;
    public function evaluate(array$evidence):array
    {
        $checks=[];$blockers=[];
        foreach($this->subjects()as$subject){$value=$evidence[$subject]??null;$missing=[];
            foreach($this->requiredFields()as$field)if(!is_array($value)||!is_string($value[$field]??null)||trim($value[$field])==='')$missing[]=$field;
            $approved=$missing===[]&&($value['status']??null)==='approved';$checks[$subject]=['status'=>$approved?'PASS':'BLOCKED',
                'reason'=>$approved?'approved_evidence':'owner_approval_or_evidence_missing','missing'=>$missing];if(!$approved)$blockers[]=$subject;
        }
        return ['status'=>$blockers===[]?'PASS':'BLOCKED','checks'=>$checks,'blockers'=>$blockers,
            'productionChangesApplied'=>false,'productionActivationAuthorized'=>false];
    }
}

final class NativeSchedulerOwnershipAudit extends NativeOwnedCapabilityAudit
{
    public const SUBJECTS=['backup','cleanup','cli_administration','database_availability','runtime_maintenance','background_jobs'];
    protected function subjects():array{return self::SUBJECTS;}
    protected function requiredFields():array{return['owner','executionIdentity','mechanism','storageAccess','writerClass',
        'admissionIntegration','maintenanceExclusion','restartPolicy','failureHandling','monitoring','evidenceReference'];}
}

final class NativeMonitoringReadinessAudit extends NativeOwnedCapabilityAudit
{
    public const SUBJECTS=['sqlite_availability','sqlite_integrity','schema_version','busy_failures','transaction_latency',
        'wal_growth','disk_capacity','backup_age','backup_integrity','maintenance_duration','stale_writers',
        'storage_generation','key_provider_availability','active_storage_authority'];
    protected function subjects():array{return self::SUBJECTS;}
    protected function requiredFields():array{return['metricName','severity','threshold','owner','incidentAction','testEvidence'];}
}

final class NativeRunbookReadinessAudit extends NativeOwnedCapabilityAudit
{
    public const SUBJECTS=['maintenance_entry','maintenance_cancellation','failed_ingress_blocking','worker_drain_timeout',
        'stale_writer','interrupted_migration','sqlite_corruption','disk_full_recovery','failed_encrypted_backup',
        'protected_staging_restore','key_provider_outage','host_replacement','failed_resume','return_to_json',
        'native_qualification_rerun'];
    protected function subjects():array{return self::SUBJECTS;}
    protected function requiredFields():array{return['preconditions','permissions','operatorRole','safetyChecks','steps',
        'verification','recovery','evidenceRetention','approvalEvidence'];}
}
