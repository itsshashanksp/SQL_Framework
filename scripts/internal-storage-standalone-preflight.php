<?php

require_once __DIR__ . '/../app/InternalStorage/Preflight/StandalonePreflight.php';

$options=getopt('', ['database:', 'profile::', 'state::', 'dry-run', 'temporary-directory::']);
$database=$options['database']??null;$profile=$options['profile']??StandaloneSqliteReadiness::DEPLOYMENT_PROFILE;$state=$options['state']??'cutover_ready';
if(!is_string($database)||trim($database)===''){
    fwrite(STDERR,"Usage: php scripts/internal-storage-standalone-preflight.php --database=/absolute/path --profile=single_server_sqlite [--state=cutover_ready] [--dry-run --temporary-directory=/isolated/path]\n");exit(2);
}
try{
    $dryRun=array_key_exists('dry-run',$options);$temporaryDirectory=$options['temporary-directory']??null;
    $report=(new StandalonePreflight())->inspect(new StandalonePreflightRequest($profile,$database,$state,temporaryDirectory:is_string($temporaryDirectory)?$temporaryDirectory:null,dryRun:$dryRun));
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
    exit($report['overallReadiness']==='FAIL'?1:($report['overallReadiness']==='BLOCKED'?3:0));
}catch(Throwable){fwrite(STDERR,json_encode(['overallReadiness'=>'FAIL','reasonCode'=>'preflight_failed','readOnly'=>true],JSON_THROW_ON_ERROR).PHP_EOL);exit(1);}
