<?php

require_once dirname(__DIR__) . '/InternalStorageException.php';
require_once dirname(__DIR__) . '/Authority/AuthorityRecord.php';
require_once __DIR__ . '/AuthenticatedControlDocument.php';

/** Authenticated immutable deployment-generation record. */
final class ExternalGenerationRecord
{
    public const FORMAT_VERSION = 1;
    private const FIELDS = ['algorithm','authorityId','databaseId','deploymentId','formatVersion',
        'operationId','previousRecordDigest','sequence','signature','storageGeneration','updatedAt'];

    private function __construct(private readonly array $values, private readonly string $json) {}

    public static function signedJson(array $values, string $key): string
    {
        if (strlen($key) < 32) throw new InternalStorageException('external_generation_key_invalid');
        $values['formatVersion'] = self::FORMAT_VERSION;
        $values['algorithm'] = AuthorityRecord::ALGORITHM;
        $values['signature'] = hash_hmac('sha256', AuthorityRecord::canonicalJson($values), $key);
        $json = json_encode($values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
        self::parse($json, $key);
        return $json;
    }

    public static function parse(string $json, string $key): self
    {
        if (strlen($key) < 32) throw new InternalStorageException('external_generation_key_invalid');
        $values=AuthenticatedControlDocument::decode($json,'external_generation_record_malformed','external_generation_record_ambiguous');
        $keys=array_keys(is_array($values)?$values:[]); sort($keys); $expected=self::FIELDS; sort($expected);
        if (!is_array($values) || array_is_list($values) || $keys!==$expected
            || $values['formatVersion']!==self::FORMAT_VERSION || $values['algorithm']!==AuthorityRecord::ALGORITHM
            || !self::id($values['deploymentId']??null,64) || !is_int($values['sequence']??null) || $values['sequence']<0
            || !is_int($values['storageGeneration']??null) || $values['storageGeneration']<0
            || ($values['databaseId']!==null && !self::id($values['databaseId'],64))
            || ($values['authorityId']!==null && !self::id($values['authorityId'],32))
            || ($values['operationId']!==null && !self::id($values['operationId'],32))
            || ($values['previousRecordDigest']!==null && !self::id($values['previousRecordDigest'],64))
            || !self::id($values['signature']??null,64) || !self::timestamp($values['updatedAt']??null)) {
            throw new InternalStorageException('external_generation_record_invalid');
        }
        if (($values['sequence']===0) !== ($values['previousRecordDigest']===null)
            || ($values['sequence']===0 && ($values['storageGeneration']!==0 || $values['databaseId']!==null
                || $values['authorityId']!==null || $values['operationId']!==null))
            || ($values['sequence']>0 && ($values['storageGeneration']<1 || $values['databaseId']===null
                || $values['authorityId']===null || $values['operationId']===null))) {
            throw new InternalStorageException('external_generation_record_invalid');
        }
        $signature=$values['signature']; unset($values['signature']);
        if (!hash_equals(hash_hmac('sha256',AuthorityRecord::canonicalJson($values),$key),$signature)) {
            throw new InternalStorageException('external_generation_authentication_failed');
        }
        $values['signature']=$signature;
        return new self($values,$json);
    }

    public function deploymentId(): string { return $this->values['deploymentId']; }
    public function sequence(): int { return $this->values['sequence']; }
    public function storageGeneration(): int { return $this->values['storageGeneration']; }
    public function databaseId(): ?string { return $this->values['databaseId']; }
    public function authorityId(): ?string { return $this->values['authorityId']; }
    public function operationId(): ?string { return $this->values['operationId']; }
    public function previousRecordDigest(): ?string { return $this->values['previousRecordDigest']; }
    public function digest(): string { return hash('sha256',$this->json); }

    private static function id(mixed $value,int $length): bool
    { return is_string($value)&&preg_match('/^[a-f0-9]{'.$length.'}$/D',$value)===1; }
    private static function timestamp(mixed $value): bool
    { try{return is_string($value)&&(new DateTimeImmutable($value))->format(DATE_ATOM)===$value;}catch(Throwable){return false;} }
}
