<?php

require_once __DIR__ . '/../app/InternalStorage/Maintenance/DurableWriterAdmissionBarrier.php';

[$script,$directory,$deploymentId,$hostId,$class,$startFile]=$argv+[null,null,null,null,null,''];
try{
    $barrier=DurableWriterAdmissionBarrier::open($directory,$deploymentId,$hostId);
    if($startFile!==''){for($i=0;$i<1000&&!is_file($startFile);$i++)usleep(1000);}
    $token=$barrier->admit($class);
    echo json_encode(['result'=>'admitted','token'=>$token,'pid'=>getmypid()],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";flush();
    $line=fgets(STDIN);if(trim((string)$line)==='complete')$barrier->complete($token);
}catch(InternalStorageException$exception){echo json_encode(['result'=>'denied','reason'=>$exception->reason()],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";flush();}
