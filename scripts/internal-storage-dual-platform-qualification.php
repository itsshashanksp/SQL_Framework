<?php

require_once dirname(__DIR__).'/app/InternalStorage/Qualification/NativeQualificationHarness.php';
require_once dirname(__DIR__).'/app/InternalStorage/Qualification/PlatformReleaseGate.php';
require_once dirname(__DIR__).'/app/InternalStorage/Qualification/OperationalReadinessAudit.php';
require_once dirname(__DIR__).'/app/InternalStorage/Qualification/NativeOperationalEvidence.php';

try {
    $kernel=php_uname('r');$isWsl=PHP_OS_FAMILY==='Linux'&&(str_contains(strtolower($kernel),'microsoft')
        ||getenv('WSL_DISTRO_NAME')!==false);$environment=$isWsl?'wsl2':'synthetic';
    $hostId=hash('sha256',php_uname('n').'|'.PHP_OS_FAMILY.'|'.$kernel);
    $sqlite=class_exists('SQLite3')?(string)(SQLite3::version()['versionString']??'unavailable'):'unavailable';
    $facts=['osVersion'=>php_uname('s').' '.$kernel,'phpVersion'=>PHP_VERSION,'sqliteVersion'=>$sqlite,
        'filesystem'=>'unobserved'];$harness=new NativeQualificationHarness();$gate=new PlatformReleaseGateEvaluator();
    $report=['formatVersion'=>1,'generatedAt'=>gmdate(DATE_ATOM),'hostDiscovery'=>[
        'classification'=>$environment,'nativeWindowsAvailable'=>PHP_OS_FAMILY==='Windows',
        'nativeLinuxAvailable'=>PHP_OS_FAMILY==='Linux'&&!$isWsl,'privilegedExecutionAuthorized'=>false],
        'windowsMatrix'=>$harness->plan('windows','synthetic',$hostId,$facts)->toArray(),
        'linuxMatrix'=>$harness->plan('linux',$environment,$hostId,$facts)->toArray(),
        'windowsNamedPipeServer'=>(new WindowsNamedPipeServerReadiness())->evaluate(null),
        'windowsGate'=>$gate->evaluate('windows',[]),'linuxGate'=>$gate->evaluate('linux',[]),
        'operationalReadiness'=>(new OperationalReadinessAudit())->evaluate([]),
        'keyCustody'=>(new NativeKeyCustodyReadinessAudit())->evaluate([]),
        'schedulerOwnership'=>(new NativeSchedulerOwnershipAudit())->evaluate([]),
        'monitoringReadiness'=>(new NativeMonitoringReadinessAudit())->evaluate([]),
        'runbookReadiness'=>(new NativeRunbookReadinessAudit())->evaluate([]),
        'productionInvariants'=>['configuredMode'=>'json','activeBackend'=>'json','sqliteActivationImplemented'=>false]];
    fwrite(STDOUT,json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL);
} catch(Throwable$exception) { fwrite(STDERR,$exception->getMessage().PHP_EOL);exit(1); }
