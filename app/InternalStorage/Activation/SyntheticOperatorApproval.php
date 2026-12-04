<?php

require_once __DIR__ . '/AuthenticatedControlDocument.php';
require_once dirname(__DIR__) . '/Authority/AuthorityRecord.php';
require_once dirname(__DIR__) . '/Authority/AuthorityFileReader.php';
require_once dirname(__DIR__) . '/Publication/ExclusiveFilePublisher.php';

/** Synthetic exact-operation approval; possession of other signing keys is insufficient. */
final class SyntheticOperatorApproval
{
    public const FORMAT_VERSION=1;
    private const FIELDS=['algorithm','authorityId','databaseId','deploymentId','expiresAt','formatVersion',
        'installationId','issuedAt','maintenanceEvidenceFingerprint','migrationId','operationId',
        'previousAuthorityId','registrySequence','registryStorageGeneration','scope','signature'];

    public static function publish(string $path,array $values,string $key):array
    {return (new ExclusiveFilePublisher())->publish($path,self::signedJson($values,$key));}

    public static function signedJson(array $values,string $key):string
    {
        if(strlen($key)<32)throw new InternalStorageException('operator_approval_key_invalid');
        $values['formatVersion']=self::FORMAT_VERSION;$values['algorithm']=AuthorityRecord::ALGORITHM;
        $values['scope']='synthetic_sqlite_activation';
        $values['signature']=hash_hmac('sha256',AuthorityRecord::canonicalJson($values),$key);
        $json=json_encode($values,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
        self::parse($json,$key);return $json;
    }

    public static function validateFile(string $path,string $key):array
    {return self::parse((new AuthorityFileReader())->read($path),$key);}

    private static function parse(string $json,string $key):array
    {
        if(strlen($key)<32)throw new InternalStorageException('operator_approval_key_invalid');
        $v=AuthenticatedControlDocument::decode($json,'operator_approval_malformed','operator_approval_ambiguous');
        $keys=array_keys($v);sort($keys);$expected=self::FIELDS;sort($expected);
        if($keys!==$expected||$v['formatVersion']!==self::FORMAT_VERSION||$v['algorithm']!==AuthorityRecord::ALGORITHM
            ||$v['scope']!=='synthetic_sqlite_activation'||!self::id($v['deploymentId']??null,64)
            ||!self::id($v['databaseId']??null,64)||!self::id($v['installationId']??null,64)
            ||!self::id($v['operationId']??null,32)||!self::id($v['authorityId']??null,32)
            ||($v['migrationId']!==null&&!self::id($v['migrationId'],32))
            ||($v['previousAuthorityId']!==null&&!self::id($v['previousAuthorityId'],32))
            ||!self::id($v['maintenanceEvidenceFingerprint']??null,64)
            ||!is_int($v['registrySequence']??null)||$v['registrySequence']<0
            ||!is_int($v['registryStorageGeneration']??null)||$v['registryStorageGeneration']<0
            ||!self::timestamp($v['issuedAt']??null)||!self::timestamp($v['expiresAt']??null)
            ||!self::id($v['signature']??null,64))throw new InternalStorageException('operator_approval_invalid');
        $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
        if(new DateTimeImmutable($v['issuedAt'])>$now||new DateTimeImmutable($v['expiresAt'])<=$now)throw new InternalStorageException('operator_approval_expired');
        $signature=$v['signature'];unset($v['signature']);
        if(!hash_equals(hash_hmac('sha256',AuthorityRecord::canonicalJson($v),$key),$signature))throw new InternalStorageException('operator_approval_authentication_failed');
        $v['signature']=$signature;$v['fingerprint']=hash('sha256',$json);return $v;
    }
    private static function id(mixed $v,int $length):bool{return is_string($v)&&preg_match('/^[a-f0-9]{'.$length.'}$/D',$v)===1;}
    private static function timestamp(mixed $v):bool{try{return is_string($v)&&(new DateTimeImmutable($v))->format(DATE_ATOM)===$v;}catch(Throwable){return false;}}
}
