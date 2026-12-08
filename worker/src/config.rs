//! Worker configuration: where ComSec is, which server it must connect to, and which
//! Credential Manager entry holds the assistant's ComSec login. Contains no secrets.

use std::fs;
use std::path::{Path, PathBuf};

use serde::{Deserialize, Serialize};

/// Credential Manager target holding the assistant's ComSec login (D-016).
pub const DEFAULT_CREDENTIAL_TARGET: &str = "OfficeAI/ComSec";

/// Credential Manager target holding this worker's backend token (WORKER_PROTOCOL.md).
pub const DEFAULT_BACKEND_CREDENTIAL_TARGET: &str = "OfficeAI/Backend";

/// Optional settings file next to the worker executable.
pub const CONFIG_FILE_NAME: &str = "comsec-worker.json";

#[derive(Debug, Clone, Serialize, Deserialize)]
#[serde(default)]
pub struct WorkerConfig {
    /// Executable started when ComSec is not running (plan §4.3.1).
    pub comsec_exe: PathBuf,
    /// Extra arguments for `comsec_exe`; empty for ComSec itself.
    pub comsec_args: Vec<String>,
    /// The login screen must show exactly this server before credentials are entered.
    pub server: String,
    pub credential_target: String,
    pub login_window_title: String,
    pub main_window_title_prefix: String,
    pub start_timeout_secs: u64,
    pub login_timeout_secs: u64,
    /// The Laravel backend; on the AI PC itself (D-018).
    pub backend_url: String,
    pub backend_credential_target: String,
    /// Seconds between claim attempts when no job is waiting.
    pub poll_secs: u64,
}

impl Default for WorkerConfig {
    fn default() -> Self {
        WorkerConfig {
            comsec_exe: PathBuf::from(
                r"C:\Program Files (x86)\SPC\Superior ComSec\ComSecApplication\Secretary.exe",
            ),
            comsec_args: Vec::new(),
            server: r"192.168.1.10\SPC".into(),
            credential_target: DEFAULT_CREDENTIAL_TARGET.into(),
            login_window_title: "Login to Superior ComSec".into(),
            main_window_title_prefix: "Superior ComSec".into(),
            // Generous for the AI PC's modest hardware (ComSec starts slowly there).
            // A cold start after a reboot was seen to take about 2 minutes.
            start_timeout_secs: 300,
            login_timeout_secs: 180,
            backend_url: "http://127.0.0.1:8000".into(),
            backend_credential_target: DEFAULT_BACKEND_CREDENTIAL_TARGET.into(),
            poll_secs: 5,
        }
    }
}

impl WorkerConfig {
    /// Loads `path`, or `comsec-worker.json` beside the executable, or the defaults.
    pub fn load(path: Option<&Path>) -> Result<(Self, Option<PathBuf>), String> {
        let candidate = match path {
            Some(p) => Some(p.to_path_buf()),
            None => std::env::current_exe()
                .ok()
                .and_then(|exe| exe.parent().map(|d| d.join(CONFIG_FILE_NAME)))
                .filter(|p| p.exists()),
        };
        match candidate {
            Some(p) => {
                let text = fs::read_to_string(&p)
                    .map_err(|e| format!("cannot read {}: {e}", p.display()))?;
                let cfg = serde_json::from_str(&text)
                    .map_err(|e| format!("invalid {}: {e}", p.display()))?;
                Ok((cfg, Some(p)))
            }
            None => Ok((WorkerConfig::default(), None)),
        }
    }

    /// File name of the ComSec process, used to recognise its windows.
    pub fn process_name(&self) -> String {
        self.comsec_exe
            .file_name()
            .map(|n| n.to_string_lossy().into_owned())
            .unwrap_or_default()
    }

    /// Host part of the server ("192.168.1.10" for `192.168.1.10\SPC`), as the main window shows it.
    pub fn server_host(&self) -> &str {
        self.server.split('\\').next().unwrap_or(&self.server)
    }
}
