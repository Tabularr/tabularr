//! The window's half of the start-up timeline in the supervisor's log.
//!
//! `deploy\run-app.ps1` logs when it started and how long each of its steps took. What happens
//! before it runs, and after the server binds, is only visible from here: when this process
//! started, when it asked Task Scheduler to start the Server, and when the port first answered.
//! Those land in the same file as `[shell]` lines, in the supervisor's own timestamp format, so
//! one file reads from the click to the page. See docs/DESKTOP.md "Start-up timeline".

use std::path::Path;
use std::sync::OnceLock;
use std::time::{Duration, Instant};

static PROCESS_STARTED: OnceLock<Instant> = OnceLock::new();

/// Records the moment this process began, once, at the top of `main`.
pub fn mark_process_start() {
    let _ = PROCESS_STARTED.set(Instant::now());
}

/// How long ago `main` began, or zero when it never recorded it.
pub fn since_process_start() -> Duration {
    PROCESS_STARTED.get().map(Instant::elapsed).unwrap_or_default()
}

/// Appends one `[shell]` line to `log`, best effort.
///
/// A diagnostic that could stop the window from starting the app is a bad trade, so every
/// failure is dropped. The supervisor writes this file too, and the lines here are written
/// at moments it is idle: before the task runs and while it polls a running server.
#[cfg(windows)]
pub fn append(log: &Path, message: &str) {
    use std::io::Write;

    let line = format!("{} [shell] {message}\r\n", local_timestamp());
    if let Ok(mut file) = std::fs::OpenOptions::new().create(true).append(true).open(log) {
        let _ = file.write_all(line.as_bytes());
    }
}

/// Off Windows systemd owns the Server and its journal, and this window starts nothing.
#[cfg(any(target_os = "linux", target_os = "macos"))]
pub fn append(_log: &Path, _message: &str) {}

/// Local wall-clock time as `yyyy-MM-dd HH:mm:ss.fff`, the supervisor's format.
#[cfg(windows)]
fn local_timestamp() -> String {
    use windows_sys::Win32::System::SystemInformation::GetLocalTime;

    // SAFETY: GetLocalTime fills the SYSTEMTIME it is given and cannot fail.
    let now = unsafe {
        let mut now = std::mem::zeroed();
        GetLocalTime(&mut now);
        now
    };

    format!(
        "{:04}-{:02}-{:02} {:02}:{:02}:{:02}.{:03}",
        now.wYear, now.wMonth, now.wDay, now.wHour, now.wMinute, now.wSecond, now.wMilliseconds
    )
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_process_clock_counts_from_the_first_mark() {
        mark_process_start();
        let first = since_process_start();
        mark_process_start();
        std::thread::sleep(Duration::from_millis(5));

        assert!(since_process_start() >= first + Duration::from_millis(5));
    }

    #[cfg(windows)]
    #[test]
    fn a_line_is_appended_in_the_supervisors_format() {
        let dir = std::env::temp_dir().join(format!("tabularr-timeline-{}", std::process::id()));
        std::fs::create_dir_all(&dir).unwrap();
        let log = dir.join("tabularr.out.log");
        std::fs::write(&log, "2026-11-08 10:00:00.000 [run-app] starting\r\n").unwrap();

        append(&log, "asked to start");

        let text = std::fs::read_to_string(&log).unwrap();
        let last = text.lines().last().unwrap();
        assert!(last.ends_with(" [shell] asked to start"), "{last}");
        assert_eq!(last.find(" [shell]"), Some(23), "{last}");
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[cfg(windows)]
    #[test]
    fn a_missing_folder_is_not_created() {
        let log = std::env::temp_dir()
            .join(format!("tabularr-timeline-missing-{}", std::process::id()))
            .join("tabularr.out.log");

        append(&log, "asked to start");

        assert!(!log.exists(), "the data root's folders belong to the installer");
    }
}
