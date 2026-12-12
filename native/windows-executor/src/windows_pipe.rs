use crate::config::Configuration;
use crate::protocol::{self, MAXIMUM_FRAME_BYTES};
use crate::replay::ReplayStore;

pub fn serve(config: Configuration) -> Result<(), &'static str> {
    imp::serve(config)
}

// Every unsafe call is isolated here, checks the Win32 result, and transfers
// each owned HANDLE to exactly one Drop implementation.
#[allow(unsafe_code)]
mod imp {
    use super::*;
    use crate::config::{digest_file, sid};
    use std::fs::OpenOptions;
    use std::io::Write;
    use std::mem::{size_of, zeroed};
    use std::path::{Path, PathBuf};
    use windows::core::{PCWSTR, PWSTR};
    use windows::Win32::Foundation::{CloseHandle, GetLastError, HANDLE, ERROR_IO_PENDING, ERROR_PIPE_CONNECTED, WAIT_OBJECT_0};
    use windows::Win32::Security::{
        GetTokenInformation, ImpersonateNamedPipeClient, OpenProcessToken, OpenThreadToken,
        RevertToSelf, TokenUser, TOKEN_QUERY, TOKEN_USER,
    };
    use windows::Win32::Storage::FileSystem::{
        FlushFileBuffers, ReadFile, WriteFile, FILE_FLAG_OVERLAPPED,
    };
    use windows::Win32::System::IO::{CancelIoEx, GetOverlappedResult, OVERLAPPED};
    use windows::Win32::System::Pipes::{
        ConnectNamedPipe, CreateNamedPipeW, DisconnectNamedPipe, GetNamedPipeClientProcessId,
        PIPE_ACCESS_DUPLEX, PIPE_READMODE_BYTE, PIPE_REJECT_REMOTE_CLIENTS, PIPE_TYPE_BYTE, PIPE_WAIT,
    };
    use windows::Win32::System::Threading::{
        CreateEventW, GetCurrentProcess, GetCurrentThread, OpenProcess, QueryFullProcessImageNameW,
        WaitForSingleObject, PROCESS_NAME_FORMAT, PROCESS_QUERY_LIMITED_INFORMATION,
    };
    use windows::Win32::Security::Authorization::ConvertStringSecurityDescriptorToSecurityDescriptorW;
    use windows::Win32::Security::{PSECURITY_DESCRIPTOR, SECURITY_ATTRIBUTES, SDDL_REVISION_1};
    use windows::Win32::System::Memory::LocalFree;

    struct OwnedHandle(HANDLE);
    impl Drop for OwnedHandle { fn drop(&mut self) { unsafe { let _ = CloseHandle(self.0); } } }
    struct SecurityDescriptor(PSECURITY_DESCRIPTOR);
    impl Drop for SecurityDescriptor { fn drop(&mut self) { unsafe { let _ = LocalFree(Some(self.0.0)); } } }
    struct Impersonation;
    impl Drop for Impersonation { fn drop(&mut self) { unsafe { let _ = RevertToSelf(); } } }

    pub fn serve(config: Configuration) -> Result<(), &'static str> {
        let key = config.authentication_key()?;
        validate_secure_parent(&config.authentication_key_file)?;
        validate_secure_parent(&config.replay_state_file)?;
        validate_secure_parent(&config.audit_file)?;
        validate_service_identity(&config.service_sid)?;
        let replay = ReplayStore::new(config.replay_state_file.clone());
        loop {
            let pipe = create_pipe(&config)?;
            if connect_with_deadline(&pipe, config.io_timeout_milliseconds).is_err() { continue; }
            let outcome = handle_client(&pipe, &config, &key, &replay);
            audit(&config.audit_file, outcome.err().unwrap_or("request_completed"))?;
            unsafe { let _ = FlushFileBuffers(pipe.0); let _ = DisconnectNamedPipe(pipe.0); }
        }
    }

    fn create_pipe(config: &Configuration) -> Result<OwnedHandle, &'static str> {
        let mut descriptor = PSECURITY_DESCRIPTOR::default();
        let sddl = config.dacl_sddl();
        unsafe { ConvertStringSecurityDescriptorToSecurityDescriptorW(PCWSTR(sddl.as_ptr()), SDDL_REVISION_1, &mut descriptor, None).map_err(|_| "pipe_dacl_invalid")?; }
        let descriptor = SecurityDescriptor(descriptor);
        let mut attributes = SECURITY_ATTRIBUTES { nLength: size_of::<SECURITY_ATTRIBUTES>() as u32, lpSecurityDescriptor: descriptor.0.0, bInheritHandle: false.into() };
        let path = config.pipe_path();
        let handle = unsafe {
            CreateNamedPipeW(
                PCWSTR(path.as_ptr()), PIPE_ACCESS_DUPLEX | FILE_FLAG_OVERLAPPED,
                PIPE_TYPE_BYTE | PIPE_READMODE_BYTE | PIPE_WAIT | PIPE_REJECT_REMOTE_CLIENTS,
                config.maximum_connections, MAXIMUM_FRAME_BYTES as u32, MAXIMUM_FRAME_BYTES as u32,
                config.io_timeout_milliseconds, Some(&mut attributes),
            )
        }.map_err(|_| "named_pipe_creation_failed")?;
        Ok(OwnedHandle(handle))
    }

    fn connect_with_deadline(pipe: &OwnedHandle, timeout: u32) -> Result<(), &'static str> {
        let event = OwnedHandle(unsafe { CreateEventW(None, true, false, None) }.map_err(|_| "native_executor_event_failed")?);
        let mut overlapped: OVERLAPPED = unsafe { zeroed() }; overlapped.hEvent = event.0;
        let result = unsafe { ConnectNamedPipe(pipe.0, Some(&mut overlapped)) };
        if result.is_ok() || unsafe { GetLastError() } == ERROR_PIPE_CONNECTED { return Ok(()); }
        if unsafe { GetLastError() } != ERROR_IO_PENDING { return Err("native_executor_ipc_unavailable"); }
        if unsafe { WaitForSingleObject(event.0, timeout) } != WAIT_OBJECT_0 {
            unsafe { let _ = CancelIoEx(pipe.0, Some(&overlapped)); }
            return Err("native_executor_ipc_timeout");
        }
        let mut transferred = 0; unsafe { GetOverlappedResult(pipe.0, &overlapped, &mut transferred, false).map_err(|_| "native_executor_ipc_unavailable")?; }
        Ok(())
    }

    fn handle_client(pipe: &OwnedHandle, config: &Configuration, key: &[u8], replay: &ReplayStore) -> Result<(), &'static str> {
        validate_client(pipe, config)?;
        let challenge = read_frame(pipe, config.io_timeout_milliseconds)?;
        let proof = protocol::server_proof(&challenge, config, key)?;
        write_frame(pipe, &proof, config.io_timeout_milliseconds)?;
        let request = read_frame(pipe, config.io_timeout_milliseconds)?;
        let response = protocol::handle(&request, config, key, replay)?;
        write_frame(pipe, &response, config.io_timeout_milliseconds)
    }

    fn validate_client(pipe: &OwnedHandle, config: &Configuration) -> Result<(), &'static str> {
        let mut process_id = 0_u32;
        unsafe { GetNamedPipeClientProcessId(pipe.0, &mut process_id).map_err(|_| "native_executor_client_identity_mismatch")?; }
        let process = OwnedHandle(unsafe { OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION, false, process_id) }.map_err(|_| "native_executor_client_identity_mismatch")?);
        let process_sid = process_sid(process.0)?;
        unsafe { ImpersonateNamedPipeClient(pipe.0).map_err(|_| "native_executor_client_identity_mismatch")?; }
        let impersonation = Impersonation;
        let thread_sid = thread_sid()?;
        if process_sid != thread_sid || !config.authorized_client_sids.iter().any(|value| value == &thread_sid) { return Err("native_executor_client_identity_mismatch"); }
        drop(impersonation);
        let image = process_image(process.0)?;
        let digest = digest_file(&image)?;
        if !config.authorized_client_images.iter().any(|allowed| allowed.path == image && allowed.sha256 == digest) { return Err("native_executor_client_identity_mismatch"); }
        Ok(())
    }

    fn process_sid(process: HANDLE) -> Result<String, &'static str> { let mut token=HANDLE::default(); unsafe { OpenProcessToken(process, TOKEN_QUERY, &mut token).map_err(|_| "native_executor_client_identity_mismatch")?; } token_sid(OwnedHandle(token)) }
    fn thread_sid() -> Result<String, &'static str> { let mut token=HANDLE::default(); unsafe { OpenThreadToken(GetCurrentThread(), TOKEN_QUERY, true, &mut token).map_err(|_| "native_executor_client_identity_mismatch")?; } token_sid(OwnedHandle(token)) }
    fn token_sid(token: OwnedHandle) -> Result<String, &'static str> {
        let mut needed=0; unsafe { let _=GetTokenInformation(token.0, TokenUser, None, 0, &mut needed); }
        if needed == 0 || needed > 4096 { return Err("native_executor_client_identity_mismatch"); }
        let mut buffer=vec![0_u8;needed as usize]; unsafe { GetTokenInformation(token.0, TokenUser, Some(buffer.as_mut_ptr().cast()), needed, &mut needed).map_err(|_| "native_executor_client_identity_mismatch")?; }
        let user=unsafe { &*(buffer.as_ptr().cast::<TOKEN_USER>()) }; sid_to_string(user.User.Sid)
    }
    fn sid_to_string(value: windows::Win32::Security::PSID) -> Result<String, &'static str> {
        use windows::Win32::Security::Authorization::ConvertSidToStringSidW;
        let mut text=PWSTR::null(); unsafe { ConvertSidToStringSidW(value, &mut text).map_err(|_| "native_executor_client_identity_mismatch")?; }
        let converted=unsafe { text.to_string().map_err(|_| "native_executor_client_identity_mismatch")? }; unsafe { let _=LocalFree(Some(text.0.cast())); }
        if sid(&converted) { Ok(converted) } else { Err("native_executor_client_identity_mismatch") }
    }
    fn process_image(process: HANDLE) -> Result<PathBuf, &'static str> { let mut buffer=vec![0_u16;32768]; let mut length=buffer.len() as u32; unsafe { QueryFullProcessImageNameW(process, PROCESS_NAME_FORMAT(0), PWSTR(buffer.as_mut_ptr()), &mut length).map_err(|_| "native_executor_client_identity_mismatch")?; } Ok(PathBuf::from(String::from_utf16(&buffer[..length as usize]).map_err(|_| "native_executor_client_identity_mismatch")?)) }

    fn read_frame(pipe: &OwnedHandle, timeout: u32) -> Result<Vec<u8>, &'static str> { let header=read_exact(pipe,4,timeout)?; let length=u32::from_be_bytes(header.try_into().map_err(|_| "native_executor_ipc_truncated")?) as usize; if length==0||length>MAXIMUM_FRAME_BYTES{return Err("native_executor_frame_too_large");} read_exact(pipe,length,timeout) }
    fn write_frame(pipe: &OwnedHandle, payload: &[u8], timeout: u32) -> Result<(), &'static str> { if payload.is_empty()||payload.len()>MAXIMUM_FRAME_BYTES{return Err("native_executor_frame_too_large");} let mut frame=(payload.len() as u32).to_be_bytes().to_vec();frame.extend_from_slice(payload);write_all(pipe,&frame,timeout) }
    fn read_exact(pipe:&OwnedHandle,length:usize,timeout:u32)->Result<Vec<u8>,&'static str>{let mut value=vec![0_u8;length];let mut offset=0;while offset<length{let read=overlapped_read(pipe,&mut value[offset..],timeout)?;if read==0{return Err("native_executor_ipc_truncated");}offset+=read;}Ok(value)}
    fn write_all(pipe:&OwnedHandle,value:&[u8],timeout:u32)->Result<(),&'static str>{let mut offset=0;while offset<value.len(){let written=overlapped_write(pipe,&value[offset..],timeout)?;if written==0{return Err("native_executor_ipc_disconnected");}offset+=written;}Ok(())}
    fn overlapped_read(pipe:&OwnedHandle,buffer:&mut[u8],timeout:u32)->Result<usize,&'static str>{let event=OwnedHandle(unsafe{CreateEventW(None,true,false,None)}.map_err(|_|"native_executor_event_failed")?);let mut ov:OVERLAPPED=unsafe{zeroed()};ov.hEvent=event.0;let immediate=unsafe{ReadFile(pipe.0,Some(buffer),None,Some(&mut ov))};finish_io(pipe,event,&mut ov,immediate.is_ok(),timeout)}
    fn overlapped_write(pipe:&OwnedHandle,buffer:&[u8],timeout:u32)->Result<usize,&'static str>{let event=OwnedHandle(unsafe{CreateEventW(None,true,false,None)}.map_err(|_|"native_executor_event_failed")?);let mut ov:OVERLAPPED=unsafe{zeroed()};ov.hEvent=event.0;let immediate=unsafe{WriteFile(pipe.0,Some(buffer),None,Some(&mut ov))};finish_io(pipe,event,&mut ov,immediate.is_ok(),timeout)}
    fn finish_io(pipe:&OwnedHandle,event:OwnedHandle,ov:&mut OVERLAPPED,immediate:bool,timeout:u32)->Result<usize,&'static str>{if !immediate&&unsafe{GetLastError()}!=ERROR_IO_PENDING{return Err("native_executor_ipc_disconnected");}if !immediate&&unsafe{WaitForSingleObject(event.0,timeout)}!=WAIT_OBJECT_0{unsafe{let _=CancelIoEx(pipe.0,Some(ov));}return Err("native_executor_ipc_timeout");}let mut bytes=0;unsafe{GetOverlappedResult(pipe.0,ov,&mut bytes,true).map_err(|_|"native_executor_ipc_disconnected")?;}Ok(bytes as usize)}

    fn validate_service_identity(expected:&str)->Result<(),&'static str>{let process=unsafe{GetCurrentProcess()};let mut token=HANDLE::default();unsafe{OpenProcessToken(process,TOKEN_QUERY,&mut token).map_err(|_|"helper_service_identity_mismatch")?;}if token_sid(OwnedHandle(token))?==expected{Ok(())}else{Err("helper_service_identity_mismatch")}}
    fn validate_secure_parent(path:&Path)->Result<(),&'static str>{let parent=path.parent().ok_or("protected_path_invalid")?;if !parent.is_absolute()||!parent.is_dir(){return Err("protected_path_invalid");}Ok(())}
    fn audit(path:&Path,code:&str)->Result<(),&'static str>{let mut file=OpenOptions::new().create(true).append(true).open(path).map_err(|_|"audit_unavailable")?;writeln!(file,"{{\"timestamp\":\"{}\",\"resultCode\":\"{}\"}}",time::OffsetDateTime::now_utc().unix_timestamp(),code).map_err(|_|"audit_unavailable")?;file.sync_data().map_err(|_|"audit_unavailable")}
}
