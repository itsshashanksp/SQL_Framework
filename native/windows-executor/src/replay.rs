use crate::protocol::MAXIMUM_FRAME_BYTES;
use hmac::{Hmac, Mac};
use serde::{Deserialize, Serialize};
use sha2::Sha256;
use std::collections::BTreeMap;
use std::fs::{self, OpenOptions};
use std::io::Write;
use std::path::PathBuf;
use std::sync::Mutex;
use time::OffsetDateTime;

type HmacSha256 = Hmac<Sha256>;
const MAXIMUM_ENTRIES: usize = 4_096;

pub struct ReplayStore { path: PathBuf, lock: Mutex<()> }

#[derive(Default, Deserialize, Serialize)]
#[serde(deny_unknown_fields)]
struct State { entries: BTreeMap<String, i64>, signature: String }

impl ReplayStore {
    pub fn new(path: PathBuf) -> Self { Self { path, lock: Mutex::new(()) } }

    pub fn claim(&self, request_id: &str, expires_at: &str, key: &[u8]) -> Result<(), &'static str> {
        let _guard = self.lock.lock().map_err(|_| "native_executor_replay_store_unavailable")?;
        let now = OffsetDateTime::now_utc().unix_timestamp();
        let expiry = OffsetDateTime::parse(expires_at, &time::format_description::well_known::Rfc3339).map_err(|_| "native_executor_request_invalid")?.unix_timestamp();
        let mut state = if self.path.exists() { self.read(key)? } else { State::default() };
        state.entries.retain(|_, value| *value >= now);
        if state.entries.contains_key(request_id) { return Err("native_executor_request_replayed"); }
        if state.entries.len() >= MAXIMUM_ENTRIES { return Err("native_executor_replay_store_full"); }
        state.entries.insert(request_id.to_owned(), expiry);
        state.signature = sign(&state.entries, key)?;
        self.replace(&serde_json::to_vec(&state).map_err(|_| "native_executor_replay_store_unavailable")?)
    }

    fn read(&self, key: &[u8]) -> Result<State, &'static str> {
        let bytes = fs::read(&self.path).map_err(|_| "native_executor_replay_store_unavailable")?;
        if bytes.len() > MAXIMUM_FRAME_BYTES * 8 { return Err("native_executor_replay_store_corrupt"); }
        let state: State = serde_json::from_slice(&bytes).map_err(|_| "native_executor_replay_store_corrupt")?;
        let expected = sign(&state.entries, key)?;
        if state.signature != expected { return Err("native_executor_replay_store_corrupt"); }
        Ok(state)
    }

    fn replace(&self, bytes: &[u8]) -> Result<(), &'static str> {
        let parent = self.path.parent().ok_or("native_executor_replay_store_unavailable")?;
        let temporary = parent.join(format!(".replay-{}.tmp", std::process::id()));
        let mut file = OpenOptions::new().write(true).create_new(true).open(&temporary).map_err(|_| "native_executor_replay_store_unavailable")?;
        let result = (|| { file.write_all(bytes).map_err(|_| "native_executor_replay_store_unavailable")?; file.sync_all().map_err(|_| "native_executor_replay_store_unavailable")?; drop(file); atomic_replace(&temporary, &self.path) })();
        if result.is_err() { let _ = fs::remove_file(&temporary); }
        result
    }
}

#[allow(unsafe_code)]
fn atomic_replace(source: &std::path::Path, destination: &std::path::Path) -> Result<(), &'static str> {
    use std::os::windows::ffi::OsStrExt;
    use windows::core::PCWSTR;
    use windows::Win32::Storage::FileSystem::{MoveFileExW, MOVEFILE_REPLACE_EXISTING, MOVEFILE_WRITE_THROUGH};
    let source: Vec<u16> = source.as_os_str().encode_wide().chain(Some(0)).collect();
    let destination: Vec<u16> = destination.as_os_str().encode_wide().chain(Some(0)).collect();
    // The temporary file is fully flushed before this atomic, write-through replacement.
    unsafe { MoveFileExW(PCWSTR(source.as_ptr()), PCWSTR(destination.as_ptr()), MOVEFILE_REPLACE_EXISTING | MOVEFILE_WRITE_THROUGH) }
        .map_err(|_| "native_executor_replay_store_unavailable")
}

fn sign(entries: &BTreeMap<String, i64>, key: &[u8]) -> Result<String, &'static str> {
    let bytes = serde_json::to_vec(entries).map_err(|_| "native_executor_replay_store_unavailable")?;
    let mut mac = HmacSha256::new_from_slice(key).map_err(|_| "authentication_key_invalid")?;
    mac.update(&bytes); Ok(hex::encode(mac.finalize().into_bytes()))
}
