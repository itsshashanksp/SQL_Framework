<?php

require_once __DIR__ . '/InternalStorageException.php';
require_once __DIR__ . '/Maintenance/SqliteWriterAdmission.php';

/**
 * Owns one connection's transaction boundary. Nested operations join it; they
 * never commit independently. A nested failure poisons the outer transaction.
 */
final class SqliteTransactionManager
{
    public const MAXIMUM_GENERATION = PHP_INT_MAX;
    private const WRITER_CLASSES = [
        'api', 'admin', 'sqlParser', 'cli', 'scheduler', 'backup', 'background',
        'setup', 'migration', 'recovery',
    ];

    private int $depth = 0;
    private bool $rollbackOnly = false;
    private bool $mutated = false;
    private ?Throwable $firstFailure = null;
    private ?SqliteWriterLease $writerLease = null;
    private ?string $activeWriterClass = null;

    public function __construct(
        private readonly PDO $connection,
        private readonly ?SqliteWriterAdmission $writerAdmission = null,
        private readonly ?string $writerClass = null
    ) {
        if ($writerClass !== null) {
            $this->assertWriterClass($writerClass);
        }
    }

    public function transaction(callable $operation): mixed
    {
        return $this->execute($operation, false);
    }

    public function immediate(callable $operation): mixed
    {
        return $this->execute($operation, true);
    }

    /**
     * Runs a final provider check after generation advancement and immediately
     * before the framework-owned COMMIT. This narrows the stale-owner window;
     * it is not an atomic substitute for infrastructure-enforced fencing.
     */
    public function immediateWithCommitGuard(callable $operation,callable $commitGuard):mixed
    {
        return $this->execute($operation,true,$commitGuard);
    }

    /**
     * Execute a framework-owned state mutation. Nested writes participate in
     * the owner transaction; the owner advances storage generation once.
     */
    public function write(callable $operation): mixed
    {
        if ($this->writerClass === null) {
            throw new InternalStorageException('sqlite_writer_admission_required');
        }
        return $this->writeAs($this->writerClass, $operation);
    }

    public function writeAs(string $writerClass, callable $operation): mixed
    {
        $this->assertWriterIdentity($writerClass);
        return $this->admitted($writerClass, function (PDO $connection) use ($operation) {
            $result = $operation($connection);
            $this->markMutation();
            return $result;
        });
    }

    /** Execute one admitted outer mutation; nested calls share its lease. */
    public function admitted(string $writerClass, callable $operation): mixed
    {
        $this->assertWriterIdentity($writerClass);
        if ($this->depth > 0) {
            if ($this->writerLease === null) {
                throw new InternalStorageException('sqlite_writer_admission_required');
            }
            if ($this->activeWriterClass !== $writerClass) {
                throw new InternalStorageException('sqlite_writer_class_mismatch');
            }
            return $this->execute($operation, true);
        }
        return $this->withAdmission($writerClass, fn () => $this->execute($operation, true));
    }

    /** Hold admission around a framework operation that owns its own transaction. */
    public function withAdmission(string $writerClass, callable $operation): mixed
    {
        $this->assertWriterIdentity($writerClass);
        if ($this->writerLease !== null) {
            if ($this->activeWriterClass !== $writerClass) {
                throw new InternalStorageException('sqlite_writer_class_mismatch');
            }
            return $operation();
        }
        if ($this->writerAdmission === null) {
            throw new InternalStorageException('sqlite_writer_admission_required');
        }
        $this->writerLease = $this->writerAdmission->acquire($this->connection, $writerClass);
        $this->activeWriterClass = $writerClass;
        try { return $operation(); }
        finally {
            try { $this->writerLease->release(); }
            finally { $this->writerLease = null; $this->activeWriterClass = null; }
        }
    }

    public function writerAdmissionEnforced(): bool { return $this->writerAdmission !== null; }
    public function activeWriterClass(): ?string { return $this->activeWriterClass; }
    public function configuredWriterClass(): ?string { return $this->writerClass; }
    public function heartbeatWriter(): void
    {
        if ($this->writerLease === null) throw new InternalStorageException('sqlite_writer_not_registered');
        $this->writerLease->heartbeat();
    }

    /** Explicitly mark a successful mutation performed inside the owner unit. */
    public function markMutation(): void
    {
        if ($this->depth < 1 || !$this->connection->inTransaction()) {
            throw new LogicException('SQLite mutation tracking requires an active transaction.');
        }
        $this->mutated = true;
    }

    public function hasActiveTransaction(): bool
    {
        return $this->depth > 0 || $this->connection->inTransaction();
    }

    private function assertWriterIdentity(string $writerClass): void
    {
        $this->assertWriterClass($writerClass);
        if ($this->writerClass !== null && $this->writerClass !== $writerClass) {
            throw new InternalStorageException('sqlite_writer_class_mismatch');
        }
    }

    private function assertWriterClass(string $writerClass): void
    {
        if (!in_array($writerClass, self::WRITER_CLASSES, true)) {
            throw new InternalStorageException('maintenance_writer_class_unknown');
        }
    }

    private function execute(callable $operation, bool $immediate,?callable $commitGuard=null): mixed
    {
        if ($this->depth > 0) {
            if($commitGuard!==null)throw new LogicException('Commit guards require ownership of the outer transaction.');
            $this->depth++;
            try {
                return $operation($this->connection);
            } catch (Throwable $exception) {
                $this->rollbackOnly = true;
                $this->firstFailure ??= $exception;
                throw $exception;
            } finally {
                $this->depth--;
            }
        }

        $this->rollbackOnly = false;
        $this->mutated = false;
        $this->firstFailure = null;
        $this->connection->exec($immediate ? 'BEGIN IMMEDIATE' : 'BEGIN');
        $this->depth = 1;
        try {
            $result = $operation($this->connection);
            if ($this->rollbackOnly) {
                $failure = $this->firstFailure ?? new InternalStorageException('transaction_rollback_only');
                $this->rollbackPreserving($failure);
                throw $failure;
            }
            if ($this->mutated) $this->advanceGeneration();
            if($commitGuard!==null)$commitGuard($this->connection);
            $this->connection->exec('COMMIT');
            return $result;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) $this->rollbackPreserving($exception);
            throw $exception;
        } finally {
            $this->depth = 0;
            $this->rollbackOnly = false;
            $this->mutated = false;
            $this->firstFailure = null;
        }
    }

    private function advanceGeneration(): void
    {
        $statement = $this->connection->prepare(<<<'SQL'
UPDATE storage_metadata
SET generation = generation + 1, updated_at = CURRENT_TIMESTAMP
WHERE singleton_id = 1 AND generation < :maximum_generation
SQL);
        $statement->execute(['maximum_generation' => self::MAXIMUM_GENERATION]);
        if ($statement->rowCount() !== 1) {
            $exists = $this->connection->query(
                "SELECT 1 FROM sqlite_master WHERE type='table' AND name='storage_metadata'"
            )->fetchColumn();
            throw new InternalStorageException($exists === false
                ? 'storage_metadata_missing'
                : 'storage_generation_overflow');
        }
    }

    private function rollbackPreserving(Throwable $original): void
    {
        try {
            $this->connection->exec('ROLLBACK');
        } catch (Throwable) {
            // The operation's original exception is the actionable failure.
        }
    }
}
