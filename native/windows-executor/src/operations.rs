use crate::config::Configuration;
use serde_json::{json, Value};
use std::collections::BTreeMap;

const OPERATIONS: &[&str] = &[
    "validate_identity", "block_ingress", "drain_web_workers", "enumerate_cli",
    "enumerate_scheduler", "enumerate_background", "inspect_handles",
    "resume_ingress", "verify_writer_absent",
];

pub fn execute(operation: &str, parameters: &BTreeMap<String, Value>, config: &Configuration) -> Result<Value, &'static str> {
    if !OPERATIONS.contains(&operation) { return Err("host_command_not_allowlisted"); }
    validate_core(parameters, config)?;
    match operation {
        "validate_identity" => {
            exact_string(parameters, "applicationPool", &config.targets.application_pool)?;
            exact_string(parameters, "expectedIdentity", &config.targets.expected_identity)?;
            exact_path(parameters, "databasePath", &config.targets.database_path)?;
            exact_keys(parameters, &["applicationPool","databaseId","databasePath","deploymentId","expectedIdentity","hostId","installationId"])?;
            Ok(json!({"target":"verified"}))
        }
        "verify_writer_absent" => {
            exact_path(parameters, "databasePath", &config.targets.database_path)?;
            exact_keys(parameters, &["databaseId","databasePath","deploymentId","hostId","installationId","processId","workerClass"])?;
            // Process liveness and writer ownership need the native writer inventory.
            // Returning unsupported is safer than inferring absence from a PID.
            Err("native_executor_operation_unsupported")
        }
        "block_ingress" | "drain_web_workers" | "resume_ingress" => {
            exact_string(parameters, "applicationPool", &config.targets.application_pool)?;
            exact_path(parameters, "databasePath", &config.targets.database_path)?;
            exact_keys(parameters, &["applicationPool","databaseId","databasePath","deploymentId","hostId","installationId"])?;
            Err("native_executor_operation_unsupported")
        }
        "enumerate_cli" | "enumerate_background" => {
            exact_path(parameters, "applicationRoot", &config.targets.application_root)?;
            exact_path(parameters, "databasePath", &config.targets.database_path)?;
            exact_keys(parameters, &["applicationRoot","databaseId","databasePath","deploymentId","hostId","installationId"])?;
            Err("native_executor_operation_unsupported")
        }
        "enumerate_scheduler" => {
            exact_string(parameters, "scheduledTaskPrefix", &config.targets.scheduled_task_prefix)?;
            exact_path(parameters, "databasePath", &config.targets.database_path)?;
            exact_keys(parameters, &["databaseId","databasePath","deploymentId","hostId","installationId","scheduledTaskPrefix"])?;
            Err("native_executor_operation_unsupported")
        }
        "inspect_handles" => {
            exact_path(parameters, "databasePath", &config.targets.database_path)?;
            let database = config.targets.database_path.to_string_lossy().into_owned();
            let expected = json!([database, format!("{}-wal", config.targets.database_path.display()), format!("{}-shm", config.targets.database_path.display())]);
            if parameters.get("paths") != Some(&expected) { return Err("native_executor_target_not_allowed"); }
            exact_keys(parameters, &["databaseId","databasePath","deploymentId","hostId","installationId","paths"])?;
            Err("native_executor_operation_unsupported")
        }
        _ => Err("host_command_not_allowlisted"),
    }
}

fn validate_core(values: &BTreeMap<String, Value>, config: &Configuration) -> Result<(), &'static str> {
    for (name, expected) in [
        ("databaseId", config.database_id.as_str()), ("deploymentId", config.deployment_id.as_str()),
        ("hostId", config.host_id.as_str()), ("installationId", config.installation_id.as_str()),
    ] { exact_string(values, name, expected)?; }
    Ok(())
}

fn exact_string(values: &BTreeMap<String, Value>, name: &str, expected: &str) -> Result<(), &'static str> {
    if values.get(name).and_then(Value::as_str) == Some(expected) { Ok(()) } else { Err("native_executor_target_not_allowed") }
}

fn exact_path(values: &BTreeMap<String, Value>, name: &str, expected: &std::path::Path) -> Result<(), &'static str> {
    exact_string(values, name, &expected.to_string_lossy())
}

fn exact_keys(values: &BTreeMap<String, Value>, expected: &[&str]) -> Result<(), &'static str> {
    let mut actual: Vec<&str> = values.keys().map(String::as_str).collect(); actual.sort_unstable();
    let mut expected = expected.to_vec(); expected.sort_unstable();
    if actual == expected { Ok(()) } else { Err("host_command_arguments_invalid") }
}
