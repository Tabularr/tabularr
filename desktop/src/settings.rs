//! The Desktop app's own knobs, and the Windows facts they are made of.
//!
//! These are not in `SettingsRegistry` with the rest of the app's knobs. Everything the Server
//! can be configured to do is declared in `App\Config\SettingsRegistry` and stored per
//! installation: one Server, one set of preferences, shared by every client that connects to
//! it. These five are per-machine, per-user facts about a client.
//!
//!   - Keep the Server running when the window closes. That is a machine-local decision about
//!     this desktop. Stored in `app_settings` it would follow the Server, so closing a window
//!     on one machine would change what closing a window does on another, and a browser tab
//!     with no window to close would read it.
//!   - Say so when a close leaves the Server running. The notification is this desktop's, and
//!     its own Don't Show Again button writes the same key.
//!   - Start the Server at sign-in. That is a per-user Startup shortcut in this user's
//!     profile, and the shortcut is the setting, so there is nothing for the Server to store.
//!     In the Windows Service shape the Server starts with Windows, so the shortcut there
//!     opens the window and the tray icon instead. On Linux it is an XDG autostart entry that
//!     starts the window in the tray, because the Server is a system service that starts with
//!     the computer. The tray menus offer the same setting.
//!   - This machine's own named programs, for the Default Apps rule editor's app picker. The
//!     Server names an app only by this name; the program it runs stays on this machine.
//!   - Which title bar the window has. A browser tab has its own, and the right answer depends
//!     on this machine's window manager.
//!     docs/DESKTOP.md "The Desktop app's settings" records them.
//!
//! A key belongs here when it is per-machine, client-only and meaningless to a browser.
//! Anything else belongs in `SettingsRegistry`.
//!
//! `start_at_logon` is not stored. The other four reach the JSON file, because there is nothing
//! else to look at for those. `start_at_logon` is answered by asking
//! whether the Startup shortcut exists, which is the rule `Get-TabularrInstallShape`
//! states in `app-port.ps1`: answer by looking, never from a marker written earlier. A stored
//! copy is a second source of truth that goes stale when a user deletes the shortcut by hand,
//! an uninstall removes it, or a profile is roamed onto a machine where it was never created.
//! The symptom is a settings page reporting a logon start that will not happen.
//!
//! A developer's window changes nothing on this machine. `--port=N` points this process at a
//! checkout's dev server while `%APPDATA%` still names the real user profile, so an unguarded
//! write here would reconfigure the installed app from the thing being developed. It is the
//! same guard as `Endpoint::request_shutdown`. The dev window reads and writes its own
//! throwaway file under `%TEMP%` and does not touch the Startup folder. `manages_this_machine`
//! is how the settings page knows to say so rather than doing nothing.

use std::path::{Path, PathBuf};

/// Which title bar a window has.
///
/// `App` hides the system's and the page's top bar takes its place, with the window buttons at
/// its right end. `System` keeps the one Windows or the window manager draws. It serializes as
/// `"app"` or `"system"`. docs/DESKTOP.md "The title bar" covers how a window switches.
#[derive(serde::Serialize, serde::Deserialize, Debug, Clone, Copy, PartialEq, Eq, Default)]
#[serde(rename_all = "lowercase")]
pub enum TitleBar {
    #[default]
    App,
    System,
}

/// One of this machine's own programs, named on Settings, Desktop, Default Apps.
///
/// `name` is what a Default Apps rule on the Server names; the Server never learns `program`,
/// which stays in this file alone. Two apps may not share a name on one machine, because the
/// name is how a rule addresses one, but the same name can point at a different program on
/// another machine.
#[derive(serde::Serialize, serde::Deserialize, Debug, Clone, PartialEq, Eq)]
pub struct UserApp {
    pub name: String,
    pub program: PathBuf,
}

/// What this machine's own Settings page is told about a user-named app.
///
/// The page shows the program so a person can tell what a name runs, and says plainly when
/// that program has gone. It never sends the program anywhere: a rule on the Server names the
/// app alone, and `launch_user_app` looks the program up again by name.
#[derive(serde::Serialize, Debug, Clone, PartialEq, Eq)]
pub struct UserAppInfo {
    pub name: String,
    pub program: String,
    /// The program is no longer on this computer, so opening a file with this app fails.
    pub missing: bool,
}

impl UserAppInfo {
    pub fn of(app: &UserApp) -> Self {
        Self {
            name: app.name.clone(),
            program: app.program.display().to_string(),
            missing: !is_program(&app.program),
        }
    }
}

/// A path a user app can name: a file, or on macOS an application bundle, which is a folder
/// that `pick_user_app_program` offers and `commands::launch_program` hands to `open -a`.
pub fn is_program(path: &Path) -> bool {
    if path.is_file() {
        return true;
    }
    #[cfg(target_os = "macos")]
    if path.is_dir() && path.extension().and_then(|ext| ext.to_str()) == Some("app") {
        return true;
    }

    false
}

/// The shape of the file on disk: the stored knobs, plus the version that lets a later shape
/// be read. Schema 1 was `keep_in_tray` alone, schema 2 adds `open_action`, schema 3 adds
/// `title_bar`, schema 4 adds `still_running_notice`, schema 5 adds `sign_in_start_set` and
/// schema 6 adds `user_apps`. An older file has no field and reads through the serde default,
/// so the defaults are the migration.
#[derive(serde::Serialize, serde::Deserialize, Debug, Clone, PartialEq, Eq)]
pub struct StoredSettings {
    pub schema: u32,
    /// Closing the last window leaves the Server running, and says so. It is the default,
    /// and the behavior every application that runs in the tray has.
    pub keep_in_tray: bool,
    /// Closing the last window raises a notification saying the Server is still running.
    /// It is on by default, and the notification's own button turns it off.
    #[serde(default = "on")]
    pub still_running_notice: bool,
    #[serde(default)]
    pub title_bar: TitleBar,
    /// The Linux window has turned Start in the Tray When I Sign In on once, at the first open
    /// on a desktop with a tray. It is never turned on again, so a user's off stays off.
    #[serde(default)]
    pub sign_in_start_set: bool,
    /// This machine's own apps, named on the Default Apps settings. See docs/DESKTOP.md
    /// "Default apps".
    #[serde(default)]
    pub user_apps: Vec<UserApp>,
}

pub const SCHEMA: u32 = 6;

/// The serde default for a knob that a file older than its field reads as on.
fn on() -> bool {
    true
}

impl Default for StoredSettings {
    fn default() -> Self {
        Self {
            schema: SCHEMA,
            keep_in_tray: true,
            still_running_notice: true,
            title_bar: TitleBar::default(),
            sign_in_start_set: false,
            user_apps: Vec::new(),
        }
    }
}

/// What the page is handed: the stored knobs, the looked-up one, and whether this window can
/// change any of them.
#[derive(serde::Serialize, Debug, Clone, Copy, PartialEq, Eq)]
pub struct ShellSettings {
    pub keep_in_tray: bool,
    pub still_running_notice: bool,
    pub start_at_logon: bool,
    pub title_bar: TitleBar,
    /// False in a `--port=N` window. The page disables the controls and says why.
    pub manages_this_machine: bool,
    pub shape: crate::shape::InstallShape,
    /// Whether this process shows a tray icon of its own, which is the Linux window's. The
    /// Window switches apply there only with one, because they are about staying in it.
    pub tray: bool,
}

/// Reads and writes the desktop-store knobs for one launch of the shell.
pub struct SettingsStore {
    file: PathBuf,
    /// `--port=N`: this window manages nothing on this machine.
    borrowed: bool,
}

impl SettingsStore {
    pub fn new(borrowed: bool) -> Self {
        Self { file: settings_file(borrowed), borrowed }
    }

    /// Everything the settings page needs, looked up fresh.
    pub fn read(&self) -> ShellSettings {
        let stored = self.stored();
        let shape = crate::shape::InstallShape::detect();

        ShellSettings {
            keep_in_tray: stored.keep_in_tray,
            still_running_notice: stored.still_running_notice,
            start_at_logon: self.manages_this_machine() && sign_in_start_is_on(shape),
            title_bar: stored.title_bar,
            manages_this_machine: self.manages_this_machine(),
            shape,
            tray: false,
        }
    }

    /// Whether the sign-in start is on now, for the tray icon's check mark.
    ///
    /// It skips the shape, because the Linux and macOS forms are one file whatever runs the
    /// Server, and the tray asks it at every watcher turn.
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    pub fn starts_at_sign_in(&self) -> bool {
        self.manages_this_machine() && startup::shortcut_exists()
    }

    /// The sign-in start's files as they are now, for noticing a change made outside the app,
    /// such as a shortcut deleted in Explorer or an entry the desktop's own settings removed.
    ///
    /// On Windows it is both shapes' shortcuts rather than the setting, because the shape costs a
    /// process spawn and the watcher asks every second. Two file checks and the registry value
    /// beside each cost nothing.
    pub fn sign_in_fingerprint(&self) -> (bool, bool) {
        if self.borrowed {
            return (false, false);
        }

        #[cfg(windows)]
        {
            use crate::shape::InstallShape;

            (startup::is_on(InstallShape::Desktop), startup::is_on(InstallShape::Service))
        }

        #[cfg(not(windows))]
        {
            (startup::shortcut_exists(), false)
        }
    }

    /// Turn the sign-in start on or off, and leave every stored knob as it is.
    ///
    /// It is the tray menu's check item. The Linux and macOS icons call it in this process, and
    /// the Windows icon reaches it through `--start-at-sign-in`.
    pub fn set_start_at_logon(&self, wanted: bool) -> Result<(), String> {
        if self.borrowed {
            return Err("A --port window does not manage the installed copy's settings.".into());
        }

        let shape = crate::shape::InstallShape::detect();
        // Only when it differs, for the reason `write` gives.
        if wanted != sign_in_start_is_on(shape) {
            set_sign_in_start(shape, wanted)?;
        }

        Ok(())
    }

    /// Is this window in a position to change anything on this machine?
    ///
    /// It is asked on its own, because the close path needs this and nothing else, and
    /// `read()` costs a `schtasks` spawn to fill in the shape. That spawn is wasted twice
    /// there: the close path detected the shape a line earlier, and it is a process launch on
    /// the path where the process is about to exit.
    pub fn manages_this_machine(&self) -> bool {
        !self.borrowed
    }

    /// The stored half alone, which is what the close path asks, where the shortcut does not
    /// matter.
    ///
    /// It is read from disk when it is asked and never memoized on this struct. The settings
    /// page is a page in the same app, so a user turns "keep running in the tray" off and
    /// closes the window seconds later. A value latched at startup gives them the old behavior
    /// once, on the close they were trying to change.
    pub fn stored(&self) -> StoredSettings {
        let Ok(text) = std::fs::read_to_string(&self.file) else {
            return StoredSettings::default();
        };

        // A corrupt or half-written file reads as the defaults, never an error and never a
        // dialog. Nothing here is worth interrupting a close for.
        serde_json::from_str(&text).unwrap_or_default()
    }

    /// Apply what the page asked for, and report what the machine actually looks like now.
    ///
    /// The two halves are independent, so the shortcut can fail, for want of rights to the
    /// Startup folder or a launcher that was never built, without losing the tray preference
    /// the user set in the same click.
    pub fn write(
        &self,
        keep_in_tray: bool,
        still_running_notice: bool,
        start_at_logon: bool,
        title_bar: TitleBar,
    ) -> Result<ShellSettings, String> {
        if self.borrowed {
            return Err(
                "This window is attached to a development server with --port, so it does not \
                 manage the installed copy's settings."
                    .into(),
            );
        }

        let stored = StoredSettings {
            schema: SCHEMA,
            keep_in_tray,
            still_running_notice,
            title_bar,
            ..self.stored()
        };
        self.persist(&stored)?;

        // Only when it differs. Writing a shortcut that is already there is harmless, and
        // deleting and rewriting one moves its timestamp for no reason and reports a failure
        // for a change nobody asked for.
        let shape = crate::shape::InstallShape::detect();
        if start_at_logon != sign_in_start_is_on(shape) {
            set_sign_in_start(shape, start_at_logon)?;
        }

        Ok(self.read())
    }

    /// Turn the still-running notification off and keep every other stored knob.
    ///
    /// It is the notification's Don't Show Again button, which reaches a fresh process through
    /// the `tabularr-shell:` URI. That process has no page to send the full state, so it
    /// changes the one key.
    pub fn silence_still_running_notice(&self) -> Result<(), String> {
        if self.borrowed {
            return Err("A --port window does not manage the installed copy's settings.".into());
        }

        let stored = StoredSettings { schema: SCHEMA, still_running_notice: false, ..self.stored() };

        self.persist(&stored)
    }

    /// Turn Start in the Tray When I Sign In on, the first time the Linux window opens on a
    /// desktop that shows its tray icon, as tray apps there do by default.
    ///
    /// It happens once. An autostart entry already there, on or off, is the user's or the
    /// desktop's own choice and is left as it is. The answer is whether it was turned on.
    #[cfg(target_os = "linux")]
    pub fn set_sign_in_start_once(&self) -> Result<bool, String> {
        self.sign_in_start_once(startup::entry_is_present(), || startup::set(true))
    }

    /// The rule of [`Self::set_sign_in_start_once`], with the entry's presence and its writer
    /// handed in.
    #[cfg_attr(not(target_os = "linux"), allow(dead_code))]
    fn sign_in_start_once(
        &self,
        entry_is_present: bool,
        turn_on: impl FnOnce() -> Result<(), String>,
    ) -> Result<bool, String> {
        let stored = self.stored();
        if self.borrowed || stored.sign_in_start_set {
            return Ok(false);
        }

        if !entry_is_present {
            turn_on()?;
        }
        self.persist(&StoredSettings { schema: SCHEMA, sign_in_start_set: true, ..stored })?;

        Ok(!entry_is_present)
    }

    /// This machine's own apps, for the Default Apps settings' app pickers.
    pub fn list_user_apps(&self) -> Vec<UserApp> {
        self.stored().user_apps
    }

    /// The stored program for a named app, for `commands::launch_user_app`. `None` when no app
    /// of that name is on this machine, which is the fallback case Default Apps names: a
    /// rule's chosen app travels by name alone, and a PC with no app of that name falls back
    /// to the rule's browser choice.
    pub fn program_for_user_app(&self, name: &str) -> Option<PathBuf> {
        self.list_user_apps().into_iter().find(|app| app.name == name).map(|app| app.program)
    }

    /// Adds a named app, or replaces the program of one already named this on this machine.
    ///
    /// The name is this machine's own choice, never sent to or validated by the Server, so
    /// nothing here forbids a name a Default Apps rule does not (yet) use.
    ///
    /// A `--port=N` window may add and remove apps, unlike every other write here, because its
    /// `file` is its own throwaway file in the temp folder. The list it edits is the list it
    /// launches from, and the installed app's file is never touched.
    pub fn add_user_app(&self, name: String, program: PathBuf) -> Result<(), String> {
        let name = name.trim().to_string();
        if name.is_empty() {
            return Err("An app needs a name.".into());
        }
        if !is_program(&program) {
            return Err(format!("{} is not a program on this computer.", program.display()));
        }

        let mut stored = self.stored();
        stored.user_apps.retain(|app| app.name != name);
        stored.user_apps.push(UserApp { name, program });
        stored.schema = SCHEMA;

        self.persist(&stored)
    }

    /// Removes a named app. Removing one that is not there is the outcome asked for, not a
    /// failure, the same rule the Startup shortcut and the autostart entry follow. A
    /// `--port=N` window edits its own throwaway file, as `add_user_app` says.
    pub fn remove_user_app(&self, name: &str) -> Result<(), String> {
        let mut stored = self.stored();
        stored.user_apps.retain(|app| app.name != name);
        stored.schema = SCHEMA;

        self.persist(&stored)
    }

    fn persist(&self, stored: &StoredSettings) -> Result<(), String> {
        let Some(parent) = self.file.parent() else {
            return Err("The settings file has no folder to write into.".into());
        };
        std::fs::create_dir_all(parent).map_err(|error| error.to_string())?;

        let text = serde_json::to_string_pretty(stored).map_err(|error| error.to_string())?;

        // Written to a temporary file and renamed, for the reason the power intent is. This
        // file is read on a close path, and a half-written one read there becomes the defaults
        // at the moment the user's preference matters.
        let temporary = self.file.with_extension(format!("{}.tmp", std::process::id()));
        std::fs::write(&temporary, text).map_err(|error| error.to_string())?;
        if let Err(error) = std::fs::rename(&temporary, &self.file) {
            let _ = std::fs::remove_file(&temporary);

            return Err(error.to_string());
        }

        Ok(())
    }
}

/// `%APPDATA%\Tabularr\desktop-settings.json` on Windows and
/// `$XDG_CONFIG_HOME/tabularr/desktop-settings.json` elsewhere, or a throwaway under the
/// temporary directory for a developer's window.
///
/// It is not under the app's data root. That belongs to the Server, is restricted to SYSTEM
/// and Administrators on a service install, and travels with a backup, and where one machine's
/// window sits when it closes is not something to restore onto another machine.
/// `tauri-plugin-window-state`'s own file sits on the same line. See docs/DATA_DIRECTORY.md.
fn settings_file(borrowed: bool) -> PathBuf {
    if borrowed {
        return std::env::temp_dir().join("tabularr-shell-desktop-settings.dev.json");
    }

    platform_settings_file()
}

#[cfg(windows)]
fn platform_settings_file() -> PathBuf {
    let roaming = std::env::var_os("APPDATA")
        .map(PathBuf::from)
        .unwrap_or_else(std::env::temp_dir);

    roaming.join("Tabularr").join("desktop-settings.json")
}

#[cfg(target_os = "linux")]
fn platform_settings_file() -> PathBuf {
    xdg_settings_file(std::env::var_os("XDG_CONFIG_HOME"), std::env::var_os("HOME"))
}

/// `~/Library/Application Support/com.tabularr.tabularr.shell/desktop-settings.json` on macOS,
/// the folder Tauri keeps the window's state in. `Application Support/Tabularr` beside it is the
/// Server's data root, which this file stays out of for the reason above.
#[cfg(target_os = "macos")]
fn platform_settings_file() -> PathBuf {
    mac_settings_file(std::env::var_os("HOME"))
}

#[cfg(target_os = "macos")]
fn mac_settings_file(home: Option<std::ffi::OsString>) -> PathBuf {
    home.map(PathBuf::from)
        .unwrap_or_else(std::env::temp_dir)
        .join("Library")
        .join("Application Support")
        .join(MAC_SHELL_ID)
        .join("desktop-settings.json")
}

/// Have the sign-in agent open the app this window runs from, when the setting is on. The agent
/// names the app's executable, so after the app was moved or renamed it opens nothing at sign-in.
#[cfg(target_os = "macos")]
pub fn point_sign_in_at_this_app() {
    if let Err(reason) = startup::point_at_this_app() {
        eprintln!("[shell] the sign-in agent could not be pointed at this app: {reason}");
    }
}

/// The window's bundle identifier, which names its own folders.
#[cfg(target_os = "macos")]
pub const MAC_SHELL_ID: &str = "com.tabularr.tabularr.shell";

/// The XDG Base Directory rule: `XDG_CONFIG_HOME` when it is an absolute path, else
/// `$HOME/.config`. The specification says to ignore a relative value.
#[cfg(target_os = "linux")]
fn xdg_settings_file(
    config_home: Option<std::ffi::OsString>,
    home: Option<std::ffi::OsString>,
) -> PathBuf {
    let config = xdg_config_home(config_home, home).unwrap_or_else(std::env::temp_dir);

    config.join("tabularr").join("desktop-settings.json")
}

/// The XDG configuration folder, which the settings file and the autostart entry share.
#[cfg(target_os = "linux")]
fn xdg_config_home(config_home: Option<std::ffi::OsString>, home: Option<std::ffi::OsString>) -> Option<PathBuf> {
    config_home
        .map(PathBuf::from)
        .filter(|path| path.is_absolute())
        .or_else(|| home.map(|home| PathBuf::from(home).join(".config")))
}

// The Startup shortcut.

/// Whether the sign-in start is on. On Windows the shape says which shortcut answers.
fn sign_in_start_is_on(shape: crate::shape::InstallShape) -> bool {
    #[cfg(windows)]
    {
        startup::is_on(shape)
    }

    #[cfg(not(windows))]
    {
        let _ = shape;

        startup::shortcut_exists()
    }
}

/// Turn the sign-in start on or off. On Windows the shape says which shortcut to write.
fn set_sign_in_start(shape: crate::shape::InstallShape, wanted: bool) -> Result<(), String> {
    #[cfg(windows)]
    {
        startup::set(shape, wanted)
    }

    #[cfg(not(windows))]
    {
        let _ = shape;

        startup::set(wanted)
    }
}

#[cfg(windows)]
mod startup {
    //! The per-user Startup shortcut, which is the sign-in start, in either install shape.
    //!
    //! In the Desktop shape it starts the Server rather than a window, and the difference is
    //! the feature. `start-app.ps1`'s Desktop-shape answer to starting the app is to open the
    //! window, which is correct for a Start-menu click and wrong here, because a user who asked
    //! for the Server at sign-in did not ask for a window at every boot. `-ServerOnly` is the
    //! flag that script grew for this caller. It runs through `TabularrRun.exe` rather than
    //! `powershell.exe`, because powershell.exe is a console application and Windows shows its
    //! console before `-WindowStyle Hidden` is read.
    //!
    //! In the Service shape the Server starts with Windows, so the shortcut opens the window
    //! and the tray icon, through this exe and `--tray`. It has a name of its own, because
    //! Setup deletes the Desktop shape's shortcut when a machine moves to the service.
    //!
    //! Task Manager and Settings, Apps, Startup switch a shortcut off without removing it, in a
    //! registry value Windows reads at sign-in. The setting is on while the shortcut is there
    //! and not switched off, and turning it on drops that value.

    use std::os::windows::ffi::OsStrExt;
    use std::path::PathBuf;

    use crate::shape::InstallShape;

    use windows::core::{Interface, PCWSTR, PWSTR};
    use windows::Win32::System::Com::{
        CoCreateInstance, CoInitializeEx, CoTaskMemFree, CoUninitialize, IPersistFile,
        CLSCTX_INPROC_SERVER, COINIT_APARTMENTTHREADED,
    };
    use windows::Win32::UI::Shell::{
        FOLDERID_Startup, IShellLinkW, SHGetKnownFolderPath, ShellLink, KNOWN_FOLDER_FLAG,
    };
    use windows_sys::Win32::Foundation::ERROR_SUCCESS;
    use windows_sys::Win32::System::Registry::{
        RegDeleteKeyValueW, RegGetValueW, HKEY_CURRENT_USER, RRF_RT_REG_BINARY,
    };

    /// The Desktop shape's file name in the Startup folder. It is frozen, because the
    /// uninstaller deletes it by this name.
    pub(super) const SERVER_SHORTCUT: &str = "Tabularr Server.lnk";

    /// The Service shape's file name. It is frozen, because `install-service.ps1 -Uninstall`
    /// deletes it from every profile by this name.
    pub(super) const WINDOW_SHORTCUT: &str = "Tabularr.lnk";

    /// The shortcut that is the setting in `shape`, or none where there is no Server.
    pub(super) fn shortcut_name(shape: InstallShape) -> Option<&'static str> {
        match shape {
            InstallShape::Desktop => Some(SERVER_SHORTCUT),
            InstallShape::Service => Some(WINDOW_SHORTCUT),
            InstallShape::None => None,
        }
    }

    /// Whether the shortcut is there and Windows' own Startup apps settings have not switched
    /// it off.
    pub fn is_on(shape: InstallShape) -> bool {
        let Some(name) = shortcut_name(shape) else {
            return false;
        };

        shortcut_path(shape).is_some_and(|path| path.exists()) && !switched_off(STARTUP_APPROVED, name)
    }

    /// Where Task Manager and Settings record a Startup shortcut they switched off, as a value
    /// under its file name whose first byte is odd when it is off.
    const STARTUP_APPROVED: &str =
        "Software\\Microsoft\\Windows\\CurrentVersion\\Explorer\\StartupApproved\\StartupFolder";

    pub(super) fn switched_off(key: &str, name: &str) -> bool {
        let (key, name) = (wide(key), wide(name));
        let mut value = [0u8; 64];
        let mut size = value.len() as u32;
        let read = unsafe {
            RegGetValueW(
                HKEY_CURRENT_USER,
                key.as_ptr(),
                name.as_ptr(),
                RRF_RT_REG_BINARY,
                std::ptr::null_mut(),
                value.as_mut_ptr().cast(),
                &mut size,
            )
        };

        read == ERROR_SUCCESS && size > 0 && value[0] & 1 == 1
    }

    /// Drop what Windows recorded, so the shortcut runs at sign-in again. A value that is not
    /// there is the ordinary case.
    pub(super) fn forget_switch(key: &str, name: &str) {
        let (key, name) = (wide(key), wide(name));
        unsafe {
            RegDeleteKeyValueW(HKEY_CURRENT_USER, key.as_ptr(), name.as_ptr());
        }
    }

    pub fn set(shape: InstallShape, wanted: bool) -> Result<(), String> {
        let Some(name) = shortcut_name(shape) else {
            return Err("No installed Tabularr Server was found on this computer, so there is nothing to start \
                        at sign-in."
                .into());
        };
        let path = shortcut_path(shape)
            .ok_or_else(|| String::from("Windows did not say where the Startup folder is."))?;

        if !wanted {
            return match std::fs::remove_file(&path) {
                Ok(()) => Ok(()),
                // Already gone is the outcome that was asked for.
                Err(error) if error.kind() == std::io::ErrorKind::NotFound => Ok(()),
                Err(error) => Err(error.to_string()),
            };
        }

        let (target, arguments, description) = if shape == InstallShape::Service {
            window_command()?
        } else {
            server_command()?
        };

        write_shortcut(&path, &target, &arguments, WORKING_FOLDER, description)?;
        forget_switch(STARTUP_APPROVED, name);
        if switched_off(STARTUP_APPROVED, name) {
            return Err(format!(
                "Windows keeps it switched off. Turn it on under {} in Windows, where it is listed as {}.",
                crate::text::navigation_path(&["Settings", "Apps", "Startup"]),
                listed_as(shape)
            ));
        }

        Ok(())
    }

    /// The shortcut's name in Windows' Startup apps, which is the title of the program it runs.
    pub(super) fn listed_as(shape: InstallShape) -> &'static str {
        if shape == InstallShape::Service {
            "Tabularr"
        } else {
            "Tabularr Server"
        }
    }

    /// The folder a shortcut starts its program in, in the words Setup's shortcuts use. Windows
    /// cannot remove a folder that a process has as its working folder, so one in the program
    /// folder would leave that folder behind after an uninstall.
    pub(super) const WORKING_FOLDER: &str = "%USERPROFILE%";

    /// What the Service shape's shortcut runs: this exe with `--tray`, which opens the window
    /// and starts the tray icon.
    fn window_command() -> Result<(PathBuf, String, &'static str), String> {
        let exe = std::env::current_exe().map_err(|error| error.to_string())?;
        let here = exe
            .parent()
            .ok_or_else(|| String::from("This program is not in a folder."))?;

        // A checkout's build has no tray program beside it, and a shortcut to it would open a
        // development window at every sign-in.
        if !here.join(crate::tray::TRAY_PROGRAM).exists() {
            return Err("This window is not inside an installation, so there is nothing to open at sign-in.".into());
        }

        Ok((exe.clone(), crate::args::TRAY_FLAG.into(), "Open Tabularr when I sign in"))
    }

    /// What the Desktop shape's shortcut runs: the launcher and the starter script.
    ///
    /// Both files are siblings of this exe's own directory, `<app>\deploy\windows\shell\`, so
    /// they are found relative to it rather than from a path the page could influence.
    fn server_command() -> Result<(PathBuf, String, &'static str), String> {
        let exe = std::env::current_exe().map_err(|error| error.to_string())?;
        let here = exe
            .parent()
            .ok_or_else(|| String::from("This program is not in a folder."))?;

        let launcher = here.join("TabularrRun.exe");
        let starter = here
            .parent()
            .ok_or_else(|| String::from("This program is not in an installation."))?
            .join("start-app.ps1");

        // This refuses rather than falling back to powershell.exe. install-logon-task.ps1
        // does fall back, because a task that flashes a console beats no task, and this is a
        // checkbox a user just checked, where a console flash at every sign-in is not what they
        // asked for. A packaged install always has the launcher, because build-installer.ps1
        // fails the build without it, so this fires only in a checkout, where there is nothing
        // to start at logon.
        if !launcher.exists() {
            return Err(format!(
                "{} is missing, so there is nothing to start at sign-in without flashing a \
                 console window. This is a development checkout rather than an installation.",
                launcher.display()
            ));
        }
        if !starter.exists() {
            return Err(format!("{} is missing.", starter.display()));
        }

        let arguments = format!(
            "-NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File \
             \"{}\" -ServerOnly -Quiet",
            starter.display()
        );

        Ok((launcher, arguments, "Start Tabularr Server when I sign in"))
    }

    fn shortcut_path(shape: InstallShape) -> Option<PathBuf> {
        let folder = known_folder(&FOLDERID_Startup)?;

        Some(folder.join(shortcut_name(shape)?))
    }

    fn known_folder(id: &windows::core::GUID) -> Option<PathBuf> {
        unsafe {
            let raw: PWSTR = SHGetKnownFolderPath(id, KNOWN_FOLDER_FLAG(0), None).ok()?;
            if raw.is_null() {
                return None;
            }

            let value = raw.to_string().ok().map(PathBuf::from);
            // It is freed on both paths, because SHGetKnownFolderPath allocates with the
            // task allocator whether or not the string then converts.
            CoTaskMemFree(Some(raw.0 as *const std::ffi::c_void));

            value
        }
    }

    /// Build the .lnk. It uses COM, because a .lnk is a COM structured-storage document and
    /// there is no text format for one.
    fn write_shortcut(
        path: &std::path::Path,
        target: &std::path::Path,
        arguments: &str,
        working: &str,
        description: &str,
    ) -> Result<(), String> {
        unsafe {
            // This runs on the async runtime, which has no apartment of its own. The
            // apartment is held for this call and given back, which is the rule `drag_out.rs`
            // states for OLE: every successful initialize owes an uninitialize, including the
            // S_FALSE one that means another caller got here first.
            let apartment = CoInitializeEx(None, COINIT_APARTMENTTHREADED);
            if apartment.is_err() {
                return Err(format!("COM was not available ({apartment:?})."));
            }

            let outcome = build(path, target, arguments, working, description);

            CoUninitialize();

            outcome
        }
    }

    unsafe fn build(
        path: &std::path::Path,
        target: &std::path::Path,
        arguments: &str,
        working: &str,
        description: &str,
    ) -> Result<(), String> {
        let link: IShellLinkW = CoCreateInstance(&ShellLink, None, CLSCTX_INPROC_SERVER)
            .map_err(|error| error.to_string())?;

        let target = wide(&target.to_string_lossy());
        let arguments = wide(arguments);
        let working = wide(working);
        let description = wide(description);

        link.SetPath(PCWSTR(target.as_ptr())).map_err(|error| error.to_string())?;
        link.SetArguments(PCWSTR(arguments.as_ptr())).map_err(|error| error.to_string())?;
        link.SetWorkingDirectory(PCWSTR(working.as_ptr())).map_err(|error| error.to_string())?;
        link.SetDescription(PCWSTR(description.as_ptr())).map_err(|error| error.to_string())?;

        let file: IPersistFile = link.cast().map_err(|error| error.to_string())?;
        let destination = wide(&path.to_string_lossy());

        file.Save(PCWSTR(destination.as_ptr()), true)
            .map_err(|error| error.to_string())
    }

    fn wide(value: &str) -> Vec<u16> {
        std::ffi::OsStr::new(value)
            .encode_wide()
            .chain(std::iter::once(0))
            .collect()
    }
}

#[cfg(target_os = "linux")]
mod startup {
    //! The XDG autostart entry that starts the window in the tray at sign-in.
    //!
    //! The Server is a system service that starts with the computer, so on Linux the setting
    //! starts the window's process instead, with no window, showing the tray icon. The entry is
    //! a copy of the app's own desktop entry in `$XDG_CONFIG_HOME/autostart/`, and its presence
    //! is the setting, the rule the Windows Startup shortcut follows. KDE's and GNOME's own
    //! autostart settings list and remove the same file.

    use std::path::{Path, PathBuf};

    /// The app's desktop entry, which the package installs, and the autostart copy's name.
    pub const ENTRY: &str = "com.tabularr.tabularr.desktop";
    pub const APP_ENTRY: &str = "/usr/share/applications/com.tabularr.tabularr.desktop";

    /// What the copy runs: the launcher, asked for the tray. On a machine where the window
    /// cannot start, the launcher exits without opening a browser.
    pub const EXEC: &str = "Exec=tabularr-ui --tray";

    pub fn shortcut_exists() -> bool {
        autostart_entry()
            .and_then(|path| std::fs::read_to_string(path).ok())
            .is_some_and(|text| is_enabled(&text))
    }

    /// Whether any entry is there, including one a desktop's own settings turned off.
    pub fn entry_is_present() -> bool {
        autostart_entry().is_some_and(|path| path.exists())
    }

    pub fn set(wanted: bool) -> Result<(), String> {
        let path = autostart_entry()
            .ok_or_else(|| String::from("Neither XDG_CONFIG_HOME nor HOME names a folder for it."))?;

        if !wanted {
            return match std::fs::remove_file(&path) {
                Ok(()) => Ok(()),
                Err(error) if error.kind() == std::io::ErrorKind::NotFound => Ok(()),
                Err(error) => Err(format!("{} could not be removed ({error}).", path.display())),
            };
        }

        let source = std::fs::read_to_string(APP_ENTRY).map_err(|error| {
            format!(
                "{APP_ENTRY} could not be read ({error}), so there is no entry to start at sign-in. \
                 This is a development checkout rather than an installed package."
            )
        })?;

        write(&path, &autostart_text(&source))
    }

    fn write(path: &Path, text: &str) -> Result<(), String> {
        let parent = path.parent().ok_or_else(|| String::from("The autostart entry has no folder."))?;
        std::fs::create_dir_all(parent)
            .map_err(|error| format!("{} could not be created ({error}).", parent.display()))?;

        let temporary = path.with_extension(format!("{}.tmp", std::process::id()));
        std::fs::write(&temporary, text)
            .map_err(|error| format!("{} could not be written ({error}).", path.display()))?;
        std::fs::rename(&temporary, path).map_err(|error| {
            let _ = std::fs::remove_file(&temporary);
            format!("{} could not be written ({error}).", path.display())
        })
    }

    fn autostart_entry() -> Option<PathBuf> {
        let config = super::xdg_config_home(std::env::var_os("XDG_CONFIG_HOME"), std::env::var_os("HOME"))?;

        Some(config.join("autostart").join(ENTRY))
    }

    /// The app's entry with the tray launch in place of its own, and no startup notification,
    /// because no window appears to end the busy cursor. The source's comments are about the
    /// package and are left out of the copy.
    pub(super) fn autostart_text(source: &str) -> String {
        let mut text = String::new();
        let mut in_main = false;

        for line in source.lines() {
            let trimmed = line.trim();
            if trimmed.starts_with('#') {
                continue;
            }
            if trimmed.starts_with('[') {
                in_main = trimmed == "[Desktop Entry]";
            }
            if in_main {
                if trimmed.starts_with("Exec=") {
                    text.push_str(EXEC);
                    text.push('\n');
                    continue;
                }
                if trimmed.starts_with("StartupNotify=") {
                    text.push_str("StartupNotify=false\n");
                    continue;
                }
                if trimmed.starts_with("Hidden=") || trimmed.starts_with("X-GNOME-Autostart-enabled=") {
                    continue;
                }
            }
            text.push_str(line);
            text.push('\n');
        }

        text
    }

    /// The autostart specification's off switches. `Hidden=true` is how a desktop records an
    /// entry the user turned off without deleting it.
    pub(super) fn is_enabled(text: &str) -> bool {
        !text.lines().map(str::trim).any(|line| {
            line.eq_ignore_ascii_case("Hidden=true") || line.eq_ignore_ascii_case("X-GNOME-Autostart-enabled=false")
        })
    }
}

#[cfg(target_os = "macos")]
mod startup {
    //! The launchd agent that opens the window in the menu bar at sign-in.
    //!
    //! The Server's own agent already starts at sign-in, so on macOS the setting starts the
    //! window's process instead, with no window, showing its menu bar icon. The agent is a plist
    //! in `~/Library/LaunchAgents/`, and its presence is the setting, the rule the Windows
    //! Startup shortcut follows. launchd reads it at the next sign-in, so nothing is loaded now.

    use std::path::{Path, PathBuf};

    /// The agent's label, beside the Server's `com.tabularr.tabularr.server`.
    pub const LABEL: &str = "com.tabularr.tabularr.window";

    pub fn shortcut_exists() -> bool {
        plist_path().is_some_and(|path| path.is_file())
    }

    /// Writes the agent again when it is there and names another app than this one.
    pub fn point_at_this_app() -> Result<(), String> {
        let Some(text) = plist_path().and_then(|path| std::fs::read_to_string(path).ok()) else {
            return Ok(());
        };
        let exe = std::env::current_exe().map_err(|error| error.to_string())?;

        if app_bundle(&exe).is_none() || names(&text, &exe) {
            return Ok(());
        }

        set(true)
    }

    /// Whether an agent's text starts this executable.
    pub(super) fn names(text: &str, exe: &Path) -> bool {
        text.contains(&format!("<string>{}</string>", escape(&exe.to_string_lossy())))
    }

    pub fn set(wanted: bool) -> Result<(), String> {
        let path = plist_path().ok_or_else(|| String::from("HOME names no folder for the sign-in agent."))?;

        if !wanted {
            return match std::fs::remove_file(&path) {
                Ok(()) => Ok(()),
                Err(error) if error.kind() == std::io::ErrorKind::NotFound => Ok(()),
                Err(error) => Err(format!("{} could not be removed ({error}).", path.display())),
            };
        }

        let exe = std::env::current_exe().map_err(|error| error.to_string())?;
        if app_bundle(&exe).is_none() {
            return Err(String::from("This window is not inside Tabularr.app, so there is nothing to open at sign-in."));
        }
        let parent = path.parent().ok_or_else(|| String::from("The sign-in agent has no folder."))?;
        std::fs::create_dir_all(parent)
            .map_err(|error| format!("{} could not be created ({error}).", parent.display()))?;

        let temporary = path.with_extension(format!("{}.tmp", std::process::id()));
        std::fs::write(&temporary, plist_text(&exe))
            .map_err(|error| format!("{} could not be written ({error}).", path.display()))?;
        std::fs::rename(&temporary, &path).map_err(|error| {
            let _ = std::fs::remove_file(&temporary);
            format!("{} could not be written ({error}).", path.display())
        })
    }

    fn plist_path() -> Option<PathBuf> {
        let home = std::env::var_os("HOME").filter(|home| !home.is_empty())?;

        Some(PathBuf::from(home).join("Library").join("LaunchAgents").join(format!("{LABEL}.plist")))
    }

    /// `Tabularr.app` for an executable in its `Contents/MacOS`.
    pub(super) fn app_bundle(exe: &Path) -> Option<PathBuf> {
        let bundle = exe.parent()?.parent()?.parent()?;

        (bundle.extension()? == "app").then(|| bundle.to_path_buf())
    }

    /// The agent: the app's own executable starts with the tray flag, once, in the signed-in
    /// user's graphical session. macOS names the agent by its first program's file name in Login
    /// Items and its background notice, so that is the window's `Tabularr` rather than `open`.
    /// A second copy hands its arguments to the first through the single-instance plugin.
    ///
    /// `AssociatedBundleIdentifiers` files the agent under the app, with its name and icon. A
    /// Developer ID build carries a Team ID, and without the key macOS names its certificate's
    /// holder in the notice instead. macOS ignores the key for a build with no Team ID.
    pub(super) fn plist_text(exe: &Path) -> String {
        let exe = escape(&exe.to_string_lossy());

        format!(
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n\
             <!DOCTYPE plist PUBLIC \"-//Apple//DTD PLIST 1.0//EN\" \"http://www.apple.com/DTDs/PropertyList-1.0.dtd\">\n\
             <plist version=\"1.0\">\n\
             <dict>\n\
             \t<key>Label</key>\n\t<string>{LABEL}</string>\n\
             \t<key>AssociatedBundleIdentifiers</key>\n\t<array>\n\t\t<string>com.tabularr.tabularr</string>\n\t</array>\n\
             \t<key>ProgramArguments</key>\n\t<array>\n\
             \t\t<string>{exe}</string>\n\t\t<string>{flag}</string>\n\
             \t</array>\n\
             \t<key>RunAtLoad</key>\n\t<true/>\n\
             \t<key>LimitLoadToSessionType</key>\n\t<string>Aqua</string>\n\
             </dict>\n\
             </plist>\n",
            flag = crate::args::TRAY_FLAG,
        )
    }

    fn escape(text: &str) -> String {
        text.replace('&', "&amp;").replace('<', "&lt;").replace('>', "&gt;")
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn scratch(name: &str) -> PathBuf {
        let dir = std::env::temp_dir().join(format!("tabularr-shell-settings-{name}-{}", std::process::id()));
        std::fs::remove_dir_all(&dir).ok();
        std::fs::create_dir_all(&dir).unwrap();

        dir
    }

    fn store_in(dir: &std::path::Path) -> SettingsStore {
        SettingsStore { file: dir.join("desktop-settings.json"), borrowed: false }
    }

    /// The default is on, and a machine that has never opened the settings page gets it. A
    /// wrong default here is the difference between closing the window leaving the Server
    /// serving and closing it stopping a library scan.
    #[test]
    fn a_machine_that_has_never_been_configured_keeps_running_in_the_tray() {
        let dir = scratch("fresh");

        assert!(store_in(&dir).stored().keep_in_tray);

        std::fs::remove_dir_all(&dir).ok();
    }

    /// A file that cannot be parsed reads as the defaults rather than an error, because this
    /// is read on a close path, where there is nobody to show a complaint to.
    #[test]
    fn a_corrupt_file_reads_as_the_defaults() {
        let dir = scratch("corrupt");
        std::fs::write(dir.join("desktop-settings.json"), "{not json at all").unwrap();

        assert_eq!(store_in(&dir).stored(), StoredSettings::default());

        std::fs::remove_dir_all(&dir).ok();
    }

    #[test]
    fn what_was_written_is_what_is_read_back() {
        let dir = scratch("roundtrip");
        let store = store_in(&dir);

        store.persist(&StoredSettings {
            schema: SCHEMA,
            keep_in_tray: false,
            still_running_notice: false,
            title_bar: TitleBar::System,
            sign_in_start_set: true,
            user_apps: Vec::new(),
        }).unwrap();

        assert!(!store.stored().still_running_notice);
        assert_eq!(store.stored().title_bar, TitleBar::System);

        assert!(!store.stored().keep_in_tray);
        assert!(store.stored().sign_in_start_set);
        assert_eq!(store.stored().schema, SCHEMA);

        // Nothing is left behind. A stray .tmp is harmless in itself, and it is what a
        // dropped rename looks like.
        let strays: Vec<_> = std::fs::read_dir(&dir)
            .unwrap()
            .filter_map(|entry| entry.ok())
            .filter(|entry| entry.file_name().to_string_lossy().ends_with(".tmp"))
            .collect();
        assert!(strays.is_empty(), "the temporary file was not renamed away");

        std::fs::remove_dir_all(&dir).ok();
    }

    /// A developer's window does not reconfigure the installed app. `--port=N` changes the
    /// port and nothing else, so `%APPDATA%` still names the real profile and the Startup
    /// folder is still the real one. It is the same guard as `Endpoint::request_shutdown`.
    #[test]
    fn a_port_override_refuses_to_change_anything() {
        let store = SettingsStore::new(true);

        assert!(
            store.write(false, false, true, TitleBar::System).is_err(),
            "a --port= window must refuse",
        );
        assert!(store.silence_still_running_notice().is_err());
        assert!(store.set_start_at_logon(true).is_err(), "nor may the tray's check item");
        assert_eq!(store.sign_in_fingerprint(), (false, false), "and it watches no shortcut");
        assert!(
            !store.file.starts_with(
                std::env::var_os("APPDATA").map(PathBuf::from).unwrap_or_default()
            ) || std::env::var_os("APPDATA").is_none(),
            "and it must not even be pointed at the installed copy's file",
        );
    }

    /// Each Windows shape answers from its own shortcut. Setup deletes the Desktop shape's on a
    /// move to the service, so the service's sign-in start needs a name Setup keeps.
    #[cfg(windows)]
    #[test]
    fn each_windows_shape_has_its_own_sign_in_shortcut() {
        use crate::shape::InstallShape;

        assert_eq!(startup::shortcut_name(InstallShape::Desktop), Some("Tabularr Server.lnk"));
        assert_eq!(startup::shortcut_name(InstallShape::Service), Some("Tabularr.lnk"));
        assert_eq!(startup::shortcut_name(InstallShape::None), None);
        assert_eq!(startup::listed_as(InstallShape::Desktop), "Tabularr Server");
        assert_eq!(startup::listed_as(InstallShape::Service), "Tabularr");
        assert!(startup::set(InstallShape::None, true).is_err(), "with no Server there is nothing to start");
    }

    /// A shortcut switched off in Windows' own Startup apps settings is off, and turning the
    /// setting on drops the switch. The key here is the test's own, under this user.
    #[cfg(windows)]
    #[test]
    fn a_shortcut_windows_switched_off_is_off_until_it_is_turned_on() {
        use windows_sys::Win32::System::Registry::{RegDeleteTreeW, RegSetKeyValueW, HKEY_CURRENT_USER, REG_BINARY};

        let wide = |value: &str| value.encode_utf16().chain(std::iter::once(0)).collect::<Vec<u16>>();
        let key = format!("Software\\TabularrShellTest-{}", std::process::id());
        struct Removed(Vec<u16>);
        impl Drop for Removed {
            fn drop(&mut self) {
                unsafe { RegDeleteTreeW(HKEY_CURRENT_USER, self.0.as_ptr()) };
            }
        }
        let _removed = Removed(wide(&key));
        let record = |first: u8| unsafe {
            let value = [first, 0, 0, 0, 1, 2, 3, 4, 5, 6, 7, 8];
            RegSetKeyValueW(
                HKEY_CURRENT_USER,
                wide(&key).as_ptr(),
                wide("Tabularr.lnk").as_ptr(),
                REG_BINARY,
                value.as_ptr().cast(),
                value.len() as u32,
            );
        };

        assert!(!startup::switched_off(&key, "Tabularr.lnk"), "no value is the ordinary case");
        for (first, off) in [(2, false), (3, true), (6, false), (7, true)] {
            record(first);
            assert_eq!(startup::switched_off(&key, "Tabularr.lnk"), off, "first byte {first}");
        }
        assert!(!startup::switched_off(&key, "Tabularr Server.lnk"), "each shortcut has its own value");

        startup::forget_switch(&key, "Tabularr.lnk");
        assert!(!startup::switched_off(&key, "Tabularr.lnk"));
    }

    /// The page reads these field names, so a rename on this side reaches the other with no
    /// error.
    #[test]
    fn the_settings_serialize_in_the_vocabulary_the_page_reads() {
        let settings = ShellSettings {
            keep_in_tray: true,
            still_running_notice: true,
            start_at_logon: false,
            title_bar: TitleBar::App,
            manages_this_machine: true,
            shape: crate::shape::InstallShape::Desktop,
            tray: false,
        };

        let json = serde_json::to_string(&settings).unwrap();

        for field in ["keep_in_tray", "still_running_notice", "start_at_logon", "title_bar", "manages_this_machine", "shape", "tray"] {
            assert!(json.contains(field), "{field} is missing from {json}");
        }
        assert_eq!(serde_json::to_string(&TitleBar::App).unwrap(), "\"app\"");
        assert_eq!(serde_json::to_string(&TitleBar::System).unwrap(), "\"system\"");
    }

    /// The autostart copy keeps the app's entry, starts the tray instead of a window, and asks
    /// for no busy cursor, because no window appears to end it.
    #[cfg(target_os = "linux")]
    #[test]
    fn the_autostart_entry_is_the_app_entry_started_in_the_tray() {
        let source = "[Desktop Entry]\n# About the package.\nType=Application\nName=Tabularr\nExec=tabularr-ui\n\
                      Icon=com.tabularr.tabularr\nStartupNotify=true\nHidden=true\nStartupWMClass=tabularr-desktop\n";
        let text = startup::autostart_text(source);

        assert_eq!(
            text,
            "[Desktop Entry]\nType=Application\nName=Tabularr\nExec=tabularr-ui --tray\nIcon=com.tabularr.tabularr\n\
             StartupNotify=false\nStartupWMClass=tabularr-desktop\n",
        );
        assert!(startup::is_enabled(&text));
    }

    /// A desktop that turns the entry off without deleting it reads as off.
    #[cfg(target_os = "linux")]
    #[test]
    fn an_entry_the_desktop_turned_off_reads_as_off() {
        assert!(!startup::is_enabled("[Desktop Entry]\nExec=tabularr-ui --tray\nHidden=true\n"));
        assert!(!startup::is_enabled("[Desktop Entry]\nX-GNOME-Autostart-enabled=false\n"));
        assert!(startup::is_enabled("[Desktop Entry]\nX-GNOME-Autostart-enabled=true\n"));
    }

    /// The launcher's `--tray` is the flag the window's own parser reads.
    #[cfg(target_os = "linux")]
    #[test]
    fn the_autostart_entry_asks_for_the_flag_the_window_reads() {
        assert_eq!(startup::EXEC, format!("Exec=tabularr-ui {}", crate::args::TRAY_FLAG));
    }

    /// The file follows `XDG_CONFIG_HOME`, falls back to `~/.config`, and ignores a relative
    /// value as the XDG Base Directory specification says.
    #[cfg(target_os = "linux")]
    #[test]
    fn the_linux_settings_file_follows_xdg_config_home() {
        let file = |config: Option<&str>, home: Option<&str>| {
            xdg_settings_file(config.map(Into::into), home.map(Into::into))
        };

        assert_eq!(
            file(Some("/home/ana/.cfg"), Some("/home/ana")),
            PathBuf::from("/home/ana/.cfg/tabularr/desktop-settings.json"),
        );
        assert_eq!(
            file(None, Some("/home/ana")),
            PathBuf::from("/home/ana/.config/tabularr/desktop-settings.json"),
        );
        assert_eq!(
            file(Some("relative/cfg"), Some("/home/ana")),
            PathBuf::from("/home/ana/.config/tabularr/desktop-settings.json"),
        );
        assert_eq!(
            file(Some(""), Some("/home/ana")),
            PathBuf::from("/home/ana/.config/tabularr/desktop-settings.json"),
        );
    }

    /// The window's file sits in its own Application Support folder, beside the Server's data
    /// root rather than inside it.
    #[cfg(target_os = "macos")]
    #[test]
    fn the_mac_settings_file_is_the_windows_own() {
        assert_eq!(
            mac_settings_file(Some("/Users/ana".into())),
            PathBuf::from("/Users/ana/Library/Application Support/com.tabularr.tabularr.shell/desktop-settings.json"),
        );
    }

    /// The sign-in agent opens the app the window runs from, in the menu bar alone.
    #[cfg(target_os = "macos")]
    #[test]
    fn the_sign_in_agent_opens_this_app_in_the_menu_bar() {
        let app = startup::app_bundle(std::path::Path::new("/Applications/Tabularr.app/Contents/MacOS/Tabularr"));
        assert_eq!(app, Some(PathBuf::from("/Applications/Tabularr.app")));
        assert_eq!(startup::app_bundle(std::path::Path::new("/Users/ana/target/release/TabularrShell")), None);

        let text = startup::plist_text(std::path::Path::new("/Applications/Tabularr & Co.app/Contents/MacOS/Tabularr"));
        assert!(
            text.contains("<array>\n\t\t<string>/Applications/Tabularr &amp; Co.app/Contents/MacOS/Tabularr</string>\n\t\t<string>--tray</string>\n\t</array>"),
            "{text}"
        );
        assert!(!text.contains("/usr/bin/open"), "{text}");
        assert!(startup::names(&text, std::path::Path::new("/Applications/Tabularr & Co.app/Contents/MacOS/Tabularr")));
        assert!(!startup::names(&text, std::path::Path::new("/Applications/Tabularr.app/Contents/MacOS/Tabularr")), "a renamed app");
        assert!(text.contains("<string>com.tabularr.tabularr.window</string>"), "{text}");
        assert!(
            text.contains("<key>AssociatedBundleIdentifiers</key>\n\t<array>\n\t\t<string>com.tabularr.tabularr</string>\n\t</array>"),
            "{text}"
        );
    }

    /// A schema-2 file has no `title_bar`, and reads as the app's own title bar. Its
    /// `open_action` is an extra field now that the Rust struct no longer carries one, and
    /// serde ignores it rather than refusing the file.
    #[test]
    fn a_schema_2_file_reads_as_the_apps_own_title_bar() {
        let dir = scratch("schema2");
        std::fs::write(
            dir.join("desktop-settings.json"),
            r#"{"schema":2,"keep_in_tray":false,"open_action":"preview"}"#,
        ).unwrap();

        let stored = store_in(&dir).stored();
        assert_eq!(stored.title_bar, TitleBar::App);
        assert!(!stored.keep_in_tray);

        std::fs::remove_dir_all(&dir).ok();
    }

    /// A schema-3 file has no `still_running_notice`, and reads as on, which is what every
    /// install did before the setting existed.
    #[test]
    fn a_schema_3_file_still_says_the_server_is_running() {
        let dir = scratch("schema3");
        std::fs::write(
            dir.join("desktop-settings.json"),
            r#"{"schema":3,"keep_in_tray":true,"open_action":"preview","title_bar":"system"}"#,
        ).unwrap();

        let stored = store_in(&dir).stored();
        assert!(stored.still_running_notice);
        assert_eq!(stored.title_bar, TitleBar::System);

        std::fs::remove_dir_all(&dir).ok();
    }

    /// The notification's button changes its own key and leaves the others as the page saved
    /// them, because the process it runs in has no page to send the rest.
    #[test]
    fn silencing_the_notice_keeps_every_other_knob() {
        let dir = scratch("silence");
        let store = store_in(&dir);
        store.persist(&StoredSettings {
            schema: SCHEMA,
            keep_in_tray: true,
            still_running_notice: true,
            title_bar: TitleBar::System,
            sign_in_start_set: true,
            user_apps: Vec::new(),
        }).unwrap();

        store.silence_still_running_notice().unwrap();

        let stored = store.stored();
        assert!(!stored.still_running_notice);
        assert!(stored.keep_in_tray);
        assert_eq!(stored.title_bar, TitleBar::System);
        assert!(stored.sign_in_start_set);

        std::fs::remove_dir_all(&dir).ok();
    }

    #[test]
    fn the_first_open_turns_sign_in_start_on_once() {
        let dir = scratch("sign-in-once");
        let store = store_in(&dir);
        let mut writes = 0;

        assert_eq!(store.sign_in_start_once(false, || { writes += 1; Ok(()) }), Ok(true));
        assert_eq!(store.sign_in_start_once(false, || { writes += 1; Ok(()) }), Ok(false));
        assert_eq!(writes, 1, "A user who turned it off after the first open keeps it off.");
        assert!(store.stored().sign_in_start_set);
        assert!(store.stored().keep_in_tray, "The other knobs keep their defaults.");

        std::fs::remove_dir_all(&dir).ok();
    }

    #[test]
    fn an_entry_already_there_is_left_as_it_is() {
        let dir = scratch("sign-in-present");
        let store = store_in(&dir);

        assert_eq!(store.sign_in_start_once(true, || panic!("an entry that is there is not rewritten")), Ok(false));
        assert!(store.stored().sign_in_start_set);

        std::fs::remove_dir_all(&dir).ok();
    }

    #[test]
    fn a_failed_write_tries_again_at_the_next_open() {
        let dir = scratch("sign-in-failed");
        let store = store_in(&dir);

        assert!(store.sign_in_start_once(false, || Err("no autostart folder".into())).is_err());
        assert!(!store.stored().sign_in_start_set);

        std::fs::remove_dir_all(&dir).ok();
    }

    /// A machine that has never written the file gets one from the button, holding the
    /// defaults with the notice off.
    #[test]
    fn silencing_the_notice_on_a_fresh_machine_writes_the_defaults_with_it_off() {
        let dir = scratch("silence-fresh");
        let store = store_in(&dir);

        store.silence_still_running_notice().unwrap();

        assert_eq!(
            store.stored(),
            StoredSettings { still_running_notice: false, ..StoredSettings::default() },
        );

        std::fs::remove_dir_all(&dir).ok();
    }

    /// A fresh machine has no apps, and a schema-5 file, which predates `user_apps`, reads the
    /// same way: the serde default is the migration, as every earlier field's has been.
    #[test]
    fn a_fresh_machine_and_a_schema_5_file_both_have_no_user_apps() {
        let dir = scratch("user-apps-fresh");
        assert_eq!(store_in(&dir).list_user_apps(), Vec::new());

        std::fs::write(
            dir.join("desktop-settings.json"),
            r#"{"schema":5,"keep_in_tray":true,"open_action":"player","title_bar":"app","sign_in_start_set":true}"#,
        )
        .unwrap();
        assert_eq!(store_in(&dir).list_user_apps(), Vec::new());
        assert!(
            store_in(&dir).stored().sign_in_start_set,
            "earlier fields still read back."
        );

        std::fs::remove_dir_all(&dir).ok();
    }

    #[test]
    fn adding_an_app_needs_a_real_program_on_this_computer() {
        let dir = scratch("user-apps-missing-program");
        let store = store_in(&dir);

        let result = store.add_user_app("VLC".into(), dir.join("does-not-exist.exe"));

        assert!(result.is_err());
        assert_eq!(store.list_user_apps(), Vec::new());

        std::fs::remove_dir_all(&dir).ok();
    }

    #[test]
    fn adding_an_app_with_no_name_is_refused() {
        let dir = scratch("user-apps-no-name");
        let store = store_in(&dir);
        let program = dir.join("player.exe");
        std::fs::write(&program, b"").unwrap();

        assert!(store.add_user_app("   ".into(), program).is_err());

        std::fs::remove_dir_all(&dir).ok();
    }

    #[test]
    fn an_added_app_is_found_by_name_and_keeps_every_other_knob() {
        let dir = scratch("user-apps-add");
        let store = store_in(&dir);
        let program = dir.join("player.exe");
        std::fs::write(&program, b"").unwrap();

        store.add_user_app("VLC".into(), program.clone()).unwrap();

        assert_eq!(store.program_for_user_app("VLC"), Some(program));
        assert_eq!(store.program_for_user_app("ghost"), None);
        assert!(
            store.stored().keep_in_tray,
            "adding an app must not disturb the other knobs."
        );

        std::fs::remove_dir_all(&dir).ok();
    }

    /// Adding an app under a name already used on this machine replaces its program, since
    /// the name is how a rule addresses one, and the Server never learns the program, so a
    /// person is renaming the program the name points at rather than creating a second app.
    #[test]
    fn adding_an_app_under_an_existing_name_replaces_its_program() {
        let dir = scratch("user-apps-replace");
        let store = store_in(&dir);
        let first = dir.join("player-1.exe");
        let second = dir.join("player-2.exe");
        std::fs::write(&first, b"").unwrap();
        std::fs::write(&second, b"").unwrap();

        store.add_user_app("VLC".into(), first).unwrap();
        store.add_user_app("VLC".into(), second.clone()).unwrap();

        assert_eq!(store.list_user_apps().len(), 1);
        assert_eq!(store.program_for_user_app("VLC"), Some(second));

        std::fs::remove_dir_all(&dir).ok();
    }

    #[test]
    fn removing_an_app_that_is_not_there_is_not_an_error() {
        let dir = scratch("user-apps-remove-missing");
        let store = store_in(&dir);

        assert!(store.remove_user_app("ghost").is_ok());

        std::fs::remove_dir_all(&dir).ok();
    }

    #[test]
    fn removing_an_app_drops_only_that_name() {
        let dir = scratch("user-apps-remove");
        let store = store_in(&dir);
        let vlc = dir.join("vlc.exe");
        let handbrake = dir.join("handbrake.exe");
        std::fs::write(&vlc, b"").unwrap();
        std::fs::write(&handbrake, b"").unwrap();
        store.add_user_app("VLC".into(), vlc).unwrap();
        store
            .add_user_app("Handbrake".into(), handbrake.clone())
            .unwrap();

        store.remove_user_app("VLC").unwrap();

        assert_eq!(store.program_for_user_app("VLC"), None);
        assert_eq!(store.program_for_user_app("Handbrake"), Some(handbrake));

        std::fs::remove_dir_all(&dir).ok();
    }

    /// A `--port=N` window edits the apps in its own throwaway file, so a developer's window
    /// can add an app and open a file with it. Its other knobs stay refused.
    #[test]
    fn a_port_override_edits_user_apps_in_its_own_file_only() {
        let dir = scratch("user-apps-borrowed");
        let store = SettingsStore { file: dir.join("desktop-settings.dev.json"), borrowed: true };
        let program = dir.join("player.exe");
        std::fs::write(&program, b"").unwrap();

        store.add_user_app("VLC".into(), program.clone()).unwrap();
        assert_eq!(store.program_for_user_app("VLC"), Some(program));
        assert!(dir.join("desktop-settings.dev.json").is_file());

        store.remove_user_app("VLC").unwrap();
        assert_eq!(store.program_for_user_app("VLC"), None);
        assert!(store.write(false, false, false, TitleBar::default()).is_err());

        std::fs::remove_dir_all(&dir).ok();
    }

    /// The page says plainly when an app's program has left this computer, rather than the
    /// app failing only when a file is opened with it.
    #[test]
    fn an_app_whose_program_is_gone_reads_as_missing() {
        let dir = scratch("user-apps-gone");
        let store = store_in(&dir);
        let program = dir.join("player.exe");
        std::fs::write(&program, b"").unwrap();
        store.add_user_app("VLC".into(), program.clone()).unwrap();

        let present = UserAppInfo::of(&store.list_user_apps()[0]);
        assert!(!present.missing);
        assert_eq!(present.program, program.display().to_string());

        std::fs::remove_file(&program).unwrap();
        assert!(UserAppInfo::of(&store.list_user_apps()[0]).missing);

        std::fs::remove_dir_all(&dir).ok();
    }
}
