<?php

require_once dirname(__DIR__).'/app/InternalStorage/Qualification/NativeQualificationHarness.php';

try{
    $platform=strtolower(trim((string)($argv[1]??'')));$environment=strtolower(trim((string)($argv[2]??'')));$hostId=strtolower(trim((string)($argv[3]??'')));
    if(!in_array($platform,['windows','linux'],true)||!in_array($environment,['synthetic','wsl2','native_disposable'],true)||preg_match('/^[a-f0-9]{64}$/D',$hostId)!==1)throw new InvalidArgumentException('Usage: php scripts/internal-storage-native-qualification-plan.php windows|linux synthetic|wsl2|native_disposable <64-hex-host-id>');
    $sqlite=class_exists('SQLite3')?((array)SQLite3::version())['versionString']??'unavailable':'unavailable';$facts=['osVersion'=>php_uname('s').' '.php_uname('r'),'sqliteVersion'=>(string)$sqlite,'filesystem'=>'unobserved'];
    fwrite(STDOUT,(new NativeQualificationHarness())->plan($platform,$environment,$hostId,$facts)->json());
}catch(Throwable$exception){fwrite(STDERR,$exception->getMessage().PHP_EOL);exit(1);}
