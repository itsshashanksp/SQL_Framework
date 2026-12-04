<?php

require_once __DIR__ . '/DurableWriterAdmissionBarrier.php';
require_once dirname(__DIR__) . '/SqliteStorageMetadata.php';

interface SqliteWriterAdmission
{
    public function acquire(PDO $connection, string $writerClass): SqliteWriterLease;
}

interface SqliteWriterLease
{
    public function heartbeat(): void;
    public function release(): void;
}

/**
 * The normal-runtime mutation capability. The filesystem barrier is acquired
 * before SQLite takes a transaction lock, which gives maintenance one stable
 * lock order: admission lock, then SQLite transaction lock.
 */
final class DurableSqliteWriterAdmission implements SqliteWriterAdmission
{
    public function __construct(
        private readonly DurableWriterAdmissionBarrier $barrier,
        private readonly string $databaseId,
        private readonly string $installationId
    ) {
        foreach ([$databaseId, $installationId] as $identity) {
            if (preg_match('/^[a-f0-9]{64}$/D', $identity) !== 1) {
                throw new InternalStorageException('writer_admission_identity_invalid');
            }
        }
    }

    public function acquire(PDO $connection, string $writerClass): SqliteWriterLease
    {
        $metadata = SqliteStorageMetadata::load($connection, $this->databaseId);
        if ($metadata->installationId === null || !hash_equals($this->installationId, $metadata->installationId)) {
            throw new InternalStorageException('writer_admission_identity_mismatch');
        }
        $report = $this->barrier->report();
        if ($report['state'] !== 'normal' || !$report['admittingWriters']) {
            throw new InternalStorageException('maintenance_writer_admission_denied');
        }
        $token = $this->barrier->admit($writerClass);
        return new DurableSqliteWriterLease($this->barrier, $token);
    }
}

final class DurableSqliteWriterLease implements SqliteWriterLease
{
    private bool $released = false;

    public function __construct(
        private readonly DurableWriterAdmissionBarrier $barrier,
        private readonly string $token
    ) {}

    public function heartbeat(): void
    {
        if ($this->released) throw new InternalStorageException('maintenance_writer_token_unknown');
        $this->barrier->heartbeat($this->token);
    }

    public function release(): void
    {
        if ($this->released) return;
        $this->barrier->complete($this->token);
        $this->released = true;
    }
}

/**
 * Explicit setup/offline capability. Its owner lock is outside SQLite and the
 * caller must already exclusively own the supplied directory. It is never
 * constructed by production startup or HTTP composition.
 */
final class ExclusiveSetupWriterAdmission implements SqliteWriterAdmission
{
    public function __construct(private readonly string $ownedDirectory)
    {
        if (!is_dir($ownedDirectory) || is_link($ownedDirectory)) {
            throw new InternalStorageException('setup_writer_authority_invalid');
        }
    }

    public function acquire(PDO $connection, string $writerClass): SqliteWriterLease
    {
        if (!in_array($writerClass, ['setup', 'migration', 'recovery'], true)) {
            throw new InternalStorageException('maintenance_writer_class_unknown');
        }
        $state = $connection->query('SELECT state FROM storage_metadata WHERE singleton_id=1')->fetchColumn();
        if (!in_array($state, ['initializing', 'shadow', 'cutover_ready', 'restored_staging'], true)) {
            throw new InternalStorageException('setup_writer_authority_invalid');
        }
        return new ExclusiveSetupWriterLease($this->ownedDirectory);
    }
}

final class ExclusiveSetupWriterLease implements SqliteWriterLease
{
    private bool $released = false;
    public function __construct(private readonly string $ownedDirectory) {}
    public function heartbeat(): void
    {
        if ($this->released || !is_dir($this->ownedDirectory)) {
            throw new InternalStorageException('setup_writer_authority_lost');
        }
    }
    public function release(): void { $this->released = true; }
}
