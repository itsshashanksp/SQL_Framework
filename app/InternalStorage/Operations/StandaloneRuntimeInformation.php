<?php

require_once __DIR__ . '/../../Runtime/RuntimeInformationProvider.php';
require_once __DIR__ . '/../../Runtime/RuntimeDetector.php';

/** Runtime facts for the isolated candidate; active production remains JSON. */
final class StandaloneRuntimeInformation implements RuntimeInformationProvider
{
    public function __construct(private readonly array $identity, private readonly ?RuntimeDetector $delegate = null) {}

    public function information(): array
    {
        $information = ($this->delegate ?? new RuntimeDetector())->information();
        $information['internalStorage'] = $this->internalStorageInformation();
        return $information;
    }

    public function internalStorageInformation(): array
    {
        return [
            'configuredMode'=>'json',
            'activeBackend'=>'json',
            'sqliteActivationImplemented'=>false,
            'candidate'=>[
                'backend'=>'sqlite',
                'deploymentProfile'=>$this->identity['deploymentProfile'] ?? null,
                'schemaVersion'=>$this->identity['schemaVersion'] ?? null,
                'storageGeneration'=>$this->identity['storageGeneration'] ?? null,
                'lifecycle'=>$this->identity['lifecycle'] ?? null,
            ],
            'operational'=>true,
            'reason'=>'inactive_candidate_only',
        ];
    }

    public function productionWebServer(?string $serverSoftware = null, ?string $family = null): string
    {
        return ($this->delegate ?? new RuntimeDetector())->productionWebServer($serverSoftware, $family);
    }
}
