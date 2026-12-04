<?php

function architectureDecisionAssert(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}

$root=dirname(__DIR__);$decision=(string)file_get_contents($root.'/docs/Internal-Storage-Architecture-Decision.md');$plan=(string)file_get_contents($root.'/docs/Internal-Storage-Native-Linux-Fencing-Plan.md');$index=(string)file_get_contents($root.'/docs/README.md');

foreach(['Model A — centralized SQLite storage owner','Model B — PostgreSQL internal storage','Model C — deployment-profile storage','Weighted total / 500','OWNER DECISION REQUIRED','Current canonical architecture','Future research, not an approved target','SQLite activation is disabled']as$required)
    architectureDecisionAssert(str_contains($decision,$required),'Architecture decision is missing: '.$required);
architectureDecisionAssert(str_contains($decision,'**307**')&&str_contains($decision,'**395**')&&str_contains($decision,'**414**'),'Weighted decision totals changed without review.');

foreach(['EXECUTION BLOCKED — AUTHORIZATION OR ENVIRONMENT MISSING','disposable native Ubuntu 24.04 LTS','combined process and storage fencing','already-open handle','pre-COMMIT RPC','chmod','No native-host infrastructure','Production SQLite activation remains disabled']as$required)
    architectureDecisionAssert(str_contains($plan,$required),'Native Linux qualification plan is missing: '.$required);

architectureDecisionAssert(str_contains($index,'Internal-Storage-Architecture-Decision.md')&&str_contains($index,'Internal-Storage-Native-Linux-Fencing-Plan.md'),'Documentation index omits Phase 3.7B-16 documents.');
foreach(['app/Storage/StorageRepositoryFactory.php','api/index.php','admin/api.php','sqlparser/index.php']as$file){$contents=(string)file_get_contents($root.'/'.$file);architectureDecisionAssert(!str_contains($contents,'Internal-Storage-Architecture-Decision')&&!str_contains($contents,'Internal-Storage-Native-Linux-Fencing-Plan'),'Production routing references architecture-only Phase 3.7B-16 artifacts.');}
foreach(['app/InternalStorage/Runtime','app/InternalStorage/Preflight']as$directory){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory,FilesystemIterator::SKIP_DOTS))as$file){if(!$file->isFile()||$file->getExtension()!=='php')continue;$contents=(string)file_get_contents($file->getPathname());architectureDecisionAssert(!str_contains($contents,'/Protocol/'),'Single-server runtime depends on distributed protocol research: '.$file->getFilename());}}

echo "Internal storage architecture decision tests passed.\n";
