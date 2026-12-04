<?php

require_once __DIR__.'/../app/Configuration/InternalStorageConfiguration.php';
require_once __DIR__.'/../app/InternalStorage/SqliteConnectionFactory.php';
require_once __DIR__.'/../app/Storage/Sqlite/SqliteStorageContextBuilder.php';
require_once __DIR__.'/../app/InternalStorage/Protocol/RepositoryProtocolDispatcher.php';
require_once __DIR__.'/../app/Security/DatabaseCredentialEncryption.php';

try {
    if ($argc !== 4) throw new InvalidArgumentException('worker_arguments_invalid');
    $request=DistributedStorageRequest::fromArray(json_decode(base64_decode($argv[2],true),true,32,JSON_THROW_ON_ERROR));
    $configuration=new InternalStorageConfiguration(['GENERIC_INTERNAL_STORAGE'=>'sqlite','GENERIC_INTERNAL_DATABASE_PATH'=>$argv[1]],dirname($argv[1]),PHP_OS_FAMILY,[]);
    $pdo=(new SqliteConnectionFactory($configuration))->openExisting();$metadata=SqliteStorageMetadata::load($pdo);$barrier=DurableWriterAdmissionBarrier::open(dirname($argv[1]).'/admission',$request->deploymentId,hash('sha256','repository-protocol-host'));
    $transactions=new SqliteTransactionManager($pdo,new DurableSqliteWriterAdmission($barrier,$metadata->databaseId,(string)$metadata->installationId),'admin');
    $storage=SqliteStorageContextBuilder::build($pdo,$transactions,new DatabaseCredentialEncryption($argv[3]));
    $identity=new SyntheticProtocolIdentity($request->nodeId,['operator']);
    $fencing=new SyntheticFencingProvider($request->deploymentId,$request->storageOwnerId,$request->authorityEpoch,$request->fencingToken);
    $dispatcher=new RepositoryProtocolDispatcher($pdo,$transactions,new RepositoryProtocolMetadata($pdo),new RepositoryOperationAdapter($storage),$fencing,[$identity->nodeId=>$identity]);
    echo json_encode($dispatcher->dispatch($request)->toArray(),JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR,$exception::class.':'.$exception->getMessage());exit(1);
}
