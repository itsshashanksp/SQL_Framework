<?php

require_once __DIR__ . '/CredentialTrustBoundary.php';

/**
 * Durable lifecycle store for short-lived authorization artifacts. It stores
 * no SQL credentials and is independent of registry and storage authority.
 */
final class DurableConnectionCapabilityStore implements ConnectionCapabilityProvider
{
    private const VERSION=1;
    private const TABLE_SQL=<<<'SQL'
CREATE TABLE trust_capabilities (
    capability_id TEXT PRIMARY KEY CHECK(length(capability_id)=64 AND capability_id NOT GLOB '*[^0-9a-f]*'),
    deployment_id TEXT NOT NULL CHECK(length(deployment_id)=64),
    node_id TEXT NOT NULL CHECK(length(node_id)=64),
    database_id TEXT NOT NULL CHECK(length(database_id) BETWEEN 1 AND 128),
    purpose TEXT NOT NULL CHECK(length(purpose) BETWEEN 1 AND 96),
    authority_epoch INTEGER NOT NULL CHECK(authority_epoch >= 0),
    issued_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    status TEXT NOT NULL CHECK(status IN ('issued','redeemed','revoked')),
    redeemed_at TEXT,
    revoked_at TEXT
)
SQL;

    private function __construct(private readonly PDO $connection){$this->verify();}

    public static function initialize(PDO $connection):self
    {
        self::configure($connection);$connection->exec('BEGIN IMMEDIATE');
        try{
            $connection->exec('CREATE TABLE trust_capability_metadata (singleton_id INTEGER PRIMARY KEY CHECK(singleton_id=1),schema_version INTEGER NOT NULL, schema_checksum TEXT NOT NULL CHECK(length(schema_checksum)=64))');
            $connection->exec(self::TABLE_SQL);
            $s=$connection->prepare('INSERT INTO trust_capability_metadata(singleton_id,schema_version,schema_checksum) VALUES(1,:version,:checksum)');
            $s->execute(['version'=>self::VERSION,'checksum'=>self::checksum()]);$connection->exec('COMMIT');
        }catch(Throwable $e){if($connection->inTransaction())$connection->exec('ROLLBACK');throw $e;}
        return new self($connection);
    }

    public static function open(PDO $connection):self{self::configure($connection);return new self($connection);}

    public function issue(DistributedStorageRequest $request,string $databaseId,string $purpose,int $ttlSeconds=30):array
    {
        if($databaseId===''||strlen($databaseId)>128||$purpose===''||strlen($purpose)>96||$ttlSeconds<1||$ttlSeconds>120)throw new DistributedProtocolException('capability_request_invalid',false,false);
        $id=bin2hex(random_bytes(32));$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));$expires=$now->modify('+'.$ttlSeconds.' seconds');
        $this->atomic(function()use($id,$request,$databaseId,$purpose,$now,$expires):void{
            $s=$this->connection->prepare('INSERT INTO trust_capabilities(capability_id,deployment_id,node_id,database_id,purpose,authority_epoch,issued_at,expires_at,status) VALUES(:id,:deployment,:node,:database,:purpose,:epoch,:issued,:expires,\'issued\')');
            $s->execute(['id'=>$id,'deployment'=>$request->deploymentId,'node'=>$request->nodeId,'database'=>$databaseId,'purpose'=>$purpose,'epoch'=>$request->authorityEpoch,'issued'=>$now->format(DATE_ATOM),'expires'=>$expires->format(DATE_ATOM)]);
        });
        return ['databaseId'=>$databaseId,'capabilityId'=>$id,'purpose'=>$purpose,'expiresInSeconds'=>$ttlSeconds];
    }

    /** $epoch must be supplied from the trusted current authority provider. */
    public function redeem(string $id,string $deploymentId,string $nodeId,int $epoch,string $purpose,?DateTimeImmutable $at=null):array
    {
        return $this->atomic(function()use($id,$deploymentId,$nodeId,$epoch,$purpose,$at):array{
            $s=$this->connection->prepare('SELECT * FROM trust_capabilities WHERE capability_id=:id');$s->execute(['id'=>$id]);$c=$s->fetch(PDO::FETCH_ASSOC);
            if(!is_array($c))throw new DistributedProtocolException('capability_invalid',false,false);
            if($c['status']==='revoked')throw new DistributedProtocolException('capability_revoked',false,false);
            if(!hash_equals($c['deployment_id'],$deploymentId)||!hash_equals($c['node_id'],$nodeId)||!hash_equals($c['purpose'],$purpose)||(int)$c['authority_epoch']!==$epoch)throw new DistributedProtocolException('capability_audience_mismatch',false,false);
            $now=$at??new DateTimeImmutable('now',new DateTimeZone('UTC'));if($now>=new DateTimeImmutable($c['expires_at']))throw new DistributedProtocolException('capability_expired',false,false);
            if($c['status']==='redeemed')throw new DistributedProtocolException('capability_replayed',false,false);
            $u=$this->connection->prepare("UPDATE trust_capabilities SET status='redeemed',redeemed_at=:at WHERE capability_id=:id AND status='issued'");$u->execute(['at'=>$now->format(DATE_ATOM),'id'=>$id]);
            if($u->rowCount()!==1)throw new DistributedProtocolException('capability_replayed',false,false);
            return ['deploymentId'=>$c['deployment_id'],'nodeId'=>$c['node_id'],'databaseId'=>$c['database_id'],'purpose'=>$c['purpose'],'authorityEpoch'=>(int)$c['authority_epoch']];
        });
    }

    public function revoke(string $id):void
    {$this->atomic(function()use($id):void{$s=$this->connection->prepare("UPDATE trust_capabilities SET status='revoked',revoked_at=:at WHERE capability_id=:id AND status='issued'");$s->execute(['at'=>gmdate(DATE_ATOM),'id'=>$id]);});}

    private function verify():void
    {
        try{$row=$this->connection->query('SELECT schema_version,schema_checksum FROM trust_capability_metadata WHERE singleton_id=1')->fetch(PDO::FETCH_ASSOC);}
        catch(Throwable $e){throw new DistributedProtocolException('capability_store_schema_missing',false,false,$e);}
        if(!is_array($row)||(int)$row['schema_version']!==self::VERSION||!hash_equals(self::checksum(),(string)$row['schema_checksum']))throw new DistributedProtocolException('capability_store_schema_mismatch',false,false);
        $integrity=$this->connection->query('PRAGMA quick_check')->fetchColumn();if($integrity!=='ok')throw new DistributedProtocolException('capability_store_corrupt',false,false);
    }
    private function atomic(callable $operation):mixed
    {
        if($this->connection->inTransaction())throw new LogicException('Capability lifecycle store requires its own transaction boundary.');
        $this->connection->exec('BEGIN IMMEDIATE');try{$v=$operation();$this->connection->exec('COMMIT');return$v;}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->exec('ROLLBACK');throw$e;}
    }
    private static function checksum():string{return hash('sha256',self::TABLE_SQL);}
    private static function configure(PDO $connection):void{$connection->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);$connection->exec('PRAGMA busy_timeout=5000');}
}
