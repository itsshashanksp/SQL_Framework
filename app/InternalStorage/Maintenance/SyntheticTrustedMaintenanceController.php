<?php

require_once __DIR__ . '/TrustedMaintenanceController.php';
require_once __DIR__ . '/StandaloneMaintenanceCoordinator.php';
require_once __DIR__ . '/StandaloneWriterDrainEvidence.php';

/** Synthetic contract harness only; it does not enumerate or control host processes. */
final class SyntheticTrustedMaintenanceController implements TrustedMaintenanceController
{
    /** @var array<string,array{active:int,handlesReleased:bool,stale:bool,observedAt:string}> */
    private array $observations=[];
    private StandaloneMaintenanceCoordinator $maintenance;

    public function __construct(
        private readonly string $hostId,
        private readonly string $issuerId,
        ?StandaloneMaintenanceCoordinator $coordinator = null
    ) {
        if (!$this->id($hostId,64) || !$this->id($issuerId,64)) throw new InvalidArgumentException('Synthetic controller identity is invalid.');
        $this->maintenance=$coordinator??new StandaloneMaintenanceCoordinator();
    }

    public function request(string $requestId): array
    {
        $this->observations=[];
        return $this->control()->request($requestId);
    }

    public function admitWriter(string $workerClass): string
    {
        return $this->control()->beginWriter($workerClass);
    }

    public function completeWriter(string $token): void
    {
        $this->control()->endWriter($token);
    }

    public function observeWorkerClass(string $workerClass,int $active,bool $handlesReleased,bool $stale=false):void
    {
        if(!in_array($workerClass,StandaloneWriterDrainEvidence::WORKER_CLASSES,true)||$active<0)throw new InternalStorageException('maintenance_worker_observation_invalid');
        $this->observations[$workerClass]=['active'=>$active,'handlesReleased'=>$handlesReleased,'stale'=>$stale,'observedAt'=>gmdate(DATE_ATOM)];
    }

    public function issueDrainEvidence(array $bindings,string $authenticationKey,DateTimeImmutable $expiresAt):string
    {
        $bindingKeys=array_keys($bindings);sort($bindingKeys);$requiredBindings=['databaseId','deploymentId','installationId'];sort($requiredBindings);
        if($bindingKeys!==$requiredBindings||!$this->id($bindings['deploymentId'],64)||!$this->id($bindings['installationId'],64)||!$this->id($bindings['databaseId'],64))throw new InternalStorageException('writer_drain_evidence_binding_invalid');
        $this->control()->verifyQuiescent();$required=StandaloneWriterDrainEvidence::WORKER_CLASSES;$known=array_keys($this->observations);sort($required);sort($known);
        if($known!==$required)throw new InternalStorageException('writer_drain_worker_set_unknown');
        $workers=[];foreach($this->observations as$class=>$observation){if($observation['active']!==0||!$observation['handlesReleased']||$observation['stale'])throw new InternalStorageException('writer_drain_active_or_unknown');
            $workers[$class]=['active'=>0,'observedAt'=>$observation['observedAt'],'proof'=>hash('sha256',$class.'|'.$observation['observedAt'].'|handles-released')];}
        $report=$this->control()->report();$issued=new DateTimeImmutable('now',new DateTimeZone('UTC'));
        if($expiresAt<=$issued)throw new InternalStorageException('writer_drain_evidence_expired');
        $values=['deploymentId'=>$bindings['deploymentId'],'installationId'=>$bindings['installationId'],'databaseId'=>$bindings['databaseId'],
            'maintenanceRequestId'=>$report['requestId'],'maintenanceGeneration'=>$report['generation'],
            'hostId'=>$this->hostId,'issuerId'=>$this->issuerId,'classification'=>'synthetic','drainStatus'=>'drained',
            'issuedAt'=>$issued->format(DATE_ATOM),'expiresAt'=>$expiresAt->format(DATE_ATOM),'workers'=>$workers];
        return StandaloneWriterDrainEvidence::signedJson($values,$authenticationKey);
    }

    public function resume(string $requestId):array{return $this->control()->resume($requestId);}
    public function report():array{return $this->control()->report()+['controller'=>'synthetic','hostControlExecuted'=>false,'workerObservations'=>$this->observations];}
    private function control():StandaloneMaintenanceCoordinator{return $this->maintenance;}
    private function id(string$value,int$length):bool{return preg_match('/^[a-f0-9]{'.$length.'}$/D',$value)===1;}
}
