<?php

require_once __DIR__ . '/../InternalStorageException.php';
require_once __DIR__ . '/StandaloneWriterDrainEvidence.php';

/**
 * Host-local durable admission barrier independent of SQLite. Admission and
 * maintenance transition are serialized by the same stable OS file lock.
 */
final class DurableWriterAdmissionBarrier
{
    private const VERSION=1;
    private string $lockPath;
    private string $statePath;

    private function __construct(private readonly string $directory,private readonly string $deploymentId,private readonly string $hostId)
    {$this->lockPath=$directory.DIRECTORY_SEPARATOR.'admission.lock';$this->statePath=$directory.DIRECTORY_SEPARATOR.'admission-state.json';}

    public static function initialize(string $directory,string $deploymentId,string $hostId):self
    {
        self::identity($deploymentId,64);self::identity($hostId,64);
        if(!self::absolute($directory)||is_link($directory))throw new InternalStorageException('maintenance_barrier_path_unsafe');
        if(!is_dir($directory)&&!@mkdir($directory,0700,true)&&!is_dir($directory))throw new InternalStorageException('maintenance_barrier_unavailable');
        @chmod($directory,0700);self::validateDirectory($directory);$self=new self(rtrim($directory,'/\\'),$deploymentId,$hostId);
        $self->locked(function(array &$state,bool $created):void{if(!$created)throw new InternalStorageException('maintenance_barrier_already_initialized');},true);
        return$self;
    }

    public static function open(string $directory,string $deploymentId,string $hostId):self
    {
        self::identity($deploymentId,64);self::identity($hostId,64);
        if(!self::absolute($directory)||!is_dir($directory)||is_link($directory))throw new InternalStorageException('maintenance_barrier_unavailable');
        self::validateDirectory($directory);
        $self=new self(rtrim($directory,'/\\'),$deploymentId,$hostId);$self->locked(static function(array &$state):void{});return$self;
    }

    public function admit(string $workerClass,?int $processId=null):string
    {
        if(!in_array($workerClass,StandaloneWriterDrainEvidence::WORKER_CLASSES,true))throw new InternalStorageException('maintenance_writer_class_unknown');
        $processId??=getmypid();if($processId<1)throw new InternalStorageException('maintenance_writer_process_invalid');
        return$this->locked(function(array &$state)use($workerClass,$processId):string{
            if($state['state']!=='normal')throw new InternalStorageException('maintenance_writer_admission_denied');
            $token=bin2hex(random_bytes(16));$now=gmdate(DATE_ATOM);$state['writers'][$token]=['class'=>$workerClass,'pid'=>$processId,'generation'=>$state['generation'],'startedAt'=>$now,'heartbeatAt'=>$now];return$token;
        });
    }

    public function heartbeat(string $token):void
    {$this->locked(function(array &$state)use($token):void{if(!isset($state['writers'][$token]))throw new InternalStorageException('maintenance_writer_token_unknown');$state['writers'][$token]['heartbeatAt']=gmdate(DATE_ATOM);});}

    public function complete(string $token):void
    {$this->locked(function(array &$state)use($token):void{if(!isset($state['writers'][$token]))throw new InternalStorageException('maintenance_writer_token_unknown');unset($state['writers'][$token]);$this->refresh($state);});}

    public function request(string $requestId):array
    {
        self::identity($requestId,32);
        return$this->locked(function(array &$state)use($requestId):array{
            if($state['state']!=='normal')throw new InternalStorageException('maintenance_request_invalid');
            $state['generation']++;$state['requestId']=$requestId;$state['state']='draining';$state['blockedAt']=gmdate(DATE_ATOM);$state['sealedAt']=null;$this->refresh($state);return$this->publicReport($state);
        });
    }

    public function report():array{return$this->locked(fn(array &$state):array=>$this->publicReport($state),false);}

    public function seal(string $requestId):array
    {
        return$this->locked(function(array &$state)use($requestId):array{
            if($state['state']!=='quiescent'||$state['writers']!==[]||!is_string($state['requestId'])||!hash_equals($state['requestId'],$requestId))throw new InternalStorageException('maintenance_not_quiescent');
            $state['sealedAt']=gmdate(DATE_ATOM);$report=$this->publicReport($state);$report['barrierFingerprint']=hash('sha256',self::canonical($report));return$report;
        });
    }

    public function staleRegistrations(int $maximumAgeSeconds=30,?DateTimeImmutable $at=null):array
    {
        if($maximumAgeSeconds<1||$maximumAgeSeconds>86400)throw new InternalStorageException('maintenance_stale_threshold_invalid');$at??=new DateTimeImmutable('now',new DateTimeZone('UTC'));
        return$this->locked(static function(array &$state)use($maximumAgeSeconds,$at):array{$stale=[];foreach($state['writers']as$token=>$writer){$age=$at->getTimestamp()-(new DateTimeImmutable($writer['heartbeatAt']))->getTimestamp();if($age>$maximumAgeSeconds)$stale[$token]=$writer+['ageSeconds'=>$age];}return$stale;},false);
    }

    public function clearStale(string $token,int $maximumAgeSeconds,callable $hostAbsenceVerifier):void
    {
        $this->locked(function(array &$state)use($token,$maximumAgeSeconds,$hostAbsenceVerifier):void{
            if(!in_array($state['state'],['draining','quiescent'],true)||!isset($state['writers'][$token]))throw new InternalStorageException('maintenance_stale_writer_invalid');
            $writer=$state['writers'][$token];$age=time()-(new DateTimeImmutable($writer['heartbeatAt']))->getTimestamp();
            if($maximumAgeSeconds<1||$age<=$maximumAgeSeconds||$hostAbsenceVerifier($writer)!==true)throw new InternalStorageException('maintenance_stale_writer_unverified');
            unset($state['writers'][$token]);$this->refresh($state);
        });
    }

    public function resume(string $requestId):array
    {
        return$this->locked(function(array &$state)use($requestId):array{
            if($state['state']!=='quiescent'||$state['writers']!==[]||!is_string($state['requestId'])||!hash_equals($state['requestId'],$requestId))throw new InternalStorageException('maintenance_resume_unsafe');
            $state['state']='normal';$state['requestId']=null;$state['blockedAt']=null;$state['sealedAt']=null;return$this->publicReport($state);
        });
    }

    private function locked(callable $operation,bool $initialize=false):mixed
    {
        self::validateDirectory($this->directory);
        if(is_link($this->lockPath)||is_link($this->statePath))throw new InternalStorageException('maintenance_barrier_path_unsafe');$handle=@fopen($this->lockPath,'c+b');if($handle===false||is_link($this->lockPath))throw new InternalStorageException('maintenance_barrier_unavailable');@chmod($this->lockPath,0600);self::validateProtectedFile($this->lockPath);
        try{if(!flock($handle,LOCK_EX))throw new InternalStorageException('maintenance_barrier_lock_failed');$created=!is_file($this->statePath);
            if($created&&!$initialize)throw new InternalStorageException('maintenance_barrier_missing');
            $state=$created?$this->initialState():$this->readState();$before=self::canonical($state);$result=$operation($state,$created);$this->validate($state);
            if($created||!hash_equals($before,self::canonical($state)))$this->writeState($state);flock($handle,LOCK_UN);return$result;
        }finally{fclose($handle);}
    }

    private function initialState():array{return['formatVersion'=>self::VERSION,'deploymentId'=>$this->deploymentId,'hostId'=>$this->hostId,'state'=>'normal','generation'=>0,'requestId'=>null,'blockedAt'=>null,'sealedAt'=>null,'writers'=>[]];}
    private function readState():array{self::validateProtectedFile($this->statePath);try{$value=json_decode((string)file_get_contents($this->statePath),true,32,JSON_THROW_ON_ERROR);}catch(Throwable $e){throw new InternalStorageException('maintenance_barrier_corrupt',$e);}if(!is_array($value))throw new InternalStorageException('maintenance_barrier_corrupt');$this->validate($value);return$value;}
    private function writeState(array $state):void{$temporary=$this->directory.DIRECTORY_SEPARATOR.'.admission-state-'.bin2hex(random_bytes(8));$handle=@fopen($temporary,'x+b');if($handle===false)throw new InternalStorageException('maintenance_barrier_write_failed');try{@chmod($temporary,0600);$json=json_encode($state,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;$offset=0;while($offset<strlen($json)){$written=fwrite($handle,substr($json,$offset));if($written===false||$written===0)throw new InternalStorageException('maintenance_barrier_write_failed');$offset+=$written;}if(!fflush($handle)||(function_exists('fsync')&&!fsync($handle)))throw new InternalStorageException('maintenance_barrier_write_failed');}catch(Throwable $e){fclose($handle);@unlink($temporary);if($e instanceof InternalStorageException)throw$e;throw new InternalStorageException('maintenance_barrier_write_failed',$e);}fclose($handle);if(!@rename($temporary,$this->statePath)){@unlink($temporary);throw new InternalStorageException('maintenance_barrier_write_failed');}@chmod($this->statePath,0600);self::validateProtectedFile($this->statePath);$this->syncDirectory();}
    private function syncDirectory():void
    {
        if(PHP_OS_FAMILY==='Windows'||!function_exists('fsync'))return;$handle=@fopen($this->directory,'rb');
        if($handle===false)throw new InternalStorageException('maintenance_barrier_write_failed');
        try{if(!@fsync($handle))throw new InternalStorageException('maintenance_barrier_write_failed');}finally{fclose($handle);}
    }
    private function validate(array $s):void{$keys=array_keys($s);sort($keys);$expected=['blockedAt','deploymentId','formatVersion','generation','hostId','requestId','sealedAt','state','writers'];sort($expected);if($keys!==$expected||$s['formatVersion']!==self::VERSION||!hash_equals($this->deploymentId,(string)$s['deploymentId'])||!hash_equals($this->hostId,(string)$s['hostId'])||!in_array($s['state'],['normal','draining','quiescent'],true)||!is_int($s['generation'])||$s['generation']<0||!is_array($s['writers'])||($s['writers']!==[]&&array_is_list($s['writers'])))throw new InternalStorageException('maintenance_barrier_corrupt');foreach($s['writers']as$token=>$writer){if(preg_match('/^[a-f0-9]{32}$/D',(string)$token)!==1||!is_array($writer)||!in_array($writer['class']??null,StandaloneWriterDrainEvidence::WORKER_CLASSES,true)||!is_int($writer['pid']??null)||$writer['pid']<1||!is_int($writer['generation']??null)||!self::timestamp($writer['startedAt']??null)||!self::timestamp($writer['heartbeatAt']??null))throw new InternalStorageException('maintenance_barrier_corrupt');}}
    private function refresh(array &$state):void{if($state['state']==='draining'&&$state['writers']===[])$state['state']='quiescent';}
    private function publicReport(array $state):array{$counts=[];foreach($state['writers']as$writer)$counts[$writer['class']]=($counts[$writer['class']]??0)+1;return['state'=>$state['state'],'generation'=>$state['generation'],'requestId'=>$state['requestId'],'admittingWriters'=>$state['state']==='normal','activeWriterCount'=>count($state['writers']),'activeWriterClasses'=>$counts,'blockedAt'=>$state['blockedAt'],'sealedAt'=>$state['sealedAt'],'deploymentId'=>$this->deploymentId,'hostId'=>$this->hostId,'durableAcrossProcesses'=>true];}
    private static function canonical(array$value):string{ksort($value);foreach($value as$key=>$item)if(is_array($item))$value[$key]=self::canonicalArray($item);return json_encode($value,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    private static function canonicalArray(array$value):array{if(!array_is_list($value))ksort($value);foreach($value as$key=>$item)if(is_array($item))$value[$key]=self::canonicalArray($item);return$value;}
    private static function identity(string$value,int$length):void{if(preg_match('/^[a-f0-9]{'.$length.'}$/D',$value)!==1)throw new InternalStorageException('maintenance_identity_invalid');}
    private static function timestamp(mixed$value):bool{try{return is_string($value)&&(new DateTimeImmutable($value))->format(DATE_ATOM)===$value;}catch(Throwable){return false;}}
    private static function validateDirectory(string$path):void
    {
        if(!is_dir($path)||is_link($path))throw new InternalStorageException('maintenance_barrier_unavailable');
        if(PHP_OS_FAMILY==='Windows')return;clearstatcache(true,$path);$permissions=@fileperms($path);$owner=@fileowner($path);
        if(!is_int($permissions)||($permissions&0077)!==0||(function_exists('posix_geteuid')&&$owner!==posix_geteuid()))
            throw new InternalStorageException('maintenance_barrier_permissions_unsafe');
    }
    private static function validateProtectedFile(string$path):void
    {
        if(!is_file($path)||is_link($path))throw new InternalStorageException('maintenance_barrier_path_unsafe');
        if(PHP_OS_FAMILY==='Windows')return;clearstatcache(true,$path);$permissions=@fileperms($path);$owner=@fileowner($path);
        if(!is_int($permissions)||($permissions&0077)!==0||(function_exists('posix_geteuid')&&$owner!==posix_geteuid()))
            throw new InternalStorageException('maintenance_barrier_permissions_unsafe');
    }
    private static function absolute(string$path):bool{return PHP_OS_FAMILY==='Windows'?preg_match('#^[A-Za-z]:[\\\\/]#D',$path)===1:str_starts_with($path,'/');}
}
