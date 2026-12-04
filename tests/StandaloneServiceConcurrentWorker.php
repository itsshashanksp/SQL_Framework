<?php

require_once __DIR__ . '/../app/InternalStorage/Runtime/StandaloneServiceComposer.php';

$inputPath = $argv[1] ?? null;
if (!is_string($inputPath) || !is_file($inputPath)) exit(2);

try {
    $input = json_decode((string) file_get_contents($inputPath), true, 32, JSON_THROW_ON_ERROR);
    $encryption = new DatabaseCredentialEncryption($input['databaseEncryption']);
    $runtime = new SqliteRuntimeCompositionRequest(
        $input['databasePath'],
        $input['authorityPath'],
        hex2bin($input['authorityKeyHex']),
        $input['installationId'],
        $input['authorityId'],
        $encryption,
        $input['writerDirectory'],
        $input['deploymentId'],
        $input['hostId'],
        'api'
    );
    $graph = (new StandaloneServiceComposer())->compose(new StandaloneServiceCompositionRequest(
        StandaloneSqliteReadiness::DEPLOYMENT_PROFILE,
        $runtime,
        $input['temporaryDirectory']
    ));
    for ($index = 0; $index < $input['iterations']; $index++) {
        if ($graph->api['apiKeys']->authenticate($input['apiKey']) === null) exit(3);
    }
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class . ':' . $exception->getMessage());
    exit(5);
}
