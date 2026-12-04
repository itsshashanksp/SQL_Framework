<?php

require_once dirname(__DIR__) . '/InternalStorageException.php';
require_once dirname(__DIR__) . '/Authority/AuthorityRecord.php';
require_once __DIR__ . '/ActivationJournalAppendRequest.php';
require_once __DIR__ . '/AuthenticatedControlDocument.php';

final class ActivationJournalEntry
{
    public const FORMAT_VERSION = 1;
    private const FIELDS=['algorithm','authorityId','databaseId','deploymentId','entryAuthentication',
        'expectedGeneration','expectedPredecessorAuthorityId','formatVersion','installationId','migrationId',
        'operationId','previousEntryDigest','resultingGeneration','step','stepNumber','timestamp'];

    private function __construct(private readonly array $values,private readonly string $json) {}

    public static function signedJson(array $values,string $key): string
    {
        if(strlen($key)<32)throw new InternalStorageException('activation_journal_key_invalid');
        $values['formatVersion']=self::FORMAT_VERSION;$values['algorithm']=AuthorityRecord::ALGORITHM;
        $values['entryAuthentication']=hash_hmac('sha256',AuthorityRecord::canonicalJson($values),$key);
        $json=json_encode($values,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
        self::parse($json,$key);return $json;
    }

    public static function parse(string $json,string $key): self
    {
        if(strlen($key)<32)throw new InternalStorageException('activation_journal_key_invalid');
        $v=AuthenticatedControlDocument::decode($json,'activation_journal_entry_malformed','activation_journal_entry_ambiguous');
        $keys=array_keys(is_array($v)?$v:[]);sort($keys);$expected=self::FIELDS;sort($expected);
        if(!is_array($v)||array_is_list($v)||$keys!==$expected||$v['formatVersion']!==self::FORMAT_VERSION
            ||$v['algorithm']!==AuthorityRecord::ALGORITHM||!self::id($v['deploymentId']??null,64)
            ||!self::id($v['operationId']??null,32)||!self::id($v['databaseId']??null,64)
            ||!self::id($v['installationId']??null,64)||($v['migrationId']!==null&&!self::id($v['migrationId'],32))
            ||!self::id($v['authorityId']??null,32)||($v['expectedPredecessorAuthorityId']!==null&&!self::id($v['expectedPredecessorAuthorityId'],32))
            ||!is_int($v['expectedGeneration']??null)||$v['expectedGeneration']<0
            ||!is_int($v['resultingGeneration']??null)||$v['resultingGeneration']<$v['expectedGeneration']
            ||!is_int($v['stepNumber']??null)||$v['stepNumber']<1||$v['stepNumber']>count(ActivationJournalAppendRequest::STEPS)
            ||!is_string($v['step']??null)||ActivationJournalAppendRequest::STEPS[$v['stepNumber']-1]!==$v['step']
            ||($v['previousEntryDigest']!==null&&!self::id($v['previousEntryDigest'],64))
            ||($v['stepNumber']===1)!==($v['previousEntryDigest']===null)
            ||!self::timestamp($v['timestamp']??null)||!self::id($v['entryAuthentication']??null,64)) {
            throw new InternalStorageException('activation_journal_entry_invalid');
        }
        $signature=$v['entryAuthentication'];unset($v['entryAuthentication']);
        if(!hash_equals(hash_hmac('sha256',AuthorityRecord::canonicalJson($v),$key),$signature)) {
            throw new InternalStorageException('activation_journal_authentication_failed');
        }
        $v['entryAuthentication']=$signature;return new self($v,$json);
    }

    public function value(string $name): mixed { return $this->values[$name]??null; }
    public function step(): string { return $this->values['step']; }
    public function stepNumber(): int { return $this->values['stepNumber']; }
    public function operationId(): string { return $this->values['operationId']; }
    public function digest(): string { return hash('sha256',$this->json); }

    private static function id(mixed $v,int $length): bool
    {return is_string($v)&&preg_match('/^[a-f0-9]{'.$length.'}$/D',$v)===1;}
    private static function timestamp(mixed $v): bool
    {try{return is_string($v)&&(new DateTimeImmutable($v))->format(DATE_ATOM)===$v;}catch(Throwable){return false;}}
}
