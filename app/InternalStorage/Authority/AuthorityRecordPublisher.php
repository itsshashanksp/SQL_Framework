<?php

require_once __DIR__ . '/AuthorityRecord.php';
require_once __DIR__ . '/AuthorityPublicationRequest.php';
require_once __DIR__ . '/../Publication/ExclusiveFilePublisher.php';

/** Inactive prepare/publish protocol. It never changes SQLite lifecycle state. */
final class AuthorityRecordPublisher
{
    public function prepare(AuthorityPublicationRequest $request): string
    {
        if (strlen($request->authenticationKey()) < 32
            || preg_match('/^[a-f0-9]{64}$/D', $request->databaseId) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $request->installationId) !== 1
            || preg_match('/^[a-f0-9]{32}$/D', $request->activationIdentity) !== 1
            || $request->schemaVersion < 1 || $request->minimumStorageGeneration < 0
            || ($request->previousAuthorityId !== null
                && preg_match('/^[a-f0-9]{32}$/D', $request->previousAuthorityId) !== 1)) {
            throw new InternalStorageException('authority_publication_input_invalid');
        }
        try { $activatedAt = (new DateTimeImmutable($request->activatedAt))->format(DATE_ATOM); }
        catch (Throwable $exception) { throw new InternalStorageException('authority_publication_input_invalid', $exception); }
        if ($activatedAt !== $request->activatedAt) throw new InternalStorageException('authority_publication_input_invalid');
        $values = [
            'formatVersion'=>AuthorityRecord::FORMAT_VERSION,
            'authorityId'=>$request->activationIdentity,
            'databaseId'=>$request->databaseId,
            'installationId'=>$request->installationId,
            'schemaVersion'=>$request->schemaVersion,
            'minimumStorageGeneration'=>$request->minimumStorageGeneration,
            'state'=>'active', 'activatedAt'=>$request->activatedAt,
            'previousAuthorityId'=>$request->previousAuthorityId,
            'algorithm'=>AuthorityRecord::ALGORITHM,
        ];
        $values['signature'] = hash_hmac('sha256', AuthorityRecord::canonicalJson($values), $request->authenticationKey());
        $json = json_encode($values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
        AuthorityRecord::parse($json);
        return $json;
    }

    public function publish(AuthorityPublicationRequest $request): array
    {
        $json = $this->prepare($request);
        return (new ExclusiveFilePublisher())->publish($request->destinationPath, $json);
    }
}
