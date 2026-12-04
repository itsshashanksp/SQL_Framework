<?php

require_once __DIR__ . '/AbstractNativeHostMaintenanceController.php';

/** Inactive IIS/FastCGI adapter; executor owns the separately trusted boundary. */
final class WindowsIisMaintenanceController extends AbstractNativeHostMaintenanceController
{
    public function __construct(
        DurableWriterAdmissionBarrier $barrier,HostMaintenanceCommandExecutor $executor,HostEvidenceSigner $signer,
        string $deploymentId,string $installationId,string $databaseId,string $hostId,string $databasePath,callable $authorization,
        private readonly string $applicationPool,private readonly string $applicationPoolIdentity,
        private readonly string $applicationRoot,private readonly string $scheduledTaskPrefix
    ){
        foreach([$applicationPool,$applicationPoolIdentity,$applicationRoot,$scheduledTaskPrefix]as$value)if($value===''||strlen($value)>512||str_contains($value,"\0")||str_contains($value,"\n")||str_contains($value,"\r"))throw new InternalStorageException('windows_host_target_invalid');
        parent::__construct($barrier,$executor,$signer,$deploymentId,$installationId,$databaseId,$hostId,$databasePath,$authorization);
    }
    protected function platform():string{return'windows';}
    protected function drainCommands():array
    {
        $target=$this->targetArguments();return[
            $this->command('validate_identity',['applicationPool'=>$this->applicationPool,'expectedIdentity'=>$this->applicationPoolIdentity]+$target),
            $this->command('block_ingress',['applicationPool'=>$this->applicationPool]+$target),
            $this->command('drain_web_workers',['applicationPool'=>$this->applicationPool]+$target),
            $this->command('enumerate_cli',['applicationRoot'=>$this->applicationRoot]+$target),
            $this->command('enumerate_scheduler',['scheduledTaskPrefix'=>$this->scheduledTaskPrefix]+$target),
            $this->command('enumerate_background',['applicationRoot'=>$this->applicationRoot]+$target),
            $this->command('inspect_handles',['paths'=>[$this->databasePath,$this->databasePath.'-wal',$this->databasePath.'-shm']]+$target),
        ];
    }
    protected function resumeCommand():HostMaintenanceCommand{return$this->command('resume_ingress',['applicationPool'=>$this->applicationPool]+$this->targetArguments());}
}
