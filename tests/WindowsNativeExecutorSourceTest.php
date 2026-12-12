<?php

require_once __DIR__.'/../app/InternalStorage/NativeExecutor/LocalIpcTransports.php';
require_once __DIR__.'/../app/InternalStorage/Qualification/NativeQualificationHarness.php';

function windowsSourceAssert(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function windowsSourceFailure(callable $operation,string $reason):void{try{$operation();}catch(InternalStorageException$e){windowsSourceAssert($e->reason()===$reason,'Unexpected '.$e->reason());return;}throw new RuntimeException('Expected '.$reason);}

$root=dirname(__DIR__);$native=$root.'/native/windows-executor';
foreach(['Cargo.toml','rust-toolchain.toml','README.md','src/config.rs','src/main.rs','src/operations.rs','src/protocol.rs','src/replay.rs','src/windows_pipe.rs','tests/fixtures/protocol-v1.json']as$file)windowsSourceAssert(is_file($native.'/'.$file),'Missing Windows helper source: '.$file);

$cargo=(string)file_get_contents($native.'/Cargo.toml');
foreach(['windows = { version = "=0.58.0"','serde = { version = "=1.0.215"','hmac = "=0.12.1"','sha2 = "=0.10.8"']as$pinned)windowsSourceAssert(str_contains($cargo,$pinned),'Native dependency is not exactly pinned: '.$pinned);

$pipe=(string)file_get_contents($native.'/src/windows_pipe.rs');$protocol=(string)file_get_contents($native.'/src/protocol.rs');$replay=(string)file_get_contents($native.'/src/replay.rs');$operations=(string)file_get_contents($native.'/src/operations.rs');
foreach(['CreateNamedPipeW','PIPE_REJECT_REMOTE_CLIENTS','FILE_FLAG_OVERLAPPED','CancelIoEx','GetNamedPipeClientProcessId','ImpersonateNamedPipeClient','OpenThreadToken','OpenProcessToken','QueryFullProcessImageNameW','RevertToSelf','DisconnectNamedPipe']as$control)windowsSourceAssert(str_contains($pipe,$control),'Windows source omits '.$control.'.');
foreach(['duplicate field','MAXIMUM_FRAME_BYTES: usize = 65_536','native_executor_request_replayed','maintenance_generation','authorization_context']as$control)windowsSourceAssert(str_contains($protocol.$replay,$control),'Protocol source omits '.$control.'.');
foreach(['block_ingress','drain_web_workers','enumerate_cli','enumerate_scheduler','enumerate_background','inspect_handles','resume_ingress','verify_writer_absent']as$operation)windowsSourceAssert(str_contains($operations,$operation),'Operation inventory omits '.$operation.'.');
foreach(['powershell','cmd.exe','CreateProcess','ShellExecute','std::process::Command']as$unsafe)windowsSourceAssert(!str_contains(strtolower($operations),strtolower($unsafe)),'Native operation layer exposes arbitrary execution: '.$unsafe);

$fixture=json_decode((string)file_get_contents($native.'/tests/fixtures/protocol-v1.json'),true,64,JSON_THROW_ON_ERROR);$key=hex2bin($fixture['keyHex']);
foreach(['validRequest','validResponse']as$field){$value=$fixture[$field];$signature=$value['signature'];unset($value['signature']);windowsSourceAssert(hash_equals($signature,hash_hmac('sha256',AuthorityRecord::canonicalJson($value),$key)),'Cross-language '.$field.' signature differs from PHP canonicalization.');}
windowsSourceAssert(count($fixture['invalidCases'])===11&&in_array('duplicate_field',$fixture['invalidCases'],true)&&in_array('generation_mismatch',$fixture['invalidCases'],true),'Negative protocol fixture inventory is incomplete.');

$sid='S-1-5-80-12345';$digest=str_repeat('a',64);$challenge=WindowsNativeExecutorServerAuthenticator::challenge($key,$sid,$digest,str_repeat('b',64));$challengeValue=json_decode($challenge,true,16,JSON_THROW_ON_ERROR);
$proof=['binaryDigest'=>$digest,'nonce'=>$challengeValue['nonce'],'processId'=>42,'protocolVersion'=>1,'serverSid'=>$sid,'type'=>WindowsNativeExecutorServerAuthenticator::TYPE_PROOF];$proof['signature']=hash_hmac('sha256',AuthorityRecord::canonicalJson($proof),$key);$proofJson=json_encode($proof,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
WindowsNativeExecutorServerAuthenticator::verify($proofJson,$challenge,$key,$sid,$digest);
$tampered=$proof;$tampered['processId']=43;windowsSourceFailure(fn()=>WindowsNativeExecutorServerAuthenticator::verify(json_encode($tampered,JSON_THROW_ON_ERROR),$challenge,$key,$sid,$digest),'native_executor_server_authentication_failed');
$extra=$proof;$extra['unexpected']=true;windowsSourceFailure(fn()=>WindowsNativeExecutorServerAuthenticator::verify(json_encode($extra,JSON_THROW_ON_ERROR),$challenge,$key,$sid,$digest),'native_executor_server_identity_mismatch');

$requirements=(new NativeQualificationHarness())->requirements('windows');
foreach(['native_pipe_creation','native_restricted_dacl','native_remote_client_rejection','native_authorized_caller_identity','native_unauthorized_caller_rejection','native_server_identity_verification','native_impersonation_cleanup','native_frame_validation','native_request_authentication','native_replay_rejection','native_concurrent_requests','native_io_timeout_cancellation','native_process_handle_cleanup','native_iis_allowlisted_operations','native_writer_drain_integration']as$requirement)windowsSourceAssert(in_array($requirement,$requirements,true),'Windows native qualification omits '.$requirement.'.');
windowsSourceAssert(count($requirements)===30,'Windows qualification matrix must retain 15 host tests and add 15 helper tests.');

echo "Windows native executor source tests passed (source/fixture checks only; native Windows qualification BLOCKED).\n";
