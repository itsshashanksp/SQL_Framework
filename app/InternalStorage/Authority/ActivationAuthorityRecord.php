<?php

require_once __DIR__ . '/AuthorityRecord.php';
require_once dirname(__DIR__) . '/Activation/AuthenticatedControlDocument.php';

/** Version 2 authority record; format 1 remains unchanged and separately parsed. */
final class ActivationAuthorityRecord
{
    public const FORMAT_VERSION=2;
    private const FIELDS=['activationOperationId','activatedAt','algorithm','authorityId','authorityKeyVersion',
        'databaseId','deploymentId','expectedPredecessorAuthorityId','formatVersion','installationId',
        'minimumStorageGeneration','registrySequence','registryStorageGeneration','schemaVersion','signature','state'];
    private function __construct(private readonly array $values,private readonly string $json){}

    public static function signedJson(array $values,string $key): string
    {
        if(strlen($key)<32)throw new InternalStorageException('activation_authority_key_invalid');
        $values['formatVersion']=self::FORMAT_VERSION;$values['algorithm']=AuthorityRecord::ALGORITHM;
        $values['signature']=hash_hmac('sha256',AuthorityRecord::canonicalJson($values),$key);
        $json=json_encode($values,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
        self::parse($json,$key);return $json;
    }

    public static function parse(string $json,string $key): self
    {
        if(strlen($key)<32)throw new InternalStorageException('activation_authority_key_invalid');
        $v=AuthenticatedControlDocument::decode($json,'activation_authority_malformed','activation_authority_ambiguous');
        $keys=array_keys(is_array($v)?$v:[]);sort($keys);$expected=self::FIELDS;sort($expected);
        if(!is_array($v)||array_is_list($v)||$keys!==$expected||$v['formatVersion']!==self::FORMAT_VERSION
            ||$v['algorithm']!==AuthorityRecord::ALGORITHM||$v['state']!=='active'
            ||!self::id($v['deploymentId']??null,64)||!self::id($v['activationOperationId']??null,32)
            ||!self::id($v['authorityId']??null,32)||!self::id($v['databaseId']??null,64)
            ||!self::id($v['installationId']??null,64)||($v['expectedPredecessorAuthorityId']!==null&&!self::id($v['expectedPredecessorAuthorityId'],32))
            ||!is_string($v['authorityKeyVersion']??null)||preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$v['authorityKeyVersion'])!==1
            ||!is_int($v['schemaVersion']??null)||$v['schemaVersion']<1
            ||!is_int($v['minimumStorageGeneration']??null)||$v['minimumStorageGeneration']<1
            ||!is_int($v['registrySequence']??null)||$v['registrySequence']<1
            ||!is_int($v['registryStorageGeneration']??null)||$v['registryStorageGeneration']<1
            ||$v['registryStorageGeneration']!==$v['minimumStorageGeneration']
            ||!self::timestamp($v['activatedAt']??null)||!self::id($v['signature']??null,64)) {
            throw new InternalStorageException('activation_authority_invalid');
        }
        $signature=$v['signature'];unset($v['signature']);
        if(!hash_equals(hash_hmac('sha256',AuthorityRecord::canonicalJson($v),$key),$signature))throw new InternalStorageException('activation_authority_authentication_failed');
        $v['signature']=$signature;return new self($v,$json);
    }

    public function value(string $name): mixed{return $this->values[$name]??null;}
    public function authorityId(): string{return $this->values['authorityId'];}
    public function databaseId(): string{return $this->values['databaseId'];}
    public function installationId(): string{return $this->values['installationId'];}
    public function deploymentId(): string{return $this->values['deploymentId'];}
    public function operationId(): string{return $this->values['activationOperationId'];}
    public function generation(): int{return $this->values['minimumStorageGeneration'];}
    public function registrySequence(): int{return $this->values['registrySequence'];}
    public function digest(): string{return hash('sha256',$this->json);}
    private static function id(mixed $v,int $length):bool{return is_string($v)&&preg_match('/^[a-f0-9]{'.$length.'}$/D',$v)===1;}
    private static function timestamp(mixed $v):bool{try{return is_string($v)&&(new DateTimeImmutable($v))->format(DATE_ATOM)===$v;}catch(Throwable){return false;}}
}
