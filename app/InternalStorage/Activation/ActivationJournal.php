<?php

require_once __DIR__ . '/ActivationJournalEntry.php';
require_once dirname(__DIR__) . '/Authority/AuthorityFileReader.php';
require_once dirname(__DIR__) . '/Publication/ExclusiveFilePublisher.php';

/** Inactive authenticated journal. Ordinary runtime code has no reference to it. */
final class ActivationJournal
{
    private const LOCK='.activation-journal.lock';
    /** @var null|callable(string,string):array */
    private $publisher;

    public function __construct(
        private readonly string $directory,
        private readonly string $authenticationKey,
        private readonly string $writerAuthorization,
        ?callable $publisher=null
    ) {
        $this->assertDirectory();
        if(strlen($authenticationKey)<32||strlen($writerAuthorization)<32||hash_equals($authenticationKey,$writerAuthorization)) {
            throw new InternalStorageException('activation_journal_key_separation_invalid');
        }
        $this->publisher=$publisher;
    }

    public static function initializeStorage(
        string $directory,string $authenticationKey,string $writerAuthorization
    ): self {
        $journal=new self($directory,$authenticationKey,$writerAuthorization);
        $path=$directory.DIRECTORY_SEPARATOR.self::LOCK;
        if(file_exists($path))throw new InternalStorageException('activation_journal_already_initialized');
        (new ExclusiveFilePublisher())->publish($path,bin2hex(random_bytes(32)).PHP_EOL);
        return $journal;
    }

    public function directory():string{return $this->directory;}

    /** @return list<string> */
    public function operationIds():array
    {
        $ids=[];
        foreach(glob($this->directory.DIRECTORY_SEPARATOR.'*-*.json')?:[] as $path){
            if(preg_match('/^([a-f0-9]{32})-[0-9]{2}\.json$/D',basename($path),$match)!==1)
                throw new InternalStorageException('activation_journal_fork_detected');
            $ids[$match[1]]=true;
        }
        $result=array_keys($ids);sort($result,SORT_STRING);return $result;
    }

    public function append(ActivationJournalAppendRequest $request,string $writerAuthorization): ActivationJournalEntry
    {
        if(!hash_equals($this->writerAuthorization,$writerAuthorization))throw new InternalStorageException('activation_journal_writer_unauthorized');
        $handle=$this->lock();
        try{
            $history=$this->readHistory($request->operationId);
            $next=count($history)+1;
            if($next>count(ActivationJournalAppendRequest::STEPS)
                ||ActivationJournalAppendRequest::STEPS[$next-1]!==$request->step) {
                throw new InternalStorageException('activation_journal_step_invalid');
            }
            if($history!==[]){
                $first=$history[0];
                foreach(['deploymentId','operationId','databaseId','installationId','migrationId','authorityId',
                    'expectedPredecessorAuthorityId','expectedGeneration','resultingGeneration'] as $field) {
                    if($first->value($field)!==$request->{$field})throw new InternalStorageException('activation_journal_fork_detected');
                }
            }
            $previous=$history===[]?null:$history[array_key_last($history)]->digest();
            $json=ActivationJournalEntry::signedJson([
                'deploymentId'=>$request->deploymentId,'operationId'=>$request->operationId,
                'databaseId'=>$request->databaseId,'installationId'=>$request->installationId,
                'migrationId'=>$request->migrationId,'authorityId'=>$request->authorityId,
                'expectedPredecessorAuthorityId'=>$request->expectedPredecessorAuthorityId,
                'expectedGeneration'=>$request->expectedGeneration,'resultingGeneration'=>$request->resultingGeneration,
                'step'=>$request->step,'stepNumber'=>$next,'previousEntryDigest'=>$previous,'timestamp'=>gmdate(DATE_ATOM),
            ],$this->authenticationKey);
            $path=$this->entryPath($request->operationId,$next);
            $publisher=$this->publisher;
            $result=$publisher===null?(new ExclusiveFilePublisher())->publish($path,$json):$publisher($path,$json);
            if(!is_array($result)||($result['published']??false)!==true)throw new InternalStorageException('activation_journal_publication_failed');
            $updated=$this->readHistory($request->operationId);
            if(count($updated)!==$next)throw new InternalStorageException('activation_journal_readback_failed');
            return $updated[array_key_last($updated)];
        }finally{flock($handle,LOCK_UN);fclose($handle);}
    }

    /** @return list<ActivationJournalEntry> */
    public function readHistory(string $operationId,?string $expectedTailDigest=null): array
    {
        if(preg_match('/^[a-f0-9]{32}$/D',$operationId)!==1)throw new InternalStorageException('activation_operation_identity_invalid');
        if($expectedTailDigest!==null&&preg_match('/^[a-f0-9]{64}$/D',$expectedTailDigest)!==1)throw new InternalStorageException('activation_journal_anchor_invalid');
        $paths=glob($this->directory.DIRECTORY_SEPARATOR.$operationId.'-*.json')?:[];
        sort($paths,SORT_STRING);$history=[];$previous=null;
        foreach($paths as $index=>$path){
            $number=$index+1;
            if(basename($path)!==basename($this->entryPath($operationId,$number)))throw new InternalStorageException('activation_journal_fork_detected');
            $entry=ActivationJournalEntry::parse((new AuthorityFileReader())->read($path),$this->authenticationKey);
            if(!hash_equals($operationId,$entry->operationId())||$entry->stepNumber()!==$number
                ||($number===1?$entry->value('previousEntryDigest')!==null:!hash_equals((string)$previous?->digest(),(string)$entry->value('previousEntryDigest')))) {
                throw new InternalStorageException('activation_journal_history_invalid');
            }
            $history[]=$entry;$previous=$entry;
        }
        if($expectedTailDigest!==null&&($previous===null||!hash_equals($expectedTailDigest,$previous->digest()))) {
            throw new InternalStorageException('activation_journal_truncated');
        }
        return $history;
    }

    private function entryPath(string $operationId,int $number): string
    {return $this->directory.DIRECTORY_SEPARATOR.$operationId.'-'.str_pad((string)$number,2,'0',STR_PAD_LEFT).'.json';}
    private function lock(){
        $path=$this->directory.DIRECTORY_SEPARATOR.self::LOCK;
        if(!is_file($path)||is_link($path))throw new InternalStorageException('activation_journal_lock_missing');
        $h=@fopen($path,'rb');if($h===false||!flock($h,LOCK_EX)){if(is_resource($h))fclose($h);throw new InternalStorageException('activation_journal_lock_unavailable');}return $h;
    }
    private function assertDirectory(): void{
        $absolute=PHP_OS_FAMILY==='Windows'?preg_match('/^[A-Za-z]:[\\\\\/]/D',$this->directory)===1:str_starts_with($this->directory,'/');
        if(!$absolute||str_contains($this->directory,"\0")||str_contains($this->directory,'://')
            ||preg_match('~(^|[\\\\/])\.\.?([\\\\/]|$)~',$this->directory)===1||!is_dir($this->directory)
            ||is_link($this->directory)||realpath($this->directory)!==$this->directory)throw new InternalStorageException('activation_journal_path_unsafe');
        $current=$this->directory;while($current!==dirname($current)){if(is_link($current))throw new InternalStorageException('activation_journal_path_unsafe');$current=dirname($current);}
        if(PHP_OS_FAMILY!=='Windows'){$p=@fileperms($this->directory);if(!is_int($p)||($p&0077)!==0)throw new InternalStorageException('activation_journal_permissions_unsafe');}
    }
}
