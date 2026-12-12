use crate::config::{constant_time_equal, digest, Configuration};
use crate::operations;
use crate::replay::ReplayStore;
use hmac::{Hmac, Mac};
use serde::de::{self, MapAccess, SeqAccess, Visitor};
use serde::{Deserialize, Deserializer, Serialize};
use serde_json::{Map, Value};
use sha2::{Digest, Sha256};
use std::collections::BTreeMap;
use std::fmt;
use time::{Duration, OffsetDateTime};

pub const VERSION: u64 = 1;
pub const MAXIMUM_FRAME_BYTES: usize = 65_536;
type HmacSha256 = Hmac<Sha256>;

#[derive(Deserialize)]
#[serde(deny_unknown_fields, rename_all = "camelCase")]
struct Challenge {
    binary_digest: String,
    nonce: String,
    protocol_version: u64,
    server_sid: String,
    signature: String,
    r#type: String,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Proof<'a> {
    binary_digest: &'a str,
    nonce: &'a str,
    process_id: u32,
    protocol_version: u64,
    server_sid: &'a str,
    r#type: &'static str,
    signature: String,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields, rename_all = "camelCase")]
struct Request {
    authorization_context: Authorization,
    database_id: String,
    deployment_id: String,
    expires_at: String,
    host_id: String,
    installation_id: String,
    issued_at: String,
    maintenance_generation: u64,
    maintenance_request_id: String,
    operation: String,
    parameters: BTreeMap<String, Value>,
    platform: String,
    protocol_version: u64,
    request_id: String,
    signature: String,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields, rename_all = "camelCase")]
struct Authorization {
    approval_id: String,
    operator_id: String,
    scope: String,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Response<'a> {
    evidence_reference: String,
    execution_status: &'static str,
    host_id: &'a str,
    observed_state: Value,
    operation: &'a str,
    protocol_version: u64,
    redacted_diagnostic: Option<&'static str>,
    request_id: &'a str,
    result_code: &'static str,
    signature: String,
    timestamp: String,
}

pub fn server_proof(frame: &[u8], config: &Configuration, key: &[u8]) -> Result<Vec<u8>, &'static str> {
    let value = unique_json(frame)?;
    let challenge: Challenge = serde_json::from_value(value.clone()).map_err(|_| "server_challenge_invalid")?;
    if challenge.protocol_version != VERSION
        || challenge.r#type != "server_identity_challenge"
        || challenge.nonce.len() != 64
        || !challenge.nonce.bytes().all(|b| b.is_ascii_hexdigit())
        || !constant_time_equal(challenge.binary_digest.as_bytes(), config.helper_binary_sha256.as_bytes())
        || !constant_time_equal(challenge.server_sid.as_bytes(), config.service_sid.as_bytes())
        || !verify_value_signature(value, key)?
    {
        return Err("server_challenge_authentication_failed");
    }
    let mut proof = Proof {
        binary_digest: &config.helper_binary_sha256,
        nonce: &challenge.nonce,
        process_id: std::process::id(),
        protocol_version: VERSION,
        server_sid: &config.service_sid,
        r#type: "server_identity_proof",
        signature: String::new(),
    };
    let unsigned = serde_json::to_value(&proof).map_err(|_| "server_proof_failed")?;
    proof.signature = sign_value(unsigned, key)?;
    serde_json::to_vec(&proof).map_err(|_| "server_proof_failed")
}

pub fn handle(frame: &[u8], config: &Configuration, key: &[u8], replay: &ReplayStore) -> Result<Vec<u8>, &'static str> {
    let value = unique_json(frame)?;
    let request: Request = serde_json::from_value(value.clone()).map_err(|_| "native_executor_request_invalid")?;
    validate_request(&request, &value, config, key)?;
    replay.claim(&request.request_id, &request.expires_at, key)?;
    let result = operations::execute(&request.operation, &request.parameters, config);
    let (status, code, evidence, diagnostic) = match result {
        Ok(value) => ("success", "operation_succeeded", value, None),
        Err(code) => ("failure", code, Value::Object(Map::new()), Some(code)),
    };
    let evidence_reference = hex::encode(Sha256::digest(canonical_bytes(&evidence)?));
    let mut response = Response {
        evidence_reference,
        execution_status: status,
        host_id: &config.host_id,
        observed_state: evidence,
        operation: &request.operation,
        protocol_version: VERSION,
        redacted_diagnostic: diagnostic,
        request_id: &request.request_id,
        result_code: code,
        signature: String::new(),
        timestamp: OffsetDateTime::now_utc().format(&time::format_description::well_known::Rfc3339).map_err(|_| "native_executor_response_failed")?,
    };
    let unsigned = serde_json::to_value(&response).map_err(|_| "native_executor_response_failed")?;
    response.signature = sign_value(unsigned, key)?;
    let bytes = serde_json::to_vec(&response).map_err(|_| "native_executor_response_failed")?;
    if bytes.len() > MAXIMUM_FRAME_BYTES { return Err("native_executor_response_too_large"); }
    Ok(bytes)
}

fn validate_request(request: &Request, value: &Value, config: &Configuration, key: &[u8]) -> Result<(), &'static str> {
    if request.protocol_version != VERSION || request.platform != "windows"
        || !hex_id(&request.request_id, 32) || !hex_id(&request.maintenance_request_id, 32)
        || request.maintenance_generation == 0 || !hex_id(&request.authorization_context.approval_id, 32)
        || !hex_id(&request.authorization_context.operator_id, 64)
        || request.authorization_context.scope != "host_maintenance"
    { return Err("native_executor_request_invalid"); }
    for (actual, expected) in [
        (&request.deployment_id, &config.deployment_id), (&request.installation_id, &config.installation_id),
        (&request.database_id, &config.database_id), (&request.host_id, &config.host_id),
    ] { if !constant_time_equal(actual.as_bytes(), expected.as_bytes()) { return Err("native_executor_identity_mismatch"); } }
    let issued = OffsetDateTime::parse(&request.issued_at, &time::format_description::well_known::Rfc3339).map_err(|_| "native_executor_request_invalid")?;
    let expires = OffsetDateTime::parse(&request.expires_at, &time::format_description::well_known::Rfc3339).map_err(|_| "native_executor_request_invalid")?;
    let now = OffsetDateTime::now_utc();
    if issued > now || expires <= now || expires - issued > Duration::seconds(120) { return Err("native_executor_request_expired"); }
    if !verify_value_signature(value.clone(), key)? { return Err("native_executor_authentication_failed"); }
    Ok(())
}

fn hex_id(value: &str, length: usize) -> bool { value.len() == length && value.bytes().all(|b| b.is_ascii_hexdigit() && !b.is_ascii_uppercase()) }

fn verify_value_signature(mut value: Value, key: &[u8]) -> Result<bool, &'static str> {
    let object = value.as_object_mut().ok_or("native_executor_request_malformed")?;
    let signature = object.remove("signature").and_then(|v| v.as_str().map(str::to_owned)).ok_or("native_executor_authentication_failed")?;
    if !digest(&signature) { return Ok(false); }
    let expected = sign_value(value, key)?;
    Ok(constant_time_equal(signature.as_bytes(), expected.as_bytes()))
}

fn sign_value(mut value: Value, key: &[u8]) -> Result<String, &'static str> {
    if let Some(object) = value.as_object_mut() { object.remove("signature"); }
    let mut mac = HmacSha256::new_from_slice(key).map_err(|_| "authentication_key_invalid")?;
    mac.update(&canonical_bytes(&value)?);
    Ok(hex::encode(mac.finalize().into_bytes()))
}

fn canonical_bytes(value: &Value) -> Result<Vec<u8>, &'static str> {
    serde_json::to_vec(&canonical(value)).map_err(|_| "canonical_serialization_failed")
}

fn canonical(value: &Value) -> Value {
    match value {
        Value::Array(values) => Value::Array(values.iter().map(canonical).collect()),
        Value::Object(values) => Value::Object(values.iter().map(|(k, v)| (k.clone(), canonical(v))).collect()),
        other => other.clone(),
    }
}

fn unique_json(bytes: &[u8]) -> Result<Value, &'static str> {
    if bytes.is_empty() || bytes.len() > MAXIMUM_FRAME_BYTES { return Err("native_executor_frame_too_large"); }
    let mut deserializer = serde_json::Deserializer::from_slice(bytes);
    let value = UniqueValue::deserialize(&mut deserializer).map_err(|_| "native_executor_request_malformed")?.0;
    deserializer.end().map_err(|_| "native_executor_request_malformed")?;
    Ok(value)
}

struct UniqueValue(Value);
impl<'de> Deserialize<'de> for UniqueValue {
    fn deserialize<D: Deserializer<'de>>(deserializer: D) -> Result<Self, D::Error> { deserializer.deserialize_any(UniqueVisitor) }
}
struct UniqueVisitor;
impl<'de> Visitor<'de> for UniqueVisitor {
    type Value = UniqueValue;
    fn expecting(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result { formatter.write_str("unique JSON") }
    fn visit_bool<E: de::Error>(self, value: bool) -> Result<Self::Value, E> { Ok(UniqueValue(Value::Bool(value))) }
    fn visit_i64<E: de::Error>(self, value: i64) -> Result<Self::Value, E> { Ok(UniqueValue(Value::Number(value.into()))) }
    fn visit_u64<E: de::Error>(self, value: u64) -> Result<Self::Value, E> { Ok(UniqueValue(Value::Number(value.into()))) }
    fn visit_f64<E: de::Error>(self, value: f64) -> Result<Self::Value, E> { serde_json::Number::from_f64(value).map(Value::Number).map(UniqueValue).ok_or_else(|| E::custom("non-finite number")) }
    fn visit_str<E: de::Error>(self, value: &str) -> Result<Self::Value, E> { Ok(UniqueValue(Value::String(value.to_owned()))) }
    fn visit_string<E: de::Error>(self, value: String) -> Result<Self::Value, E> { Ok(UniqueValue(Value::String(value))) }
    fn visit_none<E: de::Error>(self) -> Result<Self::Value, E> { Ok(UniqueValue(Value::Null)) }
    fn visit_unit<E: de::Error>(self) -> Result<Self::Value, E> { Ok(UniqueValue(Value::Null)) }
    fn visit_some<D: Deserializer<'de>>(self, d: D) -> Result<Self::Value, D::Error> { UniqueValue::deserialize(d) }
    fn visit_seq<A: SeqAccess<'de>>(self, mut seq: A) -> Result<Self::Value, A::Error> { let mut values=Vec::new(); while let Some(value)=seq.next_element::<UniqueValue>()? { values.push(value.0); } Ok(UniqueValue(Value::Array(values))) }
    fn visit_map<A: MapAccess<'de>>(self, mut map: A) -> Result<Self::Value, A::Error> { let mut values=Map::new(); while let Some(key)=map.next_key::<String>()? { if values.contains_key(&key) { return Err(de::Error::custom("duplicate field")); } values.insert(key, map.next_value::<UniqueValue>()?.0); } Ok(UniqueValue(Value::Object(values))) }
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test] fn duplicate_fields_fail_closed() { assert!(unique_json(br#"{"a":1,"a":2}"#).is_err()); }
    #[test] fn frame_limit_matches_php() { assert_eq!(MAXIMUM_FRAME_BYTES, 65_536); }
    #[test]
    fn php_fixture_uses_the_same_canonical_hmac() {
        let fixture: Value = serde_json::from_str(include_str!("../tests/fixtures/protocol-v1.json")).expect("fixture JSON");
        let key = hex::decode(fixture["keyHex"].as_str().expect("keyHex")).expect("hex key");
        assert!(verify_value_signature(fixture["validRequest"].clone(), &key).expect("request signature"));
        assert!(verify_value_signature(fixture["validResponse"].clone(), &key).expect("response signature"));
    }
}
