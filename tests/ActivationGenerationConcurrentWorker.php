<?php

require_once __DIR__ . '/../app/InternalStorage/Activation/SyntheticProtectedGenerationRegistry.php';

if($argc!==2)exit(2);
try{
    $input=json_decode((string)file_get_contents($argv[1]),true,32,JSON_THROW_ON_ERROR);
    $registry=new SyntheticProtectedGenerationRegistry($input['directory'],hex2bin($input['authenticationKey']),hex2bin($input['writerAuthorization']));
    $request=new ExternalGenerationAdvanceRequest($input['deploymentId'],$input['expectedSequence'],
        $input['expectedRecordDigest'],$input['expectedAuthorityId'],$input['nextStorageGeneration'],
        $input['databaseId'],$input['authorityId'],$input['operationId']);
    $registry->compareAndAdvance($request,hex2bin($input['writerAuthorization']));
    echo "advanced\n";exit(0);
}catch(InternalStorageException $e){echo $e->reason()."\n";exit($e->reason()==='external_generation_compare_failed'?3:4);}
