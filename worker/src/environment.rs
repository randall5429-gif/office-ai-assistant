//! Facts about the machine and desktop session the inspection ran in. M2 needs these to
//! confirm the run happened on the AI PC, in the intended (console or remote) session.

use std::ffi::c_void;

use serde::Serialize;
use windows::Win32::Foundation::ERROR_SUCCESS;
use windows::Win32::System::Registry::{HKEY_LOCAL_MACHINE, RRF_RT_REG_SZ, RegGetValueW};
use windows::Win32::System::RemoteDesktop::{ProcessIdToSessionId, WTSGetActiveConsoleSessionId};
use windows::Win32::System::SystemInformation::{
    ComputerNameDnsHostname, GetComputerNameExW, GetLocalTime,
};
use windows::Win32::UI::HiDpi::{
    DPI_AWARENESS_CONTEXT_PER_MONITOR_AWARE_V2, GetDpiForSystem, SetProcessDpiAwarenessContext,
};
use windows::Win32::UI::WindowsAndMessaging::{
    GetSystemMetrics, SM_CMONITORS, SM_CXSCREEN, SM_CYSCREEN, SM_REMOTESESSION,
};
use windows::core::{HSTRING, PWSTR};

use crate::win32::{ProcessInfo, current_process_info};

pub const TOOL_NAME: &str = "comsec-inspect";
pub const TOOL_VERSION: &str = env!("CARGO_PKG_VERSION");

#[derive(Debug, Clone, Serialize)]
pub struct Environment {
    pub tool: &'static str,
    pub tool_version: &'static str,
    pub local_time: String,
    pub computer_name: Option<String>,
    pub os: OsInfo,
    pub session_id: Option<u32>,
    pub console_session_id: u32,
    /// True when this process runs in a Remote Desktop session rather than at the console.
    pub remote_session: bool,
    pub primary_screen: (i32, i32),
    pub monitors: i32,
    pub system_dpi: u32,
    pub tool_process: ProcessInfo,
}

#[derive(Debug, Clone, Serialize)]
pub struct OsInfo {
    pub product_name: Option<String>,
    pub display_version: Option<String>,
    pub current_build: Option<String>,
}

/// Makes coordinates physical pixels so UIA rectangles, window rectangles and screen
/// size agree on scaled displays. Call before any other window API.
pub fn enable_dpi_awareness() {
    unsafe {
        let _ = SetProcessDpiAwarenessContext(DPI_AWARENESS_CONTEXT_PER_MONITOR_AWARE_V2);
    }
}

pub fn collect() -> Environment {
    let mut session = 0u32;
    let session_id = unsafe { ProcessIdToSessionId(std::process::id(), &mut session) }
        .ok()
        .map(|_| session);
    Environment {
        tool: TOOL_NAME,
        tool_version: TOOL_VERSION,
        local_time: local_time().0,
        computer_name: computer_name(),
        os: os_info(),
        session_id,
        console_session_id: unsafe { WTSGetActiveConsoleSessionId() },
        remote_session: unsafe { GetSystemMetrics(SM_REMOTESESSION) } != 0,
        primary_screen: unsafe { (GetSystemMetrics(SM_CXSCREEN), GetSystemMetrics(SM_CYSCREEN)) },
        monitors: unsafe { GetSystemMetrics(SM_CMONITORS) },
        system_dpi: unsafe { GetDpiForSystem() },
        tool_process: current_process_info(),
    }
}

/// Local time as (ISO-like display string, file-name stamp).
pub fn local_time() -> (String, String) {
    let t = unsafe { GetLocalTime() };
    (
        format!(
            "{:04}-{:02}-{:02}T{:02}:{:02}:{:02}",
            t.wYear, t.wMonth, t.wDay, t.wHour, t.wMinute, t.wSecond
        ),
        format!(
            "{:04}{:02}{:02}-{:02}{:02}{:02}",
            t.wYear, t.wMonth, t.wDay, t.wHour, t.wMinute, t.wSecond
        ),
    )
}

fn computer_name() -> Option<String> {
    let mut size = 0u32;
    // The first call fails with ERROR_MORE_DATA and reports the required size.
    let _ = unsafe { GetComputerNameExW(ComputerNameDnsHostname, None, &mut size) };
    if size == 0 {
        return None;
    }
    let mut buf = vec![0u16; size as usize + 1];
    unsafe {
        GetComputerNameExW(
            ComputerNameDnsHostname,
            Some(PWSTR(buf.as_mut_ptr())),
            &mut size,
        )
    }
    .ok()?;
    Some(String::from_utf16_lossy(&buf[..size as usize]))
}

fn os_info() -> OsInfo {
    let current_build = os_value("CurrentBuild");
    let build: u32 = current_build
        .as_deref()
        .and_then(|b| b.parse().ok())
        .unwrap_or(0);
    // Windows 11 still reports "Windows 10 ..." as ProductName; build 22000+ is Windows 11.
    let product_name = os_value("ProductName").map(|p| {
        if build >= 22000 && p.starts_with("Windows 10") {
            p.replacen("Windows 10", "Windows 11", 1)
        } else {
            p
        }
    });
    OsInfo {
        product_name,
        display_version: os_value("DisplayVersion"),
        current_build,
    }
}

fn os_value(name: &str) -> Option<String> {
    let key = HSTRING::from(r"SOFTWARE\Microsoft\Windows NT\CurrentVersion");
    let value = HSTRING::from(name);
    let mut size = 0u32;
    let status = unsafe {
        RegGetValueW(
            HKEY_LOCAL_MACHINE,
            &key,
            &value,
            RRF_RT_REG_SZ,
            None,
            None,
            Some(&mut size),
        )
    };
    if status != ERROR_SUCCESS || size == 0 {
        return None;
    }
    let mut buf = vec![0u16; size as usize / 2 + 1];
    let status = unsafe {
        RegGetValueW(
            HKEY_LOCAL_MACHINE,
            &key,
            &value,
            RRF_RT_REG_SZ,
            None,
            Some(buf.as_mut_ptr() as *mut c_void),
            Some(&mut size),
        )
    };
    if status != ERROR_SUCCESS {
        return None;
    }
    let chars = (size as usize / 2).saturating_sub(1); // size includes the terminating NUL
    Some(String::from_utf16_lossy(&buf[..chars]))
}
