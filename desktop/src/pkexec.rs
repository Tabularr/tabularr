//! `pkexec`, which runs a helper the package installs as root once polkit allows it.

/// Where a distribution installs `pkexec`.
#[cfg(target_os = "linux")]
const PROGRAMS: [&str; 2] = ["/usr/bin/pkexec", "/bin/pkexec"];

/// The exit code when the person closed the password dialog.
pub const DISMISSED: i32 = 126;

/// The exit code when polkit refused, or no agent could ask.
pub const NOT_AUTHORIZED: i32 = 127;

#[cfg(target_os = "linux")]
pub fn program() -> Option<std::path::PathBuf> {
    PROGRAMS.iter().map(std::path::PathBuf::from).find(|path| path.is_file())
}
