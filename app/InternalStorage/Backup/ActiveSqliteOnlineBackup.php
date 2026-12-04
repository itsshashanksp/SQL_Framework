<?php

require_once __DIR__ . '/SqliteBackupException.php';

/** Active snapshot policy: SQLite online backup with bounded busy retries. */
final class ActiveSqliteOnlineBackup
{
    public const BUSY_TIMEOUT_MILLISECONDS=5000;
    public const MAX_ATTEMPTS=3;
    public function snapshot(string $sourcePath,string $destinationPath):void
    {
        $last=null;
        for($attempt=1;$attempt<=self::MAX_ATTEMPTS;$attempt++){
            try{$this->attempt($sourcePath,$destinationPath);return;}
            catch(SqliteBackupException $e){$last=$e;@unlink($destinationPath);if($attempt===self::MAX_ATTEMPTS)throw $e;usleep(50000*$attempt);}
        }
        throw $last??new SqliteBackupException('active_sqlite_online_backup_failed');
    }
    private function attempt(string $sourcePath,string $destinationPath):void
    {
        if(!class_exists('SQLite3')||!method_exists('SQLite3','backup'))throw new SqliteBackupException('sqlite_online_backup_unavailable');
        if(!is_file($sourcePath)||!is_readable($sourcePath)||is_link($sourcePath))throw new SqliteBackupException('backup_source_unavailable');
        if(file_exists($destinationPath))throw new SqliteBackupException('snapshot_destination_exists');
        $source=null;$destination=null;$complete=false;
        try{
            $source=new SQLite3($sourcePath,SQLITE3_OPEN_READONLY);$source->enableExceptions(true);$source->busyTimeout(self::BUSY_TIMEOUT_MILLISECONDS);
            $destination=new SQLite3($destinationPath,SQLITE3_OPEN_READWRITE|SQLITE3_OPEN_CREATE);$destination->enableExceptions(true);$destination->busyTimeout(self::BUSY_TIMEOUT_MILLISECONDS);@chmod($destinationPath,0600);
            if(!$source->backup($destination))throw new SqliteBackupException('active_sqlite_online_backup_failed');
            $destination->close();$destination=null;$source->close();$source=null;@chmod($destinationPath,0600);
            if(PHP_OS_FAMILY!=='Windows'&&((@fileperms($destinationPath)&0077)!==0))throw new SqliteBackupException('snapshot_permissions_unsafe');
            $stream=@fopen($destinationPath,'rb');if($stream===false)throw new SqliteBackupException('active_snapshot_flush_failed');
            try{if(function_exists('fsync')&&!fsync($stream))throw new SqliteBackupException('active_snapshot_flush_failed');}finally{fclose($stream);}
            $complete=true;
        }catch(SqliteBackupException $e){throw $e;}catch(Throwable $e){throw new SqliteBackupException('active_sqlite_online_backup_failed',$e);}
        finally{if($destination instanceof SQLite3)$destination->close();if($source instanceof SQLite3)$source->close();if(!$complete)@unlink($destinationPath);}
    }
}
