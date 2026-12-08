//! The assistant's ComSec login in Windows Credential Manager (D-016).
//!
//! The password is stored as a generic credential for the Windows user the worker runs
//! as (DPAPI-protected by Windows). It is read only at login time, held in a `Secret`
//! that never prints, and wiped from memory when dropped. It is never written to stdout,
//! logs, reports or the backend.

use std::ffi::c_void;
use std::fmt;

use windows::Win32::Security::Credentials::{
    CRED_PERSIST_LOCAL_MACHINE, CRED_TYPE_GENERIC, CREDENTIALW, CredDeleteW, CredFree, CredReadW,
    CredWriteW,
};
use windows::core::{BSTR, HSTRING, PWSTR};

/// A password as UTF-16, zeroed on drop. Debug/Display never show it.
pub struct Secret(Vec<u16>);

impl Secret {
    pub fn new(s: &str) -> Self {
        Secret(s.encode_utf16().collect())
    }

    pub fn is_empty(&self) -> bool {
        self.0.is_empty()
    }

    /// The secret as text, for an HTTP header. The copy is not wiped, so use it only for
    /// tokens, never for the ComSec password.
    pub fn expose(&self) -> String {
        String::from_utf16_lossy(&self.0)
    }

    /// A BSTR copy for UI Automation's Value pattern. The caller drops it immediately.
    pub fn to_bstr(&self) -> BSTR {
        BSTR::from_wide(&self.0)
    }
}

impl Drop for Secret {
    fn drop(&mut self) {
        for c in self.0.iter_mut() {
            // Volatile so the compiler cannot skip the wipe as a dead store.
            unsafe { std::ptr::write_volatile(c, 0) };
        }
    }
}

impl fmt::Debug for Secret {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("Secret(<hidden>)")
    }
}

pub struct StoredLogin {
    pub login_name: String,
    pub password: Secret,
}

pub fn store(target: &str, login_name: &str, password: &Secret) -> Result<(), String> {
    if login_name.trim().is_empty() || password.is_empty() {
        return Err("login name and password must not be empty".into());
    }
    let mut target_w: Vec<u16> = target.encode_utf16().chain([0]).collect();
    let mut user_w: Vec<u16> = login_name.encode_utf16().chain([0]).collect();
    let mut comment_w: Vec<u16> = "AI Office Assistant: ComSec login (D-016)"
        .encode_utf16()
        .chain([0])
        .collect();
    let blob = password.0.as_ptr() as *mut u8;
    let credential = CREDENTIALW {
        Type: CRED_TYPE_GENERIC,
        TargetName: PWSTR(target_w.as_mut_ptr()),
        Comment: PWSTR(comment_w.as_mut_ptr()),
        CredentialBlobSize: (password.0.len() * 2) as u32,
        CredentialBlob: blob,
        Persist: CRED_PERSIST_LOCAL_MACHINE,
        UserName: PWSTR(user_w.as_mut_ptr()),
        ..Default::default()
    };
    unsafe { CredWriteW(&credential, 0) }.map_err(|e| format!("could not save the credential: {e}"))
}

/// Reads the stored login. `Ok(None)` when nothing is stored for `target`.
pub fn load(target: &str) -> Result<Option<StoredLogin>, String> {
    let mut raw: *mut CREDENTIALW = std::ptr::null_mut();
    if let Err(e) = unsafe { CredReadW(&HSTRING::from(target), CRED_TYPE_GENERIC, None, &mut raw) }
    {
        // ERROR_NOT_FOUND (1168) as an HRESULT.
        if e.code().0 as u32 == 0x8007_0490 {
            return Ok(None);
        }
        return Err(format!("could not read the credential: {e}"));
    }
    let result = unsafe {
        let c = &*raw;
        let login_name = if c.UserName.is_null() {
            String::new()
        } else {
            c.UserName.to_string().unwrap_or_default()
        };
        let units = c.CredentialBlobSize as usize / 2;
        let wide = std::slice::from_raw_parts(c.CredentialBlob as *const u16, units);
        let password = Secret(wide.to_vec());
        // Wipe Windows' copy of the blob before freeing it.
        std::ptr::write_bytes(c.CredentialBlob, 0, c.CredentialBlobSize as usize);
        StoredLogin {
            login_name,
            password,
        }
    };
    unsafe { CredFree(raw as *const c_void) };
    Ok(Some(result))
}

pub fn clear(target: &str) -> Result<bool, String> {
    match unsafe { CredDeleteW(&HSTRING::from(target), CRED_TYPE_GENERIC, None) } {
        Ok(()) => Ok(true),
        Err(e) if e.code().0 as u32 == 0x8007_0490 => Ok(false),
        Err(e) => Err(format!("could not delete the credential: {e}")),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn secret_never_prints() {
        let s = Secret::new("hunter2");
        assert_eq!(format!("{s:?}"), "Secret(<hidden>)");
    }
}
