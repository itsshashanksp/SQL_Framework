<?php

require_once __DIR__ . '/../InternalStorageException.php';
require_once __DIR__ . '/StandaloneWriterDrainEvidence.php';

/**
 * Process-local reference contract only. Production quiescence additionally
 * requires a trusted IIS/PHP-FPM host controller and authenticated evidence.
 */
final class StandaloneMaintenanceCoordinator
{
    public const NORMAL='normal';
    public const DRAINING='draining';
    public const QUIESCENT='quiescent';
    private string $state=self::NORMAL;
    private int $generation=0;
    private ?string $requestId=null;
    /** @var array<string,string> */ private array $writers=[];
    private bool $backgroundBlocked=false;

    public function beginWriter(string $class):string
    {
        if($this->state!==self::NORMAL)throw new InternalStorageException('maintenance_writer_admission_denied');
        if(!in_array($class,StandaloneWriterDrainEvidence::WORKER_CLASSES,true))throw new InternalStorageException('maintenance_writer_class_unknown');
        $token=bin2hex(random_bytes(16));$this->writers[$token]=$class;return $token;
    }
    public function endWriter(string $token):void
    {if(!isset($this->writers[$token]))throw new InternalStorageException('maintenance_writer_token_unknown');unset($this->writers[$token]);$this->refresh();}
    public function request(string $requestId):array
    {
        if(!self::id($requestId,32)||$this->state!==self::NORMAL)throw new InternalStorageException('maintenance_request_invalid');
        $this->generation++;$this->requestId=$requestId;$this->state=self::DRAINING;$this->backgroundBlocked=true;$this->refresh();return $this->report();
    }
    public function resume(string $requestId):array
    {
        if($this->state!==self::QUIESCENT||$this->requestId===null||!hash_equals($this->requestId,$requestId))throw new InternalStorageException('maintenance_resume_unsafe');
        $this->state=self::NORMAL;$this->requestId=null;$this->backgroundBlocked=false;return $this->report();
    }
    public function verifyQuiescent():void
    {if($this->state!==self::QUIESCENT||$this->writers!==[]||!$this->backgroundBlocked)throw new InternalStorageException('maintenance_not_quiescent');}
    public function report():array
    {
        $counts=[];foreach($this->writers as$class)$counts[$class]=($counts[$class]??0)+1;
        return ['state'=>$this->state,'generation'=>$this->generation,'requestId'=>$this->requestId,
            'admittingWriters'=>$this->state===self::NORMAL,'backgroundJobsBlocked'=>$this->backgroundBlocked,
            'activeWriterCount'=>count($this->writers),'activeWriterClasses'=>$counts,
            'hostExclusionQualified'=>false];
    }
    private function refresh():void{if($this->state===self::DRAINING&&$this->writers===[]&&$this->backgroundBlocked)$this->state=self::QUIESCENT;}
    private static function id(string $v,int $n):bool{return preg_match('/^[a-f0-9]{'.$n.'}$/D',$v)===1;}
}
