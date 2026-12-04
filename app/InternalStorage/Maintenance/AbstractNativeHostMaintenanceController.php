<?php

require_once __DIR__ . '/TrustedMaintenanceController.php';
require_once __DIR__ . '/HostCommandExecution.php';
require_once __DIR__ . '/NativeWriterDrainEvidence.php';
require_once __DIR__ . '/DurableWriterAdmissionBarrier.php';

/** Inactive host adapter. Production entry points do not construct this type. */
abstract class AbstractNativeHostMaintenanceController implements TrustedMaintenanceController
{
    protected array $observations=[];
    private $authorization;

    public function __construct(
        protected readonly DurableWriterAdmissionBarrier $barrier,
        protected readonly HostMaintenanceCommandExecutor $executor,
        protected readonly HostEvidenceSigner $signer,
        protected readonly string $deploymentId,
        protected readonly string $installationId,
        protected readonly string $databaseId,
        protected readonly string $hostId,
        protected readonly string $databasePath,
        callable $authorization
    ){
        foreach([$deploymentId,$installationId,$databaseId,$hostId]as$id)if(preg_match('/^[a-f0-9]{64}$/D',$id)!==1)throw new InternalStorageException('native_host_identity_invalid');
        if(!self::absolute($databasePath))throw new InternalStorageException('native_host_database_path_invalid');if(!in_array($executor->evidenceClassification(),['synthetic','native_disposable','production'],true))throw new InternalStorageException('native_host_evidence_classification_invalid');$this->authorization=$authorization;
    }

    abstract protected function platform():string;
    /** @return list<HostMaintenanceCommand> */abstract protected function drainCommands():array;
    abstract protected function resumeCommand():HostMaintenanceCommand;

    public function request(string $requestId):array
    {
        $this->authorize('enter',$requestId);$before=$this->barrier->report();$commands=$this->drainCommands();$this->observations=[];if($this->executor instanceof MaintenanceBoundCommandExecutor)$this->executor->bindMaintenance($requestId,$before['generation']+1);
        foreach($commands as$command){if(!in_array($command->operation,['validate_identity','block_ingress'],true))continue;$this->executeObservation($command);}
        $report=$this->barrier->request($requestId);if($this->executor instanceof MaintenanceBoundCommandExecutor)$this->executor->bindMaintenance($requestId,$report['generation']);
        foreach($commands as$command){if(in_array($command->operation,['validate_identity','block_ingress'],true))continue;$this->executeObservation($command);}
        return$this->report()+['barrier'=>$report];
    }
    public function admitWriter(string $workerClass):string{return$this->barrier->admit($workerClass);}
    public function completeWriter(string $token):void{$this->barrier->complete($token);}
    public function observeWorkerClass(string $workerClass,int $active,bool $handlesReleased,bool $stale=false):void
    {throw new InternalStorageException('native_host_caller_observation_forbidden');}

    public function issueDrainEvidence(array $bindings,string $authenticationKey,DateTimeImmutable $expiresAt):string
    {
        if($authenticationKey!=='')throw new InternalStorageException('native_host_caller_signing_key_forbidden');$this->assertBindings($bindings);$report=$this->barrier->report();$requestId=$report['requestId'];if(!is_string($requestId))throw new InternalStorageException('maintenance_not_quiescent');
        $this->refreshObservations();$workers=$this->workerEvidence();$handles=$this->handleEvidence();$sealed=$this->barrier->seal($requestId);$issued=new DateTimeImmutable('now',new DateTimeZone('UTC'));if($expiresAt<=$issued)throw new InternalStorageException('writer_drain_evidence_expired');
        return$this->signer->sign(['classification'=>$this->executor->evidenceClassification(),'platform'=>$this->platform(),'deploymentId'=>$this->deploymentId,'installationId'=>$this->installationId,'databaseId'=>$this->databaseId,'hostId'=>$this->hostId,'issuerId'=>$this->signer->issuerId,'maintenanceRequestId'=>$requestId,'maintenanceGeneration'=>$sealed['generation'],'drainStatus'=>'drained','verificationResult'=>'verified','barrier'=>['activeWriters'=>$sealed['activeWriterCount'],'admissionsBlocked'=>!$sealed['admittingWriters'],'fingerprint'=>$sealed['barrierFingerprint'],'sealedAt'=>$sealed['sealedAt']],'workers'=>$workers,'fileHandles'=>$handles,'issuedAt'=>$issued->format(DATE_ATOM),'expiresAt'=>$expiresAt->format(DATE_ATOM)]);
    }

    public function resume(string $requestId):array
    {
        $this->authorize('resume',$requestId);$before=$this->barrier->report();if($before['state']!=='quiescent'||!is_string($before['requestId'])||!hash_equals($before['requestId'],$requestId))throw new InternalStorageException('maintenance_resume_unsafe');
        $result=$this->executor->execute($this->resumeCommand());if(!$result->successful||!$result->observable)throw new InternalStorageException('native_host_resume_failed');return$this->barrier->resume($requestId);
    }
    public function clearVerifiedStaleWriter(string $token,int $maximumAgeSeconds):void
    {
        $stale=$this->barrier->staleRegistrations($maximumAgeSeconds);$registration=$stale[$token]??null;if(!is_array($registration))throw new InternalStorageException('maintenance_stale_writer_unverified');
        $command=$this->command('verify_writer_absent',['processId'=>$registration['pid'],'workerClass'=>$registration['class']]+$this->targetArguments());$result=$this->executor->execute($command);
        if(!$result->successful||!$result->observable||($result->evidence['absent']??null)!==true)throw new InternalStorageException('maintenance_stale_writer_unverified');
        $this->barrier->clearStale($token,$maximumAgeSeconds,static fn(array$writer):bool=>$writer['pid']===$registration['pid']&&$writer['class']===$registration['class']);
    }
    public function report():array{return['controller'=>'native-host-inactive','platform'=>$this->platform(),'classification'=>$this->executor->evidenceClassification(),'hostControlExecuted'=>$this->executor->evidenceClassification()!=='synthetic','observations'=>array_keys($this->observations)]+$this->barrier->report();}

    protected function command(string $operation,array $arguments):HostMaintenanceCommand{return new HostMaintenanceCommand($this->platform(),$operation,$arguments);}
    protected function targetArguments():array{return['databasePath'=>$this->databasePath,'deploymentId'=>$this->deploymentId,'installationId'=>$this->installationId,'databaseId'=>$this->databaseId,'hostId'=>$this->hostId];}

    private function executeObservation(HostMaintenanceCommand$command):void{$result=$this->executor->execute($command);if(!$result->successful||!$result->observable)throw new InternalStorageException('native_host_observation_failed');$this->observations[$command->operation]=$result->evidence;}

    private function refreshObservations():void{foreach($this->drainCommands()as$command){if(!in_array($command->operation,['enumerate_cli','enumerate_scheduler','enumerate_background','drain_web_workers','inspect_handles'],true))continue;$result=$this->executor->execute($command);if(!$result->successful||!$result->observable)throw new InternalStorageException('native_host_observation_failed');$this->observations[$command->operation]=$result->evidence;}}
    private function workerEvidence():array
    {
        $sources=['drain_web_workers'=>['api','admin','sqlParser'],'enumerate_cli'=>['cli'],'enumerate_scheduler'=>['scheduler','backup'],'enumerate_background'=>['background']];$workers=[];
        foreach($sources as$operation=>$classes){$evidence=$this->observations[$operation]??null;$counts=is_array($evidence)?($evidence['counts']??null):null;if(!is_array($counts))throw new InternalStorageException('writer_drain_worker_set_unknown');foreach($classes as$class){$active=$counts[$class]??null;if(!is_int($active)||$active!==0)throw new InternalStorageException('writer_drain_active_or_unknown');$workers[$class]=['active'=>0,'observable'=>true,'proof'=>hash('sha256',$this->platform().'|'.$operation.'|'.$class.'|'.json_encode($evidence,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))];}}
        ksort($workers);return$workers;
    }
    private function handleEvidence():array{$evidence=$this->observations['inspect_handles']??null;$handles=is_array($evidence)?($evidence['handles']??null):null;if(!is_array($handles))throw new InternalStorageException('native_writer_file_handles_unknown');foreach(['database','wal','shm']as$name)if(($handles[$name]??null)!==0)throw new InternalStorageException('native_writer_file_handles_unknown');$observedAt=gmdate(DATE_ATOM);return['database'=>0,'observedAt'=>$observedAt,'proof'=>hash('sha256',$this->databasePath.'|'.$observedAt.'|'.json_encode($evidence,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)),'shm'=>0,'wal'=>0];}
    private function assertBindings(array$bindings):void{$keys=array_keys($bindings);sort($keys);$expected=['databaseId','deploymentId','installationId'];sort($expected);if($keys!==$expected)throw new InternalStorageException('writer_drain_evidence_binding_invalid');foreach($expected as$field)if(!is_string($bindings[$field])||!hash_equals($this->{$field},$bindings[$field]))throw new InternalStorageException('writer_drain_evidence_binding_mismatch');}
    private function authorize(string$action,string$requestId):void{if(preg_match('/^[a-f0-9]{32}$/D',$requestId)!==1||($this->authorization)($action,$requestId,$this->platform())!==true)throw new InternalStorageException('native_host_maintenance_unauthorized');}
    private static function absolute(string$path):bool{return PHP_OS_FAMILY==='Windows'?preg_match('#^[A-Za-z]:[\\\\/]#D',$path)===1:str_starts_with($path,'/');}
}
