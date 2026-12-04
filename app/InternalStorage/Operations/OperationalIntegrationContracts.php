<?php

require_once __DIR__.'/../Maintenance/DurableWriterAdmissionBarrier.php';
require_once __DIR__.'/../InternalStorageException.php';
require_once __DIR__.'/SqliteMutationInventory.php';
require_once __DIR__.'/../SqliteTransactionManager.php';

final class PlatformKeyMaterial
{
    public function __construct(public readonly string$keyId,public readonly string$purpose,private readonly string$value,public readonly string$classification)
    {if(preg_match('/^[a-f0-9]{64}$/D',$keyId)!==1||!in_array($purpose,['credential_encryption','backup_encryption','evidence_authentication'],true)||strlen($value)<32||!in_array($classification,['synthetic','production'],true))throw new InternalStorageException('platform_key_material_invalid');}
    public function revealForPurpose(string$purpose):string{if(!hash_equals($this->purpose,$purpose))throw new InternalStorageException('platform_key_purpose_mismatch');return$this->value;}
}
interface PlatformKeyProvider{public function material(string$purpose):PlatformKeyMaterial;public function health():array;}

/** Required wrapper for every future SQLite-authoritative mutation source. */
final class BarrierAwareMutationRunner
{
    public function __construct(private readonly DurableWriterAdmissionBarrier$barrier,private readonly string$writerClass)
    {if(!in_array($writerClass,StandaloneWriterDrainEvidence::WORKER_CLASSES,true))throw new InternalStorageException('maintenance_writer_class_unknown');}
    public function run(callable$mutation):mixed{$token=$this->barrier->admit($this->writerClass);try{return$mutation();}finally{$this->barrier->complete($token);}}
}

/** Inactive shared execution contract for CLI, scheduler, backup and jobs. */
final class SqliteBackgroundWriter
{
    public function __construct(private readonly SqliteTransactionManager$transactions,private readonly string$writerClass)
    {if(!in_array($writerClass,['cli','scheduler','backup','background'],true))throw new InternalStorageException('maintenance_writer_class_unknown');}
    public function run(callable$mutation):mixed{return$this->transactions->writeAs($this->writerClass,$mutation);}
    public function heartbeat():void{$this->transactions->heartbeatWriter();}
}

final class WriterAdmissionCoverageAudit
{
    public const WRITERS=['installation','users','apiKeys','authorization','adminConfiguration','databaseRegistry','databaseAvailability','applicationRuntime','setup','backup','scheduler','cliAdministration'];

    public function inspect(string $repositoryRoot): array
    {
        $covered=[];$bypasses=[];$directory=rtrim($repositoryRoot,'/\\').'/app/Storage/Sqlite';
        foreach(SqliteMutationInventory::DOMAINS as$domain=>$definition){
            $path=$directory.'/'.$definition['class'].'.php';$source=is_file($path)?(string)file_get_contents($path):'';
            $safe=$source!==''&&str_contains($source,'$this->transactions->write(')
                &&!preg_match('/\$this->connection->(?:exec|prepare)\([^;]+\b(?:INSERT\s+INTO|UPDATE\s+[a-z_]|DELETE\s+FROM)\b/is',$source);
            $covered[$domain]=$safe;if(!$safe)$bypasses[]=$domain;
        }
        $manager=(string)@file_get_contents(rtrim($repositoryRoot,'/\\').'/app/InternalStorage/SqliteTransactionManager.php');
        $central=str_contains($manager,'sqlite_writer_admission_required')&&str_contains($manager,'writerAdmission->acquire');
        foreach(['setup','backup','scheduler','cliAdministration']as$writer){$covered[$writer]=$central;if(!$central)$bypasses[]=$writer;}
        return['complete'=>$bypasses===[],'covered'=>$covered,'bypasses'=>array_values(array_unique($bypasses)),
            'inventory'=>SqliteMutationInventory::document(),'centralBoundaryEnforced'=>$central,
            'productionWriterExclusionProven'=>false];
    }

    /** Kept for previous audit callers; explicit claims are never proof. */
    public function report(array$coverage):array
    {
        $bypasses=[];$covered=[];foreach(self::WRITERS as$writer){$covered[$writer]=($coverage[$writer]??false)===true;if(!$covered[$writer])$bypasses[]=$writer;}
        return['complete'=>$bypasses===[],'covered'=>$covered,'bypasses'=>$bypasses,'productionWriterExclusionProven'=>false];
    }
}

/** Inactive secret-free monitoring adapter. No scheduler or production sink is installed. */
final class InternalStorageMonitoringAdapter
{
    private $health,$metrics,$keys,$logger;
    public function __construct(callable$health,callable$metrics,callable$keys,callable$logger){$this->health=$health;$this->metrics=$metrics;$this->keys=$keys;$this->logger=$logger;}
    public function collect():array
    {
        $health=($this->health)();$metrics=($this->metrics)();$keys=($this->keys)();if(!is_array($health)||!is_array($metrics)||!is_array($keys))throw new InternalStorageException('internal_storage_monitor_invalid');$allowed=['busyFailures','transactionLatencyMilliseconds','walBytes','diskFreeBytes','backupAgeSeconds','maintenanceDurationSeconds','staleWriterCount','unexpectedGenerationChanges'];$safe=[];foreach($allowed as$name){$value=$metrics[$name]??null;if($value!==null&&((!is_int($value)&&!is_float($value))||$value<0))throw new InternalStorageException('internal_storage_monitor_invalid');$safe[$name]=$value;}$report=['status'=>$health['status']??'unknown','category'=>$health['category']??'unknown','schemaVersion'=>$health['schemaVersion']??null,'integrity'=>$health['sqliteIntegrity']??null,'backupReady'=>($health['backup']['status']??null)==='healthy','restoreReady'=>(bool)($health['restoreReady']??false),'authorityState'=>$health['authorityState']??'unknown','keyProviderAvailable'=>(bool)($keys['available']??false),'metrics'=>$safe,'collectedAt'=>gmdate(DATE_ATOM)];($this->logger)(['event'=>'internal_storage_monitor','status'=>$report['status'],'category'=>$report['category'],'keyProviderAvailable'=>$report['keyProviderAvailable'],'metrics'=>$safe]);return$report;
    }
}
