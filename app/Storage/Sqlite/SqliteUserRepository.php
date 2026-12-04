<?php

require_once __DIR__ . '/AbstractSqliteRepository.php';
require_once __DIR__ . '/../Contracts/UserStorage.php';
require_once __DIR__ . '/../../Repositories/AuthRepository.php';

final class SqliteUserRepository extends AbstractSqliteRepository implements UserStorage
{
    public function load(): array
    {
        $users = [];
        $rows = $this->connection->query('SELECT * FROM users WHERE deleted = 0 ORDER BY rowid')->fetchAll();
        foreach ($rows as $row) {
            $user = [
                'id' => (string)$row['id'],
                'username' => (string)$row['username'],
                'passwordHash' => (string)$row['password_hash'],
                'enabled' => self::boolean($row['enabled']),
                'backendRole' => $row['backend_role_id'],
                'frontendAccess' => self::boolean($row['frontend_access']),
                'frontendRole' => $row['frontend_role_id'],
                'createdAt' => (string)$row['created_at'],
                'authVersion' => (int)$row['auth_version'],
            ];
            if (self::boolean($row['name_present'])) $user['name'] = $row['name'];
            if (self::boolean($row['mobile_present'])) $user['mobile'] = $row['mobile'];
            if (self::boolean($row['email_present'])) $user['email'] = $row['email'];
            $users[] = $user;
        }
        $configuration = ['version' => 4, 'users' => $users];
        $this->validate($configuration);
        return $configuration;
    }

    public function save(array $configuration): void
    {
        $this->validate($configuration);
        $this->transactions->write(fn (PDO $connection) => $this->persist($connection, $configuration));
    }

    public function findEnabledUser(string $username): ?array
    {
        $user = $this->findUser($username);
        return $user !== null && $user['enabled'] ? $user : null;
    }

    public function findUser(string $username): ?array
    {
        foreach ($this->load()['users'] as $user) {
            if (strcasecmp($user['username'], $username) === 0) return $user;
        }
        return null;
    }

    public function findUserById(string $id): ?array
    {
        foreach ($this->load()['users'] as $user) {
            if (hash_equals($user['id'], $id)) return $user;
        }
        return null;
    }

    public function replacePasswordHash(string $username, string $expectedHash, string $newHash): bool
    {
        return $this->update(function (array &$configuration) use ($username, $expectedHash, $newHash): bool {
            foreach ($configuration['users'] as &$user) {
                if (strcasecmp($user['username'], $username) === 0
                    && hash_equals($user['passwordHash'], $expectedHash)) {
                    $user['passwordHash'] = $newHash;
                    return true;
                }
            }
            return false;
        });
    }

    public function update(callable $operation)
    {
        return $this->transactions->write(function (PDO $connection) use ($operation) {
            $configuration = $this->load();
            $result = $operation($configuration);
            $this->validate($configuration);
            $this->persist($connection, $configuration);
            return $result;
        });
    }

    public function validate(array $configuration): void
    {
        (new AuthRepository('/dev/null'))->validate($configuration);
    }

    private function persist(PDO $connection, array $configuration): void
    {
        $statement = $connection->prepare(<<<'SQL'
INSERT INTO users (id, name, username, username_canonical, mobile, email, password_hash,
backend_role_id, frontend_access, frontend_role_id, enabled, auth_version, created_at,
updated_at, name_present, mobile_present, email_present, deleted)
VALUES (:id, :name, :username, :canonical, :mobile, :email, :password_hash,
:backend_role, :frontend_access, :frontend_role, :enabled, :auth_version, :created_at,
CURRENT_TIMESTAMP, :name_present, :mobile_present, :email_present, 0)
ON CONFLICT(id) DO UPDATE SET name = excluded.name, username = excluded.username,
username_canonical = excluded.username_canonical, mobile = excluded.mobile, email = excluded.email,
password_hash = excluded.password_hash, backend_role_id = excluded.backend_role_id,
frontend_access = excluded.frontend_access, frontend_role_id = excluded.frontend_role_id,
enabled = excluded.enabled, auth_version = excluded.auth_version, created_at = excluded.created_at,
updated_at = CURRENT_TIMESTAMP, name_present = excluded.name_present,
mobile_present = excluded.mobile_present, email_present = excluded.email_present, deleted = 0
SQL);
        $kept = [];
        foreach ($configuration['users'] as $user) {
            $kept[] = $user['id'];
            $statement->execute([
                'id' => $user['id'], 'name' => $user['name'] ?? null,
                'username' => $user['username'], 'canonical' => strtolower($user['username']),
                'mobile' => $user['mobile'] ?? null, 'email' => $user['email'] ?? null,
                'password_hash' => $user['passwordHash'], 'backend_role' => $user['backendRole'],
                'frontend_access' => self::storedBoolean($user['frontendAccess']),
                'frontend_role' => $user['frontendRole'], 'enabled' => self::storedBoolean($user['enabled']),
                'auth_version' => $user['authVersion'], 'created_at' => $user['createdAt'],
                'name_present' => self::storedBoolean(array_key_exists('name', $user)),
                'mobile_present' => self::storedBoolean(array_key_exists('mobile', $user)),
                'email_present' => self::storedBoolean(array_key_exists('email', $user)),
            ]);
        }
        foreach ($connection->query('SELECT id FROM users WHERE deleted = 0')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (!in_array($id, $kept, true)) {
                // JSON user deletion leaves owned API-key records in place; they
                // become unusable because their owner no longer resolves. Keep
                // the relational owner row as a hidden tombstone to preserve
                // that behavior without weakening the owner foreign key.
                $delete = $connection->prepare(<<<'SQL'
UPDATE users
SET username_canonical = :canonical, enabled = 0, deleted = 1, updated_at = CURRENT_TIMESTAMP
WHERE id = :id
SQL);
                $delete->execute(['id' => $id, 'canonical' => '__deleted__:' . strtolower($id)]);
            }
        }
    }
}
