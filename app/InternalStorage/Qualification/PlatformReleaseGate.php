<?php

require_once __DIR__.'/NativeQualificationReport.php';
require_once dirname(__DIR__).'/Authority/AuthorityRecord.php';

final class SignedPlatformQualificationEvidence
{
    public static function sign(array$values,string$key):string
    {
        if(strlen($key)<32)throw new InternalStorageException('qualification_evidence_key_invalid');$values['formatVersion']=1;$values['algorithm']=AuthorityRecord::ALGORITHM;$values['signature']=hash_hmac('sha256',AuthorityRecord::canonicalJson($values),$key);return json_encode($values,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }
    public static function validate(string$json,string$key,array$expected,array$trustedIssuers,?DateTimeImmutable$at=null):array
    {
        try{$v=json_decode($json,true,32,JSON_THROW_ON_ERROR);}catch(Throwable$e){throw new InternalStorageException('qualification_evidence_invalid',$e);}$fields=['algorithm','cleanupResult','databaseId','deploymentId','environment','evidenceReference','expiresAt','filesystem','formatVersion','hostId','installationId','issuerId','maintenanceGeneration','osVersion','phpVersion','platform','result','signature','sqliteVersion','testId','timestamp'];$keys=array_keys(is_array($v)?$v:[]);sort($fields);sort($keys);if(!is_array($v)||$keys!==$fields||$v['formatVersion']!==1||$v['algorithm']!==AuthorityRecord::ALGORITHM||!in_array($v['platform'],['windows','linux'],true)||!in_array($v['environment'],NativeQualificationRecord::ENVIRONMENTS,true)||!in_array($v['result'],NativeQualificationRecord::STATUSES,true)||!in_array($v['cleanupResult'],['PASS','FAIL','NOT_RUN'],true)||!is_int($v['maintenanceGeneration'])||$v['maintenanceGeneration']<1)throw new InternalStorageException('qualification_evidence_invalid');foreach(['deploymentId','installationId','databaseId','hostId','issuerId']as$field)if(!self::id($v[$field]??null,64))throw new InternalStorageException('qualification_evidence_invalid');if(!in_array($v['issuerId'],$trustedIssuers,true))throw new InternalStorageException('qualification_evidence_issuer_untrusted');$signature=$v['signature'];unset($v['signature']);if(!is_string($signature)||!hash_equals(hash_hmac('sha256',AuthorityRecord::canonicalJson($v),$key),$signature))throw new InternalStorageException('qualification_evidence_authentication_failed');$now=$at??new DateTimeImmutable('now',new DateTimeZone('UTC'));try{$timestamp=new DateTimeImmutable($v['timestamp']);$expires=new DateTimeImmutable($v['expiresAt']);}catch(Throwable){throw new InternalStorageException('qualification_evidence_invalid');}if($timestamp>$now||$expires<=$now)throw new InternalStorageException('qualification_evidence_expired');foreach(['platform','deploymentId','installationId','databaseId','hostId','maintenanceGeneration','environment','filesystem','osVersion','phpVersion','sqliteVersion','testId']as$field)if(array_key_exists($field,$expected)&&$expected[$field]!==null&&($expected[$field]!==$v[$field]))throw new InternalStorageException('qualification_evidence_binding_mismatch');if($v['result']==='PASS'&&(!in_array($v['environment'],['native_disposable','production'],true)||$v['cleanupResult']!=='PASS'||!is_string($v['evidenceReference'])||$v['evidenceReference']===''))throw new InternalStorageException('qualification_evidence_promotion_rejected');return$v;
    }
    private static function id(mixed$value,int$length):bool{return is_string($value)&&preg_match('/^[a-f0-9]{'.$length.'}$/D',$value)===1;}
}

final class PlatformReleaseGateEvaluator
{
    public const REQUIRED=['native_ipc_security','executor_peer_authorization','worker_inventory','writer_exclusion',
        'filesystem_locking','sqlite_concurrency','crash_recovery','backup_integrity','restore_readiness','key_custody',
        'scheduler_ownership','monitoring_readiness','runbook_approval'];
    public function evaluate(string$platform,array$checks):array
    {
        if(!in_array($platform,['windows','linux'],true))throw new InternalStorageException('platform_release_gate_invalid');$normalized=[];$hasFail=false;$hasBlocked=false;
        foreach(self::REQUIRED as$id){$check=$checks[$id]??null;if(!is_array($check)){$normalized[$id]=['status'=>'NOT_RUN','reason'=>'evidence_missing'];$hasBlocked=true;continue;}$status=$check['status']??null;$environment=$check['environment']??null;if(!in_array($status,NativeQualificationRecord::STATUSES,true)||!in_array($environment,NativeQualificationRecord::ENVIRONMENTS,true))throw new InternalStorageException('platform_release_gate_evidence_invalid');if($status==='PASS'&&!in_array($environment,['native_disposable','production'],true)){$status='BLOCKED';$check['reason']='non_native_evidence';}$normalized[$id]=array_replace($check,['status'=>$status]);if($status==='FAIL')$hasFail=true;elseif($status!=='PASS')$hasBlocked=true;}
        return['gate'=>$platform.'_sqlite_standalone','status'=>$hasFail?'FAIL':($hasBlocked?'BLOCKED':'PASS'),'checks'=>$normalized,'productionActivationAuthorized'=>false];
    }
}
