<?php

require_once __DIR__ . '/../../Backup/BackupOperations.php';
require_once __DIR__ . '/../../Backup/BackupRecoveryService.php';
require_once __DIR__ . '/../../Backup/BackupSchedule.php';
require_once __DIR__ . '/../../Requests/ApiRequestException.php';
require_once __DIR__ . '/../Backup/ActiveSqliteBackupManager.php';

/**
 * Explicit inactive orchestration. JSON is a transparent delegate; SQLite
 * reuses encrypted format-6 archives and publishes only staged recovery data.
 */
final class BackendAwareBackupOperations implements BackupOperations
{
    private $operatorApproval;

    public function __construct(
        private readonly string $backend,
        private readonly ?BackupOperations $json = null,
        private readonly ?ActiveSqliteBackupManager $sqlite = null,
        private readonly ?ActiveSqliteBackupRequest $backupRequest = null,
        private readonly ?ActiveSqliteRestoreRequest $restoreRequest = null,
        private readonly ?string $directory = null,
        private readonly array $schedule = ['enabled'=>false, 'frequency'=>'daily', 'time'=>'02:00', 'retention'=>7],
        ?callable $operatorApproval = null
    ) {
        if (!in_array($backend, ['json', 'sqlite'], true)) {
            throw new InvalidArgumentException('Backup backend is invalid.');
        }
        if ($backend === 'json' && $json === null) throw new InvalidArgumentException('JSON backup delegate is required.');
        if ($backend === 'sqlite' && ($sqlite === null || $backupRequest === null || $restoreRequest === null
            || !is_string($directory) || $directory === '')) {
            throw new InvalidArgumentException('SQLite backup dependencies are incomplete.');
        }
        BackupSchedule::validate($schedule);
        $this->operatorApproval = $operatorApproval;
    }

    public function create(string $trigger = 'manual', string $createdBy = 'user'): array
    {
        if ($this->backend === 'json') return $this->json->create($trigger, $createdBy);
        if (!in_array($trigger, ['manual', 'scheduled'], true)
            || !in_array($createdBy, ['user', 'scheduler'], true)
            || ($trigger === 'scheduled' && !$this->schedule['enabled'])) {
            throw new ApiRequestException('Backup request is not permitted.', 'BACKUP_REQUEST_INVALID', [], 409);
        }
        $this->ensureDirectory($this->directory);
        $id = bin2hex(random_bytes(16));
        $path = $this->directory . DIRECTORY_SEPARATOR . 'backup-' . $id . '.gsb';
        try {
            $result = $this->sqlite->create($this->backupRequest, $path, $id);
            $this->applyRetention($path);
            return $this->summary($result, basename($path), $trigger, $createdBy);
        } catch (Throwable $exception) {
            throw new ApiRequestException('SQLite backup could not be created.', 'SQLITE_BACKUP_CREATION_FAILED', [], 500);
        }
    }

    public function history(): array
    {
        if ($this->backend === 'json') return $this->json->history();
        if (!is_dir($this->directory)) return [];
        $history = [];
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . 'backup-*.gsb') ?: [] as $path) {
            if (!is_file($path)) continue;
            try {
                $result = $this->sqlite->verify($path, $this->restoreRequest);
                $history[] = $this->summary($result, basename($path), 'unknown', null);
            } catch (Throwable) {
                $history[] = ['recoveryPointId'=>null, 'filename'=>basename($path), 'verification'=>'invalid',
                    'authenticity'=>'invalid', 'formatVersion'=>null, 'size'=>max(0, (int) @filesize($path))];
            }
        }
        usort($history, static fn (array $left,array $right):int=>strcmp((string)($right['filename']??''),(string)($left['filename']??'')));
        return $history;
    }

    public function download(string $recoveryPointId): array
    {
        if ($this->backend === 'json') return $this->json->download($recoveryPointId);
        $path = $this->archivePath($recoveryPointId);
        try {$this->sqlite->verify($path, $this->restoreRequest);}
        catch (Throwable) {throw new ApiRequestException('Recovery point is invalid.', 'BACKUP_VERIFICATION_FAILED', [], 422);}
        $archive = @file_get_contents($path);
        if (!is_string($archive)) throw new ApiRequestException('Recovery point is unavailable.', 'BACKUP_UNAVAILABLE', [], 404);
        return ['filename'=>basename($path), 'mediaType'=>'application/octet-stream',
            'archive'=>base64_encode($archive), 'recoveryPointId'=>$recoveryPointId];
    }

    public function previewUpload(string $filename, string $encodedArchive): array
    {
        if ($this->backend === 'json') return $this->json->previewUpload($filename, $encodedArchive);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,180}[.]gsb$/D', $filename) !== 1) {
            throw new ApiRequestException('Invalid SQLite backup.', 'INVALID_BACKUP_UPLOAD', [], 422);
        }
        $contents = base64_decode($encodedArchive, true);
        if (!is_string($contents) || $contents === '' || strlen($contents) > 128 * 1024 * 1024) {
            throw new ApiRequestException('Invalid SQLite backup.', 'INVALID_BACKUP_UPLOAD', [], 422);
        }
        $uploads = $this->directory . DIRECTORY_SEPARATOR . '.restore-uploads';$this->ensureDirectory($uploads);
        $token = bin2hex(random_bytes(24));$path = $uploads . DIRECTORY_SEPARATOR . $token . '.gsb';
        $handle = @fopen($path, 'x+b');
        if ($handle === false) throw new ApiRequestException('Restore staging is unavailable.', 'RESTORE_STAGING_UNAVAILABLE', [], 503);
        try {
            @chmod($path,0600);
            $offset=0;$length=strlen($contents);
            while($offset<$length){$written=fwrite($handle,substr($contents,$offset));if($written===false||$written===0)throw new RuntimeException('write failed');$offset+=$written;}
            if(!fflush($handle)||(function_exists('fsync')&&!fsync($handle)))throw new RuntimeException('write failed');
        }
        catch(Throwable){fclose($handle);@unlink($path);throw new ApiRequestException('Restore staging is unavailable.','RESTORE_STAGING_UNAVAILABLE',[],503);}
        fclose($handle);
        try {$verified = $this->sqlite->verify($path, $this->restoreRequest);}
        catch (Throwable) {@unlink($path);throw new ApiRequestException('Invalid SQLite backup.','BACKUP_VERIFICATION_FAILED',[],422);}
        return ['uploadToken'=>$token, 'selectedFilename'=>$filename, 'recoveryPointId'=>$verified['backupId'],
            'formatVersion'=>$verified['formatVersion'], 'verification'=>'valid', 'activationPerformed'=>false];
    }

    public function restore(string $uploadToken, bool $confirmed): array
    {
        if ($this->backend === 'json') return $this->json->restore($uploadToken, $confirmed);
        if (!$confirmed) throw new ApiRequestException('Explicit restore confirmation is required.', 'RESTORE_CONFIRMATION_REQUIRED', [], 409);
        if (preg_match('/^[a-f0-9]{48}$/D', $uploadToken) !== 1) throw new ApiRequestException('Restore upload is unavailable.', 'RESTORE_UPLOAD_UNAVAILABLE', [], 404);
        $source = $this->directory . DIRECTORY_SEPARATOR . '.restore-uploads' . DIRECTORY_SEPARATOR . $uploadToken . '.gsb';
        if (!is_file($source)) throw new ApiRequestException('Restore upload is unavailable.', 'RESTORE_UPLOAD_UNAVAILABLE', [], 404);
        try {$verified = $this->sqlite->verify($source, $this->restoreRequest);}
        catch (Throwable) {throw new ApiRequestException('Invalid SQLite backup.', 'BACKUP_VERIFICATION_FAILED', [], 422);}
        if (!is_callable($this->operatorApproval) || ($this->operatorApproval)($verified) !== true) {
            throw new ApiRequestException('Operator recovery approval is required.', 'RECOVERY_OPERATOR_APPROVAL_REQUIRED', [], 409);
        }
        $stagingRoot = $this->directory . DIRECTORY_SEPARATOR . '.staged-recovery';$this->ensureDirectory($stagingRoot);
        $destination = $stagingRoot . DIRECTORY_SEPARATOR . $uploadToken;
        $result = $this->sqlite->stageRestore($source, $destination, $this->restoreRequest);
        return $result + ['operatorApproved'=>true, 'operationalActivationPerformed'=>false];
    }

    public function health(): array
    {
        if ($this->backend === 'json') return $this->json->health();
        $parent = is_string($this->directory) ? dirname($this->directory) : '';
        if (!is_dir($this->directory)) return is_dir($parent) && is_writable($parent)
            ? ['status'=>'not_configured','category'=>'no_backups','backend'=>'sqlite','formatVersion'=>ActiveSqliteBackupManager::FORMAT_VERSION]
            : ['status'=>'unhealthy','category'=>'storage_unavailable','backend'=>'sqlite'];
        if (!is_readable($this->directory) || !is_writable($this->directory)) return ['status'=>'unhealthy','category'=>'storage_unavailable','backend'=>'sqlite'];
        $history = $this->history();$latest = $history[0] ?? null;
        if ($latest === null) return ['status'=>'not_configured','category'=>'no_backups','backend'=>'sqlite','formatVersion'=>ActiveSqliteBackupManager::FORMAT_VERSION];
        return ($latest['verification'] ?? null) === 'valid'
            ? ['status'=>'healthy','category'=>'verified','backend'=>'sqlite','formatVersion'=>ActiveSqliteBackupManager::FORMAT_VERSION,'latestRecoveryPointId'=>$latest['recoveryPointId']]
            : ['status'=>'unhealthy','category'=>'verification_failed','backend'=>'sqlite','formatVersion'=>ActiveSqliteBackupManager::FORMAT_VERSION];
    }

    public function scheduleInformation(): array
    {
        if ($this->backend === 'json') return $this->json->scheduleInformation();
        return ['configuration'=>$this->schedule,'lastBackup'=>$this->history()[0]??null,
            'lastScheduledAttempt'=>null,'nextBackupAt'=>null,'backend'=>'sqlite'];
    }

    private function summary(array $result,string $filename,string $trigger,?string $createdBy):array
    {
        return ['recoveryPointId'=>$result['backupId'],'filename'=>$filename,'createdAt'=>gmdate(DATE_ATOM),
            'size'=>max(0,(int)@filesize($this->directory.DIRECTORY_SEPARATOR.$filename)),
            'formatVersion'=>$result['formatVersion'],'verification'=>'valid','authenticity'=>'valid',
            'trigger'=>$trigger,'type'=>$trigger,'createdBy'=>$createdBy,'storageGeneration'=>$result['storageGeneration'],
            'encrypted'=>true,'backend'=>'sqlite'];
    }

    private function archivePath(string $id):string
    {
        if(preg_match('/^[a-f0-9]{32}$/D',$id)!==1)throw new ApiRequestException('Recovery point was not found.','BACKUP_NOT_FOUND',[],404);
        $path=$this->directory.DIRECTORY_SEPARATOR.'backup-'.$id.'.gsb';if(!is_file($path))throw new ApiRequestException('Recovery point was not found.','BACKUP_NOT_FOUND',[],404);return $path;
    }

    private function applyRetention(string $newest):void
    {
        $valid=[];foreach(glob($this->directory.DIRECTORY_SEPARATOR.'backup-*.gsb')?:[]as$path){try{$this->sqlite->verify($path,$this->restoreRequest);$valid[]=$path;}catch(Throwable){}}
        usort($valid,static function(string$a,string$b)use($newest):int{if($a===$newest)return-1;if($b===$newest)return 1;$time=filemtime($b)<=>filemtime($a);return$time!==0?$time:strcmp($b,$a);});foreach(array_slice($valid,$this->schedule['retention'])as$path)@unlink($path);
    }

    private function ensureDirectory(string $path):void
    {
        if(!is_dir($path)&&!@mkdir($path,0700,true)&&!is_dir($path))throw new ApiRequestException('Backup storage is unavailable.','BACKUP_STORAGE_UNAVAILABLE',[],503);@chmod($path,0700);
    }
}
