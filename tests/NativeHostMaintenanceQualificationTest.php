<?php

require_once __DIR__.'/../app/InternalStorage/Maintenance/WindowsIisMaintenanceController.php';
require_once __DIR__.'/../app/InternalStorage/Maintenance/LinuxPhpFpmMaintenanceController.php';
require_once __DIR__.'/../app/InternalStorage/Qualification/NativeQualificationHarness.php';

function nativeAssert(bool$condition,string$message):void{if(!$condition)throw new RuntimeException($message);}
function nativeRemove(string$root):void{if(!is_dir($root))return;foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST)as$item)$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());@rmdir($root);}
function nativeEvent(array$process,int$timeout=5000):array{$deadline=microtime(true)+$timeout/1000;while(microtime(true)<$deadline){$read=[$process['pipes'][1]];$write=[];$except=[];$selected=stream_select($read,$write,$except,0,100000);if($selected>0){$line=fgets($process['pipes'][1]);if(is_string($line)&&trim($line)!=='')return json_decode($line,true,16,JSON_THROW_ON_ERROR);}}throw new RuntimeException('Barrier worker timed out.');}
function nativeWorker(string$directory,string$deployment,string$host,string$class,string$start=''):array{$pipes=[];$process=proc_open([PHP_BINARY,__DIR__.'/DurableWriterBarrierWorker.php',$directory,$deployment,$host,$class,$start],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);if(!is_resource($process))throw new RuntimeException('Unable to start barrier worker.');stream_set_blocking($pipes[1],false);return['process'=>$process,'pipes'=>$pipes];}
function nativeFinish(array$worker,bool$complete=true):void{if($complete&&is_resource($worker['pipes'][0])){fwrite($worker['pipes'][0],"complete\n");fflush($worker['pipes'][0]);}foreach($worker['pipes']as$pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($worker['process']))proc_close($worker['process']);}

final class SyntheticHostExecutor implements HostMaintenanceCommandExecutor
{
    public array$commands=[];public bool$unknownHandles=false;public bool$unknownWorkers=false;
    public function __construct(private readonly string$classification='synthetic'){}
    public function evidenceClassification():string{return$this->classification;}
    public function execute(HostMaintenanceCommand$command):HostMaintenanceResult
    {
        $this->commands[]=['platform'=>$command->platform,'operation'=>$command->operation,'arguments'=>$command->arguments];
        if($command->operation==='drain_web_workers')return new HostMaintenanceResult(!$this->unknownWorkers,!$this->unknownWorkers,['counts'=>['api'=>0,'admin'=>0,'sqlParser'=>0]]);
        if($command->operation==='enumerate_cli')return new HostMaintenanceResult(true,true,['counts'=>['cli'=>0]]);
        if($command->operation==='enumerate_scheduler')return new HostMaintenanceResult(true,true,['counts'=>['scheduler'=>0,'backup'=>0]]);
        if($command->operation==='enumerate_background')return new HostMaintenanceResult(true,true,['counts'=>['background'=>0]]);
        if($command->operation==='inspect_handles')return new HostMaintenanceResult(!$this->unknownHandles,!$this->unknownHandles,['handles'=>['database'=>0,'wal'=>0,'shm'=>0]]);
        if($command->operation==='verify_writer_absent')return new HostMaintenanceResult(true,true,['absent'=>true]);
        return new HostMaintenanceResult(true,true,['target'=>'verified']);
    }
}

$run=bin2hex(random_bytes(16));$root=sys_get_temp_dir().'/generic-native-host-'.$run;mkdir($root,0700,true);$workers=[];
$id=static fn(string$value):string=>hash('sha256',$run.'/'.$value);$deployment=$id('deployment');$installation=$id('installation');$database=$id('database');$host=$id('host');$issuer=$id('issuer');$dbPath=$root.'/runtime.sqlite';file_put_contents($dbPath,'disposable');
try{
    // Cross-process admission and the maintenance race use one durable file lock.
    $barrier=DurableWriterAdmissionBarrier::initialize($root.'/barrier',$deployment,$host);$held=nativeWorker($root.'/barrier',$deployment,$host,'api');$workers[]=$held;$heldEvent=nativeEvent($held);nativeAssert($heldEvent['result']==='admitted','Cross-process writer was not admitted.');
    $request=bin2hex(random_bytes(16));$draining=$barrier->request($request);nativeAssert($draining['state']==='draining'&&$draining['activeWriterCount']===1,'Maintenance did not observe the in-flight writer.');
    try{$barrier->admit('cli');throw new RuntimeException('New writer entered after maintenance transition.');}catch(InternalStorageException$e){nativeAssert($e->reason()==='maintenance_writer_admission_denied','Unexpected admission denial.');}
    nativeFinish($held);array_pop($workers);nativeAssert($barrier->report()['state']==='quiescent','Barrier did not become quiescent after writer completion.');$sealed=$barrier->seal($request);nativeAssert(!$sealed['admittingWriters']&&$sealed['activeWriterCount']===0&&$sealed['durableAcrossProcesses'],'Barrier seal is invalid.');$barrier->resume($request);

    // Race several independent PHP processes against the atomic transition.
    $start=$root.'/race.start';$race=[];foreach(['api','admin','cli','scheduler','background']as$class){$worker=nativeWorker($root.'/barrier',$deployment,$host,$class,$start);$workers[]=$worker;$race[]=$worker;}file_put_contents($start,'go');$raceRequest=bin2hex(random_bytes(16));$barrier->request($raceRequest);$admitted=0;foreach($race as$index=>$worker){$event=nativeEvent($worker);if($event['result']==='admitted'){$admitted++;nativeFinish($worker);}else{nativeAssert($event['reason']==='maintenance_writer_admission_denied','Race worker failed unexpectedly.');nativeFinish($worker,false);}unset($workers[$index]);}$raceReport=$barrier->report();nativeAssert($raceReport['state']==='quiescent'&&$raceReport['activeWriterCount']===0,'Race left an admitted writer outside the drain set.');$barrier->seal($raceRequest);$barrier->resume($raceRequest);

    // A crashed writer remains registered until a trusted host observation proves absence.
    $crashed=nativeWorker($root.'/barrier',$deployment,$host,'backup');$workers[]=$crashed;$crashedEvent=nativeEvent($crashed);nativeAssert($crashedEvent['result']==='admitted','Crash fixture was not admitted.');$crashedToken=$crashedEvent['token'];nativeFinish($crashed,false);array_pop($workers);$crashRequest=bin2hex(random_bytes(16));nativeAssert($barrier->request($crashRequest)['state']==='draining','Crashed writer was silently discarded.');sleep(2);
    try{$barrier->clearStale($crashedToken,1,static fn(array$registration):bool=>false);throw new RuntimeException('Unverified stale writer was cleared.');}catch(InternalStorageException$e){nativeAssert($e->reason()==='maintenance_stale_writer_unverified','Unexpected stale-writer rejection.');}
    $barrier->clearStale($crashedToken,1,static fn(array$registration):bool=>is_int($registration['pid'])&&$registration['class']==='backup');nativeAssert($barrier->report()['state']==='quiescent','Verified crashed writer did not drain.');$barrier->seal($crashRequest);$barrier->resume($crashRequest);

    $key=random_bytes(32);$signer=new HostEvidenceSigner($issuer,$key);$bindings=['deploymentId'=>$deployment,'installationId'=>$installation,'databaseId'=>$database];$authorize=static fn(string$action,string$requestId,string$platform):bool=>in_array($action,['enter','resume'],true)&&in_array($platform,['windows','linux'],true);
    foreach(['windows','linux']as$platform){$directory=$root.'/'.$platform.'-barrier';$platformBarrier=DurableWriterAdmissionBarrier::initialize($directory,$deployment,$host);$executor=new SyntheticHostExecutor();$controller=$platform==='windows'
        ?new WindowsIisMaintenanceController($platformBarrier,$executor,$signer,$deployment,$installation,$database,$host,$dbPath,$authorize,'Generic-Test-Pool','TEST\\svc-framework',$root,'Generic-Test-')
        :new LinuxPhpFpmMaintenanceController($platformBarrier,$executor,$signer,$deployment,$installation,$database,$host,$dbPath,$authorize,'generic-test','generic-test-route','svc-framework',$root,'generic-test-');
        $requestId=bin2hex(random_bytes(16));$controller->request($requestId);$json=$controller->issueDrainEvidence($bindings,'',new DateTimeImmutable('+5 minutes'));$expected=$bindings+['hostId'=>$host,'maintenanceRequestId'=>$requestId,'maintenanceGeneration'=>1,'platform'=>$platform];$validated=NativeWriterDrainEvidence::validate($json,$key,$expected,[$issuer],false);nativeAssert($validated->classification==='synthetic','Synthetic executor evidence was mislabeled.');
        try{NativeWriterDrainEvidence::validate($json,$key,$expected,[$issuer],true);throw new RuntimeException('Synthetic evidence qualified production.');}catch(InternalStorageException$e){nativeAssert($e->reason()==='writer_drain_evidence_not_production','Unexpected synthetic-evidence rejection.');}
        try{NativeWriterDrainEvidence::validate($json,$key,$expected,[$id('untrusted')],false);throw new RuntimeException('Untrusted issuer was accepted.');}catch(InternalStorageException$e){nativeAssert($e->reason()==='native_writer_drain_issuer_untrusted','Unexpected issuer rejection.');}
        try{NativeWriterDrainEvidence::validate($json,random_bytes(32),$expected,[$issuer],false);throw new RuntimeException('Wrong evidence key was accepted.');}catch(InternalStorageException$e){nativeAssert($e->reason()==='writer_drain_evidence_authentication_failed','Unexpected wrong-key rejection.');}
        $tampered=json_decode($json,true,48,JSON_THROW_ON_ERROR);$tampered['classification']='production';try{NativeWriterDrainEvidence::validate(json_encode($tampered,JSON_THROW_ON_ERROR),$key,$expected,[$issuer],true);throw new RuntimeException('Tampered evidence was accepted.');}catch(InternalStorageException$e){nativeAssert($e->reason()==='writer_drain_evidence_authentication_failed','Unexpected tamper rejection.');}
        nativeAssert($controller->resume($requestId)['state']==='normal','Controller did not resume safely.');$operations=array_column($executor->commands,'operation');foreach(['validate_identity','block_ingress','drain_web_workers','enumerate_cli','enumerate_scheduler','enumerate_background','inspect_handles','resume_ingress']as$operation)nativeAssert(in_array($operation,$operations,true),'Controller omitted '.$operation.'.');
    }

    try{new HostMaintenanceCommand('linux','block_ingress',['nginxRoute'=>'allowed-but-incomplete']);throw new RuntimeException('Incomplete host command was accepted.');}catch(InternalStorageException$e){nativeAssert($e->reason()==='host_command_arguments_invalid','Unexpected host-command schema rejection.');}

    // Native adapter may clear a crashed registration only after executor proof.
    $staleBarrier=DurableWriterAdmissionBarrier::initialize($root.'/native-stale-barrier',$deployment,$host);$staleWorker=nativeWorker($root.'/native-stale-barrier',$deployment,$host,'scheduler');$workers[]=$staleWorker;$staleEvent=nativeEvent($staleWorker);nativeFinish($staleWorker,false);array_pop($workers);$staleExecutor=new SyntheticHostExecutor();$staleController=new LinuxPhpFpmMaintenanceController($staleBarrier,$staleExecutor,$signer,$deployment,$installation,$database,$host,$dbPath,$authorize,'generic-stale','stale-route','svc-framework',$root,'stale-');$staleRequest=bin2hex(random_bytes(16));nativeAssert($staleController->request($staleRequest)['state']==='draining','Native stale fixture did not remain draining.');sleep(2);$staleController->clearVerifiedStaleWriter($staleEvent['token'],1);nativeAssert($staleController->report()['state']==='quiescent','Host-verified stale registration was not cleared.');$staleController->issueDrainEvidence($bindings,'',new DateTimeImmutable('+5 minutes'));$staleController->resume($staleRequest);nativeAssert(in_array('verify_writer_absent',array_column($staleExecutor->commands,'operation'),true),'Host absence verification was not executed.');

    // Unknown observations fail closed and never produce evidence.
    $failureBarrier=DurableWriterAdmissionBarrier::initialize($root.'/failure-barrier',$deployment,$host);$failureExecutor=new SyntheticHostExecutor();$failureExecutor->unknownHandles=true;$failureController=new LinuxPhpFpmMaintenanceController($failureBarrier,$failureExecutor,$signer,$deployment,$installation,$database,$host,$dbPath,$authorize,'generic-failure','failure-route','svc-framework',$root,'failure-');
    try{$failureController->request(bin2hex(random_bytes(16)));throw new RuntimeException('Unknown handle state was accepted.');}catch(InternalStorageException$e){nativeAssert($e->reason()==='native_host_observation_failed','Unexpected fail-closed classification.');}

    $harness=new NativeQualificationHarness();$windows=$harness->plan('windows','native_disposable',$host,['osVersion'=>'unobserved','sqliteVersion'=>SQLite3::version()['versionString'],'filesystem'=>'NTFS-unobserved']);$linux=$harness->plan('linux','wsl2',$host,['osVersion'=>php_uname('r'),'sqliteVersion'=>SQLite3::version()['versionString'],'filesystem'=>'WSL2']);
    nativeAssert(count($windows->records)===15&&count($linux->records)===15,'Qualification matrices are incomplete.');nativeAssert(!array_filter($windows->records,fn($record)=>$record->status==='PASS')&&!array_filter($linux->records,fn($record)=>$record->status==='PASS'),'Harness existence was reported as qualification PASS.');
    try{new NativeQualificationRecord('linux.fabricated','PASS','production','unapproved:evidence',null,gmdate(DATE_ATOM),'PASS');throw new RuntimeException('Unapproved production PASS was accepted.');}catch(InternalStorageException$e){nativeAssert($e->reason()==='production_qualification_unapproved','Unexpected production qualification rejection.');}
    $documentation=(string)file_get_contents(__DIR__.'/../docs/Internal-Storage-Native-Host-Qualification.md');foreach(['Durable writer-admission barrier','Trusted drain evidence','Key custody and rotation requirements','Scheduler and background-worker ownership','Monitoring and observability design','Operator runbook','Actual status: BLOCKED']as$section)nativeAssert(str_contains($documentation,$section),'Native qualification documentation omits '.$section.'.');
    $planScript=(string)file_get_contents(__DIR__.'/../scripts/internal-storage-native-qualification-plan.php');foreach(['shell_exec','exec(','system(','proc_open','appcmd','systemctl']as$unsafe)nativeAssert(!str_contains($planScript,$unsafe),'Plan-only harness contains executable host control.');
    foreach(['api/index.php','admin/api.php','sqlparser/index.php','app/Storage/StorageRepositoryFactory.php','database/drivers/SQLiteDriver.php']as$file){$production=(string)file_get_contents(__DIR__.'/../'.$file);nativeAssert(!str_contains($production,'WindowsIisMaintenanceController')&&!str_contains($production,'LinuxPhpFpmMaintenanceController')&&!str_contains($production,'DurableWriterAdmissionBarrier'),'Production routing references Phase 3.7B-20 components.');}
    nativeAssert(!is_file($dbPath.'-wal')&&!is_file($dbPath.'-shm'),'Maintenance tests created SQLite sidecars.');
    echo "Native host maintenance and qualification tests passed (synthetic adapters only; native qualification BLOCKED).\n";
}finally{foreach($workers as$worker)try{nativeFinish($worker);}catch(Throwable){}nativeRemove($root);}
