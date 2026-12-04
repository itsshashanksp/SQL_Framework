<?php

require_once __DIR__ . '/../SqliteTransactionManager.php';
require_once __DIR__ . '/ProtocolVersion.php';

final class DurableProtocolDatabase
{
    public const SCHEMA_VERSION=1;
    private const DOMAINS=['installation','users','api_keys','authorization','admin_configuration','database_registry','database_availability','application_runtime'];

    public static function initialize(string $path,string $deploymentId,string $ownerId,int $authorityEpoch,string $fencingToken):PDO
    {
        if(file_exists($path)||!str_starts_with($path,sys_get_temp_dir().DIRECTORY_SEPARATOR))throw new DistributedProtocolException('protocol_database_path_unsafe',false,false);
        $directory=dirname($path);if(!is_dir($directory)||is_link($directory))throw new DistributedProtocolException('protocol_database_path_unsafe',false,false);
        $pdo=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA journal_mode=WAL');$pdo->exec('PRAGMA synchronous=FULL');$pdo->exec('PRAGMA foreign_keys=ON');$pdo->exec('PRAGMA busy_timeout=5000');
        $sql=self::migrationSql();$checksum=hash('sha256',$sql);$pdo->exec('BEGIN IMMEDIATE');
        try{$pdo->exec($sql);$statement=$pdo->prepare('INSERT INTO protocol_schema_migrations(version,checksum) VALUES(:version,:checksum)');
            $statement->execute(['version'=>self::SCHEMA_VERSION,'checksum'=>$checksum]);
            $statement=$pdo->prepare('INSERT INTO protocol_metadata(singleton_id,schema_version,deployment_id,owner_id,authority_epoch,fencing_token_digest,lease_valid,trust_available,conflicting_owner) VALUES(1,:schema,:deployment,:owner,:epoch,:fence,1,1,0)');
            $statement->execute(['schema'=>self::SCHEMA_VERSION,'deployment'=>$deploymentId,'owner'=>$ownerId,'epoch'=>$authorityEpoch,'fence'=>hash('sha256',$fencingToken)]);
            $pdo->exec("INSERT INTO storage_metadata(singleton_id,generation,updated_at) VALUES(1,0,CURRENT_TIMESTAMP)");
            $revision=$pdo->prepare('INSERT INTO protocol_resource_revisions(domain,revision) VALUES(:domain,0)');
            $state=$pdo->prepare('INSERT INTO protocol_state(domain,document_json) VALUES(:domain,:document)');
            foreach(self::initialState() as $domain=>$document){$revision->execute(['domain'=>$domain]);$state->execute(['domain'=>$domain,'document'=>json_encode($document,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);}
            $pdo->exec('COMMIT');}catch(Throwable $e){if($pdo->inTransaction())$pdo->exec('ROLLBACK');@unlink($path);throw $e;}
        if(PHP_OS_FAMILY!=='Windows')@chmod($path,0600);self::validate($pdo);return $pdo;
    }

    public static function open(string $path):PDO
    {
        if(!is_file($path))throw new DistributedProtocolException('protocol_database_missing',false,false);
        $pdo=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA foreign_keys=ON');$pdo->exec('PRAGMA busy_timeout=5000');self::validate($pdo);return $pdo;
    }

    public static function validate(PDO $pdo):void
    {
        try{$row=$pdo->query('SELECT schema_version FROM protocol_metadata WHERE singleton_id=1')->fetch();
            $migration=$pdo->query('SELECT version,checksum FROM protocol_schema_migrations ORDER BY version')->fetchAll();
            if(!is_array($row)||(int)$row['schema_version']!==self::SCHEMA_VERSION||count($migration)!==1
                ||(int)$migration[0]['version']!==self::SCHEMA_VERSION||!hash_equals(hash('sha256',self::migrationSql()),(string)$migration[0]['checksum']))
                throw new DistributedProtocolException('protocol_schema_incompatible',false,false);
            $check=$pdo->query('PRAGMA quick_check')->fetchColumn();if($check!=='ok')throw new DistributedProtocolException('protocol_database_corrupt',false,false);
        }catch(DistributedProtocolException $e){throw $e;}catch(Throwable $e){throw new DistributedProtocolException('protocol_database_corrupt',false,false,$e);}
    }

    private static function initialState():array{return [
        'installation'=>['initialized'=>false,'installationId'=>null],'users'=>[],'api_keys'=>[],
        'authorization'=>['roles'=>[],'assignments'=>[]],'admin_configuration'=>[],
        'database_registry'=>['servers'=>[],'databases'=>[],'defaultDatabaseId'=>null],
        'database_availability'=>[],'application_runtime'=>[]];}

    private static function migrationSql():string{return <<<'SQL'
CREATE TABLE protocol_schema_migrations(version INTEGER PRIMARY KEY,checksum TEXT NOT NULL CHECK(length(checksum)=64),applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE storage_metadata(singleton_id INTEGER PRIMARY KEY CHECK(singleton_id=1),generation INTEGER NOT NULL CHECK(generation>=0),updated_at TEXT NOT NULL);
CREATE TABLE protocol_metadata(singleton_id INTEGER PRIMARY KEY CHECK(singleton_id=1),schema_version INTEGER NOT NULL,deployment_id TEXT NOT NULL CHECK(length(deployment_id)=64),owner_id TEXT NOT NULL CHECK(length(owner_id)=64),authority_epoch INTEGER NOT NULL CHECK(authority_epoch>=0),fencing_token_digest TEXT NOT NULL CHECK(length(fencing_token_digest)=64),lease_valid INTEGER NOT NULL CHECK(lease_valid IN(0,1)),trust_available INTEGER NOT NULL CHECK(trust_available IN(0,1)),conflicting_owner INTEGER NOT NULL CHECK(conflicting_owner IN(0,1)));
CREATE TABLE protocol_resource_revisions(domain TEXT PRIMARY KEY,revision INTEGER NOT NULL CHECK(revision>=0));
CREATE TABLE protocol_state(domain TEXT PRIMARY KEY,document_json TEXT NOT NULL);
CREATE TABLE protocol_idempotency(node_id TEXT NOT NULL,idempotency_key TEXT NOT NULL,request_digest TEXT NOT NULL,operation TEXT NOT NULL,result_json TEXT NOT NULL,authority_epoch INTEGER NOT NULL,storage_generation INTEGER NOT NULL,resource_revision INTEGER NOT NULL,committed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(node_id,idempotency_key));
CREATE TABLE protocol_audit(sequence INTEGER PRIMARY KEY AUTOINCREMENT,request_id TEXT NOT NULL,operation TEXT NOT NULL,node_id TEXT NOT NULL,deployment_id TEXT NOT NULL,authority_epoch INTEGER NOT NULL,storage_generation INTEGER NOT NULL,result_classification TEXT NOT NULL,correlation_id TEXT NOT NULL,recorded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
SQL;}
}
