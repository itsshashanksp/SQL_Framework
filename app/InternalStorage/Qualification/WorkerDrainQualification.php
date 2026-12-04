<?php

require_once __DIR__ . '/QualificationResult.php';
require_once dirname(__DIR__) . '/Migration/OfflineMaintenanceEvidence.php';

final class WorkerDrainQualificationRequest
{
    /** @param array<string,array<string,mixed>> $evidence */
    public function __construct(public readonly ?OfflineMaintenanceEvidence $maintenanceEvidence,public readonly array $evidence)
    {
        if($maintenanceEvidence!==null&&$maintenanceEvidence->fingerprint==='')throw new InternalStorageException('worker_drain_evidence_invalid');
    }
}

interface WorkerDrainQualificationAdapter
{
    public function platform():string;
    public function workerClasses():array;
    public function qualify(WorkerDrainQualificationRequest $request):QualificationResult;
}

/** Read-only evaluator. It never enumerates, signals, starts, or stops a process. */
class DeclarativeWorkerDrainAdapter implements WorkerDrainQualificationAdapter
{
    private const CLAIMS=['newRequestsBlocked','existingRequestsDrained','backgroundWriterStopped','terminationVerified',
        'staleWorkerAbsent','maintenanceOwnershipAuthenticated','restartReadinessChecked'];
    public function __construct(private readonly string $name,private readonly array $workers)
    {
        if(!in_array($name,['linux_php_fpm','apache_php','windows_iis'],true)||$workers===[])throw new InternalStorageException('worker_drain_adapter_invalid');
    }
    public function platform():string{return $this->name;}
    public function workerClasses():array{return $this->workers;}
    public function qualify(WorkerDrainQualificationRequest $request):QualificationResult
    {
        $checks=[];$checks[]=new QualificationCheck('worker.maintenance_ownership',$request->maintenanceEvidence===null?QualificationCheck::REQUIRES_OPERATOR_EVIDENCE:QualificationCheck::VERIFIED,
            $request->maintenanceEvidence===null?'authenticated_maintenance_evidence_missing':'authenticated_maintenance_evidence_verified');
        foreach($this->workers as $worker){$e=$request->evidence[$worker]??null;$workerId=strtolower((string)preg_replace('/(?<!^)[A-Z]/','_$0',$worker));
            if(!is_array($e)){$checks[]=new QualificationCheck('worker.'.$workerId,QualificationCheck::REQUIRES_OPERATOR_EVIDENCE,'worker_evidence_missing');continue;}
            foreach(self::CLAIMS as $claim){$value=$e[$claim]??null;$status=$value===true?QualificationCheck::VERIFIED:($value===false?QualificationCheck::BLOCKED:QualificationCheck::REQUIRES_OPERATOR_EVIDENCE);
                $name=strtolower((string)preg_replace('/(?<!^)[A-Z]/','_$0',$claim));$reason=$value===true?$name.'_verified':($value===false?$name.'_failed':$name.'_evidence_missing');
                $checks[]=new QualificationCheck('worker.'.$workerId.'.'.$name,$status,$reason);}
            $evidenceId=$e['evidenceId']??null;if(!is_string($evidenceId)||preg_match('/^[a-f0-9]{64}$/D',$evidenceId)!==1)
                $checks[]=new QualificationCheck('worker.'.$workerId.'.evidence_id',QualificationCheck::REQUIRES_OPERATOR_EVIDENCE,'worker_evidence_identity_missing');
        }
        return new QualificationResult($checks);
    }
}

final class LinuxPhpFpmDrainAdapter extends DeclarativeWorkerDrainAdapter
{public function __construct(){parent::__construct('linux_php_fpm',['api','admin','sqlParser','cliWriters','scheduledJobs','backupProcesses']);}}
final class ApachePhpDrainAdapter extends DeclarativeWorkerDrainAdapter
{public function __construct(){parent::__construct('apache_php',['apacheWorkers','sqlParser','cliWriters','scheduledJobs','backupProcesses']);}}
final class WindowsIisDrainAdapter extends DeclarativeWorkerDrainAdapter
{public function __construct(){parent::__construct('windows_iis',['iisApplicationPools','sqlParser','cliWriters','scheduledJobs','backupProcesses']);}}
