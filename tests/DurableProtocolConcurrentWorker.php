<?php

require_once __DIR__ . '/../app/InternalStorage/Protocol/DurableProtocolDispatcher.php';

if($argc!==3){fwrite(STDERR,"usage\n");exit(2);}
try{$codec=new CanonicalJsonCodec();$request=$codec->decodeRequest(base64_decode($argv[2],true)?:'');
    $identity=new SyntheticProtocolIdentity($request->nodeId,['runtime','administrator']);
    $fencing=new SyntheticFencingProvider($request->deploymentId,$request->storageOwnerId,$request->authorityEpoch,$request->fencingToken);
    $dispatcher=new DurableProtocolDispatcher(DurableProtocolDatabase::open($argv[1]),$fencing,[$identity->nodeId=>$identity]);
    echo $codec->encodeResponse($dispatcher->dispatch($request));
}catch(Throwable $e){fwrite(STDERR,get_class($e).':'.$e->getMessage()."\n");exit(1);}
