<?php

require_once __DIR__ . '/AbstractNativeHostMaintenanceController.php';

/** Inactive Nginx/PHP-FPM adapter; no service command implementation is bundled. */
final class LinuxPhpFpmMaintenanceController extends AbstractNativeHostMaintenanceController
{
    public function __construct(
        DurableWriterAdmissionBarrier $barrier,HostMaintenanceCommandExecutor $executor,HostEvidenceSigner $signer,
        string $deploymentId,string $installationId,string $databaseId,string $hostId,string $databasePath,callable $authorization,
        private readonly string $phpFpmPool,private readonly string $nginxRoute,private readonly string $serviceAccount,
        private readonly string $applicationRoot,private readonly string $schedulerUnitPrefix
    ){
        foreach([$phpFpmPool,$nginxRoute,$serviceAccount,$applicationRoot,$schedulerUnitPrefix]as$value)if($value===''||strlen($value)>512||str_contains($value,"\0")||str_contains($value,"\n")||str_contains($value,"\r"))throw new InternalStorageException('linux_host_target_invalid');
        parent::__construct($barrier,$executor,$signer,$deploymentId,$installationId,$databaseId,$hostId,$databasePath,$authorization);
    }
    protected function platform():string{return'linux';}
    protected function drainCommands():array
    {
        $target=$this->targetArguments();return[
            $this->command('validate_identity',['phpFpmPool'=>$this->phpFpmPool,'expectedAccount'=>$this->serviceAccount]+$target),
            $this->command('block_ingress',['nginxRoute'=>$this->nginxRoute]+$target),
            $this->command('drain_web_workers',['phpFpmPool'=>$this->phpFpmPool]+$target),
            $this->command('enumerate_cli',['applicationRoot'=>$this->applicationRoot]+$target),
            $this->command('enumerate_scheduler',['unitPrefix'=>$this->schedulerUnitPrefix]+$target),
            $this->command('enumerate_background',['applicationRoot'=>$this->applicationRoot]+$target),
            $this->command('inspect_handles',['paths'=>[$this->databasePath,$this->databasePath.'-wal',$this->databasePath.'-shm']]+$target),
        ];
    }
    protected function resumeCommand():HostMaintenanceCommand{return$this->command('resume_ingress',['nginxRoute'=>$this->nginxRoute,'phpFpmPool'=>$this->phpFpmPool]+$this->targetArguments());}
}
