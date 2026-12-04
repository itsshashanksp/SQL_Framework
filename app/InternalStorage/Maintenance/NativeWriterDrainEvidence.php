<?php

require_once __DIR__ . '/../Authority/AuthorityRecord.php';
require_once __DIR__ . '/../InternalStorageException.php';
require_once __DIR__ . '/StandaloneWriterDrainEvidence.php';

/** Authenticated native-host evidence. It authorizes nothing by itself. */
final class NativeWriterDrainEvidence
{
    public const FORMAT_VERSION = 1;

    private function __construct(
        public readonly string $classification,
        public readonly string $fingerprint,
        private readonly array $values
    ) {}

    public static function signedJson(array $values, string $key): string
    {
        if (strlen($key) < 32) {
            throw new InternalStorageException('writer_drain_key_invalid');
        }
        $values['formatVersion'] = self::FORMAT_VERSION;
        $values['algorithm'] = AuthorityRecord::ALGORITHM;
        $values['signature'] = hash_hmac('sha256', AuthorityRecord::canonicalJson($values), $key);
        return json_encode($values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            . PHP_EOL;
    }

    public static function validate(
        string $json,
        string $key,
        array $expected,
        array $trustedIssuers,
        bool $requireProduction = true,
        ?DateTimeImmutable $at = null
    ): self {
        if (strlen($key) < 32) {
            throw new InternalStorageException('writer_drain_key_invalid');
        }
        try {
            $values = json_decode($json, true, 48, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            throw new InternalStorageException('native_writer_drain_evidence_invalid', $exception);
        }
        $fields = [
            'algorithm', 'barrier', 'classification', 'databaseId', 'deploymentId', 'drainStatus',
            'expiresAt', 'fileHandles', 'formatVersion', 'hostId', 'installationId', 'issuedAt',
            'issuerId', 'maintenanceGeneration', 'maintenanceRequestId', 'platform', 'signature',
            'verificationResult', 'workers',
        ];
        $keys = array_keys(is_array($values) ? $values : []);
        sort($fields);
        sort($keys);
        if (!is_array($values)
            || array_is_list($values)
            || $keys !== $fields
            || $values['formatVersion'] !== self::FORMAT_VERSION
            || $values['algorithm'] !== AuthorityRecord::ALGORITHM
            || !in_array($values['classification'], ['synthetic', 'native_disposable', 'production'], true)
            || !in_array($values['platform'], ['windows', 'linux'], true)
            || $values['drainStatus'] !== 'drained'
            || $values['verificationResult'] !== 'verified') {
            throw new InternalStorageException('native_writer_drain_evidence_invalid');
        }
        foreach ([
            'deploymentId'=>64,
            'installationId'=>64,
            'databaseId'=>64,
            'hostId'=>64,
            'issuerId'=>64,
            'maintenanceRequestId'=>32,
        ] as $field => $length) {
            if (!self::id($values[$field] ?? null, $length)) {
                throw new InternalStorageException('native_writer_drain_evidence_invalid');
            }
        }
        if (!in_array($values['issuerId'], $trustedIssuers, true)) {
            throw new InternalStorageException('native_writer_drain_issuer_untrusted');
        }
        if (!is_int($values['maintenanceGeneration'])
            || $values['maintenanceGeneration'] < 1
            || !self::time($values['issuedAt'])
            || !self::time($values['expiresAt'])) {
            throw new InternalStorageException('native_writer_drain_evidence_invalid');
        }
        self::validateBarrier($values['barrier'] ?? null);
        self::validateWorkers($values['workers'] ?? null);
        self::validateHandles($values['fileHandles'] ?? null);

        $now = $at ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if (new DateTimeImmutable($values['issuedAt']) > $now
            || new DateTimeImmutable($values['expiresAt']) <= $now) {
            throw new InternalStorageException('writer_drain_evidence_expired');
        }
        foreach ([
            'deploymentId', 'installationId', 'databaseId', 'hostId',
            'maintenanceRequestId', 'platform',
        ] as $field) {
            if (!isset($expected[$field])
                || !is_string($expected[$field])
                || !hash_equals($expected[$field], (string)$values[$field])) {
                throw new InternalStorageException('writer_drain_evidence_binding_mismatch');
            }
        }
        if (($expected['maintenanceGeneration'] ?? null) !== $values['maintenanceGeneration']) {
            throw new InternalStorageException('writer_drain_generation_mismatch');
        }
        $signature = $values['signature'];
        unset($values['signature']);
        $authenticated = hash_hmac('sha256', AuthorityRecord::canonicalJson($values), $key);
        if (!hash_equals($authenticated, (string)$signature)) {
            throw new InternalStorageException('writer_drain_evidence_authentication_failed');
        }
        if ($requireProduction && $values['classification'] !== 'production') {
            throw new InternalStorageException('writer_drain_evidence_not_production');
        }
        return new self(
            $values['classification'],
            hash('sha256', AuthorityRecord::canonicalJson($values)),
            $values
        );
    }

    private static function validateBarrier(mixed $barrier): void
    {
        if (!is_array($barrier)
            || array_keys($barrier) !== ['activeWriters', 'admissionsBlocked', 'fingerprint', 'sealedAt']
            || $barrier['activeWriters'] !== 0
            || $barrier['admissionsBlocked'] !== true
            || !self::id($barrier['fingerprint'] ?? null, 64)
            || !self::time($barrier['sealedAt'] ?? null)) {
            throw new InternalStorageException('native_writer_exclusion_unverified');
        }
    }

    private static function validateWorkers(mixed $workers): void
    {
        $workerKeys = array_keys(is_array($workers) ? $workers : []);
        sort($workerKeys);
        $required = StandaloneWriterDrainEvidence::WORKER_CLASSES;
        sort($required);
        if ($workerKeys !== $required) {
            throw new InternalStorageException('writer_drain_worker_set_unknown');
        }
        foreach ($workers as $worker) {
            if (!is_array($worker)
                || array_keys($worker) !== ['active', 'observable', 'proof']
                || $worker['active'] !== 0
                || $worker['observable'] !== true
                || !self::id($worker['proof'] ?? null, 64)) {
                throw new InternalStorageException('writer_drain_active_or_unknown');
            }
        }
    }

    private static function validateHandles(mixed $handles): void
    {
        if (!is_array($handles)
            || array_keys($handles) !== ['database', 'observedAt', 'proof', 'shm', 'wal']
            || $handles['database'] !== 0
            || $handles['wal'] !== 0
            || $handles['shm'] !== 0
            || !self::time($handles['observedAt'] ?? null)
            || !self::id($handles['proof'] ?? null, 64)) {
            throw new InternalStorageException('native_writer_file_handles_unknown');
        }
    }

    private static function id(mixed $value, int $length): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{' . $length . '}$/D', $value) === 1;
    }

    private static function time(mixed $value): bool
    {
        try {
            return is_string($value) && (new DateTimeImmutable($value))->format(DATE_ATOM) === $value;
        } catch (Throwable) {
            return false;
        }
    }
}
