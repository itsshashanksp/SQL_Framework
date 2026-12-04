<?php

final class InfrastructureFencingException extends RuntimeException
{
    public function __construct(public readonly string $classification){parent::__construct($classification);}
}

final class QualificationAuthorityState
{
    private bool $available=true;
    public function __construct(private string $ownerId,private int $epoch)
    {self::identifier($ownerId);if($epoch<1)throw new InvalidArgumentException('Invalid authority epoch.');}
    public function ownerId():string{return$this->ownerId;}
    public function epoch():int{return$this->epoch;}
    public function setAvailable(bool $available):void{$this->available=$available;}
    public function requireAvailable():void{if(!$this->available)throw new InfrastructureFencingException('authority_provider_unavailable');}
    public function transfer(string $expectedOwner,string $replacementOwner):int
    {
        if(!$this->available)throw new InfrastructureFencingException('authority_provider_unavailable');
        self::identifier($expectedOwner);self::identifier($replacementOwner);
        if(!hash_equals($this->ownerId,$expectedOwner))throw new InfrastructureFencingException('authority_owner_conflict');
        $this->ownerId=$replacementOwner;return++$this->epoch;
    }
    private static function identifier(string $value):void{if(preg_match('/^[a-f0-9]{64}$/D',$value)!==1)throw new InvalidArgumentException('Invalid authority identity.');}
}

final class QualificationOwnerProcess
{
    /** @param array<int,resource> $pipes */
    private function __construct(private $process,private array $pipes,public readonly string $runId,
        public readonly string $ownerId,public readonly int $epoch,public readonly string $databasePath,
        public readonly int $pid,private array $childPids=[]){ }

    public static function start(string $worker,string $databasePath,string $runId,string $ownerId,int $epoch):self
    {
        if(!is_file($worker)||!is_file($databasePath)||preg_match('/^[a-f0-9]{32}$/D',$runId)!==1||preg_match('/^[a-f0-9]{64}$/D',$ownerId)!==1||$epoch<1)throw new InfrastructureFencingException('worker_start_invalid');
        $pipes=[];$process=proc_open([PHP_BINARY,$worker,$databasePath,$runId,$ownerId,(string)$epoch],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        if(!is_resource($process))throw new InfrastructureFencingException('worker_start_failed');
        stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);$status=proc_get_status($process);$pid=(int)($status['pid']??0);
        $self=new self($process,$pipes,$runId,$ownerId,$epoch,$databasePath,$pid);
        try{$event=$self->event(3000);if(($event['event']??null)!=='started'||($event['pid']??null)!==$pid||($event['runId']??null)!==$runId||($event['ownerId']??null)!==$ownerId||($event['epoch']??null)!==$epoch)throw new InfrastructureFencingException('worker_identity_mismatch');return$self;}
        catch(Throwable $e){$self->terminate(100);throw$e;}
    }

    public function command(string $command,array $payload=[]):void
    {
        if(!$this->running())throw new InfrastructureFencingException('worker_not_running');
        $value=['command'=>$command]+$payload;$encoded=json_encode($value,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        if(fwrite($this->pipes[0],$encoded)!==strlen($encoded)||!fflush($this->pipes[0]))throw new InfrastructureFencingException('worker_command_failed');
    }

    public function event(int $timeoutMilliseconds):array
    {
        $deadline=microtime(true)+$timeoutMilliseconds/1000;
        while(microtime(true)<$deadline){$read=[$this->pipes[1]];$write=[];$except=[];$remaining=max(0,$deadline-microtime(true));$seconds=(int)$remaining;$microseconds=(int)(($remaining-$seconds)*1000000);$selected=@stream_select($read,$write,$except,$seconds,$microseconds);
            if($selected===false)throw new InfrastructureFencingException('worker_event_failed');
            if($selected>0){$line=fgets($this->pipes[1]);if(is_string($line)&&trim($line)!==''){$value=json_decode($line,true,16,JSON_THROW_ON_ERROR);if(!is_array($value)||($value['runId']??null)!==$this->runId||($value['ownerId']??null)!==$this->ownerId||($value['epoch']??null)!==$this->epoch)throw new InfrastructureFencingException('worker_event_identity_mismatch');if(($value['event']??null)==='child_started'&&is_int($value['childPid']??null))$this->childPids[]=$value['childPid'];return$value;}}
            if(!$this->running()){$stderr=stream_get_contents($this->pipes[2]);throw new InfrastructureFencingException($stderr===''?'worker_exited':'worker_exited_with_error');}
        }
        throw new InfrastructureFencingException('worker_event_timeout');
    }

    public function running():bool{return is_resource($this->process)&&(proc_get_status($this->process)['running']??false)===true;}
    /** @return list<int> */public function childPids():array{return array_values(array_unique($this->childPids));}
    public function pause():void{if(!$this->running()||!function_exists('posix_kill')||!posix_kill($this->pid,SIGSTOP))throw new InfrastructureFencingException('worker_pause_failed');}
    public function databaseHandleCount():int
    {
        if(!$this->running()||PHP_OS_FAMILY==='Windows')return 0;$directory='/proc/'.$this->pid.'/fd';if(!is_dir($directory))return 0;$count=0;
        foreach(scandir($directory)?:[]as$entry){if($entry==='.'||$entry==='..')continue;$target=@readlink($directory.'/'.$entry);if(is_string($target)&&str_starts_with($target,$this->databasePath))$count++;}return$count;
    }

    /** @return array{pid:int,signal:string,exitCode:int,signaled:bool,termSignal:int,children:list<int>,survivors:list<int>} */
    public function terminate(int $graceMilliseconds=250):array
    {
        $signal='already_exited';
        if($this->running()){
            try{$this->command('shutdown');}catch(Throwable){}$signal='graceful';$this->waitForExit($graceMilliseconds);
            if($this->running()&&function_exists('posix_kill')){posix_kill($this->pid,SIGTERM);$signal='sigterm';$this->waitForExit($graceMilliseconds);}
            if($this->running()){proc_terminate($this->process,9);$signal='sigkill';$this->waitForExit(1000);}
        }
        foreach($this->childPids()as$child){if(self::pidAlive($child)&&function_exists('posix_kill')){posix_kill($child,SIGTERM);self::waitForPidExit($child,200);if(self::pidAlive($child)){posix_kill($child,SIGKILL);self::waitForPidExit($child,1000);}}}
        $survivors=[];foreach($this->childPids()as$child)if(self::pidAlive($child))$survivors[]=$child;
        if($this->running()||$survivors!==[])throw new InfrastructureFencingException('worker_termination_unverified');$status=is_resource($this->process)?proc_get_status($this->process):[];
        foreach($this->pipes as$pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($this->process))proc_close($this->process);
        return['pid'=>$this->pid,'signal'=>$signal,'exitCode'=>(int)($status['exitcode']??-1),'signaled'=>(bool)($status['signaled']??false),'termSignal'=>(int)($status['termsig']??0),'children'=>$this->childPids(),'survivors'=>$survivors];
    }
    private function waitForExit(int $milliseconds):void{$deadline=microtime(true)+$milliseconds/1000;while($this->running()&&microtime(true)<$deadline)usleep(10000);}
    private static function waitForPidExit(int $pid,int $milliseconds):void{$deadline=microtime(true)+$milliseconds/1000;while(self::pidAlive($pid)&&microtime(true)<$deadline)usleep(10000);}
    private static function pidAlive(int $pid):bool
    {if($pid<=1||!function_exists('posix_kill')||!@posix_kill($pid,0))return false;$stat=@file_get_contents('/proc/'.$pid.'/stat');return!is_string($stat)||preg_match('/^\d+ \(.+\) Z /D',$stat)!==1;}
}

interface InfrastructureFencingController
{
    public function admitInitial(QualificationOwnerProcess $owner):void;
    public function replace(QualificationOwnerProcess $oldOwner,string $replacementOwner,callable $startReplacement,int $timeoutMilliseconds=3000):QualificationOwnerProcess;
    public function recover(QualificationOwnerProcess $current):void;
    public function recordScenario(string $scenario,array $evidence):void;
}

/** Test-only controller. Process termination is real; storage revocation is not. */
final class LocalProcessFencingController implements InfrastructureFencingController
{
    private ?QualificationOwnerProcess $current=null;private bool $available=true;private ?string $nextFailure=null;private bool $replacementInProgress=false;
    public function __construct(private readonly string $runId,private readonly string $evidenceDirectory,private readonly QualificationAuthorityState $authority)
    {
        $root=realpath(sys_get_temp_dir());$evidence=realpath($evidenceDirectory);$marker=$evidenceDirectory.'/.fencing-qualification-owned';
        if($root===false||$evidence===false||!str_starts_with($evidence.DIRECTORY_SEPARATOR,$root.DIRECTORY_SEPARATOR)||!is_file($marker)||trim((string)file_get_contents($marker))!==$runId)throw new InfrastructureFencingException('unsafe_evidence_directory');
    }
    public function setAvailable(bool $available):void{$this->available=$available;}
    public function failNext(string $classification):void{if(!in_array($classification,['controller_failed','controller_timeout'],true))throw new InvalidArgumentException('Invalid controller failure.');$this->nextFailure=$classification;}
    public function admitInitial(QualificationOwnerProcess $owner):void
    {
        $this->ready();if($this->current!==null||!hash_equals($this->authority->ownerId(),$owner->ownerId)||$this->authority->epoch()!==$owner->epoch||!$owner->running())throw new InfrastructureFencingException('initial_admission_denied');$this->current=$owner;$this->event('replacement_admitted',['pid'=>$owner->pid,'ownerId'=>$owner->ownerId,'epoch'=>$owner->epoch,'initial'=>true]);
    }
    public function recover(QualificationOwnerProcess $current):void
    {$this->ready();if(!hash_equals($this->authority->ownerId(),$current->ownerId)||$this->authority->epoch()!==$current->epoch||!$current->running())throw new InfrastructureFencingException('controller_recovery_denied');$this->current=$current;$this->event('controller_recovered',['pid'=>$current->pid,'ownerId'=>$current->ownerId,'epoch'=>$current->epoch]);}
    public function replace(QualificationOwnerProcess $oldOwner,string $replacementOwner,callable $startReplacement,int $timeoutMilliseconds=3000):QualificationOwnerProcess
    {
        $this->ready();if($timeoutMilliseconds<100||$timeoutMilliseconds>10000)throw new InfrastructureFencingException('controller_timeout_invalid');if($this->replacementInProgress)throw new InfrastructureFencingException('competing_replacement');
        if($this->current!==$oldOwner||!hash_equals($this->authority->ownerId(),$oldOwner->ownerId)||$this->authority->epoch()!==$oldOwner->epoch)throw new InfrastructureFencingException('owner_not_current');
        $this->replacementInProgress=true;$started=microtime(true);$this->event('old_owner_admission_closed',['pid'=>$oldOwner->pid,'ownerId'=>$oldOwner->ownerId,'epoch'=>$oldOwner->epoch]);
        try{
            if($this->nextFailure!==null){$failure=$this->nextFailure;$this->nextFailure=null;throw new InfrastructureFencingException($failure);}$this->authority->requireAvailable();
            $termination=$oldOwner->terminate(min(500,$timeoutMilliseconds));if((microtime(true)-$started)*1000>$timeoutMilliseconds)throw new InfrastructureFencingException('controller_timeout');
            if($oldOwner->running()||$oldOwner->databaseHandleCount()!==0||$termination['survivors']!==[])throw new InfrastructureFencingException('old_owner_not_fenced');
            $this->event('old_owner_exit_verified',$termination+['ownerId'=>$oldOwner->ownerId,'epoch'=>$oldOwner->epoch]);
            $nextEpoch=$this->authority->transfer($oldOwner->ownerId,$replacementOwner);$this->event('authority_transferred',['oldOwnerId'=>$oldOwner->ownerId,'ownerId'=>$replacementOwner,'epoch'=>$nextEpoch]);
            $replacement=$startReplacement($nextEpoch);if(!$replacement instanceof QualificationOwnerProcess||!hash_equals($replacement->ownerId,$replacementOwner)||$replacement->epoch!==$nextEpoch||!$replacement->running())throw new InfrastructureFencingException('replacement_admission_failed');
            $this->current=$replacement;$this->event('replacement_admitted',['pid'=>$replacement->pid,'ownerId'=>$replacement->ownerId,'epoch'=>$replacement->epoch,'initial'=>false]);return$replacement;
        }catch(Throwable $e){$classification=$e instanceof InfrastructureFencingException?$e->classification:'replacement_admission_failed';$this->event('replacement_failed',['classification'=>$classification,'oldOwnerId'=>$oldOwner->ownerId,'requestedOwnerId'=>$replacementOwner]);if($e instanceof InfrastructureFencingException)throw$e;throw new InfrastructureFencingException($classification);}
        finally{$this->replacementInProgress=false;}
    }
    public function recordScenario(string $scenario,array $evidence):void{if(preg_match('/^[a-z0-9_-]{2,96}$/D',$scenario)!==1)throw new InvalidArgumentException('Invalid scenario.');$this->event('scenario',['scenario'=>$scenario,'evidence'=>$evidence]);}
    private function ready():void{if(!$this->available)throw new InfrastructureFencingException('controller_unavailable');}
    private function event(string $event,array $data):void{$record=['recordedAt'=>gmdate(DATE_ATOM),'runId'=>$this->runId,'event'=>$event]+$data;$json=json_encode($record,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";if(file_put_contents($this->evidenceDirectory.'/evidence.jsonl',$json,FILE_APPEND|LOCK_EX)===false)throw new InfrastructureFencingException('evidence_write_failed');}
}
