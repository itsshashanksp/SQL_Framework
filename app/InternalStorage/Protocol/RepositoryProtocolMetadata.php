<?php

require_once __DIR__ . '/../SqliteStorageMetadata.php';
require_once __DIR__ . '/../InternalSchema.php';
require_once __DIR__ . '/SyntheticAuthority.php';

/**
 * Inactive, separately versioned metadata candidate for repository-backed
 * protocol tests. It adds no domain state and owns no generation counter.
 */
final class RepositoryProtocolMetadata
{
    public const VERSION = 1;
    public const RETENTION_SECONDS = 2592000;

    private const SQL = <<<'SQL'
CREATE TABLE repository_protocol_migrations (
 version INTEGER PRIMARY KEY, checksum TEXT NOT NULL, applied_at TEXT NOT NULL
);
CREATE TABLE repository_protocol_authority (
 singleton_id INTEGER PRIMARY KEY CHECK (singleton_id=1), protocol_schema_version INTEGER NOT NULL,
 deployment_id TEXT NOT NULL, database_id TEXT NOT NULL, installation_id TEXT NOT NULL,
 owner_id TEXT NOT NULL, authority_epoch INTEGER NOT NULL, fencing_token_digest TEXT NOT NULL,
 external_generation INTEGER NOT NULL, lease_valid INTEGER NOT NULL, trust_available INTEGER NOT NULL,
 conflicting_owner INTEGER NOT NULL, updated_at TEXT NOT NULL
);
CREATE TABLE repository_protocol_revisions (
 resource_key TEXT PRIMARY KEY, revision INTEGER NOT NULL CHECK (revision>=0)
);
CREATE TABLE repository_protocol_idempotency (
 node_id TEXT NOT NULL, operation TEXT NOT NULL, idempotency_key TEXT NOT NULL,
 request_digest TEXT NOT NULL, result_json TEXT NOT NULL, authority_epoch INTEGER NOT NULL,
 storage_generation INTEGER NOT NULL, resource_revision INTEGER NOT NULL,
 committed_at TEXT NOT NULL, expires_at TEXT NOT NULL,
 PRIMARY KEY(node_id,operation,idempotency_key)
);
CREATE TABLE repository_protocol_audit (
 sequence INTEGER PRIMARY KEY AUTOINCREMENT, request_id TEXT NOT NULL, operation TEXT NOT NULL,
 node_id TEXT NOT NULL, deployment_id TEXT NOT NULL, authority_epoch INTEGER NOT NULL,
 storage_generation INTEGER NOT NULL, result_classification TEXT NOT NULL,
 correlation_id TEXT NOT NULL, recorded_at TEXT NOT NULL
);
SQL;

    public function __construct(private readonly PDO $connection) {}

    public static function install(PDO $connection, string $deploymentId, string $ownerId,
        int $epoch, string $token, int $externalGeneration): self
    {
        $metadata = SqliteStorageMetadata::load($connection);
        $metadata->requireOperational();
        if ($metadata->schemaVersion !== InternalSchema::latestVersion() || $metadata->installationId === null) {
            throw new DistributedProtocolException('repository_schema_incompatible', false, false);
        }
        foreach ([$deploymentId, $ownerId, $token] as $id) {
            if (preg_match('/^[a-f0-9]{64}$/D', $id) !== 1) {
                throw new DistributedProtocolException('authority_identifier_invalid', false, false);
            }
        }
        if ($epoch < 0 || $externalGeneration < 0 || $metadata->generation < $externalGeneration) {
            throw new DistributedProtocolException('external_generation_rollback', false, false);
        }
        $connection->exec('BEGIN IMMEDIATE');
        try {
            foreach (array_filter(array_map('trim', explode(';', self::SQL))) as $statement) {
                $connection->exec($statement);
            }
            $now = gmdate(DATE_ATOM);
            $insert = $connection->prepare('INSERT INTO repository_protocol_migrations VALUES (:version,:checksum,:at)');
            $insert->execute(['version'=>self::VERSION, 'checksum'=>hash('sha256', self::SQL), 'at'=>$now]);
            $authority = $connection->prepare('INSERT INTO repository_protocol_authority VALUES (1,:version,:deployment,:database,:installation,:owner,:epoch,:token,:generation,1,1,0,:at)');
            $authority->execute(['version'=>self::VERSION, 'deployment'=>$deploymentId, 'database'=>$metadata->databaseId,
                'installation'=>$metadata->installationId, 'owner'=>$ownerId, 'epoch'=>$epoch,
                'token'=>hash('sha256', $token), 'generation'=>$externalGeneration, 'at'=>$now]);
            $connection->exec('COMMIT');
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) $connection->exec('ROLLBACK');
            throw $exception;
        }
        $store = new self($connection);
        $store->verify();
        return $store;
    }

    public function verify(): void
    {
        $row = $this->connection->query('SELECT version,checksum FROM repository_protocol_migrations')->fetch();
        if (!is_array($row) || (int)$row['version'] !== self::VERSION
            || !hash_equals(hash('sha256', self::SQL), (string)$row['checksum'])) {
            throw new DistributedProtocolException('repository_protocol_schema_invalid', false, false);
        }
        foreach (['repository_protocol_authority','repository_protocol_revisions','repository_protocol_idempotency','repository_protocol_audit'] as $table) {
            $s=$this->connection->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=:name");
            $s->execute(['name'=>$table]);
            if ($s->fetchColumn() === false) throw new DistributedProtocolException('repository_protocol_schema_invalid', false, false);
        }
    }

    public function validateAuthority(DistributedStorageRequest $request): void
    {
        $metadata = SqliteStorageMetadata::load($this->connection);
        $metadata->requireOperational();
        $row=$this->connection->query('SELECT * FROM repository_protocol_authority WHERE singleton_id=1')->fetch();
        if (!is_array($row)) throw new DistributedProtocolException('authority_missing', false, false);
        if (!(bool)$row['trust_available']) throw new DistributedProtocolException('external_trust_unavailable', true, false);
        if ((bool)$row['conflicting_owner']) throw new DistributedProtocolException('conflicting_storage_owners', false, false);
        if (!(bool)$row['lease_valid']) throw new DistributedProtocolException('storage_owner_lease_expired', false, false);
        if (!hash_equals((string)$row['deployment_id'],$request->deploymentId)) throw new DistributedProtocolException('deployment_identity_mismatch',false,false);
        if (!hash_equals((string)$row['database_id'],$metadata->databaseId)) throw new DistributedProtocolException('database_identity_mismatch',false,false);
        if ($metadata->installationId===null || !hash_equals((string)$row['installation_id'],$metadata->installationId)) throw new DistributedProtocolException('installation_identity_mismatch',false,false);
        if (!hash_equals((string)$row['owner_id'],$request->storageOwnerId)) throw new DistributedProtocolException('storage_owner_identity_mismatch',false,false);
        if ((int)$row['authority_epoch']!==$request->authorityEpoch) throw new DistributedProtocolException('authority_epoch_stale',false,false);
        if (!hash_equals((string)$row['fencing_token_digest'],hash('sha256',$request->fencingToken))) throw new DistributedProtocolException('fencing_token_stale',false,false);
        if ($metadata->generation < (int)$row['external_generation']) throw new DistributedProtocolException('external_generation_rollback',false,false);
    }

    public function revision(string $key): int
    {
        $s=$this->connection->prepare('SELECT revision FROM repository_protocol_revisions WHERE resource_key=:key');
        $s->execute(['key'=>$key]);
        $value=$s->fetchColumn();return $value===false?0:(int)$value;
    }

    /** @param list<string> $keys */
    public function advance(array $keys): void
    {
        $s=$this->connection->prepare('INSERT INTO repository_protocol_revisions(resource_key,revision) VALUES(:key,1) ON CONFLICT(resource_key) DO UPDATE SET revision=revision+1');
        foreach (array_values(array_unique($keys)) as $key) $s->execute(['key'=>$key]);
    }

    public function idempotency(string $node,string $operation,string $key): ?array
    {
        $s=$this->connection->prepare('SELECT * FROM repository_protocol_idempotency WHERE node_id=:node AND operation=:operation AND idempotency_key=:key');
        $s->execute(['node'=>$node,'operation'=>$operation,'key'=>$key]);
        $row=$s->fetch(); return is_array($row)?$row:null;
    }

    public function remember(DistributedStorageRequest $request,string $operation,array $result,int $generation,int $revision): void
    {
        $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
        $s=$this->connection->prepare('INSERT INTO repository_protocol_idempotency VALUES(:node,:operation,:key,:digest,:result,:epoch,:generation,:revision,:committed,:expires)');
        $s->execute(['node'=>$request->nodeId,'operation'=>$operation,'key'=>$request->idempotencyKey,
            'digest'=>$request->digest(),'result'=>json_encode($result,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
            'epoch'=>$request->authorityEpoch,'generation'=>$generation,'revision'=>$revision,
            'committed'=>$now->format(DATE_ATOM),'expires'=>$now->modify('+'.self::RETENTION_SECONDS.' seconds')->format(DATE_ATOM)]);
    }

    public function updateDeliveryStatus(string $node,string $operation,string $key,string $status):array
    {
        if(!in_array($status,['available','unrecoverable'],true))throw new InvalidArgumentException('Invalid secret delivery status.');
        $row=$this->idempotency($node,$operation,$key);if($row===null)throw new DistributedProtocolException('idempotency_result_missing',false,false);
        $result=json_decode((string)$row['result_json'],true,32,JSON_THROW_ON_ERROR);
        if(!isset($result['deliveryId'])||($result['deliveryStatus']??null)!=='pending')return $result;
        $result['deliveryStatus']=$status;$s=$this->connection->prepare('UPDATE repository_protocol_idempotency SET result_json=:result WHERE node_id=:node AND operation=:operation AND idempotency_key=:key');
        $s->execute(['result'=>json_encode($result,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),'node'=>$node,'operation'=>$operation,'key'=>$key]);return $result;
    }

    public function audit(DistributedStorageRequest $request,string $classification,int $generation): void
    {
        $s=$this->connection->prepare('INSERT INTO repository_protocol_audit(request_id,operation,node_id,deployment_id,authority_epoch,storage_generation,result_classification,correlation_id,recorded_at) VALUES(:request,:operation,:node,:deployment,:epoch,:generation,:classification,:correlation,:at)');
        $s->execute(['request'=>$request->requestId,'operation'=>$request->domain.'.'.$request->operation,
            'node'=>$request->nodeId,'deployment'=>$request->deploymentId,'epoch'=>$request->authorityEpoch,
            'generation'=>$generation,'classification'=>$classification,'correlation'=>$request->correlationId,'at'=>gmdate(DATE_ATOM)]);
    }
}
