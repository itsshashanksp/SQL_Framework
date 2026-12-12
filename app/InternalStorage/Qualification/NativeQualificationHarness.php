<?php

require_once __DIR__ . '/NativeQualificationReport.php';
require_once __DIR__ . '/PlatformReleaseGate.php';

/** Evidence harness. It never invokes privileged host operations itself. */
final class NativeQualificationHarness
{
    private const WINDOWS=['ntfs_acl','named_pipe_security','iis_pool_identity','fastcgi_concurrency','maintenance_admission','worker_drain','cli_exclusion','scheduled_task_exclusion','wal_shm_locking','file_handle_release','crash_recovery','disk_full','encrypted_backup','protected_restore','agent_interference',
        'native_pipe_creation','native_restricted_dacl','native_remote_client_rejection','native_authorized_caller_identity','native_unauthorized_caller_rejection','native_server_identity_verification','native_impersonation_cleanup','native_frame_validation','native_request_authentication','native_replay_rejection','native_concurrent_requests','native_io_timeout_cancellation','native_process_handle_cleanup','native_iis_allowlisted_operations','native_writer_drain_integration'];
    private const LINUX=['native_filesystem','unix_socket_security','php_fpm_identity','nginx_ingress_exclusion','php_worker_concurrency','maintenance_admission','cli_exclusion','scheduler_exclusion','wal_shm_behavior','descriptor_release','crash_recovery','disk_full','encrypted_backup','protected_restore','restart_sequence'];
    public function requirements(string$platform):array{return$platform==='windows'?self::WINDOWS:($platform==='linux'?self::LINUX:throw new InternalStorageException('native_qualification_platform_invalid'));}
    public function plan(string $platform,string $environment,string $hostId,array $facts=[]):NativeQualificationReport
    {
        if(!in_array($environment,['synthetic','wsl2','native_disposable'],true))throw new InternalStorageException('native_qualification_environment_invalid');$tests=$this->requirements($platform);$now=gmdate(DATE_ATOM);
        $reason=$environment==='native_disposable'?'operator_approval_required':($environment==='wsl2'?'wsl2_is_not_native_qualification':'synthetic_executor_only');$status=$environment==='native_disposable'?'NOT_RUN':'BLOCKED';$records=[];foreach($tests as$id)$records[]=new NativeQualificationRecord($platform.'.'.$id,$status,$environment,null,$reason,$now,'NOT_RUN');
        return $this->report($platform,$environment,$hostId,$facts,$records);
    }

    public function evaluate(string$platform,string$environment,string$hostId,array$facts,array$results):NativeQualificationReport
    {
        if(!in_array($environment,NativeQualificationRecord::ENVIRONMENTS,true))throw new InternalStorageException('native_qualification_environment_invalid');$records=[];$now=gmdate(DATE_ATOM);
        foreach($this->requirements($platform)as$id){$result=$results[$id]??null;$status=is_array($result)?($result['status']??'NOT_RUN'):'NOT_RUN';$reference=is_array($result)?($result['evidenceReference']??null):null;$cleanup=is_array($result)?($result['cleanupResult']??'NOT_RUN'):'NOT_RUN';$reason=is_array($result)?($result['failureReason']??null):'evidence_missing';$generation=is_array($result)&&is_int($result['maintenanceGeneration']??null)?$result['maintenanceGeneration']:null;$authenticated=is_array($result)&&($result['evidenceAuthenticated']??false)===true;if($status==='PASS'&&!in_array($environment,['native_disposable','production'],true)){$status='BLOCKED';$reason='non_native_environment';$reference=null;$cleanup='NOT_RUN';}elseif($status==='PASS'&&!$authenticated){$status='BLOCKED';$reason='authenticated_evidence_required';$reference=null;$cleanup='NOT_RUN';}$records[]=new NativeQualificationRecord($platform.'.'.$id,$status,$environment,$reference,$reason,$now,$cleanup,$generation,$authenticated);}
        return$this->report($platform,$environment,$hostId,$facts,$records);
    }

    /** Validate signed evidence before it may enter a native report. */
    public function evaluateAuthenticated(string$platform,string$environment,string$hostId,array$facts,array$signedEvidence,
        string$key,array$trustedIssuers,int$maintenanceGeneration,?DateTimeImmutable$at=null):NativeQualificationReport
    {
        $results=[];$expected=['platform'=>$platform,'deploymentId'=>$facts['deploymentId']??null,
            'installationId'=>$facts['installationId']??null,'databaseId'=>$facts['databaseId']??null,
            'hostId'=>$hostId,'maintenanceGeneration'=>$maintenanceGeneration,'environment'=>$environment,
            'filesystem'=>$facts['filesystem']??null,'osVersion'=>$facts['osVersion']??null,
            'phpVersion'=>$facts['phpVersion']??PHP_VERSION,'sqliteVersion'=>$facts['sqliteVersion']??null];
        foreach($this->requirements($platform)as$id){
            $document=$signedEvidence[$id]??null;if(!is_string($document))continue;
            $values=SignedPlatformQualificationEvidence::validate($document,$key,$expected+['testId'=>$platform.'.'.$id],$trustedIssuers,$at);
            $results[$id]=['status'=>$values['result'],'evidenceReference'=>$values['evidenceReference'],
                'cleanupResult'=>$values['cleanupResult'],'failureReason'=>null,
                'maintenanceGeneration'=>$values['maintenanceGeneration'],'evidenceAuthenticated'=>true];
        }
        return$this->evaluate($platform,$environment,$hostId,$facts,$results);
    }
    private function report(string$platform,string$environment,string$hostId,array$facts,array$records):NativeQualificationReport
    {$bindings=[];foreach(['deploymentId','installationId','databaseId']as$key)if(isset($facts[$key]))$bindings[$key]=$facts[$key];return new NativeQualificationReport($platform,(string)($facts['osVersion']??'unobserved'),PHP_VERSION,(string)($facts['sqliteVersion']??'unobserved'),(string)($facts['filesystem']??'unobserved'),$hostId,$environment,$records,$bindings);}
}
