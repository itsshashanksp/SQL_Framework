<?php

require_once __DIR__.'/../app/InternalStorage/Protocol/DurableCapabilityStore.php';

if($argc!==8){fwrite(STDERR,"usage\n");exit(2);}
try{
    $pdo=new PDO('sqlite:'.$argv[1]);$store=DurableConnectionCapabilityStore::open($pdo);
    $claims=$store->redeem($argv[2],$argv[3],$argv[4],(int)$argv[5],$argv[6],new DateTimeImmutable($argv[7]));
    echo json_encode(['success'=>true,'claims'=>$claims],JSON_THROW_ON_ERROR);
}catch(DistributedProtocolException $e){echo json_encode(['success'=>false,'error'=>$e->errorCode],JSON_THROW_ON_ERROR);}
