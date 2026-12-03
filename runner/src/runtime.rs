//! Finds (or fetches) the FrankenPHP binary Eien runs apps on.

use std::env;
use std::fs;
use std::path::PathBuf;
use std::process::Command;

const RELEASES: &str = "https://github.com/php/frankenphp/releases/latest/download";

pub fn home() -> PathBuf {
    let base = env::var_os("HOME").map(PathBuf::from).unwrap_or_default();

    base.join(".eien")
}

pub fn managed_path() -> PathBuf {
    home().join("bin").join("frankenphp")
}

/// Order: $EIEN_RUNTIME, then ~/.eien/bin/frankenphp, then PATH.
pub fn locate() -> Option<PathBuf> {
    if let Some(custom) = env::var_os("EIEN_RUNTIME") {
        let custom = PathBuf::from(custom);

        if custom.is_file() {
            return Some(custom);
        }
    }

    let managed = managed_path();

    if managed.is_file() {
        return Some(managed);
    }

    let path = env::var_os("PATH")?;

    env::split_paths(&path)
        .map(|dir| dir.join("frankenphp"))
        .find(|candidate| candidate.is_file())
}

fn asset() -> Result<&'static str, String> {
    match (env::consts::OS, env::consts::ARCH) {
        ("macos", "aarch64") => Ok("frankenphp-mac-arm64"),
        ("macos", "x86_64") => Ok("frankenphp-mac-x86_64"),
        ("linux", "aarch64") => Ok("frankenphp-linux-aarch64"),
        ("linux", "x86_64") => Ok("frankenphp-linux-x86_64"),
        (os, arch) => Err(format!("no FrankenPHP build for {os}/{arch} yet")),
    }
}

pub fn download_url() -> Result<String, String> {
    Ok(format!("{RELEASES}/{}", asset()?))
}

pub fn install() -> Result<PathBuf, String> {
    let url = download_url()?;
    let target = managed_path();
    let partial = target.with_extension("part");

    fs::create_dir_all(target.parent().unwrap()).map_err(|e| e.to_string())?;

    println!("Fetching {url}");

    let status = Command::new("curl")
        .args(["-fL", "--progress-bar", "-o"])
        .arg(&partial)
        .arg(&url)
        .status()
        .map_err(|e| format!("could not run curl: {e}"))?;

    if !status.success() {
        let _ = fs::remove_file(&partial);

        return Err("download failed".into());
    }

    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;

        fs::set_permissions(&partial, fs::Permissions::from_mode(0o755))
            .map_err(|e| e.to_string())?;
    }

    fs::rename(&partial, &target).map_err(|e| e.to_string())?;

    Ok(target)
}
