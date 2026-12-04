<?php

require_once dirname(__DIR__) . '/InternalStorageException.php';

final class NativeQualificationRecord
{
    public const STATUSES=['PASS','FAIL','BLOCKED','NOT_RUN'];
    public const ENVIRONMENTS=['synthetic','wsl2','native_disposable','production'];
    public function __construct(
        public readonly string $testId,public readonly string $status,public readonly string $environment,
        public readonly ?string $evidenceReference,public readonly ?string $failureReason,public readonly string $timestamp,
        public readonly string $cleanupResult,public readonly ?int $maintenanceGeneration=null,
        public readonly bool $evidenceAuthenticated=false
    ){
        if(preg_match('/^[a-z0-9_.-]{2,96}$/D',$testId)!==1||!in_array($status,self::STATUSES,true)||!in_array($environment,self::ENVIRONMENTS,true)||!self::time($timestamp)||!in_array($cleanupResult,['PASS','FAIL','NOT_RUN'],true))throw new InternalStorageException('native_qualification_record_invalid');
        if($status==='PASS'&&($evidenceReference===null||$evidenceReference===''||$cleanupResult!=='PASS'))throw new InternalStorageException('native_qualification_pass_unsubstantiated');
        if($environment==='production'&&$status==='PASS'&&!str_starts_with((string)$evidenceReference,'approved:'))throw new InternalStorageException('production_qualification_unapproved');
        if($status==='PASS'&&in_array($environment,['native_disposable','production'],true)&&(!$evidenceAuthenticated||$maintenanceGeneration===null||$maintenanceGeneration<1))throw new InternalStorageException('native_qualification_pass_unauthenticated');
    }
    public function toArray():array{return['testIdentifier'=>$this->testId,'result'=>$this->status,'evidenceClassification'=>$this->environment,'evidenceReference'=>$this->evidenceReference,'timestamp'=>$this->timestamp,'failureReason'=>$this->failureReason,'cleanupResult'=>$this->cleanupResult,'maintenanceGeneration'=>$this->maintenanceGeneration,'evidenceAuthenticated'=>$this->evidenceAuthenticated];}
    private static function time(string$value):bool{try{return(new DateTimeImmutable($value))->format(DATE_ATOM)===$value;}catch(Throwable){return false;}}
}

final class NativeQualificationReport
{
    /** @param list<NativeQualificationRecord> $records */
    public function __construct(
        public readonly string $platform,public readonly string $osVersion,public readonly string $phpVersion,
        public readonly string $sqliteVersion,public readonly string $filesystem,public readonly string $hostId,
        public readonly string $environment,public readonly array $records,public readonly array $bindings=[]
    ){
        if(!in_array($platform,['windows','linux'],true)||!in_array($environment,NativeQualificationRecord::ENVIRONMENTS,true)||preg_match('/^[a-f0-9]{64}$/D',$hostId)!==1||$records===[])throw new InternalStorageException('native_qualification_report_invalid');
        foreach($records as$record)if(!$record instanceof NativeQualificationRecord||$record->environment!==$environment)throw new InternalStorageException('native_qualification_report_invalid');
        foreach($bindings as$key=>$value)if(!in_array($key,['deploymentId','installationId','databaseId'],true)||!is_string($value)||preg_match('/^[a-f0-9]{64}$/D',$value)!==1)throw new InternalStorageException('native_qualification_report_invalid');
    }
    public function toArray():array{return['platform'=>$this->platform,'osVersion'=>$this->osVersion,'phpVersion'=>$this->phpVersion,'sqliteVersion'=>$this->sqliteVersion,'filesystem'=>$this->filesystem,'deploymentIdentity'=>$this->bindings['deploymentId']??null,'installationIdentity'=>$this->bindings['installationId']??null,'databaseIdentity'=>$this->bindings['databaseId']??null,'hostIdentity'=>$this->hostId,'testEnvironmentClassification'=>$this->environment,'productionQualificationClaimed'=>$this->environment==='production'&&count(array_filter($this->records,fn($r)=>$r->status==='PASS'))===count($this->records),'tests'=>array_map(fn($r)=>$r->toArray(),$this->records)];}
    public function json():string{return json_encode($this->toArray(),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;}
}
