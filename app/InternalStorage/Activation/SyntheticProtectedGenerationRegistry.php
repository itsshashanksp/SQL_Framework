<?php

require_once __DIR__ . '/ExternalGenerationProvider.php';
require_once __DIR__ . '/ExternalGenerationRecord.php';
require_once dirname(__DIR__) . '/Authority/AuthorityFileReader.php';
require_once dirname(__DIR__) . '/Publication/ExclusiveFilePublisher.php';

/**
 * Development/test-only local registry. It is not qualified against privileged
 * whole-host rollback or production filesystem durability.
 */
final class SyntheticProtectedGenerationRegistry implements ExternalGenerationProvider
{
    private const LOCK = '.generation-registry.lock';
    /** @var null|callable(string,string):array */
    private $publisher;

    public function __construct(
        private readonly string $directory,
        private readonly string $authenticationKey,
        private readonly string $writerAuthorization,
        ?callable $publisher = null
    ) {
        $this->assertDirectory();
        if (strlen($authenticationKey)<32 || strlen($writerAuthorization)<32
            || hash_equals($authenticationKey,$writerAuthorization)) {
            throw new InternalStorageException('external_generation_key_separation_invalid');
        }
        $this->publisher=$publisher;
    }

    /** Explicit setup action; constructors and reads never initialize state. */
    public static function initialize(
        string $directory,
        string $deploymentId,
        string $authenticationKey,
        string $writerAuthorization
    ): self {
        $registry=new self($directory,$authenticationKey,$writerAuthorization);
        $lock=$directory.DIRECTORY_SEPARATOR.self::LOCK;
        $initial=$directory.DIRECTORY_SEPARATOR.self::fileName(0);
        if (file_exists($lock)||file_exists($initial)) throw new InternalStorageException('external_generation_already_initialized');
        (new ExclusiveFilePublisher())->publish($lock,bin2hex(random_bytes(32)).PHP_EOL);
        $json=ExternalGenerationRecord::signedJson([
            'deploymentId'=>$deploymentId,'sequence'=>0,'storageGeneration'=>0,
            'databaseId'=>null,'authorityId'=>null,'operationId'=>null,
            'previousRecordDigest'=>null,'updatedAt'=>gmdate(DATE_ATOM),
        ],$authenticationKey);
        (new ExclusiveFilePublisher())->publish($initial,$json);
        $registry->readCurrent($deploymentId);
        return $registry;
    }

    public function readCurrent(string $deploymentId): ExternalGenerationRecord
    {
        if (preg_match('/^[a-f0-9]{64}$/D',$deploymentId)!==1) throw new InternalStorageException('deployment_identity_invalid');
        $files=glob($this->directory.DIRECTORY_SEPARATOR.'generation-*.json') ?: [];
        if ($files===[]) throw new InternalStorageException('external_generation_missing');
        sort($files,SORT_STRING); $previous=null;
        foreach ($files as $index=>$path) {
            if (basename($path)!==self::fileName($index)) throw new InternalStorageException('external_generation_history_invalid');
            $record=ExternalGenerationRecord::parse((new AuthorityFileReader())->read($path),$this->authenticationKey);
            if (!hash_equals($deploymentId,$record->deploymentId()) || $record->sequence()!==$index
                || ($index===0 ? $record->previousRecordDigest()!==null
                    : !hash_equals((string)$previous?->digest(),(string)$record->previousRecordDigest()))) {
                throw new InternalStorageException('external_generation_history_invalid');
            }
            if ($previous!==null && $record->storageGeneration()<=$previous->storageGeneration()) {
                throw new InternalStorageException('external_generation_rollback');
            }
            $previous=$record;
        }
        return $previous;
    }

    public function compareAndAdvance(
        ExternalGenerationAdvanceRequest $request,
        string $writerAuthorization
    ): ExternalGenerationAdvanceResult {
        if (!hash_equals($this->writerAuthorization,$writerAuthorization)) {
            throw new InternalStorageException('external_generation_writer_unauthorized');
        }
        $handle=$this->lock();
        try {
            $current=$this->readCurrent($request->deploymentId);
            if ($current->sequence()!==$request->expectedSequence
                || !hash_equals($current->digest(),$request->expectedRecordDigest)
                || (($current->authorityId()===null)!==($request->expectedAuthorityId===null))
                || ($current->authorityId()!==null && !hash_equals($current->authorityId(),(string)$request->expectedAuthorityId))) {
                throw new InternalStorageException('external_generation_compare_failed');
            }
            if ($request->nextStorageGeneration<=$current->storageGeneration()) {
                throw new InternalStorageException('external_generation_stale_update');
            }
            $json=ExternalGenerationRecord::signedJson([
                'deploymentId'=>$request->deploymentId,'sequence'=>$current->sequence()+1,
                'storageGeneration'=>$request->nextStorageGeneration,'databaseId'=>$request->databaseId,
                'authorityId'=>$request->authorityId,'operationId'=>$request->operationId,
                'previousRecordDigest'=>$current->digest(),'updatedAt'=>gmdate(DATE_ATOM),
            ],$this->authenticationKey);
            $path=$this->directory.DIRECTORY_SEPARATOR.self::fileName($current->sequence()+1);
            $publisher=$this->publisher;
            $publication=$publisher===null
                ? (new ExclusiveFilePublisher())->publish($path,$json)
                : $publisher($path,$json);
            if (!is_array($publication)||($publication['published']??false)!==true) {
                throw new InternalStorageException('external_generation_publication_failed');
            }
            $next=$this->readCurrent($request->deploymentId);
            if ($next->sequence()!==$current->sequence()+1 || !hash_equals($next->authorityId()??'',$request->authorityId)) {
                throw new InternalStorageException('external_generation_readback_failed');
            }
            return new ExternalGenerationAdvanceResult($next,true);
        } finally { flock($handle,LOCK_UN); fclose($handle); }
    }

    private function lock()
    {
        $path=$this->directory.DIRECTORY_SEPARATOR.self::LOCK;
        if (!is_file($path)||is_link($path)) throw new InternalStorageException('external_generation_lock_missing');
        $handle=@fopen($path,'rb');
        if ($handle===false||!flock($handle,LOCK_EX)) { if(is_resource($handle))fclose($handle); throw new InternalStorageException('external_generation_lock_unavailable'); }
        return $handle;
    }

    private function assertDirectory(): void
    {
        $absolute=PHP_OS_FAMILY==='Windows'?preg_match('/^[A-Za-z]:[\\\\\/]/D',$this->directory)===1:str_starts_with($this->directory,'/');
        if (!$absolute||str_contains($this->directory,"\0")||str_contains($this->directory,'://')
            ||preg_match('~(^|[\\\\/])\.\.?([\\\\/]|$)~',$this->directory)===1||!is_dir($this->directory)
            ||is_link($this->directory)||realpath($this->directory)!==$this->directory) {
            throw new InternalStorageException('external_generation_path_unsafe');
        }
        $current=$this->directory;
        while($current!==dirname($current)){if(is_link($current))throw new InternalStorageException('external_generation_path_unsafe');$current=dirname($current);}
        if(PHP_OS_FAMILY!=='Windows'){$p=@fileperms($this->directory);if(!is_int($p)||($p&0077)!==0)throw new InternalStorageException('external_generation_permissions_unsafe');}
    }

    private static function fileName(int $sequence): string
    { return 'generation-'.str_pad((string)$sequence,20,'0',STR_PAD_LEFT).'.json'; }
}
