<?php

require_once __DIR__ . '/../../Runtime/ProcessControl.php';

/** Inactive process-control adapter; it never starts or signals an OS process. */
final class StandaloneProcessControl implements ProcessControl
{
    public function __construct(private readonly string $service)
    {
        if (!in_array($service, ['api', 'sqlParser'], true)) throw new InvalidArgumentException('Unsupported service.');
    }

    public function status(): array
    {
        return ['service'=>$this->service,'running'=>false,'healthy'=>null,'status'=>'externally_managed',
            'controlMode'=>'inactive_candidate','pid'=>null,'port'=>null,'startedAt'=>null];
    }

    public function start(): array {return $this->unsupported('start');}
    public function stop(): array {return $this->unsupported('stop');}
    public function restart(): array {return $this->unsupported('restart');}

    private function unsupported(string $operation): array
    {
        throw new RuntimeException("{$this->service} {$operation} requires a qualified host controller.");
    }
}
