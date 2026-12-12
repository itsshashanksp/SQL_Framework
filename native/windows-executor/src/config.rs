use serde::Deserialize;
use sha2::{Digest, Sha256};
use std::ffi::{OsStr, OsString};
use std::fs;
use std::path::{Path, PathBuf};

#[derive(Clone, Deserialize)]
#[serde(deny_unknown_fields, rename_all = "camelCase")]
pub struct Configuration {
    pub pipe_name: String,
    pub service_sid: String,
    pub authorized_client_sids: Vec<String>,
    pub authorized_client_images: Vec<ClientImage>,
    pub helper_binary_sha256: String,
    pub authentication_key_file: PathBuf,
    pub replay_state_file: PathBuf,
    pub audit_file: PathBuf,
    pub deployment_id: String,
    pub installation_id: String,
    pub database_id: String,
    pub host_id: String,
    pub targets: Targets,
    pub maximum_connections: u32,
    pub io_timeout_milliseconds: u32,
}

#[derive(Clone, Deserialize)]
#[serde(deny_unknown_fields, rename_all = "camelCase")]
pub struct ClientImage {
    pub path: PathBuf,
    pub sha256: String,
}

#[derive(Clone, Deserialize)]
#[serde(deny_unknown_fields, rename_all = "camelCase")]
pub struct Targets {
    pub application_pool: String,
    pub expected_identity: String,
    pub application_root: PathBuf,
    pub scheduled_task_prefix: String,
    pub database_path: PathBuf,
}

impl Configuration {
    pub fn load(path: &OsStr) -> Result<Self, &'static str> {
        let path = Path::new(path);
        if !path.is_absolute() {
            return Err("configuration_path_not_absolute");
        }
        let bytes = fs::read(path).map_err(|_| "configuration_unavailable")?;
        if bytes.len() > 65_536 {
            return Err("configuration_too_large");
        }
        let value: Self = serde_json::from_slice(&bytes).map_err(|_| "configuration_invalid")?;
        value.validate()?;
        Ok(value)
    }

    fn validate(&self) -> Result<(), &'static str> {
        if !self.pipe_name.starts_with("GenericReporting-")
            || self.pipe_name.len() > 81
            || !self.pipe_name.chars().all(|c| c.is_ascii_alphanumeric() || "._-".contains(c))
        {
            return Err("pipe_name_invalid");
        }
        if !sid(&self.service_sid)
            || self.authorized_client_sids.is_empty()
            || self.authorized_client_sids.iter().any(|value| !sid(value))
            || self.authorized_client_images.is_empty()
            || self.authorized_client_images.iter().any(|value| {
                !value.path.is_absolute() || !digest(&value.sha256)
            })
            || !digest(&self.helper_binary_sha256)
            || ![&self.deployment_id, &self.installation_id, &self.database_id, &self.host_id]
                .iter().all(|value| digest(value))
            || !self.authentication_key_file.is_absolute()
            || !self.replay_state_file.is_absolute()
            || !self.audit_file.is_absolute()
            || !self.targets.application_root.is_absolute()
            || !self.targets.database_path.is_absolute()
            || self.maximum_connections == 0
            || self.maximum_connections > 16
            || !(100..=5_000).contains(&self.io_timeout_milliseconds)
        {
            return Err("configuration_invalid");
        }
        let executable = std::env::current_exe().map_err(|_| "helper_identity_unavailable")?;
        let actual = digest_file(&executable)?;
        if !constant_time_equal(actual.as_bytes(), self.helper_binary_sha256.as_bytes()) {
            return Err("helper_binary_digest_mismatch");
        }
        Ok(())
    }

    pub fn authentication_key(&self) -> Result<Vec<u8>, &'static str> {
        let bytes = fs::read(&self.authentication_key_file).map_err(|_| "authentication_key_unavailable")?;
        if bytes.len() != 64 || !bytes.iter().all(u8::is_ascii_hexdigit) {
            return Err("authentication_key_invalid");
        }
        hex::decode(bytes).map_err(|_| "authentication_key_invalid")
    }

    pub fn pipe_path(&self) -> Vec<u16> {
        OsString::from(format!(r"\\.\pipe\{}", self.pipe_name))
            .encode_wide_null()
    }

    pub fn dacl_sddl(&self) -> Vec<u16> {
        let mut value = String::from("D:P");
        value.push_str(&format!("(A;;GA;;;{})", self.service_sid));
        for sid in &self.authorized_client_sids {
            value.push_str(&format!("(A;;GRGW;;;{sid})"));
        }
        OsString::from(value).encode_wide_null()
    }
}

pub fn digest_file(path: &Path) -> Result<String, &'static str> {
    let bytes = fs::read(path).map_err(|_| "executable_identity_unavailable")?;
    Ok(hex::encode(Sha256::digest(bytes)))
}

pub fn digest(value: &str) -> bool {
    value.len() == 64 && value.bytes().all(|byte| byte.is_ascii_hexdigit() && !byte.is_ascii_uppercase())
}

pub fn sid(value: &str) -> bool {
    value.starts_with("S-1-") && value.len() <= 184 && value[4..].split('-').all(|part| !part.is_empty() && part.bytes().all(|b| b.is_ascii_digit()))
}

pub fn constant_time_equal(left: &[u8], right: &[u8]) -> bool {
    left.len() == right.len() && left.iter().zip(right).fold(0_u8, |diff, (a, b)| diff | (a ^ b)) == 0
}

trait WideNull {
    fn encode_wide_null(&self) -> Vec<u16>;
}

impl WideNull for OsString {
    fn encode_wide_null(&self) -> Vec<u16> {
        use std::os::windows::ffi::OsStrExt;
        self.encode_wide().chain(Some(0)).collect()
    }
}
