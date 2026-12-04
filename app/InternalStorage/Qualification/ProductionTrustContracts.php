<?php

require_once __DIR__ . '/QualificationResult.php';
require_once dirname(__DIR__) . '/Activation/ExternalGenerationProvider.php';

final class ExternalTrustAnchorEvidence
{
    public function __construct(
        public readonly string $providerId,
        public readonly string $providerVersion,
        public readonly string $anchorId,
        public readonly bool $independentlyAdministered,
        public readonly bool $authenticatedReads,
        public readonly bool $compareAndAdvance,
        public readonly bool $concurrentWriterProtection,
        public readonly bool $durableCommitAcknowledgement,
        public readonly bool $recoveryProcedureApproved
    ) {
        foreach([$providerId,$providerVersion,$anchorId] as $value)if(preg_match('/^[A-Za-z0-9._-]{1,96}$/D',$value)!==1)throw new InternalStorageException('external_trust_anchor_evidence_invalid');
    }
}

/** Runtime receives only this read capability. */
interface QualifiedExternalGenerationReader extends ExternalGenerationReader
{
    public function trustAnchorEvidence(string $deploymentId):ExternalTrustAnchorEvidence;
}

/** Operator-only capability; compatible with the existing CAS record contract. */
interface OperatorAuthorizedExternalGenerationProvider extends ExternalGenerationProvider,QualifiedExternalGenerationReader
{
    public function durableCommitAcknowledgement(ExternalGenerationRecord $record):string;
}

/** Separately authorized initialization/recovery capability, never a runtime dependency. */
interface ExternalGenerationRecoveryCapability
{
    public function recoveryQualification(string $deploymentId,string $expectedAnchorId):QualificationResult;
}

final class ExternalTrustProviderQualifier
{
    public function qualify(?QualifiedExternalGenerationReader $provider,string $deploymentId):QualificationResult
    {
        if($provider===null)return new QualificationResult([new QualificationCheck('trust_provider',QualificationCheck::BLOCKED,'trust_provider_missing')]);
        if(preg_match('/^[a-f0-9]{64}$/D',$deploymentId)!==1)return new QualificationResult([new QualificationCheck('deployment_identity',QualificationCheck::BLOCKED,'deployment_identity_invalid')]);
        try{$e=$provider->trustAnchorEvidence($deploymentId);$record=$provider->readCurrent($deploymentId);}
        catch(Throwable){return new QualificationResult([new QualificationCheck('trust_provider',QualificationCheck::BLOCKED,'trust_provider_read_failed')]);}
        $checks=[new QualificationCheck('trust_provider.binding',hash_equals($deploymentId,$record->deploymentId())?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,
            hash_equals($deploymentId,$record->deploymentId())?'deployment_binding_verified':'deployment_binding_mismatch')];
        foreach(['independentlyAdministered'=>'independent_anchor','authenticatedReads'=>'authenticated_reads','compareAndAdvance'=>'compare_and_advance',
            'concurrentWriterProtection'=>'concurrent_writer_protection','durableCommitAcknowledgement'=>'durable_commit_acknowledgement','recoveryProcedureApproved'=>'recovery_procedure'] as $field=>$id){
            $ok=$e->{$field};$checks[]=new QualificationCheck('trust_provider.'.$id,$ok?QualificationCheck::VERIFIED:QualificationCheck::REQUIRES_OPERATOR_EVIDENCE,$ok?$id.'_verified':$id.'_evidence_missing');
        }
        return new QualificationResult($checks);
    }
}
