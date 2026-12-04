<?php

require_once __DIR__ . '/AbstractSqliteRepository.php';
require_once __DIR__ . '/../Contracts/ApiKeyStorage.php';
require_once __DIR__ . '/../../Repositories/ApiKeyRepository.php';
require_once __DIR__ . '/../../Security/ApiKeyExpirationPolicy.php';

final class SqliteApiKeyRepository extends AbstractSqliteRepository implements ApiKeyStorage
{
    public function load(): array
    {
        $statement = $this->connection->query(<<<'SQL'
SELECT k.*, a.role_id FROM api_keys k
LEFT JOIN api_key_role_assignments a ON a.api_key_id = k.id
ORDER BY k.rowid
SQL);
        $keys = [];
        foreach ($statement->fetchAll() as $row) {
            $key = [
                'id' => (string)$row['id'],
                'name' => (string)$row['name'],
                'ownerUserId' => (string)$row['owner_user_id'],
                'roles' => [$row['role_id']],
                'secretHash' => (string)$row['secret_hash'],
                'fingerprint' => (string)$row['fingerprint'],
                'enabled' => self::boolean($row['enabled']),
                'revokedAt' => $row['revoked_at'],
                'createdAt' => (string)$row['created_at'],
                'lastUsedAt' => $row['last_used_at'],
            ];
            if ($row['expires_at'] !== null) $key['expiresAt'] = (string)$row['expires_at'];
            $keys[] = $key;
        }
        $value = ['version' => 3, 'keys' => $keys];
        $this->validate($value);
        return $value;
    }

    public function update(callable $operation)
    {
        return $this->transactions->write(function (PDO $connection) use ($operation) {
            $value = $this->load();
            $result = $operation($value);
            $this->validate($value);
            $this->persist($connection, $value);
            return $result;
        });
    }

    public function findById(string $id): ?array
    {
        foreach ($this->load()['keys'] as $key) {
            if (hash_equals($key['id'], $id)) return $key;
        }
        return null;
    }

    public function validate(array $value): void
    {
        (new ApiKeyRepository('/dev/null'))->validate($value);
    }

    private function persist(PDO $connection, array $value): void
    {
        $connection->exec('DELETE FROM api_key_role_assignments');
        $connection->exec('DELETE FROM api_keys');
        $keyStatement = $connection->prepare(<<<'SQL'
INSERT INTO api_keys (id, owner_user_id, name, secret_hash, fingerprint, enabled,
revoked_at, created_at, last_used_at, expires_at)
VALUES (:id, :owner, :name, :secret_hash, :fingerprint, :enabled,
:revoked_at, :created_at, :last_used_at, :expires_at)
SQL);
        $roleStatement = $connection->prepare(
            'INSERT INTO api_key_role_assignments (api_key_id, role_id) VALUES (:id, :role)'
        );
        foreach ($value['keys'] as $key) {
            $keyStatement->execute([
                'id' => $key['id'], 'owner' => $key['ownerUserId'], 'name' => $key['name'],
                'secret_hash' => $key['secretHash'], 'fingerprint' => $key['fingerprint'],
                'enabled' => self::storedBoolean($key['enabled']), 'revoked_at' => $key['revokedAt'],
                'created_at' => $key['createdAt'], 'last_used_at' => $key['lastUsedAt'],
                'expires_at' => ApiKeyExpirationPolicy::normalize($key['expiresAt'] ?? null),
            ]);
            $roleStatement->execute(['id' => $key['id'], 'role' => $key['roles'][0]]);
        }
    }
}
