//! Client for worker protocol v1 (WORKER_PROTOCOL.md): heartbeat, claim, progress,
//! result. The backend runs on the same PC (D-018); requests carry the worker's bearer
//! token from Credential Manager.

use std::time::Duration;

use serde::Deserialize;
use serde_json::{Value, json};
use ureq::Agent;

use crate::credentials::Secret;

pub const PROTOCOL: u32 = 1;

pub struct Backend {
    base: String,
    token: Secret,
    agent: Agent,
}

#[derive(Debug, Deserialize)]
pub struct Job {
    pub id: String,
    #[serde(rename = "type")]
    pub kind: String,
    pub payload: Value,
    pub attempt: u32,
}

#[derive(Deserialize)]
struct Claimed {
    job: Job,
}

impl Backend {
    pub fn new(base_url: &str, token: Secret) -> Self {
        let agent: Agent = Agent::config_builder()
            .http_status_as_error(false)
            .timeout_global(Some(Duration::from_secs(30)))
            .build()
            .into();
        Backend {
            base: base_url.trim_end_matches('/').to_string(),
            token,
            agent,
        }
    }

    /// POSTs `body` to `path`; returns the status and the JSON body, if any.
    fn post(&self, path: &str, body: &Value) -> Result<(u16, Option<Value>), String> {
        let url = format!("{}/api/worker/v1/{path}", self.base);
        let mut response = self
            .agent
            .post(&url)
            .header("Authorization", &format!("Bearer {}", self.token.expose()))
            .header("Accept", "application/json")
            .header("X-Worker-Version", env!("CARGO_PKG_VERSION"))
            .send_json(body)
            .map_err(|e| format!("backend unreachable ({url}): {e}"))?;
        let status = response.status().as_u16();
        let json = if status == 204 {
            None
        } else {
            response.body_mut().read_json::<Value>().ok()
        };
        match status {
            401 => Err(
                "backend refused the worker token (401); run: comsec-worker backend set-token"
                    .into(),
            ),
            s if s >= 500 => Err(format!("backend error {s}")),
            _ => Ok((status, json)),
        }
    }

    pub fn heartbeat(&self, status: Value) -> Result<(), String> {
        let (code, body) = self.post("heartbeat", &json!({ "status": status }))?;
        let protocol = body.as_ref().and_then(|b| b["protocol"].as_u64());
        if code != 200 || protocol != Some(PROTOCOL as u64) {
            return Err(format!(
                "unexpected heartbeat reply {code} (protocol {protocol:?}, worker speaks {PROTOCOL})"
            ));
        }
        Ok(())
    }

    /// Claims the next job of these types, if any.
    pub fn claim(&self, types: &[&str]) -> Result<Option<Job>, String> {
        match self.post("claim", &json!({ "types": types }))? {
            (204, _) => Ok(None),
            (200, Some(body)) => serde_json::from_value::<Claimed>(body)
                .map(|c| Some(c.job))
                .map_err(|e| format!("bad claim reply: {e}")),
            (code, _) => Err(format!("unexpected claim reply {code}")),
        }
    }

    pub fn progress(&self, job: &str, step: &str) -> Result<(), String> {
        match self.post(&format!("jobs/{job}/progress"), &json!({ "step": step }))? {
            (200, _) => Ok(()),
            (409, _) => Err("lease lost".into()),
            (code, _) => Err(format!("unexpected progress reply {code}")),
        }
    }

    /// Reports a job's outcome. 409 means the lease was lost (the job may have been given
    /// to another attempt); the result is then dropped by the backend.
    pub fn result(&self, job: &str, outcome: Result<Value, Value>) -> Result<(), String> {
        let body = match outcome {
            Ok(result) => json!({ "ok": true, "result": result }),
            Err(error) => json!({ "ok": false, "error": error }),
        };
        match self.post(&format!("jobs/{job}/result"), &body)? {
            (200, _) => Ok(()),
            (409, _) => Err(
                "lease lost before the result was reported; the backend kept its own state".into(),
            ),
            (code, _) => Err(format!("unexpected result reply {code}")),
        }
    }
}
