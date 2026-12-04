<?php

require_once dirname(__DIR__) . '/InternalStorageException.php';

final class QualificationCheck
{
    public const VERIFIED='verified';
    public const BLOCKED='blocked';
    public const REQUIRES_OPERATOR_EVIDENCE='requires_operator_evidence';
    public const UNSUPPORTED_PLATFORM='unsupported_platform';
    public function __construct(public readonly string $id,public readonly string $status,public readonly string $reason)
    {
        if(preg_match('/^[a-z0-9_.-]{1,96}$/D',$id)!==1
            ||!in_array($status,[self::VERIFIED,self::BLOCKED,self::REQUIRES_OPERATOR_EVIDENCE,self::UNSUPPORTED_PLATFORM],true)
            ||preg_match('/^[a-z0-9_.-]{1,128}$/D',$reason)!==1)throw new InternalStorageException('qualification_check_invalid');
    }
    public function toArray():array{return ['id'=>$this->id,'status'=>$this->status,'reason'=>$this->reason];}
}

/** Secret-free, qualification-only result. `ready` never authorizes activation. */
final class QualificationResult
{
    /** @param list<QualificationCheck> $checks */
    public function __construct(public readonly array $checks)
    {
        if($checks===[])throw new InternalStorageException('qualification_result_empty');
        foreach($checks as $check)if(!$check instanceof QualificationCheck)throw new InternalStorageException('qualification_result_invalid');
    }
    public function status():string
    {
        $statuses=array_map(static fn(QualificationCheck $c):string=>$c->status,$this->checks);
        if(in_array(QualificationCheck::UNSUPPORTED_PLATFORM,$statuses,true))return 'unsupported_platform';
        if(in_array(QualificationCheck::BLOCKED,$statuses,true))return 'blocked';
        if(in_array(QualificationCheck::REQUIRES_OPERATOR_EVIDENCE,$statuses,true))return 'requires_operator_evidence';
        return 'ready';
    }
    public function toArray():array{return ['status'=>$this->status(),'scope'=>'qualification_only','productionActivationAuthorized'=>false,
        'checks'=>array_map(static fn(QualificationCheck $c):array=>$c->toArray(),$this->checks)];}
    /** @param list<QualificationResult> $results */
    public static function combine(array $results):self{$checks=[];foreach($results as $result){if(!$result instanceof self)throw new InternalStorageException('qualification_result_invalid');array_push($checks,...$result->checks);}return new self($checks);}
}
