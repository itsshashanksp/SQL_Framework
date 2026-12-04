<?php

require_once __DIR__ . '/AbstractSqliteRepository.php';
require_once __DIR__ . '/../Contracts/AuthorizationStorage.php';
require_once __DIR__ . '/../../Repositories/AuthorizationRepository.php';

final class SqliteAuthorizationRepository extends AbstractSqliteRepository implements AuthorizationStorage
{
    public function load(): array
    {
        $permissions = [];
        foreach ($this->connection->query('SELECT role_id, permission FROM role_permissions ORDER BY rowid')->fetchAll() as $row) {
            $permissions[(string)$row['role_id']][] = (string)$row['permission'];
        }
        $roles = [];
        foreach ($this->connection->query('SELECT id, name, domain FROM roles ORDER BY rowid')->fetchAll() as $row) {
            $id = (string)$row['id'];
            $roles[$id] = ['name' => (string)$row['name'], 'domain' => (string)$row['domain'],
                'permissions' => $permissions[$id] ?? []];
        }
        $value = [
            'version' => 4,
            'publicRoles' => $this->assignmentIds('public_role_assignments'),
            'legacyApiKeyRoles' => $this->assignmentIds('legacy_api_key_role_assignments'),
            'roles' => $roles,
        ];
        $this->validate($value);
        return $value;
    }

    public function save(array $value): void
    {
        $this->validate($value);
        $this->transactions->write(function (PDO $connection) use ($value): void {
            $connection->exec('DELETE FROM role_permissions');
            $connection->exec('DELETE FROM public_role_assignments');
            $connection->exec('DELETE FROM legacy_api_key_role_assignments');
            $role = $connection->prepare('UPDATE roles SET name = :name, domain = :domain WHERE id = :id');
            $permission = $connection->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (:role, :permission)');
            foreach ($value['roles'] as $id => $definition) {
                $role->execute(['id' => $id, 'name' => $definition['name'], 'domain' => $definition['domain']]);
                if ($role->rowCount() !== 1) throw new RuntimeException('Invalid authorization role.');
                foreach ($definition['permissions'] as $allowed) {
                    $permission->execute(['role' => $id, 'permission' => $allowed]);
                }
            }
            $this->saveAssignments($connection, 'public_role_assignments', $value['publicRoles']);
            $this->saveAssignments($connection, 'legacy_api_key_role_assignments', $value['legacyApiKeyRoles']);
        });
    }

    public function roleIds(): array
    {
        return array_keys($this->load()['roles']);
    }

    public function validate(array $value): void
    {
        (new AuthorizationRepository('/dev/null'))->validate($value);
    }

    private function assignmentIds(string $table): array
    {
        return array_map('strval', $this->connection->query("SELECT role_id FROM {$table} ORDER BY rowid")->fetchAll(PDO::FETCH_COLUMN));
    }

    private function saveAssignments(PDO $connection, string $table, array $roles): void
    {
        $statement = $connection->prepare("INSERT INTO {$table} (role_id) VALUES (:role)");
        foreach ($roles as $role) $statement->execute(['role' => $role]);
    }
}
