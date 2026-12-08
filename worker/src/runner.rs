//! `comsec-worker run`: the worker loop (WORKER_PROTOCOL.md). Sends a heartbeat with
//! ComSec's state, claims one job at a time, runs it and reports the result.
//!
//! Log lines carry job IDs, types, outcomes and timings only, never company or personal
//! data: the result goes to the backend, not to the console.

use std::thread::sleep;
use std::time::{Duration, Instant};

use serde_json::{Value, json};
use windows::Win32::UI::Accessibility::IUIAutomation;

use crate::backend::{Backend, Job};
use crate::comsec;
use crate::config::WorkerConfig;
use crate::credentials;
use crate::environment::{enable_dpi_awareness, local_time};
use crate::listing;
use crate::lookup::{self, Query};
use crate::uia::create_automation;

const HEARTBEAT_EVERY: Duration = Duration::from_secs(30);

/// Job types this worker can run.
pub const JOB_TYPES: &[&str] = &["comsec.lookup", "comsec.master_listing", "comsec.personal_listing"];

pub fn log(line: &str) {
    println!("{} {line}", local_time().0);
}

/// Runs until stopped (Ctrl+C or closing the window), or after one job/empty poll with
/// `once`.
pub fn run(cfg: &WorkerConfig, once: bool) -> Result<(), String> {
    enable_dpi_awareness();
    let stored = credentials::load(&cfg.backend_credential_target)?.ok_or_else(|| {
        format!(
            "no backend token stored under \"{}\"; run: comsec-worker backend set-token",
            cfg.backend_credential_target
        )
    })?;
    let backend = Backend::new(&cfg.backend_url, stored.password);
    let automation = create_automation(2000, 10000).map_err(|e| format!("UI Automation: {e}"))?;
    log(&format!(
        "worker \"{}\" {} polling {} (Ctrl+C to stop)",
        stored.login_name,
        env!("CARGO_PKG_VERSION"),
        cfg.backend_url
    ));

    let mut last_heartbeat: Option<Instant> = None;
    loop {
        if last_heartbeat.is_none_or(|t| t.elapsed() >= HEARTBEAT_EVERY) {
            let status = json!({ "comsec": comsec::detect(cfg) });
            match backend.heartbeat(status) {
                Ok(()) => last_heartbeat = Some(Instant::now()),
                Err(e) if once => return Err(e),
                Err(e) => log(&format!("heartbeat failed: {e}")),
            }
        }
        match backend.claim(JOB_TYPES) {
            Ok(Some(job)) => {
                handle(cfg, &automation, &backend, job);
                if once {
                    return Ok(());
                }
            }
            Ok(None) if once => {
                log("no job waiting");
                return Ok(());
            }
            Ok(None) => sleep(Duration::from_secs(cfg.poll_secs)),
            Err(e) if once => return Err(e),
            Err(e) => {
                log(&format!("claim failed: {e}"));
                sleep(Duration::from_secs(cfg.poll_secs.max(10)));
            }
        }
    }
}

fn handle(cfg: &WorkerConfig, automation: &IUIAutomation, backend: &Backend, job: Job) {
    let started = Instant::now();
    log(&format!(
        "job {} {} attempt {}: started",
        job.id, job.kind, job.attempt
    ));
    let outcome = execute(cfg, automation, &job);
    let summary = match &outcome {
        Ok(_) => "succeeded".to_string(),
        Err(e) => format!("stopped: {}", e["kind"].as_str().unwrap_or("error")),
    };
    log(&format!(
        "job {} {summary} in {:.1} s",
        job.id,
        started.elapsed().as_secs_f64()
    ));
    if let Err(e) = backend.result(&job.id, outcome) {
        log(&format!("job {}: could not report the result: {e}", job.id));
    }
}

fn execute(cfg: &WorkerConfig, automation: &IUIAutomation, job: &Job) -> Result<Value, Value> {
    run_job(cfg, automation, job).map_err(|e| blocked_or(cfg, e))
}

/// A failure while ComSec shows a window the worker did not expect (left open for a
/// person) is reported as `blocked`, naming the window, so the backend waits instead of
/// failing every following job.
fn blocked_or(cfg: &WorkerConfig, error: Value) -> Value {
    if error["kind"] != "failed" {
        return error;
    }
    match comsec::detect(cfg) {
        comsec::ComSecState::UnexpectedWindow { title, .. } => json!({
            "kind": "blocked",
            "window": title,
            "reason": format!(
                "ComSec is showing \"{title}\", which a person needs to close. {}",
                error["reason"].as_str().unwrap_or("")
            ),
            "step": error["step"],
        }),
        _ => error,
    }
}

fn run_job(cfg: &WorkerConfig, automation: &IUIAutomation, job: &Job) -> Result<Value, Value> {
    match job.kind.as_str() {
        "comsec.lookup" => {
            let Some(company) = job.payload["company"]
                .as_str()
                .filter(|c| !c.trim().is_empty())
            else {
                return Err(
                    json!({ "kind": "bad_request", "reason": "payload.company is missing" }),
                );
            };
            let details = job.payload["details"].as_bool().unwrap_or(true);
            let members = job.payload["members"].as_bool().unwrap_or(false);
            lookup::lookup(cfg, automation, Query::parse(company), details, members)
                .map(|r| serde_json::to_value(r).unwrap_or(Value::Null))
                .map_err(|e| serde_json::to_value(e).unwrap_or(Value::Null))
        }
        kind @ ("comsec.master_listing" | "comsec.personal_listing") => listing::read_report(
            cfg,
            automation,
            listing::report(kind).expect("a listing job type"),
            job.payload["export_only"].as_bool().unwrap_or(false),
        )
        .map(|r| serde_json::to_value(r).unwrap_or(Value::Null))
        .map_err(|e| serde_json::to_value(e).unwrap_or(Value::Null)),
        other => Err(
            json!({ "kind": "unsupported", "reason": format!("job type {other} is not handled by this worker") }),
        ),
    }
}
