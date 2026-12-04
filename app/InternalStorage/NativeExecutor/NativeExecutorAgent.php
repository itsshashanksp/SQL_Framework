<?php

require_once __DIR__.'/NativeExecutorProtocol.php';

/** Immutable least-privilege agent policy; it cannot describe shell commands. */
final class NativeExecutorAgentProfile
{
    public const OPERATIONS=['validate_identity','block_ingress','drain_web_workers','enumerate_cli','enumerate_scheduler','enumerate_background','inspect_handles','verify_writer_absent','resume_ingress'];
    public function __construct(
        public readonly string$platform,public readonly string$serviceIdentity,
        public readonly array$operatorIds,public readonly array$operations
    ){
        if(!in_array($platform,['windows','linux'],true)||$serviceIdentity===''||strlen($serviceIdentity)>256
            ||$operatorIds===[]||$operations===[])throw new InternalStorageException('native_executor_agent_profile_invalid');
        foreach($operatorIds as$id)if(!is_string($id)||preg_match('/^[a-f0-9]{64}$/D',$id)!==1)throw new InternalStorageException('native_executor_agent_profile_invalid');
        foreach($operations as$operation)if(!in_array($operation,self::OPERATIONS,true))throw new InternalStorageException('native_executor_agent_profile_invalid');
    }
}

/** Authorization callable used by the existing NativeExecutorProtocol endpoint. */
final class NativeExecutorAgentAuthorization
{
    private $approvalVerifier;
    public function __construct(private readonly NativeExecutorAgentProfile$profile,callable$approvalVerifier)
    {$this->approvalVerifier=$approvalVerifier;}
    public function __invoke(array$context,HostMaintenanceCommand$command,array$request):bool
    {
        if($command->platform!==$this->profile->platform||!in_array($command->operation,$this->profile->operations,true))return false;
        $operator=$context['operatorId']??null;$approval=$context['approvalId']??null;
        if(!is_string($operator)||!in_array($operator,$this->profile->operatorIds,true)||!is_string($approval))return false;
        return($this->approvalVerifier)($approval,$operator,$command,$request)===true;
    }
}

/**
 * Inactive local agent composition. Privileged operation handlers are supplied
 * externally and are never installed by this factory.
 */
final class NativeExecutorAgentFactory
{
    public static function endpoint(
        NativeExecutorAgentProfile$profile,string$deploymentId,string$installationId,string$databaseId,string$hostId,
        string$key,NativeExecutorTargetPolicy$targets,NativeExecutorReplayGuard$replay,
        NativeExecutorOperationHandler$handler,NativeExecutorAuditSink$audit,callable$approvalVerifier,
        callable$maintenanceVerifier
    ):NativeExecutorProtocolEndpoint{
        return new NativeExecutorProtocolEndpoint($profile->platform,$deploymentId,$installationId,$databaseId,$hostId,$key,
            $targets,$replay,$handler,$audit,new NativeExecutorAgentAuthorization($profile,$approvalVerifier),$maintenanceVerifier);
    }
}
