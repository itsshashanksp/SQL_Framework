<?php

/** Optional SQLite schema migration for databases predating API-key expiration. */
final class ApiKeyExpirationMigrationCandidate
{
    public static function apply(PDO $connection):void
    {
        if(self::present($connection))return;
        $connection->exec('BEGIN IMMEDIATE');
        try{$connection->exec('ALTER TABLE api_keys ADD COLUMN expires_at TEXT');$connection->exec('COMMIT');}
        catch(Throwable $e){if($connection->inTransaction())$connection->exec('ROLLBACK');throw$e;}
    }
    public static function present(PDO $connection):bool
    {foreach($connection->query('PRAGMA table_info(api_keys)')->fetchAll(PDO::FETCH_ASSOC)as$column)if(($column['name']??null)==='expires_at')return true;return false;}
}
