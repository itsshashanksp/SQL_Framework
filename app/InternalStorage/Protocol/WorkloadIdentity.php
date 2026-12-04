<?php

require_once __DIR__ . '/SyntheticAuthority.php';

final class WorkloadCertificateIdentity
{
    /** @param list<string> $roles */
    public function __construct(public readonly string $certificateFingerprint,public readonly string $nodeId,
        public readonly string $deploymentId,public readonly array $roles,public readonly bool $revoked,
        public readonly DateTimeImmutable $notBefore,public readonly DateTimeImmutable $notAfter,
        public readonly string $protocolMinimum,public readonly string $protocolMaximum)
    {
        foreach([$certificateFingerprint,$nodeId,$deploymentId] as $value)if(preg_match('/^[a-f0-9]{64}$/D',$value)!==1)throw new DistributedProtocolException('workload_identity_invalid',false,false);
        if($roles===[]||array_diff($roles,DistributedOperationCatalog::ROLES)!==[]||$notAfter<=$notBefore)throw new DistributedProtocolException('workload_identity_invalid',false,false);
    }
}

interface WorkloadIdentityMapper
{
    public function resolve(string $certificateFingerprint,DateTimeImmutable $at,string $protocolVersion):?WorkloadCertificateIdentity;
}

final class SyntheticWorkloadIdentityMapper implements WorkloadIdentityMapper
{
    /** @param array<string,WorkloadCertificateIdentity> $identities */
    public function __construct(private readonly array $identities){}
    public function resolve(string $certificateFingerprint,DateTimeImmutable $at,string $protocolVersion):?WorkloadCertificateIdentity
    {
        $identity=$this->identities[$certificateFingerprint]??null;if(!$identity instanceof WorkloadCertificateIdentity||$identity->revoked||$at<$identity->notBefore||$at>=$identity->notAfter)return null;
        [$major,$minor]=array_map('intval',explode('.',$protocolVersion));[$minMajor,$minMinor]=array_map('intval',explode('.',$identity->protocolMinimum));[$maxMajor,$maxMinor]=array_map('intval',explode('.',$identity->protocolMaximum));
        $value=$major*100000+$minor;$minimum=$minMajor*100000+$minMinor;$maximum=$maxMajor*100000+$maxMinor;
        return $value>=$minimum&&$value<=$maximum?$identity:null;
    }
}
