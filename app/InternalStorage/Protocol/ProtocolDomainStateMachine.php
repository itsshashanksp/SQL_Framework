<?php

require_once __DIR__ . '/OperationCatalog.php';

/** Shared synthetic domain semantics for in-memory and durable dispatchers. */
final class ProtocolDomainStateMachine
{
    /** @param null|callable(string):void $fault */
    public function execute(array &$state,DistributedOperation $definition,array $payload,?callable $fault=null):array
    {
        $key=$definition->domain.'.'.$definition->name;$fail=static function(string $operation)use($fault):void{if($fault!==null)$fault($operation);};
        $findUser=static function(string $field,string $value,bool $enabledOnly)use(&$state):array{foreach($state['users'] as $user)if(($user[$field]??null)===$value&&(!$enabledOnly||($user['enabled']??false)))return $user;return [];};
        $setEnabled=static function(string $id,bool $enabled)use(&$state):array{foreach($state['users'] as &$user)if(($user['id']??null)===$id){$user['enabled']=$enabled;return ['id'=>$id,'enabled'=>$enabled];}throw new DistributedProtocolException('user_not_found',false,false);};
        return match($key){
            'installation.read'=>$state['installation'],
            'installation.initialize_with_first_admin'=>$this->initialize($state,$payload,$key,$fail),
            'users.find_enabled'=>$findUser('username',$payload['username'],true),
            'users.find_by_id'=>$findUser('id',$payload['id'],false),
            'users.create'=>$this->createUser($state,$payload),
            'users.set_enabled'=>$setEnabled($payload['id'],$payload['enabled']),
            'users.replace_password_hash'=>$this->replacePassword($state,$payload),
            'users.disable_with_api_key_revocation'=>$this->disableAndRevoke($state,$payload,$key,$fail,$setEnabled),
            'api_keys.find_by_id'=>$state['api_keys'][$payload['id']]??[],
            'api_keys.create'=>$this->createKey($state,$payload),
            'api_keys.revoke'=>$this->revokeKey($state,$payload['id']),
            'authorization.snapshot'=>$state['authorization'],
            'authorization.replace'=>$this->replace($state,'authorization',['roles'=>$payload['roles'],'assignments'=>$payload['assignments']]),
            'admin_configuration.read'=>$state['admin_configuration'],
            'admin_configuration.update'=>$this->replace($state,'admin_configuration',array_replace($state['admin_configuration'],$payload['changes']),true),
            'database_registry.read'=>$state['database_registry'],
            'database_registry.connection_capability'=>$this->capability($state,$payload['databaseId'],$payload['purpose']),
            'database_registry.save_server'=>$this->saveRegistry($state,'servers',$payload),
            'database_registry.save_database'=>$this->saveDatabase($state,$payload),
            'database_registry.set_default'=>$this->setDefault($state,$payload['id']),
            'database_registry.delete_database_with_availability'=>$this->deleteDatabase($state,$payload['id'],$key,$fail),
            'database_availability.status'=>$this->availability($state,$payload['databaseId']??null),
            'database_availability.set'=>$this->setAvailability($state,$payload['databaseId']??null,$payload['available']),
            'database_availability.forget'=>$this->forgetAvailability($state,$payload['databaseId']),
            'application_runtime.status'=>$this->runtime($state,$payload['service']),
            'application_runtime.control'=>$this->control($state,$payload['service'],$payload['command']),
            default=>throw new DistributedProtocolException('operation_unsupported',false,false)};
    }
    public function affectedDomains(DistributedOperation $definition):array{return match($definition->domain.'.'.$definition->name){
        'installation.initialize_with_first_admin'=>['installation','users'],'users.disable_with_api_key_revocation'=>['users','api_keys'],
        'database_registry.delete_database_with_availability'=>['database_registry','database_availability'],default=>[$definition->domain]};}
    public function redact(mixed $value):mixed{if(!is_array($value))return $value;$safe=[];foreach($value as $key=>$child){if(is_string($key)&&preg_match('/password|secret|token|credential|envelope|hash/i',$key)===1)continue;$safe[$key]=$this->redact($child);}return $safe;}
    private function initialize(array &$s,array $p,string $op,callable $fail):array{if($s['installation']['initialized'])throw new DistributedProtocolException('installation_already_initialized',false,false);$s['installation']=['initialized'=>true,'installationId'=>$p['installationId']];$fail($op);$s['users'][$p['username']]=['id'=>hash('sha256',$p['username']),'username'=>$p['username'],'passwordHash'=>$p['passwordHash'],'enabled'=>true,'systemAdministrator'=>true];return ['initialized'=>true,'administratorCreated'=>true];}
    private function createUser(array &$s,array $p):array{if(isset($s['users'][$p['username']]))throw new DistributedProtocolException('user_conflict',false,false);$s['users'][$p['username']]=$p;return ['id'=>$p['id'],'username'=>$p['username'],'enabled'=>$p['enabled']];}
    private function replacePassword(array &$s,array $p):array{foreach($s['users'] as &$user)if(($user['id']??null)===$p['id']){if(!hash_equals((string)$user['passwordHash'],$p['expectedHash']))return ['replaced'=>false];$user['passwordHash']=$p['newHash'];return ['replaced'=>true];}return ['replaced'=>false];}
    private function disableAndRevoke(array &$s,array $p,string $op,callable $fail,callable $set):array{$set($p['id'],false);$fail($op);$count=0;foreach($s['api_keys'] as &$key)if($key['ownerId']===$p['id']&&!$key['revoked']){$key['revoked']=true;$count++;}return ['id'=>$p['id'],'revokedApiKeys'=>$count];}
    private function createKey(array &$s,array $p):array{$id=substr(hash('sha256',$p['ownerId'].'|'.$p['name'].'|'.count($s['api_keys'])),0,16);if(isset($s['api_keys'][$id]))throw new DistributedProtocolException('api_key_conflict',false,false);$s['api_keys'][$id]=['id'=>$id,'ownerId'=>$p['ownerId'],'revoked'=>false];return ['id'=>$id,'ownerId'=>$p['ownerId'],'revoked'=>false,'deliveryId'=>hash('sha256','synthetic-delivery-'.$id),'deliveryStatus'=>'available'];}
    private function revokeKey(array &$s,string $id):array{if(!isset($s['api_keys'][$id]))throw new DistributedProtocolException('api_key_not_found',false,false);$s['api_keys'][$id]['revoked']=true;return ['id'=>$id,'revoked'=>true];}
    private function replace(array &$s,string $domain,array $value,bool $returnValue=false):array{$s[$domain]=$value;return $returnValue?$value:['updated'=>true];}
    private function saveRegistry(array &$s,string $kind,array $p):array{$s['database_registry'][$kind][$p['id']]=$p;return ['id'=>$p['id'],'saved'=>true];}
    private function saveDatabase(array &$s,array $p):array{if(!isset($s['database_registry']['servers'][$p['serverId']]))throw new DistributedProtocolException('database_server_not_found',false,false);return $this->saveRegistry($s,'databases',$p);}
    private function setDefault(array &$s,string $id):array{if(!isset($s['database_registry']['databases'][$id]))throw new DistributedProtocolException('database_not_found',false,false);$s['database_registry']['defaultDatabaseId']=$id;return ['id'=>$id,'default'=>true];}
    private function deleteDatabase(array &$s,string $id,string $op,callable $fail):array{unset($s['database_registry']['databases'][$id]);$fail($op);unset($s['database_availability'][$id]);if($s['database_registry']['defaultDatabaseId']===$id)$s['database_registry']['defaultDatabaseId']=null;return ['id'=>$id,'deleted'=>true];}
    private function capability(array $s,?string $id,string $purpose):array{$id??=$s['database_registry']['defaultDatabaseId'];if($id===null||!isset($s['database_registry']['databases'][$id]))throw new DistributedProtocolException('database_not_found',false,false);return ['databaseId'=>$id,'capabilityId'=>hash('sha256','synthetic-capability-'.$id.'-'.$purpose),'purpose'=>$purpose,'expiresInSeconds'=>30];}
    private function availability(array $s,?string $id):array{return $id===null?$s['database_availability']:['databaseId'=>$id,'available'=>$s['database_availability'][$id]??false];}
    private function setAvailability(array &$s,?string $id,bool $available):array{$id??=$s['database_registry']['defaultDatabaseId'];if($id===null)throw new DistributedProtocolException('database_not_found',false,false);$s['database_availability'][$id]=$available;return ['databaseId'=>$id,'available'=>$available];}
    private function forgetAvailability(array &$s,string $id):array{unset($s['database_availability'][$id]);return ['databaseId'=>$id,'forgotten'=>true];}
    private function runtime(array $s,string $service):array{return ['service'=>$service,'enabled'=>$s['application_runtime'][$service]??false];}
    private function control(array &$s,string $service,string $command):array{if(!in_array($command,['start','stop','restart'],true))throw new DistributedProtocolException('runtime_command_invalid',false,false);$s['application_runtime'][$service]=$command!=='stop';return $this->runtime($s,$service);}
}
