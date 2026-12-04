<?php

require_once __DIR__ . '/StandaloneOperationsCompositionRequest.php';
require_once __DIR__ . '/StandaloneServiceComposer.php';
require_once __DIR__ . '/../Operations/BackendAwareHealthMonitor.php';
require_once __DIR__ . '/../Operations/StandaloneProcessControl.php';
require_once __DIR__ . '/../Operations/StandaloneRuntimeInformation.php';
require_once __DIR__ . '/../../Services/AdminService.php';

/** Complete inactive single-server candidate. It is absent from HTTP/startup. */
final class StandaloneOperationsComposer
{
    public function compose(StandaloneOperationsCompositionRequest $request): StandaloneServiceGraph
    {
        $base = (new StandaloneServiceComposer())->compose($request->services);
        $context = $base->storage;
        if (($base->identity['writerClass'] ?? null) !== 'admin') {
            throw new InternalStorageException('standalone_operations_writer_class_invalid');
        }
        $temporary = $request->services->temporaryDirectory;
        $logs = $temporary . DIRECTORY_SEPARATOR . 'logs';
        $health = new BackendAwareHealthMonitor(
            'sqlite',
            $base->admin['health'],
            $request->services->storage->databasePath,
            $request->services->storage->databaseEncryption(),
            fn (): array => $request->backup->health(),
            fn (): array => $request->maintenance->report()
        );
        $apiProcess = new StandaloneProcessControl('api');
        $parserProcess = new StandaloneProcessControl('sqlParser');
        $runtime = new StandaloneRuntimeInformation($base->identity);
        $logger = new Logger($logs);
        $admin = new AdminService(
            $context->adminConfiguration,
            $request->services->storage->databasePath,
            static function (array $configuration): void {
                throw new DatabaseConnectionException(DatabaseConnectionException::FAILED);
            },
            $apiProcess,
            $runtime,
            $parserProcess,
            new DatabaseAuthenticationSupport(),
            $context->databaseAvailability,
            $logger,
            $health,
            $context->applicationRuntime,
            $request->backup,
            static fn (DatabaseContext $server): array => [
                'checked'=>false,
                'reason'=>'external_connection_blocked',
            ],
            $context->databaseRegistry,
            $context->installation,
            $base->admin['apiKeys']
        );
        return new StandaloneServiceGraph(
            $context,
            $base->api,
            array_replace($base->admin, [
                'adminService'=>$admin,
                'health'=>$health,
                'backup'=>$request->backup,
                'maintenance'=>$request->maintenance,
                'apiProcessControl'=>$apiProcess,
                'sqlParserProcessControl'=>$parserProcess,
                'runtimeInformation'=>$runtime,
            ]),
            $base->sqlParser,
            $base->identity + [
                'operationsIntegrated'=>true,
                'productionRoutingConnected'=>false,
            ]
        );
    }
}
