<?php

require_once __DIR__ . '/../Authority/AuthorityRecord.php';
require_once __DIR__ . '/../Authority/AuthorityFileReader.php';
require_once __DIR__ . '/../Publication/ExclusiveFilePublisher.php';
require_once __DIR__ . '/MigrationSourceSet.php';

/** Signed external binding between the offline source, destination, and owner. */
final class OfflineMigrationAttestation
{
    public const FORMAT_VERSION = 1;

    public static function publish(string $path, array $values, string $key): array
    {
        $json = self::signedJson($values, $key);
        $publication = (new ExclusiveFilePublisher())->publish($path, $json);
        return [...$publication, 'pathFingerprint'=>hash('sha256', $path)];
    }

    public static function signedJson(array $values, string $key): string
    {
        if (strlen($key) < 32) throw new MigrationException('attestation_key_invalid');
        $values['formatVersion'] = self::FORMAT_VERSION;
        $values['algorithm'] = AuthorityRecord::ALGORITHM;
        $values['signature'] = hash_hmac('sha256', AuthorityRecord::canonicalJson($values), $key);
        return json_encode($values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    }

    public static function validateFile(string $path, string $key): array
    {
        if (strlen($key) < 32) throw new MigrationException('attestation_key_invalid');
        try { $json=(new AuthorityFileReader())->read($path); $v=json_decode($json,true,32,JSON_THROW_ON_ERROR); }
        catch (Throwable $exception) { throw new MigrationException('attestation_invalid', $exception); }
        $fields=['algorithm','completedAt','databaseId','destinationVerification','domainFingerprints',
            'formatVersion','installationId','maintenanceEvidenceFingerprint','migrationId','signature',
            'sourceFingerprint','sourceVerification'];
        $keys=array_keys(is_array($v)?$v:[]); sort($keys); sort($fields);
        if (!is_array($v) || array_is_list($v) || $keys!==$fields || $v['formatVersion']!==self::FORMAT_VERSION
            || $v['algorithm']!==AuthorityRecord::ALGORITHM || $v['sourceVerification']!=='verified'
            || $v['destinationVerification']!=='verified' || !self::id($v['migrationId'],32)
            || !self::id($v['sourceFingerprint'],64) || !self::id($v['databaseId'],64)
            || !self::id($v['installationId'],64) || !self::id($v['maintenanceEvidenceFingerprint'],64)
            || !self::id($v['signature'],64) || !self::timestamp($v['completedAt'])
            || !is_array($v['domainFingerprints']) || array_keys($v['domainFingerprints'])!==MigrationSourceSet::DOMAINS) {
            throw new MigrationException('attestation_invalid');
        }
        foreach ($v['domainFingerprints'] as $fingerprint) if (!self::id($fingerprint,64)) throw new MigrationException('attestation_invalid');
        $signature=$v['signature']; unset($v['signature']);
        if (!hash_equals(hash_hmac('sha256', AuthorityRecord::canonicalJson($v), $key),$signature)) {
            throw new MigrationException('attestation_authentication_failed');
        }
        $v['signature']=$signature; $v['fingerprint']=hash('sha256',$json); return $v;
    }

    private static function id(mixed $v,int $length): bool { return is_string($v)&&preg_match('/^[a-f0-9]{'.$length.'}$/D',$v)===1; }
    private static function timestamp(mixed $v): bool { try{return is_string($v)&&(new DateTimeImmutable($v))->format(DATE_ATOM)===$v;}catch(Throwable){return false;} }
}
