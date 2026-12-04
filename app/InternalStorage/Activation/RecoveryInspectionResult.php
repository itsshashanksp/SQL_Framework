<?php

final class RecoveryInspectionResult
{
    public function __construct(
        public readonly string $classification,
        public readonly bool $runtimeEligible,
        public readonly bool $recoveryRequired,
        public readonly array $issues,
        public readonly array $observations
    ) {}
    public function toArray():array{return ['classification'=>$this->classification,'runtimeEligible'=>$this->runtimeEligible,
        'recoveryRequired'=>$this->recoveryRequired,'issues'=>$this->issues,'observations'=>$this->observations];}
}
