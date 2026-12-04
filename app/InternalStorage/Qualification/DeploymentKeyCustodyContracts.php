<?php

require_once __DIR__ . '/QualificationResult.php';

final class DeploymentIdentityRecord
{
    public function __construct(public readonly string $deploymentId,public readonly string $providerId,public readonly string $version,public readonly bool $independentlyProvisioned)
    {
        if(preg_match('/^[a-f0-9]{64}$/D',$deploymentId)!==1||preg_match('/^[A-Za-z0-9._-]{1,96}$/D',$providerId)!==1
            ||preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$version)!==1)throw new InternalStorageException('deployment_identity_record_invalid');
    }
}
interface DeploymentIdentityProvider{public function current():?DeploymentIdentityRecord;}

final class QualificationKeyDescriptor
{
    public const ACTIVE='active';public const REVOKED='revoked';
    public function __construct(public readonly string $purpose,public readonly string $keyId,public readonly string $version,
        public readonly string $status,public readonly bool $runtimeReadable,public readonly bool $operatorReadable)
    {
        if(!in_array($purpose,KeyCustodyQualifier::PURPOSES,true)||preg_match('/^[A-Za-z0-9._-]{1,96}$/D',$keyId)!==1
            ||preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$version)!==1||!in_array($status,[self::ACTIVE,self::REVOKED],true))
            throw new InternalStorageException('qualification_key_descriptor_invalid');
    }
}
/** Metadata only. Secret acquisition belongs to separately permissioned cryptographic adapters. */
interface KeyCustodyProvider{public function describe(string $purpose):?QualificationKeyDescriptor;public function rotationEvidence(string $purpose):bool;public function revocationEvidence(string $purpose):bool;}

final class KeyCustodyQualifier
{
    public const PURPOSES=['authority_verification','authority_signing','registry_authentication','journal_authentication',
        'backup_encryption','backup_authentication','maintenance_evidence','operator_approval','database_credential_encryption'];
    public function qualify(?DeploymentIdentityProvider $identityProvider,?KeyCustodyProvider $keys,array $expectedVersions=[]):QualificationResult
    {
        $checks=[];$identity=$identityProvider?->current();$keyIds=[];
        $checks[]=new QualificationCheck('deployment_identity',$identity!==null&&$identity->independentlyProvisioned?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,
            $identity===null?'deployment_identity_missing':($identity->independentlyProvisioned?'deployment_identity_independent':'deployment_identity_not_independent'));
        foreach(self::PURPOSES as $purpose){$descriptor=$keys?->describe($purpose);$expected=$expectedVersions[$purpose]??null;
            if($descriptor===null){$checks[]=new QualificationCheck('key.'.$purpose,QualificationCheck::BLOCKED,'key_missing');continue;}
            if($descriptor->status===QualificationKeyDescriptor::REVOKED){$checks[]=new QualificationCheck('key.'.$purpose,QualificationCheck::BLOCKED,'key_revoked');continue;}
            if($expected!==null&&!hash_equals((string)$expected,$descriptor->version)){$checks[]=new QualificationCheck('key.'.$purpose,QualificationCheck::BLOCKED,'key_version_mismatch');continue;}
            $keyIds[$descriptor->keyId]=($keyIds[$descriptor->keyId]??0)+1;
            $operatorOnly=in_array($purpose,['authority_signing','backup_encryption','backup_authentication','maintenance_evidence','operator_approval'],true);
            $runtimeRequired=in_array($purpose,['authority_verification','journal_authentication','database_credential_encryption'],true);
            $permissions=(!$operatorOnly||(!$descriptor->runtimeReadable&&$descriptor->operatorReadable))&&(!$runtimeRequired||$descriptor->runtimeReadable);
            $checks[]=new QualificationCheck('key.'.$purpose,$permissions?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,
                $permissions?'key_descriptor_verified':'key_permission_boundary_invalid');
            $rotation=$keys?->rotationEvidence($purpose)??false;$revocation=$keys?->revocationEvidence($purpose)??false;
            $checks[]=new QualificationCheck('key.'.$purpose.'.rotation',$rotation?QualificationCheck::VERIFIED:QualificationCheck::REQUIRES_OPERATOR_EVIDENCE,
                $rotation?'rotation_evidence_verified':'rotation_evidence_missing');
            $checks[]=new QualificationCheck('key.'.$purpose.'.revocation',$revocation?QualificationCheck::VERIFIED:QualificationCheck::REQUIRES_OPERATOR_EVIDENCE,
                $revocation?'revocation_evidence_verified':'revocation_evidence_missing');
        }
        $unique=!in_array(true,array_map(static fn(int $count):bool=>$count>1,$keyIds),true);
        $checks[]=new QualificationCheck('key.separation',$unique?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,$unique?'key_identifiers_separated':'key_identifier_reused');
        return new QualificationResult($checks);
    }
}
