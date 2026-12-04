<?php

require_once __DIR__ . '/../Authority/AuthorityRecord.php';
require_once __DIR__ . '/../InternalStorageException.php';

/** Authenticated writer-drain evidence contract; tests issue synthetic records. */
final class StandaloneWriterDrainEvidence
{
    public const FORMAT_VERSION=1;
    public const WORKER_CLASSES=['api','admin','sqlParser','cli','scheduler','backup','background'];
    private function __construct(private readonly array $values,public readonly string $classification){}

    public static function signedJson(array $values,string $key):string
    {
        if(strlen($key)<32)throw new InternalStorageException('writer_drain_key_invalid');
        $values['formatVersion']=self::FORMAT_VERSION;$values['algorithm']=AuthorityRecord::ALGORITHM;
        $values['signature']=hash_hmac('sha256',AuthorityRecord::canonicalJson($values),$key);
        return json_encode($values,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
    }
    public static function validate(string $json,string $key,array $expected,bool $requireProduction=true,?DateTimeImmutable $at=null):self
    {
        if(strlen($key)<32)throw new InternalStorageException('writer_drain_key_invalid');
        try{$v=json_decode($json,true,32,JSON_THROW_ON_ERROR);}catch(Throwable $e){throw new InternalStorageException('writer_drain_evidence_invalid',$e);}
        $fields=['algorithm','classification','databaseId','deploymentId','drainStatus','expiresAt','formatVersion','hostId','installationId','issuedAt','issuerId','maintenanceGeneration','maintenanceRequestId','signature','workers'];
        $keys=array_keys(is_array($v)?$v:[]);sort($keys);sort($fields);
        if(!is_array($v)||array_is_list($v)||$keys!==$fields||$v['formatVersion']!==self::FORMAT_VERSION||$v['algorithm']!==AuthorityRecord::ALGORITHM
            ||!in_array($v['classification'],['synthetic','production'],true)||$v['drainStatus']!=='drained'
            ||!self::id($v['deploymentId'],64)||!self::id($v['installationId'],64)||!self::id($v['databaseId'],64)
            ||!self::id($v['hostId'],64)||!self::id($v['issuerId'],64)||!self::id($v['maintenanceRequestId'],32)
            ||!is_int($v['maintenanceGeneration'])||$v['maintenanceGeneration']<1||!self::time($v['issuedAt'])||!self::time($v['expiresAt'])
            ||!self::id($v['signature'],64)||!is_array($v['workers'])||array_is_list($v['workers']))throw new InternalStorageException('writer_drain_evidence_invalid');
        $workerKeys=array_keys($v['workers']);sort($workerKeys);$required=self::WORKER_CLASSES;sort($required);
        if($workerKeys!==$required)throw new InternalStorageException('writer_drain_worker_set_unknown');
        foreach($v['workers']as$worker)if(!is_array($worker)||array_keys($worker)!==['active','observedAt','proof']||$worker['active']!==0||!self::time($worker['observedAt'])||!self::id($worker['proof'],64))throw new InternalStorageException('writer_drain_active_or_unknown');
        $now=$at??new DateTimeImmutable('now',new DateTimeZone('UTC'));
        if(new DateTimeImmutable($v['issuedAt'])>$now||new DateTimeImmutable($v['expiresAt'])<=$now)throw new InternalStorageException('writer_drain_evidence_expired');
        foreach(['deploymentId','installationId','databaseId','maintenanceRequestId','hostId','issuerId']as$field)if(!isset($expected[$field])||!hash_equals((string)$expected[$field],$v[$field]))throw new InternalStorageException('writer_drain_evidence_binding_mismatch');
        if(($expected['maintenanceGeneration']??null)!==$v['maintenanceGeneration'])throw new InternalStorageException('writer_drain_generation_mismatch');
        $signature=$v['signature'];unset($v['signature']);if(!hash_equals(hash_hmac('sha256',AuthorityRecord::canonicalJson($v),$key),$signature))throw new InternalStorageException('writer_drain_evidence_authentication_failed');
        if($requireProduction&&$v['classification']!=='production')throw new InternalStorageException('writer_drain_evidence_synthetic');
        return new self($v,$v['classification']);
    }
    public function fingerprint():string{return hash('sha256',AuthorityRecord::canonicalJson($this->values));}
    private static function id(mixed $v,int$n):bool{return is_string($v)&&preg_match('/^[a-f0-9]{'.$n.'}$/D',$v)===1;}
    private static function time(mixed$v):bool{try{return is_string($v)&&(new DateTimeImmutable($v))->format(DATE_ATOM)===$v;}catch(Throwable){return false;}}
}
