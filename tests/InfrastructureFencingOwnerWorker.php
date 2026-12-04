<?php

require_once __DIR__.'/../app/Configuration/InternalStorageConfiguration.php';
require_once __DIR__.'/../app/InternalStorage/SqliteConnectionFactory.php';
require_once __DIR__.'/../app/InternalStorage/SqliteTransactionManager.php';
require_once __DIR__.'/../app/InternalStorage/SqliteStorageMetadata.php';

if($argc!==5||preg_match('/^[a-f0-9]{32}$/D',$argv[2])!==1||preg_match('/^[a-f0-9]{64}$/D',$argv[3])!==1||(int)$argv[4]<1){fwrite(STDERR,"invalid worker arguments\n");exit(2);}
[$script,$database,$runId,$ownerId,$epochValue]=$argv;$epoch=(int)$epochValue;$root=dirname($database);$childPid=null;
$emit=static function(string $event,array $data=[])use($runId,$ownerId,$epoch):void{echo json_encode(['event'=>$event,'runId'=>$runId,'ownerId'=>$ownerId,'epoch'=>$epoch]+$data,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";flush();};
$read=static function():array{$line=fgets(STDIN);if(!is_string($line))throw new RuntimeException('controller_channel_closed');$value=json_decode($line,true,8,JSON_THROW_ON_ERROR);if(!is_array($value)||!is_string($value['command']??null))throw new RuntimeException('controller_command_invalid');return$value;};
try{
    $configuration=new InternalStorageConfiguration(['GENERIC_INTERNAL_STORAGE'=>'sqlite','GENERIC_INTERNAL_DATABASE_PATH'=>$database],$root,PHP_OS_FAMILY,[]);$pdo=(new SqliteConnectionFactory($configuration))->openExisting();$transactions=new SqliteTransactionManager($pdo);$metadata=SqliteStorageMetadata::load($pdo);$emit('started',['pid'=>getmypid(),'databaseId'=>$metadata->databaseId,'generation'=>$metadata->generation]);
    while(true){$command=$read();
        if($command['command']==='shutdown')break;
        if($command['command']==='spawn_child'){
            if(!function_exists('pcntl_fork'))throw new RuntimeException('pcntl_unavailable');$childPid=pcntl_fork();if($childPid===-1)throw new RuntimeException('child_start_failed');if($childPid===0){while(true)usleep(250000);}
            $emit('child_started',['childPid'=>$childPid]);continue;
        }
        if($command['command']!=='begin'){$emit('command_rejected',['classification'=>'unknown_command']);continue;}
        $label=(string)($command['label']??'mutation');
        try{
            $transactions->immediateWithCommitGuard(function(PDO $connection)use($transactions,$ownerId,$epoch,$label,$emit,$read):void{
                $statement=$connection->prepare('INSERT INTO infrastructure_fencing_mutations(owner_id,authority_epoch,label,created_at) VALUES(:owner,:epoch,:label,:at)');$statement->execute(['owner'=>$ownerId,'epoch'=>$epoch,'label'=>$label,'at'=>gmdate(DATE_ATOM)]);$transactions->markMutation();$emit('transaction_started',['label'=>$label]);$release=$read();if($release['command']!=='release_operation')throw new RuntimeException('transaction_aborted');
            },function(PDO $connection)use($label,$emit,$read):void{$emit('precommit_guard_passed',['label'=>$label,'generation'=>SqliteStorageMetadata::load($connection)->generation]);$release=$read();if($release['command']!=='release_commit')throw new RuntimeException('commit_aborted');});
            $emit('committed',['label'=>$label,'generation'=>SqliteStorageMetadata::load($pdo)->generation]);
        }catch(Throwable $e){$emit('rolled_back',['label'=>$label,'classification'=>'transaction_interrupted']);}
    }
}catch(Throwable $e){fwrite(STDERR,get_class($e).':'.$e->getMessage()."\n");exit(1);}finally{if(is_int($childPid)&&$childPid>1&&function_exists('posix_kill')){@posix_kill($childPid,SIGTERM);if(function_exists('pcntl_waitpid'))@pcntl_waitpid($childPid,$status);}}
$emit('exited',['pid'=>getmypid()]);
