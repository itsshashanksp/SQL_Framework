<?php

require_once __DIR__ . '/OperationCatalog.php';
require_once __DIR__ . '/CredentialTrustBoundary.php';
require_once __DIR__ . '/../../Storage/InternalStorageContext.php';
require_once __DIR__ . '/../../Authorization/RoleModel.php';
require_once __DIR__ . '/../../Security/ApiKeyExpirationPolicy.php';

/** Translates typed protocol commands into the existing eight repository contracts. */
final class RepositoryOperationAdapter
{
    public function __construct(private readonly InternalStorageContext $storage,
        private readonly ?SyntheticRecipientCredentialChannel $credentialChannel=null,
        private readonly ?SyntheticOneTimeSecretBroker $secretBroker=null,
        private readonly ?ConnectionCapabilityProvider $capabilityIssuer=null) {}

    /** @return list<string> */
    public static function unsupportedOperations(): array { return []; }

    public function resourceKey(DistributedOperation $operation,array $payload): string
    {
        return match ($operation->domain) {
            'installation','authorization','admin_configuration' => $operation->domain . ':singleton',
            'users' => 'users:' . ($payload['id'] ?? strtolower($payload['username'] ?? 'collection')),
            'api_keys' => 'api_keys:' . ($payload['id'] ?? 'collection'),
            'database_registry' => 'database_registry:singleton',
            'database_availability' => 'database_availability:' . ($payload['databaseId'] ?? 'default'),
            'application_runtime' => 'application_runtime:' . ($payload['service'] ?? 'collection'),
            default => throw new DistributedProtocolException('domain_unsupported',false,false),
        };
    }

    /** @return array{result:array,affected:list<string>,postCommit?:callable} */
    public function execute(DistributedOperation $operation,array $payload,?callable $fault=null,?DistributedStorageRequest $request=null): array
    {
        $name=$operation->domain.'.'.$operation->name;
        $result=match($name) {
            'installation.read'=>$this->installationRead(),
            'installation.initialize_with_first_admin'=>$this->initialize($payload,$fault),
            'users.find_enabled'=>$this->safeUser($this->storage->users->findEnabledUser($payload['username'])),
            'users.find_by_id'=>$this->safeUser($this->storage->users->findUserById($payload['id'])),
            'users.create'=>$this->createUser($payload),
            'users.set_enabled'=>$this->setUserEnabled($payload),
            'users.replace_password_hash'=>$this->replacePassword($payload),
            'users.disable_with_api_key_revocation'=>$this->disableAndRevoke($payload,$fault),
            'api_keys.find_by_id'=>$this->safeApiKey($this->storage->apiKeys->findById($payload['id'])),
            'api_keys.create'=>$this->createApiKey($payload,$this->request($request)),
            'api_keys.revoke'=>$this->revokeApiKey($payload['id']),
            'authorization.snapshot'=>$this->authorizationSnapshot(),
            'authorization.replace'=>$this->replaceAuthorization($payload),
            'admin_configuration.read'=>$this->storage->adminConfiguration->load(),
            'admin_configuration.update'=>$this->updateAdmin($payload['changes']),
            'database_registry.read'=>$this->registryRead(),
            'database_registry.connection_capability'=>$this->connectionCapability($payload,$this->request($request)),
            'database_registry.save_server'=>$this->saveServer($payload,$this->request($request)),
            'database_registry.save_database'=>$this->saveDatabase($payload,$this->request($request)),
            'database_registry.set_default'=>$this->setDefault($payload['id']),
            'database_registry.delete_database_with_availability'=>$this->deleteDatabase($payload['id'],$fault),
            'database_availability.status'=>$this->availabilityStatus($payload['databaseId']??null),
            'database_availability.set'=>$this->availabilitySet($payload['available'],$payload['databaseId']??null),
            'database_availability.forget'=>$this->availabilityForget($payload['databaseId']),
            'application_runtime.status'=>$this->runtimeStatus($payload['service']),
            'application_runtime.control'=>$this->runtimeControl($payload['service'],$payload['command']),
            default=>throw new DistributedProtocolException('repository_operation_unsupported',false,false),
        };
        $affected=[$this->resourceKey($operation,$payload)];
        if($name==='installation.initialize_with_first_admin')$affected[]='users:'.$this->userIdForUsername($payload['username']);
        if($name==='users.disable_with_api_key_revocation')$affected[]='api_keys:owner:'.$payload['id'];
        if($name==='database_registry.delete_database_with_availability')$affected[]='database_availability:'.$payload['id'];
        if($name==='api_keys.create')return ['result'=>$result['result'],'affected'=>$affected,'postCommit'=>$result['postCommit']];
        return ['result'=>$result,'affected'=>$affected];
    }

    private function installationRead():array{$v=$this->storage->installation->load();return ['initialized'=>$v['initialized'],'installationId'=>$v['installationId']];}
    private function initialize(array $p,?callable $fault):array
    {
        $current=$this->storage->installation->load();
        if($current['initialized'])throw new DistributedProtocolException('installation_already_initialized',false,false);
        if(!hash_equals($current['installationId'],$p['installationId']))throw new DistributedProtocolException('installation_identity_mismatch',false,false);
        $this->storage->installation->save(['version'=>1,'installationId'=>$p['installationId'],'initialized'=>true]);
        if($fault)$fault('composite_midpoint');
        $id=$this->userIdForUsername($p['username']);
        $this->storage->users->update(function(array &$c)use($p,$id):void{
            if($c['users']!==[])throw new DistributedProtocolException('first_administrator_conflict',false,false);
            $c['users'][]=['id'=>$id,'username'=>$p['username'],'passwordHash'=>$p['passwordHash'],'enabled'=>true,
                'backendRole'=>RoleModel::SYSTEM_ADMINISTRATOR,'frontendAccess'=>true,
                'frontendRole'=>RoleModel::APPLICATION_ADMINISTRATOR,'createdAt'=>gmdate(DATE_ATOM),'authVersion'=>1];
        });
        return ['initialized'=>true,'administratorCreated'=>true];
    }
    private function safeUser(?array $u):array{return $u===null?[]:['id'=>$u['id'],'username'=>$u['username'],'enabled'=>$u['enabled'],'systemAdministrator'=>$u['backendRole']===RoleModel::SYSTEM_ADMINISTRATOR];}
    private function createUser(array $p):array{$this->storage->users->update(function(array &$c)use($p):void{$c['users'][]=['id'=>$p['id'],'username'=>$p['username'],'passwordHash'=>$p['passwordHash'],'enabled'=>$p['enabled'],'backendRole'=>RoleModel::READ_ONLY,'frontendAccess'=>false,'frontendRole'=>null,'createdAt'=>gmdate(DATE_ATOM),'authVersion'=>1];});return ['id'=>$p['id'],'username'=>$p['username'],'enabled'=>$p['enabled']];}
    private function setUserEnabled(array $p):array{$found=false;$this->storage->users->update(function(array &$c)use($p,&$found):void{foreach($c['users'] as &$u)if(hash_equals($u['id'],$p['id'])){$u['enabled']=$p['enabled'];$u['authVersion']++;$found=true;break;}});if(!$found)throw new DistributedProtocolException('user_not_found',false,false);return ['id'=>$p['id'],'enabled'=>$p['enabled']];}
    private function replacePassword(array $p):array{$u=$this->storage->users->findUserById($p['id']);if($u===null)throw new DistributedProtocolException('user_not_found',false,false);return ['replaced'=>$this->storage->users->replacePasswordHash($u['username'],$p['expectedHash'],$p['newHash'])];}
    private function disableAndRevoke(array $p,?callable $fault):array{$this->setUserEnabled(['id'=>$p['id'],'enabled'=>false]);if($fault)$fault('composite_midpoint');$count=0;$this->storage->apiKeys->update(function(array &$c)use($p,&$count):void{foreach($c['keys'] as &$k)if(hash_equals($k['ownerUserId'],$p['id'])&&$k['enabled']){$k['enabled']=false;$k['revokedAt']=gmdate(DATE_ATOM);$count++;}});return ['id'=>$p['id'],'revokedApiKeys'=>$count];}
    private function safeApiKey(?array $k):array{return $k===null?[]:['id'=>$k['id'],'ownerId'=>$k['ownerUserId'],'revoked'=>!$k['enabled']||$k['revokedAt']!==null];}
    private function createApiKey(array $p,DistributedStorageRequest $request):array
    {
        if($this->secretBroker===null)throw new DistributedProtocolException('secret_delivery_provider_unavailable',false,false);
        $owner=$this->storage->users->findUserById($p['ownerId']);
        if($owner===null||!$owner['enabled'])throw new DistributedProtocolException('api_key_owner_unavailable',false,false);
        $name=trim($p['name']);
        $expiresAt=$p['expiresAt'];
        if($name===''||strlen($name)>128||!in_array($p['role'],RoleModel::apiKeyRoles(),true)
            ||$p['scopes']!==[$p['role']]||($expiresAt!==null&&!ApiKeyExpirationPolicy::valid($expiresAt))
            ||!hash_equals($request->nodeId,$p['deliveryRecipient']))throw new DistributedProtocolException('api_key_request_invalid',false,false);
        do{$id=bin2hex(random_bytes(8));}while($this->storage->apiKeys->findById($id)!==null);
        $secret=rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');$raw='gsk_'.$id.'_'.$secret;
        $record=['id'=>$id,'name'=>$name,'ownerUserId'=>$owner['id'],'roles'=>[$p['role']],
            'secretHash'=>password_hash($secret,PASSWORD_DEFAULT),'fingerprint'=>substr(hash('sha256',$raw),0,12),
            'enabled'=>true,'revokedAt'=>null,'createdAt'=>gmdate(DATE_ATOM),'lastUsedAt'=>null,'expiresAt'=>$expiresAt];
        $this->storage->apiKeys->update(function(array &$v)use($record):void{$v['keys'][]=$record;});
        $deliveryId=$this->secretBroker->deliveryId();$broker=$this->secretBroker;
        return ['result'=>['id'=>$id,'ownerId'=>$owner['id'],'revoked'=>false,'deliveryId'=>$deliveryId,'deliveryStatus'=>'pending'],
            'postCommit'=>static function()use($broker,$deliveryId,$request,$raw):void{$broker->publish($deliveryId,$request->deploymentId,$request->nodeId,$request->authorityEpoch,$raw);}];
    }
    private function revokeApiKey(string $id):array{$found=false;$this->storage->apiKeys->update(function(array &$c)use($id,&$found):void{foreach($c['keys'] as &$k)if(hash_equals($k['id'],$id)){$k['enabled']=false;$k['revokedAt']??=gmdate(DATE_ATOM);$found=true;break;}});if(!$found)throw new DistributedProtocolException('api_key_not_found',false,false);return ['id'=>$id,'revoked'=>true];}
    private function authorizationSnapshot():array{$v=$this->storage->authorization->load();return ['roles'=>$v['roles'],'assignments'=>['publicRoles'=>$v['publicRoles'],'legacyApiKeyRoles'=>$v['legacyApiKeyRoles']]];}
    private function replaceAuthorization(array $p):array{$a=$p['assignments'];if(array_diff(array_keys($a),['publicRoles','legacyApiKeyRoles'])!==[])throw new DistributedProtocolException('payload_schema_invalid',false,false);$this->storage->authorization->save(['version'=>4,'roles'=>$p['roles'],'publicRoles'=>$a['publicRoles']??[],'legacyApiKeyRoles'=>$a['legacyApiKeyRoles']??[]]);return ['updated'=>true];}
    private function updateAdmin(array $changes):array{return $this->storage->adminConfiguration->update(function(array &$c)use($changes):array{$c=array_replace_recursive($c,$changes);return $c;});}
    private function registryRead():array{$v=$this->storage->databaseRegistry->metadata();return ['servers'=>$v['servers'],'databases'=>$v['databases'],'defaultDatabaseId'=>$v['defaultDatabase']];}
    private function connectionCapability(array $p,DistributedStorageRequest $request):array
    {
        if($this->capabilityIssuer===null)throw new DistributedProtocolException('capability_provider_unavailable',false,false);
        $metadata=$this->storage->databaseRegistry->metadata();$id=$p['databaseId']??$metadata['defaultDatabase'];
        if($id===null||!isset($metadata['databases'][$id])||!$metadata['databases'][$id]['enabled'])throw new DistributedProtocolException('database_not_found',false,false);
        return $this->capabilityIssuer->issue($request,$id,$p['purpose']);
    }
    private function saveServer(array $p,DistributedStorageRequest $request):array
    {
        $value=$this->openCredential($p['connectionEnvelope'],$request,'database_registry.save_server:'.$p['id']);
        if(array_keys($value)!==['connection']||!is_array($value['connection']))throw new DistributedProtocolException('credential_payload_invalid',false,false);
        $this->storage->databaseRegistry->saveServer($p['id'],$p['name'],$p['enabled'],$value['connection']);return ['id'=>$p['id'],'saved'=>true];
    }
    private function saveDatabase(array $p,DistributedStorageRequest $request):array
    {
        $value=$this->openCredential($p['catalogEnvelope'],$request,'database_registry.save_database:'.$p['id']);
        if(array_keys($value)!==['catalog']||!is_string($value['catalog']))throw new DistributedProtocolException('credential_payload_invalid',false,false);
        $this->storage->databaseRegistry->saveDatabase($p['id'],$p['name'],$p['serverId'],$p['enabled'],$value['catalog']);return ['id'=>$p['id'],'saved'=>true];
    }
    private function setDefault(string $id):array{$this->storage->databaseRegistry->setDefaultDatabase($id);return ['id'=>$id,'default'=>true];}
    private function deleteDatabase(string $id,?callable $fault):array{$this->storage->databaseRegistry->deleteDatabase($id);if($fault)$fault('composite_midpoint');$this->storage->databaseAvailability->forget($id);return ['id'=>$id,'deleted'=>true];}
    private function availabilityStatus(?string $id):array{$v=$this->storage->databaseAvailability->status($id);return ['databaseId'=>$v['database'],'available'=>$v['available']];}
    private function availabilitySet(bool $available,?string $id):array{$v=$this->storage->databaseAvailability->setAvailable($available,$id);return ['databaseId'=>$v['database'],'available'=>$v['available']];}
    private function availabilityForget(string $id):array{$this->storage->databaseAvailability->forget($id);return ['databaseId'=>$id,'forgotten'=>true];}
    private function runtimeStatus(string $service):array{$canonical=$service==='sqlparser'?'sqlParser':$service;$v=$this->storage->applicationRuntime->status($canonical);return ['service'=>$service,'enabled'=>$v['applicationRuntime']['enabled']];}
    private function runtimeControl(string $service,string $command):array{$canonical=$service==='sqlparser'?'sqlParser':$service;$v=$this->storage->applicationRuntime->control($canonical,$command);return ['service'=>$service,'enabled'=>$v['applicationRuntime']['enabled']];}
    private function userIdForUsername(string $username):string{return substr(hash('sha256','repository-protocol-user:'.strtolower($username)),0,32);}
    private function request(?DistributedStorageRequest $request):DistributedStorageRequest{return $request??throw new DistributedProtocolException('credential_request_context_missing',false,false);}
    private function openCredential(array $envelope,DistributedStorageRequest $request,string $purpose):array
    {if($this->credentialChannel===null)throw new DistributedProtocolException('credential_trust_provider_unavailable',false,false);return $this->credentialChannel->open($envelope,$request,$purpose);}
    public function secretDeliveryStatus(string $deliveryId,string $nodeId):string{return $this->secretBroker?->status($deliveryId,$nodeId)??'unrecoverable';}
}
