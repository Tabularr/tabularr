//! Which install shape this machine has, and therefore whether this process owns the Server.
//!
//! The shape replaced the install mode.
//!
//! Three modes, `service`, `logon` and `app`, told the last two apart by whether the scheduled
//! task carried a `<LogonTrigger>`. Both user-session modes register the same task with the
//! same principal and the same action, so the trigger was a fact about when Windows starts the
//! app rather than about the app. That is now a per-user Startup shortcut the user toggles
//! from Settings, in `settings.rs`. What is left is the distinction that changes behavior:
//!
//!   - Service shape: a Windows service runs the Server. It starts at boot, it outlives every
//!     window, and stopping it needs elevation. This process is a client of it and never
//!     touches its lifecycle.
//!   - Desktop shape: a per-user scheduled task runs the Server, started on demand by this
//!     process. This process owns that lifecycle.
//!   - None: neither is registered. That is a checkout, or an install removed underneath a
//!     running window.
//!
//! The shape is answered by looking, every time, and it is never cached or read from a marker.
//!
//! It mirrors `Get-TabularrInstallShape` in `deploy\windows\app-port.ps1`. An install, an
//! uninstall or a shape switch can happen underneath a window opened hours earlier, and a
//! stale answer drives the wrong supervisor. The cost is one service-manager open and one
//! `schtasks /Query` per ask, which is milliseconds, on a settings page load and a window
//! close.
//!
//! The service is asked about first, because a machine should never have both, and if one did
//! the service is what starts at boot and therefore what is in charge.
//!
//! On Linux the Server is the package's systemd unit, so the answer is Service when systemd
//! has `tabularr.service` and None otherwise. There is no Desktop shape there.
//!
//! On macOS the Server is the user's launchd agent, so the answer is Desktop when its plist is
//! in place or this app carries a Server it can register, and None otherwise. There is no
//! Service shape there.

/// What runs the Server on this machine.
#[derive(Debug, Clone, Copy, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "lowercase")]
pub enum InstallShape {
    /// A Windows service. This process is a client and nothing more.
    Service,
    /// A per-user scheduled task this process starts on demand.
    Desktop,
    /// Neither is registered.
    None,
}

impl InstallShape {
    /// Does the Desktop app own the Server's lifecycle here?
    ///
    /// This is the question every close path asks. A window never owns the Server. This
    /// process does, and only in the Desktop shape. Answering `true` for a service would make
    /// closing a window try to stop something that needs elevation and belongs to the whole
    /// machine.
    pub fn owns_the_server(self) -> bool {
        matches!(self, Self::Desktop)
    }

    /// Look at the machine.
    pub fn detect() -> Self {
        if platform::service_is_registered(SERVICE_NAME) {
            return Self::Service;
        }

        if platform::task_is_registered(crate::endpoint::TASK_NAME) {
            return Self::Desktop;
        }

        Self::None
    }
}

/// Whether another account of this computer has the scheduled task, which [`InstallShape::detect`]
/// answers as none.
///
/// Windows shows a task to the account it runs as and to administrators, and answers any other account
/// as if there were none. Its registration in the registry is refused to such an account, which tells
/// the two apart. The tray and `app-port.ps1` ask the same.
pub fn belongs_to_another_account() -> bool {
    platform::task_key_is_refused(crate::endpoint::TASK_NAME)
}

/// The service manager's record of a service's state, or the Win32 error that refused it.
#[cfg(windows)]
pub use platform::service_status;

/// The WinSW service `deploy\windows\install-service.ps1` registers.
///
/// The name is frozen, like every other identifier in this deployment. The tray, the
/// installer, the uninstaller and `app-port.ps1` all spell it, and renaming it turns a shape
/// detection into "not installed". The Linux packages' systemd unit carries the same name.
pub const SERVICE_NAME: &str = "tabularr";

#[cfg(windows)]
mod platform {
    use std::os::windows::ffi::OsStrExt;
    use std::process::Command;

    use windows_sys::Win32::Foundation::{GetLastError, ERROR_ACCESS_DENIED};
    use windows_sys::Win32::System::Services::{
        CloseServiceHandle, OpenSCManagerW, OpenServiceW, QueryServiceStatusEx, SC_MANAGER_CONNECT,
        SC_STATUS_PROCESS_INFO, SERVICE_QUERY_CONFIG, SERVICE_QUERY_STATUS, SERVICE_STATUS_PROCESS,
    };

    /// Is a service by this name registered?
    ///
    /// It goes through the service manager rather than running `sc.exe query` and reading its
    /// exit code. `sc query` on a missing service exits 1060, which is readable enough, but it
    /// is a process spawn on a path that runs at every window close, and a spawn is what can
    /// paint a console when a flag is forgotten.
    ///
    /// It asks for SERVICE_QUERY_CONFIG rather than SERVICE_QUERY_STATUS. The question is
    /// whether the service exists, and asking for the narrower right keeps this working for a
    /// standard user. Windows refuses the right only on a service that exists, so an account
    /// that may not read this one still learns that it is registered.
    pub fn service_is_registered(name: &str) -> bool {
        let wide = wide(name);

        unsafe {
            let manager = OpenSCManagerW(std::ptr::null(), std::ptr::null(), SC_MANAGER_CONNECT);
            if manager.is_null() {
                // There are no rights to talk to the service manager. "Not a service
                // install" is the wrong answer, and it is the one with the least damage,
                // because the Desktop shape's paths ask the page or the task first and none
                // of them reaches past this process's own user.
                return false;
            }

            let service = OpenServiceW(manager, wide.as_ptr(), SERVICE_QUERY_CONFIG);
            let error = if service.is_null() { GetLastError() } else { 0 };
            if !service.is_null() {
                CloseServiceHandle(service);
            }
            CloseServiceHandle(manager);

            open_found_a_service(error)
        }
    }

    /// Whether opening a service by name, which ended in this Win32 error or 0, found one.
    pub fn open_found_a_service(error: u32) -> bool {
        error == 0 || error == ERROR_ACCESS_DENIED
    }

    /// The service manager's record of a service's state, or the Win32 error that refused it.
    pub fn service_status(name: &str) -> Result<SERVICE_STATUS_PROCESS, u32> {
        let wide = wide(name);

        unsafe {
            let manager = OpenSCManagerW(std::ptr::null(), std::ptr::null(), SC_MANAGER_CONNECT);
            if manager.is_null() {
                return Err(GetLastError());
            }
            let service = OpenServiceW(manager, wide.as_ptr(), SERVICE_QUERY_STATUS);
            let answer = if service.is_null() {
                Err(GetLastError())
            } else {
                let mut status: SERVICE_STATUS_PROCESS = std::mem::zeroed();
                let mut needed = 0u32;
                let answered = QueryServiceStatusEx(
                    service,
                    SC_STATUS_PROCESS_INFO,
                    (&mut status as *mut SERVICE_STATUS_PROCESS).cast(),
                    std::mem::size_of::<SERVICE_STATUS_PROCESS>() as u32,
                    &mut needed,
                );
                let answer = if answered == 0 { Err(GetLastError()) } else { Ok(status) };
                CloseServiceHandle(service);
                answer
            };
            CloseServiceHandle(manager);

            answer
        }
    }

    /// Is the per-user scheduled task registered?
    ///
    /// `schtasks /Query` exits non-zero when there is no such task. It is read as an exit code
    /// and never parsed, because its output is localized and UTF-16 and neither is worth
    /// reading to answer a yes-or-no question.
    pub fn task_is_registered(name: &str) -> bool {
        let mut command = Command::new("schtasks.exe");
        command.args(["/Query", "/TN", name]);
        crate::endpoint::no_console(&mut command);

        command
            .output()
            .map(|outcome| outcome.status.success())
            .unwrap_or(false)
    }

    /// Whether a task is registered where this account may not look.
    pub fn task_key_is_refused(name: &str) -> bool {
        key_is_refused(&format!(
            "SOFTWARE\\Microsoft\\Windows NT\\CurrentVersion\\Schedule\\TaskCache\\Tree\\{name}"
        ))
    }

    /// Whether a key of the machine's registry is there and refused to this account.
    pub fn key_is_refused(path: &str) -> bool {
        use windows_sys::Win32::System::Registry::{
            RegCloseKey, RegOpenKeyExW, HKEY, HKEY_LOCAL_MACHINE, KEY_READ,
        };

        let path = wide(path);
        let mut key: HKEY = std::ptr::null_mut();
        let error = unsafe { RegOpenKeyExW(HKEY_LOCAL_MACHINE, path.as_ptr(), 0, KEY_READ, &mut key) };
        if error == 0 {
            unsafe { RegCloseKey(key) };
        }

        error == ERROR_ACCESS_DENIED
    }

    fn wide(value: &str) -> Vec<u16> {
        std::ffi::OsStr::new(value)
            .encode_wide()
            .chain(std::iter::once(0))
            .collect()
    }
}

#[cfg(target_os = "linux")]
mod platform {
    use std::path::Path;

    /// Where a package or an administrator puts a system unit file.
    ///
    /// `/etc` holds an administrator's own units and overrides, `/usr/lib` is where the
    /// `.deb` and the `.rpm` install `tabularr.service`, and `/lib` is the same place on
    /// a system that is not merged-usr.
    pub const UNIT_DIRECTORIES: [&str; 3] =
        ["/etc/systemd/system", "/usr/lib/systemd/system", "/lib/systemd/system"];

    /// Does systemd know a unit by this name?
    ///
    /// It looks for the unit file rather than asking `systemctl`, because this runs at every
    /// window close and a file lookup costs no process spawn.
    pub fn service_is_registered(name: &str) -> bool {
        unit_file_exists(name, &UNIT_DIRECTORIES.map(Path::new))
    }

    pub fn unit_file_exists(name: &str, directories: &[&Path]) -> bool {
        let unit = format!("{name}.service");

        directories.iter().any(|directory| directory.join(&unit).exists())
    }

    /// There is no scheduled task off Windows, so there is no Desktop shape.
    pub fn task_is_registered(_name: &str) -> bool {
        false
    }

    /// Every account of a computer reads the same unit.
    pub fn task_key_is_refused(_name: &str) -> bool {
        false
    }
}

#[cfg(target_os = "macos")]
mod platform {
    /// macOS has no system service of this app's, because the agent runs in the user's session.
    pub fn service_is_registered(_name: &str) -> bool {
        false
    }

    /// The agent stands where Windows has its scheduled task. An app that carries a Server it
    /// has not registered yet counts too, because the first start registers it.
    pub fn task_is_registered(_name: &str) -> bool {
        crate::launch_agent::is_registered() || crate::launch_agent::bundled_program().is_some()
    }

    /// Each account registers an agent of its own from the app.
    pub fn task_key_is_refused(_name: &str) -> bool {
        false
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The invariant the client and server split exists to establish, asserted where a
    /// mutation would otherwise pass every other test in this file.
    #[test]
    fn only_the_desktop_shape_owns_the_server() {
        assert!(InstallShape::Desktop.owns_the_server());
        assert!(
            !InstallShape::Service.owns_the_server(),
            "A service outlives every window and needs elevation to stop. A window that \
             believed it owned one would try to stop the whole machine's Server on a close.",
        );
        assert!(
            !InstallShape::None.owns_the_server(),
            "Nothing registered means nothing this process may claim to manage.",
        );
    }

    /// An account that may not read the service has the Service shape all the same.
    #[cfg(windows)]
    #[test]
    fn a_service_this_account_may_not_read_is_registered() {
        use windows_sys::Win32::Foundation::{ERROR_ACCESS_DENIED, ERROR_SERVICE_DOES_NOT_EXIST};

        assert!(platform::open_found_a_service(0));
        assert!(platform::open_found_a_service(ERROR_ACCESS_DENIED));
        assert!(!platform::open_found_a_service(ERROR_SERVICE_DOES_NOT_EXIST));
    }

    /// `SECURITY` is every Windows computer's, and no account but the system reads it.
    #[cfg(windows)]
    #[test]
    fn a_registration_this_account_may_not_read_is_another_accounts() {
        assert!(platform::key_is_refused("SECURITY"));
        assert!(!platform::key_is_refused("SOFTWARE"));
        assert!(!platform::task_key_is_refused("tabularr-no-such-task"));
    }

    #[cfg(windows)]
    #[test]
    fn the_service_managers_record_is_read_or_refused_by_its_error() {
        use windows_sys::Win32::Foundation::ERROR_SERVICE_DOES_NOT_EXIST;
        use windows_sys::Win32::System::Services::SERVICE_RUNNING;

        assert_eq!(service_status("EventLog").map(|status| status.dwCurrentState), Ok(SERVICE_RUNNING));
        assert_eq!(
            service_status("tabularr-no-such-service").map(|status| status.dwCurrentState),
            Err(ERROR_SERVICE_DOES_NOT_EXIST),
        );
    }

    /// A unit file in any of the three directories makes the Service shape, and a missing
    /// one in all three makes none.
    #[cfg(target_os = "linux")]
    #[test]
    fn a_unit_file_in_any_unit_directory_is_a_service() {
        let root = std::env::temp_dir().join(format!("tabularr-shell-units-{}", std::process::id()));
        let (etc, usr_lib) = (root.join("etc"), root.join("usr-lib"));
        std::fs::create_dir_all(&etc).unwrap();
        std::fs::create_dir_all(&usr_lib).unwrap();
        let directories = [etc.as_path(), usr_lib.as_path()];

        assert!(!platform::unit_file_exists(SERVICE_NAME, &directories));

        std::fs::write(usr_lib.join("tabularr.service"), "[Unit]\n").unwrap();
        assert!(platform::unit_file_exists(SERVICE_NAME, &directories));
        assert!(
            !platform::unit_file_exists("tabularr-other", &directories),
            "only the unit by this name counts",
        );

        std::fs::remove_dir_all(&root).ok();
    }

    /// The packages install the unit to `/usr/lib/systemd/system`, which has to be searched.
    #[cfg(target_os = "linux")]
    #[test]
    fn the_package_unit_directory_is_searched() {
        assert!(platform::UNIT_DIRECTORIES.contains(&"/usr/lib/systemd/system"));
        assert!(platform::UNIT_DIRECTORIES.contains(&"/etc/systemd/system"));
        assert!(platform::UNIT_DIRECTORIES.contains(&"/lib/systemd/system"));
    }

    /// The page reads these as strings, so a rename on this side reaches the other with no
    /// error.
    #[test]
    fn the_shapes_serialize_in_the_vocabulary_the_page_reads() {
        let spelled = |shape: InstallShape| serde_json::to_string(&shape).unwrap();

        assert_eq!(spelled(InstallShape::Service), "\"service\"");
        assert_eq!(spelled(InstallShape::Desktop), "\"desktop\"");
        assert_eq!(spelled(InstallShape::None), "\"none\"");
    }
}
