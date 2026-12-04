<?php

require_once __DIR__ . '/../InternalStorageException.php';

/** Structured host operation. It deliberately has no shell-string representation. */
final class HostMaintenanceCommand
{
    private const OPERATIONS = [
        'windows'=>['validate_identity','block_ingress','drain_web_workers','enumerate_cli','enumerate_scheduler','enumerate_background','inspect_handles','resume_ingress','verify_writer_absent'],
        'linux'=>['validate_identity','block_ingress','drain_web_workers','enumerate_cli','enumerate_scheduler','enumerate_background','inspect_handles','resume_ingress','verify_writer_absent'],
    ];
    private const ARGUMENTS = [
        'windows'=>[
            'validate_identity'=>['applicationPool','databaseId','databasePath','deploymentId','expectedIdentity','hostId','installationId'],
            'block_ingress'=>['applicationPool','databaseId','databasePath','deploymentId','hostId','installationId'],
            'drain_web_workers'=>['applicationPool','databaseId','databasePath','deploymentId','hostId','installationId'],
            'enumerate_cli'=>['applicationRoot','databaseId','databasePath','deploymentId','hostId','installationId'],
            'enumerate_scheduler'=>['databaseId','databasePath','deploymentId','hostId','installationId','scheduledTaskPrefix'],
            'enumerate_background'=>['applicationRoot','databaseId','databasePath','deploymentId','hostId','installationId'],
            'inspect_handles'=>['databaseId','databasePath','deploymentId','hostId','installationId','paths'],
            'resume_ingress'=>['applicationPool','databaseId','databasePath','deploymentId','hostId','installationId'],
            'verify_writer_absent'=>['databaseId','databasePath','deploymentId','hostId','installationId','processId','workerClass'],
        ],
        'linux'=>[
            'validate_identity'=>['databaseId','databasePath','deploymentId','expectedAccount','hostId','installationId','phpFpmPool'],
            'block_ingress'=>['databaseId','databasePath','deploymentId','hostId','installationId','nginxRoute'],
            'drain_web_workers'=>['databaseId','databasePath','deploymentId','hostId','installationId','phpFpmPool'],
            'enumerate_cli'=>['applicationRoot','databaseId','databasePath','deploymentId','hostId','installationId'],
            'enumerate_scheduler'=>['databaseId','databasePath','deploymentId','hostId','installationId','unitPrefix'],
            'enumerate_background'=>['applicationRoot','databaseId','databasePath','deploymentId','hostId','installationId'],
            'inspect_handles'=>['databaseId','databasePath','deploymentId','hostId','installationId','paths'],
            'resume_ingress'=>['databaseId','databasePath','deploymentId','hostId','installationId','nginxRoute','phpFpmPool'],
            'verify_writer_absent'=>['databaseId','databasePath','deploymentId','hostId','installationId','processId','workerClass'],
        ],
    ];

    public function __construct(public readonly string $platform,public readonly string $operation,public readonly array $arguments)
    {
        if(!isset(self::OPERATIONS[$platform])||!in_array($operation,self::OPERATIONS[$platform],true))throw new InternalStorageException('host_command_not_allowlisted');
        if($arguments===[]||array_is_list($arguments))throw new InternalStorageException('host_command_arguments_invalid');$keys=array_keys($arguments);sort($keys);$expected=self::ARGUMENTS[$platform][$operation];sort($expected);if($keys!==$expected)throw new InternalStorageException('host_command_arguments_invalid');
        foreach($arguments as$key=>$value){if(preg_match('/^[a-z][a-zA-Z0-9]{0,63}$/D',(string)$key)!==1||!self::safe($value))throw new InternalStorageException('host_command_arguments_invalid');}
    }
    private static function safe(mixed$value):bool
    {
        if(is_bool($value)||is_int($value))return true;
        if(is_string($value))return $value!==''&&strlen($value)<=4096&&!str_contains($value,"\0")&&!str_contains($value,"\r")&&!str_contains($value,"\n");
        if(is_array($value)&&array_is_list($value)&&count($value)<=16){foreach($value as$item)if(!self::safe($item))return false;return true;}
        return false;
    }
}

final class HostMaintenanceResult
{
    public function __construct(public readonly bool $successful,public readonly bool $observable,public readonly array $evidence=[])
    {
        if(!$observable&&$successful)throw new InternalStorageException('host_command_result_invalid');
        foreach(array_keys($evidence)as$key)if(!is_string($key)||preg_match('/^[a-z][a-zA-Z0-9]{0,63}$/D',$key)!==1)throw new InternalStorageException('host_command_result_invalid');
    }
}

interface HostMaintenanceCommandExecutor
{
    public function execute(HostMaintenanceCommand $command):HostMaintenanceResult;
    /** synthetic, native_disposable, or production */
    public function evidenceClassification():string;
}

interface MaintenanceBoundCommandExecutor extends HostMaintenanceCommandExecutor
{
    public function bindMaintenance(string $requestId,int $generation):void;
}

/** In-memory key holder for isolated composition. Production requires an external secret provider. */
final class HostEvidenceSigner
{
    public function __construct(public readonly string $issuerId,private readonly string $key)
    {
        if(preg_match('/^[a-f0-9]{64}$/D',$issuerId)!==1||strlen($key)<32)throw new InternalStorageException('host_evidence_signer_invalid');
    }
    public function sign(array $values):string{return NativeWriterDrainEvidence::signedJson($values,$this->key);}
}
