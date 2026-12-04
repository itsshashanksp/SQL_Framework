<?php

require_once __DIR__ . '/../app/Security/ApiKeyExpirationPolicy.php';
require_once __DIR__ . '/../app/Repositories/ApiKeyRepository.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteApiKeyRepository.php';

function expirationAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$now = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
$future = '2026-01-01T00:00:01+00:00';
$boundary = '2026-01-01T00:00:00+00:00';
expirationAssert(ApiKeyExpirationPolicy::normalize(null) === null, 'Null expiration changed meaning.');
expirationAssert(ApiKeyExpirationPolicy::normalize($future) === $future, 'Valid UTC expiration was not preserved.');
expirationAssert(!ApiKeyExpirationPolicy::expired($future, $now), 'Future expiration was rejected.');
expirationAssert(ApiKeyExpirationPolicy::expired($boundary, $now), 'Boundary expiration was not rejected.');

foreach ([
    '',
    '2026-01-01T00:00:00Z',
    '2026-01-01T00:00:00+01:00',
    '2026-02-30T00:00:00+00:00',
    'not-a-timestamp',
] as $invalid) {
    expirationAssert(!ApiKeyExpirationPolicy::valid($invalid), 'Malformed expiration was accepted: ' . $invalid);
    try {
        ApiKeyExpirationPolicy::normalize($invalid);
        throw new RuntimeException('Malformed expiration normalization succeeded.');
    } catch (InvalidArgumentException) {
    }
}

$record = [
    'id'=>str_repeat('a', 16),
    'name'=>'Parity key',
    'ownerUserId'=>str_repeat('b', 32),
    'roles'=>[RoleModel::READ_ONLY],
    'secretHash'=>password_hash('secret', PASSWORD_DEFAULT),
    'fingerprint'=>str_repeat('c', 12),
    'enabled'=>true,
    'revokedAt'=>null,
    'createdAt'=>'2026-01-01T00:00:00+00:00',
    'lastUsedAt'=>null,
    'expiresAt'=>$future,
];
$document = ['version'=>3, 'keys'=>[$record]];
$json = new ApiKeyRepository('/dev/null');
$sqliteValidation = new SqliteApiKeyRepository(new PDO('sqlite::memory:'));
$json->validate($document);
$sqliteValidation->validate($document);
$invalidDocument = $document;
$invalidDocument['keys'][0]['expiresAt'] = 'invalid';
foreach ([$json, $sqliteValidation] as $repository) {
    try {
        $repository->validate($invalidDocument);
        throw new RuntimeException('Backend accepted malformed expiration.');
    } catch (RuntimeException $exception) {
        expirationAssert(
            $exception->getMessage() !== 'Backend accepted malformed expiration.',
            $exception->getMessage()
        );
    }
}

expirationAssert(
    password_verify('secret', $record['secretHash']),
    'Expiration validation changed the API-key hash.'
);
echo "API-key expiration policy tests passed.\n";
