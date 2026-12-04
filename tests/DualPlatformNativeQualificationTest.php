<?php

require_once __DIR__.'/../app/InternalStorage/Qualification/NativeQualificationHarness.php';
require_once __DIR__.'/../app/InternalStorage/Qualification/NativeOperationalEvidence.php';

function dualAssert(bool$condition,string$message):void{if(!$condition)throw new RuntimeException($message);}
function dualFailure(callable$operation,string$reason):void{try{$operation();}catch(InternalStorageException$e){dualAssert($e->reason()===$reason,'Unexpected '.$e->reason());return;}throw new RuntimeException('Expected '.$reason);}

$id=static fn(string$value):string=>hash('sha256',$value);$now=new DateTimeImmutable('2026-01-01T00:00:00+00:00');
$expires=$now->modify('+10 minutes')->format(DATE_ATOM);$key=str_repeat('k',32);$issuer=$id('issuer');
$facts=['osVersion'=>'Disposable Linux 1','phpVersion'=>PHP_VERSION,'sqliteVersion'=>'3.53.4','filesystem'=>'ext4',
    'deploymentId'=>$id('deployment'),'installationId'=>$id('installation'),'databaseId'=>$id('database')];
$host=$id('host');$harness=new NativeQualificationHarness();$documents=[];
foreach($harness->requirements('linux')as$test){$documents[$test]=SignedPlatformQualificationEvidence::sign([
    'platform'=>'linux','osVersion'=>$facts['osVersion'],'phpVersion'=>$facts['phpVersion'],
    'sqliteVersion'=>$facts['sqliteVersion'],'filesystem'=>$facts['filesystem'],'hostId'=>$host,
    'deploymentId'=>$facts['deploymentId'],'installationId'=>$facts['installationId'],'databaseId'=>$facts['databaseId'],
    'maintenanceGeneration'=>7,'testId'=>'linux.'.$test,'environment'=>'native_disposable','result'=>'PASS',
    'evidenceReference'=>'fixture:'.$test,'issuerId'=>$issuer,'timestamp'=>$now->format(DATE_ATOM),
    'expiresAt'=>$expires,'cleanupResult'=>'PASS'],$key);}
$report=$harness->evaluateAuthenticated('linux','native_disposable',$host,$facts,$documents,$key,[$issuer],7,$now)->toArray();
dualAssert(count(array_filter($report['tests'],fn(array$r):bool=>$r['result']==='PASS'&&$r['evidenceAuthenticated']===true&&$r['maintenanceGeneration']===7))===15,'Authenticated native evidence was not retained.');
$raw=[];foreach($harness->requirements('linux')as$test)$raw[$test]=['status'=>'PASS','evidenceReference'=>'raw:'.$test,'cleanupResult'=>'PASS'];
$rawReport=$harness->evaluate('linux','native_disposable',$host,$facts,$raw)->toArray();
dualAssert(count(array_filter($rawReport['tests'],fn(array$r):bool=>$r['result']==='BLOCKED'))===15,'Unauthenticated native evidence was promoted.');
$tampered=json_decode($documents['native_filesystem'],true,32,JSON_THROW_ON_ERROR);$tampered['hostId']=$id('other-host');
dualFailure(fn()=>$harness->evaluateAuthenticated('linux','native_disposable',$host,$facts,['native_filesystem'=>json_encode($tampered,JSON_THROW_ON_ERROR)],$key,[$issuer],7,$now),'qualification_evidence_authentication_failed');

$pipe=(new WindowsNamedPipeServerReadiness())->evaluate(null);dualAssert($pipe['status']==='BLOCKED'&&$pipe['reason']==='native_helper_not_implemented'&&!$pipe['productionInstallationAuthorized'],'Missing Windows server was overstated.');
$incomplete=(new WindowsNamedPipeServerReadiness())->evaluate(['capabilities'=>[]]);dualAssert($incomplete['status']==='BLOCKED'&&count($incomplete['missingCapabilities'])===count(WindowsNamedPipeServerReadiness::REQUIRED_CAPABILITIES),'Incomplete helper was accepted.');

$keyAudit=(new NativeKeyCustodyReadinessAudit())->evaluate([]);$scheduler=(new NativeSchedulerOwnershipAudit())->evaluate([]);
$monitoring=(new NativeMonitoringReadinessAudit())->evaluate([]);$runbooks=(new NativeRunbookReadinessAudit())->evaluate([]);
dualAssert($keyAudit['status']==='BLOCKED'&&count($keyAudit['blockers'])===3,'Missing key custody did not block.');
dualAssert($scheduler['status']==='BLOCKED'&&count($scheduler['blockers'])===6,'Missing scheduler owners did not block.');
dualAssert($monitoring['status']==='BLOCKED'&&count($monitoring['blockers'])===14,'Missing monitoring owners did not block.');
dualAssert($runbooks['status']==='BLOCKED'&&count($runbooks['blockers'])===15,'Missing runbook approvals did not block.');

$script=shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../scripts/internal-storage-dual-platform-qualification.php'));
$machine=json_decode((string)$script,true,64,JSON_THROW_ON_ERROR);
dualAssert($machine['hostDiscovery']['classification']==='wsl2'&&$machine['windowsGate']['status']==='BLOCKED'
    &&$machine['linuxGate']['status']==='BLOCKED'&&$machine['productionInvariants']['activeBackend']==='json'
    &&$machine['productionInvariants']['sqliteActivationImplemented']===false,'Machine report overstated this WSL2 environment.');

echo "Dual-platform native qualification tests passed (authenticated evidence enforced; native gates BLOCKED).\n";
