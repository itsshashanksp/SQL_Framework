<?php

require_once __DIR__.'/../app/InternalStorage/NativeExecutor/NativeExecutorAgent.php';
require_once __DIR__.'/../app/InternalStorage/NativeExecutor/LocalIpcTransports.php';
require_once __DIR__.'/../app/InternalStorage/Qualification/NativeQualificationHarness.php';
require_once __DIR__.'/../app/InternalStorage/Qualification/PlatformReleaseGate.php';
require_once __DIR__.'/../app/InternalStorage/Qualification/DeployedWriterInventory.php';
require_once __DIR__.'/../app/InternalStorage/Qualification/OperationalReadinessAudit.php';

function platformAssert(bool$condition,string$message):void{if(!$condition)throw new RuntimeException($message);}
function platformFailure(callable$operation,string$reason):void{try{$operation();}catch(InternalStorageException$e){platformAssert($e->reason()===$reason,'Unexpected failure '.$e->reason());return;}throw new RuntimeException('Expected '.$reason);}

$id=static fn(string$value):string=>hash('sha256',$value);$operator=$id('qualified-operator');
$profile=new NativeExecutorAgentProfile('linux','uid:1001',[$operator],NativeExecutorAgentProfile::OPERATIONS);
$authorization=new NativeExecutorAgentAuthorization($profile,static fn(string$approval,string$subject):bool=>$approval===substr(hash('sha256','approval'),0,32)&&$subject===$operator);
$context=['approvalId'=>substr(hash('sha256','approval'),0,32),'operatorId'=>$operator,'scope'=>'host_maintenance'];
$command=new HostMaintenanceCommand('linux','block_ingress',['databaseId'=>$id('database'),'databasePath'=>'/var/lib/generic/internal.sqlite','deploymentId'=>$id('deployment'),'hostId'=>$id('host'),'installationId'=>$id('installation'),'nginxRoute'=>'generic-local']);
platformAssert($authorization($context,$command,[])&&!$authorization([...$context,'operatorId'=>$id('unknown')],$command,[]),'Agent operator authorization failed closed incorrectly.');
$restricted=new NativeExecutorAgentAuthorization(new NativeExecutorAgentProfile('linux','uid:1001',[$operator],['validate_identity']),static fn()=>true);
platformAssert(!$restricted($context,$command,[]),'Agent operation allowlist was bypassed.');

$declarations=[];foreach(StandaloneWriterDrainEvidence::WORKER_CLASSES as$class)$declarations[$class]=[
    'owner'=>'framework-'.$class,'entryPoint'=>'inactive:'.$class,'processIdentity'=>'unassigned:'.$class,
    'storageIdentity'=>'internal-sqlite','admissionParticipant'=>true,'maintenanceBehavior'=>'drain-and-block',
    'lifecycleHandling'=>'heartbeat-and-stale-detection','restartBehavior'=>'remain-blocked-until-resume',
    'evidenceReference'=>'synthetic:'.$class];
$inventory=(new DeployedWriterInventory())->audit($declarations);platformAssert($inventory['complete']&&!$inventory['writerExclusionProven'],'Complete writer inventory overstated production evidence.');
$unknown=(new DeployedWriterInventory())->audit($declarations+['unmanaged'=>$declarations['api']]);platformAssert(!$unknown['complete']&&$unknown['unknown']===['unmanaged'],'Unknown writer did not block inventory.');

$harness=new NativeQualificationHarness();$host=$id('qualification-host');$facts=['osVersion'=>php_uname('r'),'sqliteVersion'=>SQLite3::version()['versionString'],'filesystem'=>'wsl2','deploymentId'=>$id('deployment'),'installationId'=>$id('installation'),'databaseId'=>$id('database')];$pass=[];
foreach($harness->requirements('linux')as$test)$pass[$test]=['status'=>'PASS','evidenceReference'=>'wsl2:test','cleanupResult'=>'PASS'];
$wsl=$harness->evaluate('linux','wsl2',$host,$facts,$pass)->toArray();platformAssert(count($wsl['tests'])===15&&count(array_filter($wsl['tests'],static fn(array$record):bool=>$record['result']==='BLOCKED'))===15&&!$wsl['productionQualificationClaimed'],'WSL2 evidence was promoted.');
$windows=$harness->plan('windows','synthetic',$host,['filesystem'=>'unobserved'])->toArray();platformAssert(count($windows['tests'])===30&&count(array_filter($windows['tests'],static fn(array$record):bool=>$record['result']==='BLOCKED'))===30&&$windows['testEnvironmentClassification']==='synthetic','Windows qualification plan is incomplete.');

$gate=new PlatformReleaseGateEvaluator();$wslChecks=[];foreach(PlatformReleaseGateEvaluator::REQUIRED as$check)$wslChecks[$check]=['status'=>'PASS','environment'=>'wsl2'];$linuxGate=$gate->evaluate('linux',$wslChecks);$windowsGate=$gate->evaluate('windows',[]);platformAssert($linuxGate['status']==='BLOCKED'&&$windowsGate['status']==='BLOCKED'&&$linuxGate['gate']!==$windowsGate['gate'],'Independent release gates were promoted or coupled.');
$operations=(new OperationalReadinessAudit())->evaluate([]);platformAssert(!$operations['ready']&&count($operations['blockers'])===count(OperationalReadinessAudit::AREAS)&&!$operations['productionActivationAuthorized'],'Operational blockers were understated.');
if(PHP_OS_FAMILY!=='Windows')platformFailure(fn()=>(new WindowsNamedPipeNativeExecutorTransport('GenericReporting-Qualification'))->exchange('{}',100,1024),'native_windows_named_pipe_unavailable');

echo "Native platform qualification preparation tests passed (WSL2/synthetic evidence only; both release gates BLOCKED).\n";
