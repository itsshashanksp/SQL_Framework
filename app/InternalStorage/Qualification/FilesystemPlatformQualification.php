<?php

require_once __DIR__ . '/QualificationResult.php';
require_once dirname(__DIR__) . '/Activation/SyntheticActivationEnvironment.php';

final class FilesystemQualificationRequest
{
    public function __construct(public readonly SyntheticActivationEnvironment $environment,public readonly string $directory,
        public readonly string $targetPlatform,public readonly array $operatorEvidence=[])
    {
        $environment->assertPath($directory,true);
        if(!in_array($targetPlatform,['linux_php_fpm','apache_php','windows_iis'],true))throw new InternalStorageException('filesystem_qualification_platform_invalid');
    }
}

/** Non-destructive checks use operation-owned files only and clean them before return. */
final class FilesystemPlatformQualifier
{
    public function qualify(FilesystemQualificationRequest $request):QualificationResult
    {
        $checks=[];$directory=realpath($request->directory);
        if($directory===false||!is_dir($directory)||is_link($request->directory))return new QualificationResult([
            new QualificationCheck('filesystem.path',QualificationCheck::BLOCKED,'filesystem_path_unsafe')]);
        $symlinkSafe=true;$current=$directory;while($current!==$request->environment->root){if(is_link($current)){$symlinkSafe=false;break;}$parent=dirname($current);if($parent===$current)break;$current=$parent;}
        $checks[]=new QualificationCheck('filesystem.symlink_defense',$symlinkSafe?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,$symlinkSafe?'symlink_ancestors_absent':'symlink_ancestor_detected');
        $isWsl=$this->isWsl();
        if($request->targetPlatform==='windows_iis'&&PHP_OS_FAMILY!=='Windows'){
            $checks[]=new QualificationCheck('platform.windows_iis',QualificationCheck::UNSUPPORTED_PLATFORM,$isWsl?'wsl_does_not_qualify_windows_iis':'windows_iis_checks_unavailable');
        }else{$checks[]=new QualificationCheck('platform.current',QualificationCheck::VERIFIED,'target_platform_matches_runtime');}
        if(PHP_OS_FAMILY!=='Windows'){$permissions=@fileperms($directory);$owner=@fileowner($directory);$effective=function_exists('posix_geteuid')?posix_geteuid():getmyuid();$safe=is_int($permissions)&&($permissions&0077)===0&&is_int($owner)&&$owner===$effective;
            $checks[]=new QualificationCheck('filesystem.permissions',$safe?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,$safe?'owner_permissions_verified':'owner_permissions_unsafe');}
        else{$checks[]=$this->evidence('filesystem.ntfs_acl',$request->operatorEvidence,'ntfsAclQualified');}
        $checks[]=new QualificationCheck('sqlite.extensions',extension_loaded('pdo_sqlite')&&extension_loaded('sqlite3')?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,
            extension_loaded('pdo_sqlite')&&extension_loaded('sqlite3')?'sqlite_extensions_verified':'sqlite_extensions_missing');
        array_push($checks,...$this->exercise($directory));
        foreach(['localFilesystemQualified'=>'local_filesystem','antivirusQualified'=>'antivirus_interference',
            'backupAgentQualified'=>'backup_agent_interference','openHandleQualified'=>'open_handle_behavior'] as $field=>$id)$checks[]=$this->evidence('filesystem.'.$id,$request->operatorEvidence,$field);
        foreach(['diskFullTest'=>'disk_full','powerLossTest'=>'power_loss','abruptTerminationTest'=>'abrupt_termination'] as $field=>$id)$checks[]=$this->evidence('durability.'.$id,$request->operatorEvidence,$field);
        if($request->targetPlatform==='windows_iis'){$checks[]=$this->evidence('platform.iis_pool_identity',$request->operatorEvidence,'iisPoolIdentityQualified');
            $checks[]=$this->evidence('filesystem.windows_directory_durability',$request->operatorEvidence,'windowsDirectoryDurabilityQualified');}
        return new QualificationResult($checks);
    }
    private function exercise(string $directory):array
    {
        $root=$directory.'/.qualification-'.bin2hex(random_bytes(8));if(!@mkdir($root,0700))return [new QualificationCheck('filesystem.operation',QualificationCheck::BLOCKED,'qualification_temporary_directory_failed')];
        $checks=[];try{
            $source=$root.'/source';$destination=$root.'/destination';$h=@fopen($source,'x+b');$fileSync=false;
            if($h!==false){$fileSync=fwrite($h,'qualification')===13&&fflush($h)&&(!function_exists('fsync')||fsync($h));fclose($h);}
            $checks[]=new QualificationCheck('filesystem.file_sync',$fileSync?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,$fileSync?'file_sync_verified':'file_sync_failed');
            $published=@link($source,$destination);$collision=!@link($source,$destination);
            $checks[]=new QualificationCheck('filesystem.no_replace',$published&&$collision?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,$published&&$collision?'no_replace_verified':'no_replace_failed');
            $directorySync=false;if(PHP_OS_FAMILY!=='Windows'){$dh=@fopen($root,'rb');if($dh!==false){$directorySync=!function_exists('fsync')||@fsync($dh);fclose($dh);}}
            $checks[]=new QualificationCheck('filesystem.directory_sync',PHP_OS_FAMILY==='Windows'?QualificationCheck::REQUIRES_OPERATOR_EVIDENCE:($directorySync?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED),
                PHP_OS_FAMILY==='Windows'?'directory_sync_platform_evidence_required':($directorySync?'directory_sync_verified':'directory_sync_failed'));
            if(class_exists('SQLite3')){$db=$root.'/wal.sqlite';$sqlite=new SQLite3($db,SQLITE3_OPEN_READWRITE|SQLITE3_OPEN_CREATE);$sqlite->enableExceptions(true);$mode=strtolower((string)$sqlite->querySingle('PRAGMA journal_mode=WAL'));
                $sqlite->exec('CREATE TABLE qualification(id INTEGER PRIMARY KEY,value TEXT NOT NULL)');$sqlite->exec("INSERT INTO qualification(value) VALUES('ok')");
                $second=new SQLite3($db,SQLITE3_OPEN_READWRITE);$second->enableExceptions(true);$second->busyTimeout(50);$sqlite->exec('BEGIN IMMEDIATE');$locked=false;$secondStarted=false;
                try{$second->exec('BEGIN IMMEDIATE');$secondStarted=true;}catch(Throwable){$locked=true;}finally{if($secondStarted)$second->exec('ROLLBACK');$sqlite->exec('ROLLBACK');$second->close();$sqlite->close();}
                $walOk=$mode==='wal'&&$locked;$checks[]=new QualificationCheck('sqlite.wal_locking',$walOk?QualificationCheck::VERIFIED:QualificationCheck::BLOCKED,$walOk?'wal_locking_verified':'wal_locking_failed');}
            else{$checks[]=new QualificationCheck('sqlite.wal_locking',QualificationCheck::BLOCKED,'sqlite3_extension_missing');}
        }catch(Throwable){$checks[]=new QualificationCheck('filesystem.operation',QualificationCheck::BLOCKED,'qualification_exercise_failed');}
        finally{$this->remove($root);}return $checks;
    }
    private function evidence(string $id,array $evidence,string $field):QualificationCheck{$ok=$evidence[$field]??null;return new QualificationCheck($id,$ok===true?QualificationCheck::VERIFIED:QualificationCheck::REQUIRES_OPERATOR_EVIDENCE,$ok===true?'operator_evidence_verified':'operator_evidence_missing');}
    private function isWsl():bool{$version=@file_get_contents('/proc/version');return is_string($version)&&stripos($version,'microsoft')!==false;}
    private function remove(string $path):void{if(!is_dir($path))return;$items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($items as $item)$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());@rmdir($path);}
}
