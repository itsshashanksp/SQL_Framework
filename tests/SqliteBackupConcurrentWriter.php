<?php

if ($argc !== 3) exit(2);
[$script, $databasePath, $readyPath] = $argv;
try {
    $pdo = new PDO('sqlite:' . $databasePath, null, null, [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout=5000');
    file_put_contents($readyPath, 'ready');
    for ($index = 0; $index < 200; $index++) {
        $pdo->exec('BEGIN IMMEDIATE');
        $pdo->exec("UPDATE storage_metadata SET generation=generation+1, updated_at=CURRENT_TIMESTAMP WHERE singleton_id=1");
        $pdo->exec('COMMIT');
        usleep(5000);
    }
    exit(0);
} catch (Throwable $exception) {
    exit(1);
}
