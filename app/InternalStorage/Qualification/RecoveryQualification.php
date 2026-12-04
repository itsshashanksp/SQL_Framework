<?php

require_once __DIR__ . '/QualificationResult.php';
require_once dirname(__DIR__) . '/Authority/ActivationAuthorityRecord.php';
require_once dirname(__DIR__) . '/Authority/AuthorityFileReader.php';
require_once dirname(__DIR__) . '/Authority/AuthorityRecord.php';
require_once dirname(__DIR__) . '/Activation/AuthenticatedControlDocument.php';
require_once dirname(__DIR__) . '/Activation/ExternalGenerationRecord.php';

final class RecoveryCandidate
{
    public function __construct(public readonly string $backupId,public readonly string $deploymentId,public readonly string $databaseId,
        public readonly string $installationId,public readonly string $backupAuthorityId,public readonly int $storageGeneration,
        public readonly string $activationOperationId,public readonly string $journalHeadDigest)
    {
        if(!self::id($backupId,32)||!self::id($deploymentId,64)||!self::id($databaseId,64)||!self::id($installationId,64)
            ||!self::id($backupAuthorityId,32)||$storageGeneration<1||!self::id($activationOperationId,32)||!self::id($journalHeadDigest,64))
            throw new InternalStorageException('recovery_candidate_invalid');
    }
    public static function fromFormat6Manifest(array $m):self
    {try{return new self($m['backupId'],$m['identities']['deploymentId'],$m['identities']['databaseId'],$m['identities']['installationId'],
        $m['identities']['authorityId'],$m['sqlite']['storageGeneration'],$m['identities']['activationOperationId'],$m['activationJournal']['headDigest']);}
        catch(Throwable $e){throw new InternalStorageException('recovery_candidate_invalid',$e);}}
    private static function id(mixed $v,int $n):bool{return is_string($v)&&preg_match('/^[a-f0-9]{'.$n.'}$/D',$v)===1;}
}

final class RecoveryAuthorization
{
    private const FIELDS=['algorithm','approvalId','backupId','candidateAuthorityId','candidateDatabaseId','candidateInstallationId',
        'candidateJournalHeadDigest','candidateStorageGeneration','deploymentId','expectedAuthorityId','expectedRegistrySequence',
        'expectedRegistryStorageGeneration','expiresAt','formatVersion','issuedAt','newAuthorityId','recoveryId','recoveryJournalId','signature'];
    private function __construct(private readonly array $values){}
    public static function signedJson(array $values,string $key):string
    {if(strlen($key)<32)throw new InternalStorageException('recovery_approval_key_invalid');$values['formatVersion']=1;$values['algorithm']=AuthorityRecord::ALGORITHM;
        $values['signature']=hash_hmac('sha256',AuthorityRecord::canonicalJson($values),$key);$json=json_encode($values,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
        self::parse($json,$key);return $json;}
    public static function read(string $path,string $key):self{return self::parse((new AuthorityFileReader())->read($path),$key);}
    private static function parse(string $json,string $key):self
    {
        if(strlen($key)<32)throw new InternalStorageException('recovery_approval_key_invalid');
        $v=AuthenticatedControlDocument::decode($json,'recovery_approval_invalid','recovery_approval_ambiguous');$keys=array_keys(is_array($v)?$v:[]);sort($keys);$expected=self::FIELDS;sort($expected);
        if(!is_array($v)||array_is_list($v)||$keys!==$expected||$v['formatVersion']!==1||$v['algorithm']!==AuthorityRecord::ALGORITHM
            ||!self::id($v['approvalId']??null,32)||!self::id($v['recoveryId']??null,32)||!self::id($v['recoveryJournalId']??null,32)
            ||!self::id($v['backupId']??null,32)||!self::id($v['deploymentId']??null,64)||!self::id($v['candidateDatabaseId']??null,64)
            ||!self::id($v['candidateInstallationId']??null,64)||!self::id($v['candidateAuthorityId']??null,32)
            ||!self::id($v['candidateJournalHeadDigest']??null,64)||!is_int($v['candidateStorageGeneration']??null)||$v['candidateStorageGeneration']<1
            ||!self::id($v['expectedAuthorityId']??null,32)||!self::id($v['newAuthorityId']??null,32)
            ||$v['expectedAuthorityId']===$v['newAuthorityId']||!is_int($v['expectedRegistrySequence']??null)||$v['expectedRegistrySequence']<1
            ||!is_int($v['expectedRegistryStorageGeneration']??null)||$v['expectedRegistryStorageGeneration']<1
            ||!self::time($v['issuedAt']??null)||!self::time($v['expiresAt']??null)||!self::id($v['signature']??null,64))throw new InternalStorageException('recovery_approval_invalid');
        $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));if(new DateTimeImmutable($v['issuedAt'])>$now||new DateTimeImmutable($v['expiresAt'])<=$now)throw new InternalStorageException('recovery_approval_expired');
        $signature=$v['signature'];unset($v['signature']);if(!hash_equals(hash_hmac('sha256',AuthorityRecord::canonicalJson($v),$key),$signature))throw new InternalStorageException('recovery_approval_authentication_failed');
        $v['signature']=$signature;return new self($v);
    }
    public function value(string $field):mixed{return $this->values[$field]??null;}
    private static function id(mixed $v,int $n):bool{return is_string($v)&&preg_match('/^[a-f0-9]{'.$n.'}$/D',$v)===1;}
    private static function time(mixed $v):bool{try{return is_string($v)&&(new DateTimeImmutable($v))->format(DATE_ATOM)===$v;}catch(Throwable){return false;}}
}

/** Read-only recovery journal view. Mutation belongs to a later approved coordinator. */
interface RecoveryJournalReader
{
    public function committedIntent(string $recoveryId,string $recoveryJournalId):bool;
    /** @return list<string> */ public function conflictingRecoveryIds(string $deploymentId,string $databaseId,string $recoveryId):array;
}

final class RecoveryQualificationRequest
{
    public function __construct(public readonly RecoveryCandidate $candidate,public readonly string $approvalPath,private readonly string $approvalKey,
        public readonly ?ActivationAuthorityRecord $currentAuthority,public readonly ?ExternalGenerationRecord $currentRegistry,
        public readonly ?RecoveryJournalReader $recoveryJournal)
    {if(strlen($approvalKey)<32)throw new InternalStorageException('recovery_approval_key_invalid');}
    public function approvalKey():string{return $this->approvalKey;}
}

/** Planning only: no restore promotion, publication, registry advance, or journal append. */
final class RecoveryQualificationPlanner
{
    public function qualify(RecoveryQualificationRequest $request):QualificationResult
    {
        $c=$request->candidate;$checks=[];
        try{$approval=RecoveryAuthorization::read($request->approvalPath,$request->approvalKey());}
        catch(Throwable){return new QualificationResult([new QualificationCheck('recovery.approval',QualificationCheck::BLOCKED,'recovery_approval_invalid')]);}
        $authority=$request->currentAuthority;$registry=$request->currentRegistry;
        if($authority===null)$checks[]=new QualificationCheck('recovery.authority',QualificationCheck::BLOCKED,'current_authority_missing');
        else{$authorityOk=hash_equals($c->deploymentId,$authority->deploymentId())&&hash_equals((string)$approval->value('expectedAuthorityId'),$authority->authorityId())
                &&hash_equals($c->databaseId,$authority->databaseId())&&hash_equals($c->installationId,$authority->installationId());
            $checks[]=new QualificationCheck('recovery.authority',$authorityOk?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,$authorityOk?'current_authority_verified':'current_authority_conflict');}
        if($registry===null)$checks[]=new QualificationCheck('recovery.registry',QualificationCheck::BLOCKED,'current_registry_missing');
        else{
            $exact=hash_equals($c->deploymentId,$registry->deploymentId())&&$registry->sequence()===$approval->value('expectedRegistrySequence')
                &&$registry->storageGeneration()===$approval->value('expectedRegistryStorageGeneration')
                &&hash_equals((string)$approval->value('expectedAuthorityId'),(string)$registry->authorityId())
                &&hash_equals($c->databaseId,(string)$registry->databaseId());
            $checks[]=new QualificationCheck('recovery.registry',$exact?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,$exact?'registry_precondition_verified':'registry_precondition_conflict');
            $stale=$c->storageGeneration<$registry->storageGeneration();$checks[]=new QualificationCheck('recovery.candidate_generation',$stale?QualificationCheck::BLOCKED:QualificationCheck::VERIFIED,$stale?'candidate_generation_stale':'candidate_generation_acceptable');
        }
        $binding=['backupId'=>$c->backupId,'deploymentId'=>$c->deploymentId,'candidateDatabaseId'=>$c->databaseId,
            'candidateInstallationId'=>$c->installationId,'candidateAuthorityId'=>$c->backupAuthorityId,'candidateJournalHeadDigest'=>$c->journalHeadDigest];
        $bindingOk=$approval->value('candidateStorageGeneration')===$c->storageGeneration;
        foreach($binding as $field=>$value)if(!hash_equals($value,(string)$approval->value($field)))$bindingOk=false;
        $checks[]=new QualificationCheck('recovery.approval_binding',$bindingOk?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,$bindingOk?'recovery_approval_binding_verified':'recovery_approval_binding_mismatch');
        $journal=$request->recoveryJournal;$recoveryId=(string)$approval->value('recoveryId');$journalId=(string)$approval->value('recoveryJournalId');
        $committed=$journal?->committedIntent($recoveryId,$journalId)??false;
        $checks[]=new QualificationCheck('recovery.journal',$committed?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,$committed?'recovery_journal_commitment_verified':'recovery_journal_commitment_missing');
        $conflicts=$journal?->conflictingRecoveryIds($c->deploymentId,$c->databaseId,$recoveryId)??[];
        $checks[]=new QualificationCheck('recovery.conflicts',$conflicts===[]?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,$conflicts===[]?'no_conflicting_recovery':'conflicting_recovery_request');
        $newAuthorityDistinct=!hash_equals($c->backupAuthorityId,(string)$approval->value('newAuthorityId'));
        $checks[]=new QualificationCheck('recovery.new_authority_identity',$newAuthorityDistinct?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,
            $newAuthorityDistinct?'successor_authority_identity_verified':'successor_authority_reuses_backup_authority');
        $checks[]=new QualificationCheck('recovery.new_authority',QualificationCheck::REQUIRES_OPERATOR_EVIDENCE,'new_authority_epoch_publication_not_implemented');
        $checks[]=new QualificationCheck('recovery.outcome_verification',QualificationCheck::REQUIRES_OPERATOR_EVIDENCE,'operational_outcome_verification_required');
        return new QualificationResult($checks);
    }
}
