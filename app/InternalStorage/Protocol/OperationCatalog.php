<?php

require_once __DIR__ . '/ProtocolVersion.php';

final class DistributedOperation
{
    public function __construct(
        public readonly string $domain,
        public readonly string $name,
        public readonly string $version,
        public readonly string $requiredRole,
        public readonly bool $mutation,
        public readonly bool $composite,
        public readonly array $requiredPayload,
        public readonly array $optionalPayload = []
    ) {}

    public function validatePayload(array $payload): void
    {
        if ($payload !== [] && array_is_list($payload)) throw new DistributedProtocolException('payload_schema_invalid', false, false);
        $schema = $this->requiredPayload + $this->optionalPayload;
        if (array_diff(array_keys($payload), array_keys($schema)) !== []
            || array_diff(array_keys($this->requiredPayload), array_keys($payload)) !== []) {
            throw new DistributedProtocolException('payload_schema_invalid', false, false);
        }
        foreach ($payload as $field => $value) {
            if (!$this->validType($value, $schema[$field])) throw new DistributedProtocolException('payload_schema_invalid', false, false);
        }
    }

    private function validType(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value) && $value !== '',
            'nullable_string' => $value === null || is_string($value),
            'bool' => is_bool($value),
            'int' => is_int($value),
            'array' => is_array($value),
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            default => false,
        };
    }
}

final class DistributedOperationCatalog
{
    public const DOMAINS = ['installation', 'users', 'api_keys', 'authorization', 'admin_configuration',
        'database_registry', 'database_availability', 'application_runtime'];
    public const ROLES = ['runtime', 'administrator', 'storage_owner', 'operator'];

    /** @return array<string,DistributedOperation> */
    public static function all(): array
    {
        $definitions = [
            new DistributedOperation('installation', 'read', '1.0', 'runtime', false, false, []),
            new DistributedOperation('installation', 'initialize_with_first_admin', '1.0', 'operator', true, true,
                ['installationId' => 'string', 'username' => 'string', 'passwordHash' => 'string']),

            new DistributedOperation('users', 'find_enabled', '1.0', 'runtime', false, false, ['username' => 'string']),
            new DistributedOperation('users', 'find_by_id', '1.0', 'runtime', false, false, ['id' => 'string']),
            new DistributedOperation('users', 'create', '1.0', 'administrator', true, false,
                ['id' => 'string', 'username' => 'string', 'passwordHash' => 'string', 'enabled' => 'bool']),
            new DistributedOperation('users', 'set_enabled', '1.0', 'administrator', true, false,
                ['id' => 'string', 'enabled' => 'bool']),
            new DistributedOperation('users', 'replace_password_hash', '1.0', 'runtime', true, false,
                ['id' => 'string', 'expectedHash' => 'string', 'newHash' => 'string']),
            new DistributedOperation('users', 'disable_with_api_key_revocation', '1.0', 'administrator', true, true,
                ['id' => 'string']),

            new DistributedOperation('api_keys', 'find_by_id', '1.0', 'runtime', false, false, ['id' => 'string']),
            new DistributedOperation('api_keys', 'create', '1.0', 'administrator', true, false,
                ['ownerId' => 'string', 'name' => 'string', 'role' => 'string', 'scopes' => 'array',
                    'expiresAt' => 'nullable_string', 'deliveryRecipient' => 'string']),
            new DistributedOperation('api_keys', 'revoke', '1.0', 'administrator', true, false, ['id' => 'string']),

            new DistributedOperation('authorization', 'snapshot', '1.0', 'runtime', false, false, []),
            new DistributedOperation('authorization', 'replace', '1.0', 'administrator', true, false,
                ['roles' => 'object', 'assignments' => 'object']),

            new DistributedOperation('admin_configuration', 'read', '1.0', 'runtime', false, false, []),
            new DistributedOperation('admin_configuration', 'update', '1.0', 'administrator', true, false,
                ['changes' => 'object']),

            new DistributedOperation('database_registry', 'read', '1.0', 'runtime', false, false, []),
            new DistributedOperation('database_registry', 'connection_capability', '1.0', 'runtime', false, false,
                ['databaseId' => 'nullable_string', 'purpose' => 'string']),
            new DistributedOperation('database_registry', 'save_server', '1.0', 'administrator', true, false,
                ['id' => 'string', 'name' => 'string', 'enabled' => 'bool', 'connectionEnvelope' => 'object']),
            new DistributedOperation('database_registry', 'save_database', '1.0', 'administrator', true, false,
                ['id' => 'string', 'name' => 'string', 'serverId' => 'string', 'enabled' => 'bool', 'catalogEnvelope' => 'object']),
            new DistributedOperation('database_registry', 'set_default', '1.0', 'administrator', true, false, ['id' => 'string']),
            new DistributedOperation('database_registry', 'delete_database_with_availability', '1.0', 'administrator', true, true,
                ['id' => 'string']),

            new DistributedOperation('database_availability', 'status', '1.0', 'runtime', false, false,
                [], ['databaseId' => 'nullable_string']),
            new DistributedOperation('database_availability', 'set', '1.0', 'administrator', true, false,
                ['available' => 'bool'], ['databaseId' => 'nullable_string']),
            new DistributedOperation('database_availability', 'forget', '1.0', 'administrator', true, false,
                ['databaseId' => 'string']),

            new DistributedOperation('application_runtime', 'status', '1.0', 'runtime', false, false, ['service' => 'string']),
            new DistributedOperation('application_runtime', 'control', '1.0', 'administrator', true, false,
                ['service' => 'string', 'command' => 'string']),
        ];
        $catalog = [];
        foreach ($definitions as $definition) $catalog[$definition->domain . '.' . $definition->name] = $definition;
        return $catalog;
    }

    public static function resolve(string $domain, string $operation): DistributedOperation
    {
        if (!in_array($domain, self::DOMAINS, true)) throw new DistributedProtocolException('domain_unsupported', false, false);
        $definition = self::all()[$domain . '.' . $operation] ?? null;
        if ($definition === null) throw new DistributedProtocolException('operation_unsupported', false, false);
        return $definition;
    }
}
