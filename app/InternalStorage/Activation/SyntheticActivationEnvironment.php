<?php

require_once dirname(__DIR__) . '/InternalStorageException.php';

/** Capability restricting B8A mutation to an explicit system-temporary harness. */
final class SyntheticActivationEnvironment
{
    private const MARKER='.synthetic-sqlite-activation-harness';
    private function __construct(public readonly string $root,private readonly string $nonce){}

    public static function create(string $root):self
    {
        $resolved=realpath($root);$temporary=realpath(sys_get_temp_dir());
        if($resolved===false||$temporary===false||$resolved===$temporary
            ||!str_starts_with($resolved,rtrim($temporary,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)
            ||is_link($root)||$resolved!==$root)throw new InternalStorageException('synthetic_activation_root_invalid');
        if(PHP_OS_FAMILY!=='Windows'){$p=@fileperms($root);if(!is_int($p)||($p&0077)!==0)throw new InternalStorageException('synthetic_activation_permissions_unsafe');}
        $marker=$root.DIRECTORY_SEPARATOR.self::MARKER;
        if(file_exists($marker)||is_link($marker))throw new InternalStorageException('synthetic_activation_harness_exists');
        $nonce=bin2hex(random_bytes(32));
        $handle=@fopen($marker,'x+b');if($handle===false)throw new InternalStorageException('synthetic_activation_harness_create_failed');
        try{if(fwrite($handle,$nonce.PHP_EOL)!==65||!fflush($handle)||(function_exists('fsync')&&!fsync($handle)))throw new InternalStorageException('synthetic_activation_harness_create_failed');}
        finally{fclose($handle);}@chmod($marker,0600);
        return new self($resolved,$nonce);
    }

    public function assertPath(string $path,bool $mustExist=false):void
    {
        $parent=realpath(dirname($path));
        if($path===''||str_contains($path,"\0")||str_contains($path,'://')||$parent===false
            ||($parent!==$this->root&&!str_starts_with($parent,$this->root.DIRECTORY_SEPARATOR))
            ||is_link($path)||($mustExist&&!file_exists($path)))throw new InternalStorageException('synthetic_activation_path_outside_harness');
        $this->assertValid();
    }

    public function assertValid():void
    {
        $marker=$this->root.DIRECTORY_SEPARATOR.self::MARKER;
        if(!is_file($marker)||is_link($marker)||!hash_equals($this->nonce,trim((string)file_get_contents($marker))))throw new InternalStorageException('synthetic_activation_harness_invalid');
    }
}
