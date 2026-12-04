<?php

require_once __DIR__ . '/../app/InternalStorage/SqliteTransactionManager.php';

function writerClassAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function writerClassFailure(callable $operation, string $reason): void
{
    try {
        $operation();
    } catch (InternalStorageException $exception) {
        writerClassAssert($exception->reason() === $reason, 'Unexpected writer failure: ' . $exception->reason());
        return;
    }
    throw new RuntimeException('Expected writer failure: ' . $reason);
}

$connection = new PDO('sqlite::memory:');
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$connection->exec(
    'CREATE TABLE storage_metadata ('
    . 'singleton_id INTEGER PRIMARY KEY, generation INTEGER NOT NULL, updated_at TEXT NOT NULL)'
);
$connection->exec("INSERT INTO storage_metadata VALUES (1, 0, CURRENT_TIMESTAMP)");
$observed = [];
$admission = new class($observed) implements SqliteWriterAdmission {
    /** @var array<int,string> */
    public array $observed = [];

    public function __construct(array &$observed)
    {
        $this->observed =& $observed;
    }

    public function acquire(PDO $connection, string $writerClass): SqliteWriterLease
    {
        $this->observed[] = $writerClass;
        return new class implements SqliteWriterLease {
            public function heartbeat(): void {}
            public function release(): void {}
        };
    }
};

foreach (['api', 'admin', 'sqlParser', 'cli', 'scheduler'] as $writerClass) {
    $manager = new SqliteTransactionManager($connection, $admission, $writerClass);
    $manager->write(static fn (PDO $pdo): string => 'ok');
    writerClassAssert(
        $observed[array_key_last($observed)] === $writerClass,
        'Trusted composition did not preserve writer identity: ' . $writerClass
    );
}

$api = new SqliteTransactionManager($connection, $admission, 'api');
writerClassFailure(
    static fn () => $api->writeAs('admin', static fn (PDO $pdo): null => null),
    'sqlite_writer_class_mismatch'
);
writerClassFailure(
    static fn () => new SqliteTransactionManager($connection, $admission, 'unknown'),
    'maintenance_writer_class_unknown'
);
$api->admitted('api', function () use ($api): void {
    writerClassAssert($api->activeWriterClass() === 'api', 'Outer writer identity was not retained.');
    $api->admitted('api', static fn (PDO $pdo): null => null);
    writerClassFailure(
        static fn () => $api->admitted('admin', static fn (PDO $pdo): null => null),
        'sqlite_writer_class_mismatch'
    );
    writerClassAssert($api->activeWriterClass() === 'api', 'Nested operation changed writer identity.');
});

writerClassAssert($api->activeWriterClass() === null, 'Writer identity leaked after transaction completion.');
echo "Writer-class composition tests passed.\n";
