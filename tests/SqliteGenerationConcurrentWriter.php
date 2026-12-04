<?php

require_once __DIR__ . '/../app/Configuration/InternalStorageConfiguration.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteConnectionFactory.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteTransactionManager.php';

[$script, $path, $iterations] = $argv + [null, null, null];
if (!is_string($path) || !is_numeric($iterations)) exit(2);
$configuration = new InternalStorageConfiguration([
    'GENERIC_INTERNAL_STORAGE' => 'sqlite',
    'GENERIC_INTERNAL_DATABASE_PATH' => $path,
], dirname($path), PHP_OS_FAMILY, []);
$connection = (new SqliteConnectionFactory($configuration))->openExisting();
$transactions = new SqliteTransactionManager($connection, new ExclusiveSetupWriterAdmission(dirname($path)), 'setup');
for ($index = 0; $index < (int)$iterations; $index++) {
    $transactions->write(static function (PDO $pdo): void {
        $pdo->exec('UPDATE generation_probe SET value = value + 1 WHERE singleton_id = 1');
    });
}
