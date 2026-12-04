<?php

require_once __DIR__ . '/OperationCatalog.php';
require_once __DIR__ . '/ProtocolEnvelope.php';

final class ProtocolResponseValidator
{
    private const ENVELOPE_FIELDS=['requestId','success','result','authorityEpoch','storageGeneration','resourceRevision','errorCode','retryable','outcomeAmbiguous'];

    public function validateDecoded(DistributedOperation $operation,array $value):void
    {
        $keys=array_keys($value);sort($keys,SORT_STRING);$expected=self::ENVELOPE_FIELDS;sort($expected,SORT_STRING);
        if($keys!==$expected||!is_string($value['requestId'])||preg_match('/^[a-f0-9]{64}$/D',$value['requestId'])!==1
            ||!is_bool($value['success'])||!is_array($value['result'])||!is_int($value['authorityEpoch'])||$value['authorityEpoch']<0
            ||!is_int($value['storageGeneration'])||$value['storageGeneration']<0
            ||!($value['resourceRevision']===null||is_int($value['resourceRevision'])&&$value['resourceRevision']>=0)
            ||!($value['errorCode']===null||is_string($value['errorCode'])&&preg_match('/^[a-z0-9_]{1,96}$/D',$value['errorCode'])===1)
            ||!is_bool($value['retryable'])||!is_bool($value['outcomeAmbiguous']))throw new DistributedProtocolException('response_schema_invalid',false,false);
        if($value['success']){
            if($value['errorCode']!==null||$value['retryable']||$value['outcomeAmbiguous']||$value['resourceRevision']===null)
                throw new DistributedProtocolException('response_schema_invalid',false,false);
            $this->validateResult($operation,$value['result']);
        }else{
            if($value['errorCode']===null||$value['result']!==[])throw new DistributedProtocolException('response_schema_invalid',false,false);
            if($value['outcomeAmbiguous']&&!$value['retryable'])throw new DistributedProtocolException('response_schema_invalid',false,false);
        }
        if($this->containsSensitiveKey($value['result']))throw new DistributedProtocolException('response_sensitive_data_detected',false,false);
    }

    private function validateResult(DistributedOperation $operation,array $result):void
    {
        $key=$operation->domain.'.'.$operation->name;$schemas=self::schemas();$schema=$schemas[$key]??null;
        if($schema===null)throw new DistributedProtocolException('response_schema_missing',false,false);
        if(($schema['dynamic']??false)===true)return;
        if($result===[]&&($schema['empty']??false)===true)return;
        $required=$schema['required'];$optional=$schema['optional']??[];$fields=$required+$optional;
        if(array_diff(array_keys($required),array_keys($result))!==[]||array_diff(array_keys($result),array_keys($fields))!==[])
            throw new DistributedProtocolException('response_schema_invalid',false,false);
        foreach($result as $field=>$value)if(!$this->validType($value,$fields[$field]))throw new DistributedProtocolException('response_schema_invalid',false,false);
    }
    private function validType(mixed $value,string $type):bool{return match($type){'string'=>is_string($value),'nullable_string'=>$value===null||is_string($value),
        'bool'=>is_bool($value),'int'=>is_int($value),'object'=>is_array($value)&&($value===[]||!array_is_list($value)),default=>false};}
    private function containsSensitiveKey(array $value):bool{foreach($value as $key=>$child){if(is_string($key)&&preg_match('/^(?:password|secret|token|credential|credentials|.*Envelope|.*Hash)$/i',$key)===1)return true;if(is_array($child)&&$this->containsSensitiveKey($child))return true;}return false;}
    private static function schemas():array
    {
        $r=static fn(array $required,array $optional=[],bool $empty=false):array=>compact('required','optional','empty');
        return [
            'installation.read'=>$r(['initialized'=>'bool'],['installationId'=>'nullable_string']),
            'installation.initialize_with_first_admin'=>$r(['initialized'=>'bool','administratorCreated'=>'bool']),
            'users.find_enabled'=>$r(['id'=>'string','username'=>'string','enabled'=>'bool'],['systemAdministrator'=>'bool'],true),
            'users.find_by_id'=>$r(['id'=>'string','username'=>'string','enabled'=>'bool'],['systemAdministrator'=>'bool'],true),
            'users.create'=>$r(['id'=>'string','username'=>'string','enabled'=>'bool']),
            'users.set_enabled'=>$r(['id'=>'string','enabled'=>'bool']),
            'users.replace_password_hash'=>$r(['replaced'=>'bool']),
            'users.disable_with_api_key_revocation'=>$r(['id'=>'string','revokedApiKeys'=>'int']),
            'api_keys.find_by_id'=>$r(['id'=>'string','ownerId'=>'string','revoked'=>'bool'],[],true),
            'api_keys.create'=>$r(['id'=>'string','ownerId'=>'string','revoked'=>'bool','deliveryId'=>'string','deliveryStatus'=>'string']),
            'api_keys.revoke'=>$r(['id'=>'string','revoked'=>'bool']),
            'authorization.snapshot'=>$r(['roles'=>'object','assignments'=>'object']),
            'authorization.replace'=>$r(['updated'=>'bool']),
            'admin_configuration.read'=>['dynamic'=>true],'admin_configuration.update'=>['dynamic'=>true],
            'database_registry.read'=>$r(['servers'=>'object','databases'=>'object','defaultDatabaseId'=>'nullable_string']),
            'database_registry.connection_capability'=>$r(['databaseId'=>'string','capabilityId'=>'string','purpose'=>'string','expiresInSeconds'=>'int']),
            'database_registry.save_server'=>$r(['id'=>'string','saved'=>'bool']),
            'database_registry.save_database'=>$r(['id'=>'string','saved'=>'bool']),
            'database_registry.set_default'=>$r(['id'=>'string','default'=>'bool']),
            'database_registry.delete_database_with_availability'=>$r(['id'=>'string','deleted'=>'bool']),
            'database_availability.status'=>['dynamic'=>true],
            'database_availability.set'=>$r(['databaseId'=>'string','available'=>'bool']),
            'database_availability.forget'=>$r(['databaseId'=>'string','forgotten'=>'bool']),
            'application_runtime.status'=>$r(['service'=>'string','enabled'=>'bool']),
            'application_runtime.control'=>$r(['service'=>'string','enabled'=>'bool']),
        ];
    }
}
