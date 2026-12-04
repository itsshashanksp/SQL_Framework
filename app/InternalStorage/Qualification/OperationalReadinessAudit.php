<?php

final class OperationalReadinessAudit
{
    public const AREAS=['credential_key_custody','backup_key_custody','evidence_key_custody','key_rotation','key_revocation','key_escrow','host_replacement','backup_scheduler','cleanup_scheduler','cli_ownership','availability_monitoring','background_writer_ownership','integrity_monitoring','busy_monitoring','wal_monitoring','disk_monitoring','backup_age_monitoring','maintenance_monitoring','generation_monitoring','key_provider_monitoring','failed_maintenance_recovery','migration_recovery','corruption_recovery','disk_full_recovery','restore_recovery','safe_resume_runbook'];
    public function evaluate(array$evidence):array
    {
        $checks=[];$blockers=[];foreach(self::AREAS as$area){$value=$evidence[$area]??null;$ready=is_array($value)
            &&($value['status']??null)==='approved'&&is_string($value['owner']??null)&&trim($value['owner'])!==''
            &&is_string($value['evidence']??null)&&trim($value['evidence'])!==''
            &&is_string($value['approvalEvidence']??null)&&trim($value['approvalEvidence'])!=='';
            $checks[$area]=$ready?$value:['status'=>'blocked','reason'=>'owner_evidence_or_approval_missing'];if(!$ready)$blockers[]=$area;}
        return['ready'=>$blockers===[],'status'=>$blockers===[]?'PASS':'BLOCKED','checks'=>$checks,
            'blockers'=>$blockers,'productionActivationAuthorized'=>false];
    }
}
