<?php

require_once __DIR__.'/../app/InternalStorage/Installation/SqliteInstallationInitializer.php';
require_once __DIR__.'/../app/InternalStorage/NativeExecutor/LocalIpcTransports.php';
require_once __DIR__.'/../app/InternalStorage/Operations/OperationalIntegrationContracts.php';
require_once __DIR__.'/../app/Storage/Sqlite/SqliteStorageContextBuilder.php';

function b22Assert(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function b22Failure(callable$operation,string$reason):void{try{$operation();}catch(InternalStorageException$e){b22Assert($e->reason()===$reason,'Unexpected failure '.$e->reason().' instead of '.$reason);return;}throw new RuntimeException('Expected failure '.$reason);}
function b22Remove(string$path):void{if(!is_dir($path))return;$items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($items as$item)$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());@rmdir($path);}

final class B22Audit implements NativeExecutorAuditSink{public array$records=[];public function record(array$record):void{$this->records[]=$record;}}
final class B22Handler implements NativeExecutorOperationHandler{public function execute(HostMaintenanceCommand$command,int$timeoutMilliseconds):HostMaintenanceResult{return new HostMaintenanceResult(true,true,['operation'=>$command->operation,'bounded'=>$timeoutMilliseconds<=5000]);}}

$root=sys_get_temp_dir().'/generic-b22-'.bin2hex(random_bytes(8));mkdir($root,0700,true);chmod($root,0700);
try{
    $database=$root.'/internal.sqlite';$password='Writer-Admission-Test-Password-1!';
    (new SqliteInstallationInitializer())->initialize(SqliteInstallationRequest::fromArray(['destinationPath'=>$database,'name'=>'Admission Admin','username'=>'Admission.Admin','mobile'=>'+15550002200','email'=>'admission@example.test','password'=>$password,'passwordConfirmation'=>$password]));
    $configuration=new InternalStorageConfiguration(['GENERIC_INTERNAL_STORAGE'=>'sqlite','GENERIC_INTERNAL_DATABASE_PATH'=>$database],$root,PHP_OS_FAMILY,[]);
    $connection=(new SqliteConnectionFactory($configuration))->openExisting();$metadata=SqliteStorageMetadata::load($connection);
    $deployment=hash('sha256','b22-deployment');$host=hash('sha256','b22-host');$barrier=DurableWriterAdmissionBarrier::initialize($root.'/admission',$deployment,$host);
    if(PHP_OS_FAMILY!=='Windows'){
        chmod($root.'/admission',0777);b22Failure(fn()=>DurableWriterAdmissionBarrier::open($root.'/admission',$deployment,$host),'maintenance_barrier_permissions_unsafe');chmod($root.'/admission',0700);
        chmod($root.'/admission/admission-state.json',0666);b22Failure(fn()=>$barrier->report(),'maintenance_barrier_permissions_unsafe');chmod($root.'/admission/admission-state.json',0600);
    }
    $admission=new DurableSqliteWriterAdmission($barrier,$metadata->databaseId,(string)$metadata->installationId);
    $transactions=new SqliteTransactionManager($connection,$admission,'admin');$context=SqliteStorageContextBuilder::build($connection,$transactions);

    $unguarded=new SqliteInstallationRepository($connection,new SqliteTransactionManager($connection));
    b22Failure(fn()=>$unguarded->save($context->installation->load()),'sqlite_writer_admission_required');
    $before=SqliteStorageMetadata::load($connection)->generation;
    $transactions->admitted('admin',function()use($context,$barrier):void{
        $context->installation->save($context->installation->load());$context->users->save($context->users->load());
        $context->apiKeys->update(static function(array &$value):void{});$context->authorization->save($context->authorization->load());
        $context->adminConfiguration->save($context->adminConfiguration->load());$context->databaseRegistry->importDocument($context->databaseRegistry->exportDocument());
        $context->databaseAvailability->importState($context->databaseAvailability->exportState());$context->applicationRuntime->importState($context->applicationRuntime->exportState());
        b22Assert($barrier->report()['activeWriterCount']===1,'Nested domains double-registered the writer.');
    });
    b22Assert(SqliteStorageMetadata::load($connection)->generation===$before+1,'Outer mutation did not advance generation exactly once.');
    $beforeRollback=SqliteStorageMetadata::load($connection)->generation;try{$transactions->admitted('admin',function()use($context):void{$context->users->save($context->users->load());throw new DomainException('rollback');});}catch(DomainException){}
    b22Assert(SqliteStorageMetadata::load($connection)->generation===$beforeRollback,'Rollback advanced generation.');
    $requestId=bin2hex(random_bytes(16));$transactions->admitted('admin',function()use($barrier,$requestId):void{$report=$barrier->request($requestId);b22Assert($report['state']==='draining'&&$report['activeWriterCount']===1,'Maintenance declared early quiescence.');});
    b22Assert($barrier->report()['state']==='quiescent','Admitted writer did not drain to quiescence.');b22Failure(fn()=>$context->users->save($context->users->load()),'maintenance_writer_admission_denied');$barrier->resume($requestId);
    foreach(['cli','scheduler','backup','background']as$writerClass){$writerTransactions=new SqliteTransactionManager($connection,$admission,$writerClass);$writer=new SqliteBackgroundWriter($writerTransactions,$writerClass);$writer->run(function(PDO$pdo)use($writer):void{$writer->heartbeat();$pdo->query('SELECT 1')->fetchColumn();});}
    $audit=(new WriterAdmissionCoverageAudit())->inspect(dirname(__DIR__));b22Assert($audit['complete']&&count($audit['covered'])===12&&$audit['centralBoundaryEnforced'],'Writer coverage audit found a bypass.');

    if(PHP_OS_FAMILY==='Linux'&&function_exists('pcntl_fork')&&function_exists('posix_geteuid')){
        $socketDirectory=$root.'/ipc';mkdir($socketDirectory,0700);chmod($socketDirectory,0700);$socket=$socketDirectory.'/executor.sock';$installation=(string)$metadata->installationId;$databaseId=$metadata->databaseId;$key=random_bytes(32);$operator=hash('sha256','b22-operator');$approval=substr(hash('sha256','b22-approval'),0,32);
        $policy=new NativeExecutorTargetPolicy('linux',['databaseId'=>$databaseId,'databasePath'=>$database,'deploymentId'=>$deployment,'hostId'=>$host,'installationId'=>$installation,'nginxRoute'=>'b22-route']);
        $endpoint=new NativeExecutorProtocolEndpoint('linux',$deployment,$installation,$databaseId,$host,$key,$policy,new FileNativeExecutorReplayGuard($root.'/replay/state.json'),new B22Handler(),new B22Audit(),static fn(array$authorization):bool=>$authorization['operatorId']===$operator,static fn(string$request,int$generation):bool=>$generation===1);
        $agent=new UnixDomainSocketExecutorAgent($socket,posix_geteuid(),$endpoint);$agent->listen();chmod($socket,0666);b22Failure(fn()=>UnixDomainSocketNativeExecutorTransport::validatePath($socket,false,posix_geteuid()),'native_executor_socket_path_unsafe');chmod($socket,0600);$pid=pcntl_fork();b22Assert($pid>=0,'Unable to fork disposable IPC agent.');if($pid===0){try{$agent->serveOnce();$agent->close();exit(0);}catch(Throwable$e){fwrite(STDERR,$e->getMessage());exit(9);}}
        $transport=new UnixDomainSocketNativeExecutorTransport($socket,posix_geteuid());$client=new LinuxNativeExecutor('native_disposable',$deployment,$installation,$databaseId,$host,$key,['approvalId'=>$approval,'operatorId'=>$operator,'scope'=>'host_maintenance'],$transport);$client->bindMaintenance(bin2hex(random_bytes(16)),1);
        $result=$client->execute(new HostMaintenanceCommand('linux','block_ingress',['databaseId'=>$databaseId,'databasePath'=>$database,'deploymentId'=>$deployment,'hostId'=>$host,'installationId'=>$installation,'nginxRoute'=>'b22-route']));pcntl_waitpid($pid,$status);$agent->close();b22Assert($result->successful&&pcntl_wexitstatus($status)===0&&!file_exists($socket),'Native Unix socket dispatch or cleanup failed.');
        b22Failure(fn()=>new UnixDomainSocketNativeExecutorTransport('/tmp/unsafe.sock',posix_geteuid()),'native_executor_socket_path_unsafe');
        file_put_contents($socket,'stale');b22Failure(fn()=>(new UnixDomainSocketExecutorAgent($socket,posix_geteuid(),$endpoint))->listen(),'native_executor_socket_stale');if(file_exists($socket))unlink($socket);
        $unsafeReplay=$root.'/unsafe-replay';mkdir($unsafeReplay,0700);$replay=new FileNativeExecutorReplayGuard($unsafeReplay.'/state.json');chmod($unsafeReplay,0777);b22Failure(fn()=>$replay->claim(bin2hex(random_bytes(16)),new DateTimeImmutable('+1 minute')),'native_executor_replay_store_permissions_unsafe');chmod($unsafeReplay,0700);
        $frame=fopen('php://temp','r+b');fwrite($frame,pack('N',8).'short');rewind($frame);b22Failure(fn()=>LocalIpcFrame::read($frame,64),'native_executor_ipc_truncated');fclose($frame);
        $frame=fopen('php://temp','r+b');b22Failure(fn()=>LocalIpcFrame::write($frame,str_repeat('x',65),64),'native_executor_frame_too_large');fclose($frame);
    }
    if(PHP_OS_FAMILY!=='Windows')b22Failure(fn()=>(new WindowsNamedPipeNativeExecutorTransport('GenericReporting-Test'))->exchange('{}',100,1024),'native_windows_named_pipe_unavailable');
    echo "Writer admission and native IPC tests passed (Linux native disposable IPC where available; Windows native test BLOCKED off Windows).\n";
}finally{b22Remove($root);}
