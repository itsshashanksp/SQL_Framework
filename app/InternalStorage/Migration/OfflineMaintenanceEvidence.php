<?php

require_once __DIR__ . '/../Authority/AuthorityRecord.php';
require_once __DIR__ . '/../Authority/AuthorityFileReader.php';
require_once __DIR__ . '/MigrationException.php';

/** Authenticated evidence issued by a trusted external process supervisor. */
final class OfflineMaintenanceEvidence
{
    public const FORMAT_VERSION = 1;
    public const WRITERS = ['admin', 'api', 'cliWriters', 'runtimeControl', 'scheduledBackup', 'sqlParser'];

    private function __construct(private readonly array $values, public readonly string $fingerprint) {}

    public static function signedJson(array $values, string $key): string
    {
        if (strlen($key) < 32) throw new MigrationException('maintenance_key_invalid');
        $values['formatVersion'] = self::FORMAT_VERSION;
        $values['algorithm'] = AuthorityRecord::ALGORITHM;
        $values['signature'] = hash_hmac('sha256', AuthorityRecord::canonicalJson($values), $key);
        return json_encode($values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    }

    public static function read(string $path, string $key, string $lockContents): self
    {
        if (strlen($key) < 32) throw new MigrationException('maintenance_key_invalid');
        try { $json = (new AuthorityFileReader())->read($path); $value = json_decode($json, true, 32, JSON_THROW_ON_ERROR); }
        catch (Throwable $exception) { throw new MigrationException('maintenance_evidence_invalid', $exception); }
        $fields = ['algorithm','expiresAt','formatVersion','issuedAt','lockFingerprint','ownershipId',
            'signature','sourceFingerprint','writers'];
        if (!is_array($value) || array_is_list($value) || self::keys($value) !== self::keys(array_fill_keys($fields, null))
            || $value['formatVersion'] !== self::FORMAT_VERSION || $value['algorithm'] !== AuthorityRecord::ALGORITHM
            || !self::identifier($value['ownershipId'], 32) || !self::identifier($value['lockFingerprint'], 64)
            || !self::identifier($value['sourceFingerprint'], 64) || !self::identifier($value['signature'], 64)
            || !hash_equals(hash('sha256', $lockContents), $value['lockFingerprint'])
            || !self::timestamp($value['issuedAt']) || !self::timestamp($value['expiresAt'])) {
            throw new MigrationException('maintenance_evidence_invalid');
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if (new DateTimeImmutable($value['issuedAt']) > $now || new DateTimeImmutable($value['expiresAt']) <= $now) {
            throw new MigrationException('maintenance_evidence_expired');
        }
        if (!is_array($value['writers']) || array_is_list($value['writers'])
            || self::keys($value['writers']) !== self::WRITERS) {
            throw new MigrationException('writer_evidence_incomplete');
        }
        foreach ($value['writers'] as $writer) {
            if (!is_array($writer) || array_keys($writer) !== ['observedAt', 'proof', 'state']
                || $writer['state'] !== 'stopped' || !self::timestamp($writer['observedAt'])
                || !self::identifier($writer['proof'], 64)) {
                throw new MigrationException('writer_evidence_invalid');
            }
        }
        $signature = $value['signature']; unset($value['signature']);
        if (!hash_equals(hash_hmac('sha256', AuthorityRecord::canonicalJson($value), $key), $signature)) {
            throw new MigrationException('maintenance_evidence_authentication_failed');
        }
        $value['signature'] = $signature;
        return new self($value, hash('sha256', $json));
    }

    public function ownershipId(): string { return $this->values['ownershipId']; }
    public function sourceFingerprint(): string { return $this->values['sourceFingerprint']; }

    private static function keys(array $value): array { $keys=array_keys($value); sort($keys); return $keys; }
    private static function identifier(mixed $value, int $length): bool { return is_string($value) && preg_match('/^[a-f0-9]{'.$length.'}$/D', $value) === 1; }
    private static function timestamp(mixed $value): bool { try { return is_string($value) && (new DateTimeImmutable($value))->format(DATE_ATOM)===$value; } catch (Throwable) { return false; } }
}
