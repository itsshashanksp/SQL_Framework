<?php

require_once __DIR__ . '/../app/InternalStorage/Qualification/ProductionTrustContracts.php';
require_once __DIR__ . '/../app/InternalStorage/Qualification/DeploymentKeyCustodyContracts.php';
require_once __DIR__ . '/../app/InternalStorage/Qualification/WorkerDrainQualification.php';
require_once __DIR__ . '/../app/InternalStorage/Qualification/FilesystemPlatformQualification.php';
require_once __DIR__ . '/../app/InternalStorage/Qualification/RecoveryQualification.php';
require_once __DIR__ . '/../app/InternalStorage/Qualification/ProductionReadinessEvaluator.php';
require_once __DIR__ . '/../app/InternalStorage/Activation/SyntheticProtectedGenerationRegistry.php';
require_once __DIR__ . '/../app/Runtime/SqliteRuntimeCapability.php';

function qualificationAssert(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function qualificationRemove(string $path):void{if(!is_dir($path))return;$items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($items as $item)$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());@rmdir($path);}
function qualificationHas(QualificationResult $result,string $id,string $status,string $reason):bool{foreach($result->checks as $check)if($check->id===$id&&$check->status===$status&&$check->reason===$reason)return true;return false;}
function qualificationWorkerEvidence(array $workers,bool $stale=false):array{$result=[];foreach($workers as $worker)$result[$worker]=[
    'newRequestsBlocked'=>true,'existingRequestsDrained'=>true,'backgroundWriterStopped'=>true,'terminationVerified'=>true,
    'staleWorkerAbsent'=>!$stale,'maintenanceOwnershipAuthenticated'=>true,'restartReadinessChecked'=>true,'evidenceId'=>hash('sha256','worker-'.$worker),
];return $result;}

$root=sys_get_temp_dir().'/generic-production-qualification-'.bin2hex(random_bytes(8));mkdir($root,0700,true);chmod($root,0700);
try{
    $environment=SyntheticActivationEnvironment::create($root);$deploymentId=hash('sha256','qualification-deployment');
    $databaseId=hash('sha256','qualification-database');$installationId=hash('sha256','qualification-installation');
    $authorityId=substr(hash('sha256','qualification-authority'),0,32);$operationId=substr(hash('sha256','qualification-operation'),0,32);
    $registryKey=random_bytes(32);$registryRecord=ExternalGenerationRecord::parse(ExternalGenerationRecord::signedJson([
        'deploymentId'=>$deploymentId,'sequence'=>4,'storageGeneration'=>10,'databaseId'=>$databaseId,'authorityId'=>$authorityId,
        'operationId'=>$operationId,'previousRecordDigest'=>str_repeat('a',64),'updatedAt'=>'2026-11-11T00:00:00+00:00',
    ],$registryKey),$registryKey);
    $provider=new class($registryRecord) implements QualifiedExternalGenerationReader{
        public function __construct(private ExternalGenerationRecord $record){}
        public function readCurrent(string $deploymentId):ExternalGenerationRecord{return $this->record;}
        public function trustAnchorEvidence(string $deploymentId):ExternalTrustAnchorEvidence{return new ExternalTrustAnchorEvidence(
            'test-control-plane','v1','independent-anchor',true,true,true,true,true,true);}
    };
    $trustQualifier=new ExternalTrustProviderQualifier();
    qualificationAssert($trustQualifier->qualify(null,$deploymentId)->status()==='blocked','Missing trust provider was not blocked.');
    qualificationAssert($trustQualifier->qualify($provider,'invalid')->status()==='blocked','Invalid deployment identity was not blocked.');
    $trust=$trustQualifier->qualify($provider,$deploymentId);qualificationAssert($trust->status()==='ready','Complete trust-provider evidence was not ready.');

    // Existing provider contract still rejects unauthorized generation advancement.
    $registryDirectory=$root.'/synthetic-registry';mkdir($registryDirectory,0700);chmod($registryDirectory,0700);
    $registryAuth=random_bytes(32);$registryWriter=random_bytes(32);$synthetic=SyntheticProtectedGenerationRegistry::initialize($registryDirectory,$deploymentId,$registryAuth,$registryWriter);
    $initial=$synthetic->readCurrent($deploymentId);$unauthorized=false;
    try{$synthetic->compareAndAdvance(new ExternalGenerationAdvanceRequest($deploymentId,0,$initial->digest(),null,1,$databaseId,$authorityId,$operationId),random_bytes(32));}
    catch(InternalStorageException $e){$unauthorized=$e->reason()==='external_generation_writer_unauthorized';}
    qualificationAssert($unauthorized,'Unauthorized generation advancement was not rejected.');

    $identityProvider=new class($deploymentId) implements DeploymentIdentityProvider{public function __construct(private string $id){}public function current():?DeploymentIdentityRecord{return new DeploymentIdentityRecord($this->id,'test-deployment-control','v1',true);}};
    $keyProvider=function(array $missing=[],array $revoked=[],array $versions=[]):KeyCustodyProvider{return new class($missing,$revoked,$versions) implements KeyCustodyProvider{
        public function __construct(private array $missing,private array $revoked,private array $versions){}
        public function describe(string $purpose):?QualificationKeyDescriptor{if(in_array($purpose,$this->missing,true))return null;return new QualificationKeyDescriptor(
            $purpose,'test-'.$purpose,$this->versions[$purpose]??'v1',in_array($purpose,$this->revoked,true)?QualificationKeyDescriptor::REVOKED:QualificationKeyDescriptor::ACTIVE,
            !in_array($purpose,['authority_signing','backup_encryption','backup_authentication','maintenance_evidence','operator_approval'],true),true);}
        public function rotationEvidence(string $purpose):bool{return true;}public function revocationEvidence(string $purpose):bool{return true;}
    };};
    $keyQualifier=new KeyCustodyQualifier();$keys=$keyQualifier->qualify($identityProvider,$keyProvider(),array_fill_keys(KeyCustodyQualifier::PURPOSES,'v1'));
    qualificationAssert($keys->status()==='ready','Complete key metadata did not qualify.');
    $missingKeys=$keyQualifier->qualify($identityProvider,$keyProvider(['backup_encryption']));
    qualificationAssert(qualificationHas($missingKeys,'key.backup_encryption','blocked','key_missing'),'Missing backup key was not blocked.');
    $revokedKeys=$keyQualifier->qualify($identityProvider,$keyProvider([],['operator_approval']));
    qualificationAssert(qualificationHas($revokedKeys,'key.operator_approval','blocked','key_revoked'),'Revoked approval key was not blocked.');
    $wrongVersion=$keyQualifier->qualify($identityProvider,$keyProvider([],[],['journal_authentication'=>'v2']),['journal_authentication'=>'v1']);
    qualificationAssert(qualificationHas($wrongVersion,'key.journal_authentication','blocked','key_version_mismatch'),'Wrong key version was not blocked.');

    // Authenticate maintenance ownership with the existing evidence format.
    $lock=$root.'/maintenance.lock';$ownership=bin2hex(random_bytes(16));file_put_contents($lock,$ownership.PHP_EOL);chmod($lock,0600);$maintenanceKey=random_bytes(32);$now=gmdate(DATE_ATOM);$writers=[];
    foreach(OfflineMaintenanceEvidence::WRITERS as $writer)$writers[$writer]=['observedAt'=>$now,'proof'=>hash('sha256',$writer.$ownership),'state'=>'stopped'];
    $evidencePath=$root.'/maintenance-evidence.json';file_put_contents($evidencePath,OfflineMaintenanceEvidence::signedJson([
        'ownershipId'=>$ownership,'lockFingerprint'=>hash_file('sha256',$lock),'sourceFingerprint'=>hash('sha256','qualification-source'),
        'issuedAt'=>$now,'expiresAt'=>(new DateTimeImmutable('+1 hour'))->format(DATE_ATOM),'writers'=>$writers,
    ],$maintenanceKey));chmod($evidencePath,0600);$maintenance=OfflineMaintenanceEvidence::read($evidencePath,$maintenanceKey,file_get_contents($lock));
    $linux=new LinuxPhpFpmDrainAdapter();$completeWorkers=$linux->qualify(new WorkerDrainQualificationRequest($maintenance,qualificationWorkerEvidence($linux->workerClasses())));
    qualificationAssert($completeWorkers->status()==='ready','Complete worker-drain evidence did not qualify.');
    $incompleteWorkers=$linux->qualify(new WorkerDrainQualificationRequest($maintenance,[]));
    qualificationAssert($incompleteWorkers->status()==='requires_operator_evidence','Incomplete worker evidence was not requested.');
    $staleWorkers=$linux->qualify(new WorkerDrainQualificationRequest($maintenance,qualificationWorkerEvidence($linux->workerClasses(),true)));
    qualificationAssert($staleWorkers->status()==='blocked','Stale-worker evidence was not blocked.');

    $filesystemDirectory=$root.'/filesystem';mkdir($filesystemDirectory,0700);chmod($filesystemDirectory,0700);
    $fsQualifier=new FilesystemPlatformQualifier();$missingFs=$fsQualifier->qualify(new FilesystemQualificationRequest($environment,$filesystemDirectory,'linux_php_fpm'));
    qualificationAssert($missingFs->status()==='requires_operator_evidence','Missing filesystem evidence was not reported: '.$missingFs->status().':'.json_encode($missingFs->toArray()));
    $windows=$fsQualifier->qualify(new FilesystemQualificationRequest($environment,$filesystemDirectory,'windows_iis'));
    qualificationAssert($windows->status()==='unsupported_platform','WSL/Linux incorrectly qualified Windows/IIS.');
    $allEvidence=array_fill_keys(['localFilesystemQualified','antivirusQualified','backupAgentQualified','openHandleQualified','diskFullTest','powerLossTest','abruptTerminationTest'],true);
    $filesystem=$fsQualifier->qualify(new FilesystemQualificationRequest($environment,$filesystemDirectory,'linux_php_fpm',$allEvidence));
    qualificationAssert($filesystem->status()==='ready','Complete Linux filesystem evidence did not qualify.');

    $authorityKey=random_bytes(32);$authority=ActivationAuthorityRecord::parse(ActivationAuthorityRecord::signedJson([
        'deploymentId'=>$deploymentId,'activationOperationId'=>$operationId,'authorityId'=>$authorityId,'databaseId'=>$databaseId,
        'installationId'=>$installationId,'schemaVersion'=>6,'minimumStorageGeneration'=>10,'registrySequence'=>4,
        'registryStorageGeneration'=>10,'activatedAt'=>'2026-11-11T00:00:00+00:00','expectedPredecessorAuthorityId'=>null,
        'authorityKeyVersion'=>'v1','state'=>'active'], $authorityKey),$authorityKey);
    $candidate=new RecoveryCandidate(str_repeat('b',32),$deploymentId,$databaseId,$installationId,$authorityId,10,$operationId,str_repeat('c',64));
    $approvalKey=random_bytes(32);$approvalPath=$root.'/recovery-approval.json';$recoveryId=str_repeat('d',32);$journalId=str_repeat('e',32);$newAuthority=str_repeat('f',32);
    $approvalValues=['approvalId'=>str_repeat('1',32),'recoveryId'=>$recoveryId,'recoveryJournalId'=>$journalId,'backupId'=>$candidate->backupId,
        'deploymentId'=>$deploymentId,'candidateDatabaseId'=>$databaseId,'candidateInstallationId'=>$installationId,'candidateAuthorityId'=>$authorityId,
        'candidateStorageGeneration'=>10,'candidateJournalHeadDigest'=>$candidate->journalHeadDigest,
        'expectedAuthorityId'=>$authorityId,'newAuthorityId'=>$newAuthority,
        'expectedRegistrySequence'=>4,'expectedRegistryStorageGeneration'=>10,'issuedAt'=>$now,'expiresAt'=>(new DateTimeImmutable('+1 hour'))->format(DATE_ATOM)];
    file_put_contents($approvalPath,RecoveryAuthorization::signedJson($approvalValues,$approvalKey));chmod($approvalPath,0600);
    $journal=new class implements RecoveryJournalReader{public bool $committed=true;public array $conflicts=[];public function committedIntent(string $recoveryId,string $recoveryJournalId):bool{return $this->committed;}public function conflictingRecoveryIds(string $deploymentId,string $databaseId,string $recoveryId):array{return $this->conflicts;}};
    $planner=new RecoveryQualificationPlanner();$recovery=$planner->qualify(new RecoveryQualificationRequest($candidate,$approvalPath,$approvalKey,$authority,$registryRecord,$journal));
    qualificationAssert($recovery->status()==='requires_operator_evidence'&&qualificationHas($recovery,'recovery.approval_binding','verified','recovery_approval_binding_verified'),
        'Valid recovery candidate was not held for operator-controlled promotion evidence.');
    $tampered=$root.'/tampered-approval.json';$bytes=file_get_contents($approvalPath);$bytes[80]=chr(ord($bytes[80])^1);file_put_contents($tampered,$bytes);chmod($tampered,0600);
    qualificationAssert($planner->qualify(new RecoveryQualificationRequest($candidate,$tampered,$approvalKey,$authority,$registryRecord,$journal))->status()==='blocked','Invalid recovery approval was not blocked.');
    $staleCandidate=new RecoveryCandidate(str_repeat('2',32),$deploymentId,$databaseId,$installationId,$authorityId,9,$operationId,str_repeat('3',64));
    $staleApproval=$root.'/stale-approval.json';$staleValues=$approvalValues;$staleValues['backupId']=$staleCandidate->backupId;$staleValues['candidateStorageGeneration']=9;
    $staleValues['candidateJournalHeadDigest']=$staleCandidate->journalHeadDigest;$staleValues['approvalId']=str_repeat('4',32);file_put_contents($staleApproval,RecoveryAuthorization::signedJson($staleValues,$approvalKey));chmod($staleApproval,0600);
    qualificationAssert($planner->qualify(new RecoveryQualificationRequest($staleCandidate,$staleApproval,$approvalKey,$authority,$registryRecord,$journal))->status()==='blocked','Stale backup candidate was not blocked.');
    $journal->committed=false;qualificationAssert($planner->qualify(new RecoveryQualificationRequest($candidate,$approvalPath,$approvalKey,$authority,$registryRecord,$journal))->status()==='blocked','Missing recovery journal commitment was not blocked.');
    $journal->committed=true;$journal->conflicts=[str_repeat('5',32)];qualificationAssert($planner->qualify(new RecoveryQualificationRequest($candidate,$approvalPath,$approvalKey,$authority,$registryRecord,$journal))->status()==='blocked','Conflicting recovery request was not blocked.');
    $journal->conflicts=[];qualificationAssert($planner->qualify(new RecoveryQualificationRequest($candidate,$approvalPath,$approvalKey,null,$registryRecord,$journal))->status()==='blocked','Missing authority record was not blocked.');

    $readiness=(new ProductionReadinessEvaluator())->evaluate([$trust,$keys,$completeWorkers,$filesystem,$recovery]);
    qualificationAssert($readiness['status']==='requires_operator_evidence'&&!$readiness['productionActivationAuthorized']
        &&$readiness['scope']==='qualification_only','Readiness aggregation implied production activation.');
    $capability=(new SqliteRuntimeCapability())->report(new InternalStorageConfiguration([],$root,PHP_OS_FAMILY,[]));
    qualificationAssert($capability['activeBackend']==='json'&&!$capability['sqliteActivationImplemented'],'Qualification enabled SQLite.');
    foreach(['api/index.php','admin/api.php','sqlparser/index.php','app/Storage/StorageRepositoryFactory.php','app/Backup/BackupRecoveryService.php'] as $file)
        qualificationAssert(!str_contains((string)file_get_contents(dirname(__DIR__).'/'.$file),'ProductionReadinessEvaluator'),'Production routing references qualification tooling.');
    echo "SQLite production qualification tests passed.\n";
}finally{qualificationRemove($root);}
