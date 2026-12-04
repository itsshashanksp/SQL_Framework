<?php

require_once dirname(__DIR__) . '/InternalStorageException.php';

/** Strict value object for an authenticated, external deployment binding. */
final class AuthorityRecord
{
    public const FORMAT_VERSION = 1;
    public const ALGORITHM = 'HMAC-SHA256';
    private const FIELDS = ['formatVersion', 'authorityId', 'databaseId', 'installationId',
        'schemaVersion', 'minimumStorageGeneration', 'state', 'activatedAt',
        'previousAuthorityId', 'algorithm', 'signature'];

    private function __construct(private readonly array $values) {}

    public static function parse(string $json): self
    {
        if ($json === '' || str_contains($json, "\0")) throw new InternalStorageException('authority_record_malformed');
        self::assertNoDuplicateFields($json);
        try { $values = json_decode($json, true, 32, JSON_THROW_ON_ERROR); }
        catch (Throwable $exception) { throw new InternalStorageException('authority_record_malformed', $exception); }
        if (!is_array($values) || array_is_list($values) || !self::sameKeys($values, self::FIELDS)) {
            throw new InternalStorageException('authority_record_fields_invalid');
        }
        if (($values['formatVersion'] ?? null) !== self::FORMAT_VERSION) {
            throw new InternalStorageException('authority_record_version_unsupported');
        }
        if (($values['algorithm'] ?? null) !== self::ALGORITHM) {
            throw new InternalStorageException('authority_algorithm_unsupported');
        }
        if (!self::identifier($values['authorityId'] ?? null, 32)
            || !self::identifier($values['databaseId'] ?? null, 64)
            || !self::identifier($values['installationId'] ?? null, 64)
            || !is_int($values['schemaVersion'] ?? null) || $values['schemaVersion'] < 1
            || !is_int($values['minimumStorageGeneration'] ?? null) || $values['minimumStorageGeneration'] < 0
            || ($values['state'] ?? null) !== 'active'
            || !self::timestamp($values['activatedAt'] ?? null)
            || ($values['previousAuthorityId'] !== null && !self::identifier($values['previousAuthorityId'], 32))
            || !self::identifier($values['signature'] ?? null, 64)) {
            throw new InternalStorageException('authority_record_invalid');
        }
        return new self($values);
    }

    public function authorityId(): string { return $this->values['authorityId']; }
    public function databaseId(): string { return $this->values['databaseId']; }
    public function installationId(): string { return $this->values['installationId']; }
    public function schemaVersion(): int { return $this->values['schemaVersion']; }
    public function minimumStorageGeneration(): int { return $this->values['minimumStorageGeneration']; }
    public function state(): string { return $this->values['state']; }
    public function activatedAt(): string { return $this->values['activatedAt']; }
    public function signature(): string { return $this->values['signature']; }

    public function authenticatedPayload(): string
    {
        $payload = $this->values;
        unset($payload['signature']);
        return self::canonicalJson($payload);
    }

    /** Test/publication-phase utility; this phase never writes the result. */
    public static function canonicalJson(array $value): string
    {
        $canonical = self::canonicalize($value);
        try {
            return json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            throw new InternalStorageException('authority_record_malformed', $exception);
        }
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        foreach ($value as $key => $child) $value[$key] = self::canonicalize($child);
        return $value;
    }

    private static function sameKeys(array $value, array $expected): bool
    {
        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        sort($expected, SORT_STRING);
        return $keys === $expected;
    }

    private static function identifier(mixed $value, int $length): bool
    {
        return is_string($value) && strlen($value) === $length
            && preg_match('/^[a-f0-9]+$/D', $value) === 1;
    }

    private static function timestamp(mixed $value): bool
    {
        if (!is_string($value) || $value === '') return false;
        try { return (new DateTimeImmutable($value))->format(DATE_ATOM) === $value; }
        catch (Throwable) { return false; }
    }

    private static function assertNoDuplicateFields(string $json): void
    {
        if (preg_match_all('/"((?:\\\\.|[^"\\\\])*)"\s*:/u', $json, $matches) === false) {
            throw new InternalStorageException('authority_record_malformed');
        }
        $seen = [];
        foreach ($matches[1] as $encoded) {
            try { $field = json_decode('"' . $encoded . '"', true, 2, JSON_THROW_ON_ERROR); }
            catch (Throwable $exception) { throw new InternalStorageException('authority_record_malformed', $exception); }
            if (!is_string($field) || isset($seen[$field])) {
                throw new InternalStorageException('authority_record_ambiguous');
            }
            $seen[$field] = true;
        }
    }
}
