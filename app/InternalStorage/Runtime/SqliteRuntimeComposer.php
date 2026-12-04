<?php

require_once __DIR__ . '/SqliteRuntimeCompositionRequest.php';
require_once __DIR__ . '/SqliteRuntimePathValidator.php';
require_once __DIR__ . '/SqliteRuntimeValidator.php';
require_once __DIR__ . '/../SqliteConnectionFactory.php';
require_once __DIR__ . '/../Maintenance/SqliteWriterAdmission.php';

/** Inactive operational composition boundary. No production entry point calls it. */
final class SqliteRuntimeComposer
{
    public function compose(SqliteRuntimeCompositionRequest $request): InternalStorageContext
    {
        $configuration = (new SqliteRuntimePathValidator())->configuration($request->databasePath);
        $preflight = (new SqliteConnectionFactory($configuration))->openExistingReadOnly();
        $validated = $this->validate($preflight, $request);
        $databaseId = $validated['metadata']->databaseId;
        unset($validated, $preflight);
        gc_collect_cycles();

        // Reopen for this worker's read/write lifetime and repeat every binding
        // check so a path swap between preflight and composition fails closed.
        $connection = (new SqliteConnectionFactory($configuration))->openExisting();
        $validated = $this->validate($connection, $request);
        if (!hash_equals($databaseId, $validated['metadata']->databaseId)) {
            throw new InternalStorageException('database_identity_mismatch');
        }
        return $validated['context'];
    }

    private function validate(PDO $connection, SqliteRuntimeCompositionRequest $request): array
    {
        $admission = null;
        if ($request->writerAdmissionDirectory !== null) {
            $barrier = DurableWriterAdmissionBarrier::open(
                $request->writerAdmissionDirectory,
                (string)$request->deploymentId,
                (string)$request->hostId
            );
            $metadata = SqliteStorageMetadata::load($connection);
            if ($metadata->installationId === null) {
                throw new InternalStorageException('writer_admission_identity_mismatch');
            }
            $admission = new DurableSqliteWriterAdmission($barrier, $metadata->databaseId, $metadata->installationId);
        }
        $transactions = new SqliteTransactionManager($connection, $admission, $request->writerClass);
        $validator = new SqliteRuntimeValidator();
        $validated = $validator->validateStorage($connection, $transactions, 'active');
        $metadata = $validated['metadata'];
        $metadata->requireOperational();
        (new AuthorityRecordValidator())->validateFile(
            $request->authorityPath,
            $request->authenticationKey(),
            $metadata,
            $request->deploymentInstallationId,
            $request->expectedAuthorityId,
            $validated['schemaVersion']
        );
        $validated['context'] = $validator->validateContext(
            $connection, $transactions, $metadata, $request->databaseEncryption
        );
        return $validated;
    }
}
