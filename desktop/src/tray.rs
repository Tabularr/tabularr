//! Keeping a notification-area icon on screen whenever a Server is left running.
//!
//! On Windows the icon is `TabularrTray.exe`, and this process starts it rather than owning
//! one. The shell stays trayless there on purpose: that program reports on the Server in both
//! install shapes and outlives every window, which is exactly what is needed by a user who
//! closed the last window and left the Server serving.
//!
//! Only the installer used to start it, from the Startup shortcut and the Start Menu, so
//! choosing Exit on its own menu removed the only thing on screen saying the Server was
//! still there until the next sign-in.
//!
//! Starting it twice is safe. The program holds `Local\TabularrTrayIcon` and ends at once
//! when a second instance cannot take it, so this never has to ask whether one is already
//! running.
//!
//! On Linux and macOS this process draws the icon itself, in [`indicator`], because there is
//! no program to start. On macOS it sits in the menu bar.

use std::path::PathBuf;
use std::process::Command;

use crate::shape::InstallShape;

/// The program that draws the icon, beside this exe.
pub const TRAY_PROGRAM: &str = "TabularrTray.exe";

/// Make sure this machine's notification-area icon is on screen.
///
/// Does nothing outside the Desktop shape, from a developer's window, or in a checkout that
/// has no program to run. A failure to start it is not worth a word to the user: the icon is
/// how the Server announces itself, not something they asked for in this moment.
pub fn ensure_running(shape: InstallShape, port_overridden: bool) {
    if !should_start(shape, port_overridden) {
        return;
    }

    start_icon();
}

/// Start the icon in any shape, which the Service shape's sign-in shortcut asks for with
/// `--tray`. The icon reports on a service as well as on a task.
pub fn start_icon() {
    // The macOS Desktop shape draws its icon in this process, and there is no program to run.
    if cfg!(not(windows)) {
        return;
    }

    let Some(program) = program_path() else {
        return;
    };
    if !program.exists() {
        return;
    }

    let _ = Command::new(program).spawn();
}

/// Whether this machine and this window may start the icon at all.
///
/// Service shape is excluded because the Server there belongs to the machine, starts at
/// boot and was never this window's to represent. A `--port=N` window manages nothing, and
/// an icon it started would report on the installed app it is not talking to.
pub fn should_start(shape: InstallShape, port_overridden: bool) -> bool {
    shape == InstallShape::Desktop && !port_overridden
}

/// Where the tray program sits, which is beside this exe in `…\deploy\windows\shell`.
fn program_path() -> Option<PathBuf> {
    let exe = std::env::current_exe().ok()?;

    Some(exe.parent()?.join(TRAY_PROGRAM))
}

/// The Linux tray icon, drawn by this process through Tauri's tray and libayatana-appindicator3.
///
/// It shows whether the Server answers and offers Open Tabularr, New Window, Start Server, Stop
/// Server, the sign-in start as a check item, and Quit. It lives as long as this process, so with Keep in the Tray on, closing the
/// last window leaves it as the way back. The icon is a StatusNotifierItem, which KDE Plasma
/// shows and stock GNOME does not, so it is built only where a host answers on the session bus.
/// Without one, closing the last window quits, as it did before the tray.
/// See docs/DESKTOP.md "Linux".
///
/// On macOS the icon is an `NSStatusItem` in the menu bar, which every Mac shows, so it needs no
/// probe. See docs/DESKTOP.md "macOS".
#[cfg(any(target_os = "linux", target_os = "macos"))]
pub mod indicator {
    #[cfg(target_os = "linux")]
    use std::ffi::CString;
    use std::sync::Mutex;

    #[cfg(target_os = "linux")]
    use gtk::prelude::*;
    #[cfg(target_os = "linux")]
    use gtk::{gio, glib};
    use tauri::image::Image;
    use tauri::menu::{CheckMenuItem, Menu, MenuItem, PredefinedMenuItem};
    use tauri::tray::{TrayIcon, TrayIconBuilder};
    use tauri::{AppHandle, Manager};

    /// The menu items' ids, which the menu handler in main.rs matches.
    pub const OPEN: &str = "open";
    pub const NEW_WINDOW: &str = "new-window";
    pub const START: &str = "start-server";
    pub const STOP: &str = "stop-server";
    pub const SIGN_IN: &str = "start-at-sign-in";
    pub const QUIT: &str = "quit";

    /// The sign-in check item, in the words Settings, Desktop gives the same switch.
    #[cfg(target_os = "linux")]
    pub const SIGN_IN_LABEL: &str = "Start in the Tray When I Sign In";
    #[cfg(target_os = "macos")]
    pub const SIGN_IN_LABEL: &str = "Open in the Menu Bar When I Sign In";

    /// The two states, the Windows tray's largest frames, which brand/logo/icons.py writes.
    pub(super) const RUNNING: &[u8] = include_bytes!("../icons/tray/running.png");
    pub(super) const STOPPED: &[u8] = include_bytes!("../icons/tray/stopped.png");

    /// The libraries Tauri's indicator crate loads, in the order it tries them.
    ///
    /// It loads one on the first icon and panics when neither is installed, so this process
    /// asks first. A headless server installed without Recommends has neither.
    #[cfg(target_os = "linux")]
    pub const LIBRARIES: [&str; 2] = ["libayatana-appindicator3.so.1", "libappindicator3.so.1"];

    /// The session-bus name a tray host owns. KDE Plasma owns it, and GNOME owns it only with
    /// the AppIndicator extension installed.
    #[cfg(target_os = "linux")]
    pub const HOST: &str = "org.kde.StatusNotifierWatcher";

    /// The icon and the menu items that change with the Server.
    pub struct Indicator {
        icon: TrayIcon,
        status: MenuItem<tauri::Wry>,
        start: MenuItem<tauri::Wry>,
        stop: MenuItem<tauri::Wry>,
        sign_in: CheckMenuItem<tauri::Wry>,
        /// The state last drawn, so an unchanged state is not drawn again every second.
        shown: Mutex<Option<bool>>,
    }

    /// Whether the indicator library is installed, asked with `dlopen` the way Tauri loads it.
    #[cfg(target_os = "linux")]
    pub fn library_is_installed() -> bool {
        LIBRARIES.iter().any(|name| {
            let Ok(name) = CString::new(*name) else {
                return false;
            };
            // SAFETY: a valid C string and documented flags. The handle is closed at once, and
            // a library Tauri loaded already stays mapped.
            unsafe {
                let handle = libc::dlopen(name.as_ptr(), libc::RTLD_LAZY | libc::RTLD_LOCAL);
                if handle.is_null() {
                    return false;
                }
                libc::dlclose(handle);
            }

            true
        })
    }

    /// Whether a tray host answers on the session bus now.
    #[cfg(target_os = "linux")]
    pub fn host_is_present() -> bool {
        let Ok(bus) = gio::bus_get_sync(gio::BusType::Session, gio::Cancellable::NONE) else {
            return false;
        };

        bus.call_sync(
            Some("org.freedesktop.DBus"),
            "/org/freedesktop/DBus",
            "org.freedesktop.DBus",
            "NameHasOwner",
            Some(&(HOST,).to_variant()),
            glib::VariantTy::new("(b)").ok(),
            gio::DBusCallFlags::NONE,
            1000,
            gio::Cancellable::NONE,
        )
        .ok()
        .and_then(|reply| reply.get::<(bool,)>())
        .is_some_and(|(owned,)| owned)
    }

    /// Whether an icon built now would be on screen.
    #[cfg(target_os = "linux")]
    pub fn can_show() -> bool {
        library_is_installed() && host_is_present()
    }

    /// The menu bar is always there on macOS.
    #[cfg(target_os = "macos")]
    pub fn can_show() -> bool {
        true
    }

    /// Whether this process has its icon on screen.
    pub fn is_shown(app: &AppHandle) -> bool {
        app.try_state::<Indicator>().is_some()
    }

    /// Build the icon once. `on_menu` hears each item's id on the main thread.
    pub fn install<F>(app: &AppHandle, on_menu: F) -> tauri::Result<()>
    where
        F: Fn(&AppHandle, &str) + Send + Sync + 'static,
    {
        if is_shown(app) {
            return Ok(());
        }

        let status = MenuItem::with_id(app, "status", "Checking...", false, None::<&str>)?;
        let open = MenuItem::with_id(app, OPEN, "Open Tabularr", true, None::<&str>)?;
        let new_window = MenuItem::with_id(app, NEW_WINDOW, "New Window", true, None::<&str>)?;
        let start = MenuItem::with_id(app, START, "Start Server", false, None::<&str>)?;
        let stop = MenuItem::with_id(app, STOP, "Stop Server", false, None::<&str>)?;
        let sign_in = CheckMenuItem::with_id(app, SIGN_IN, SIGN_IN_LABEL, true, false, None::<&str>)?;
        let quit = MenuItem::with_id(app, QUIT, "Quit", true, None::<&str>)?;
        let menu = Menu::with_items(
            app,
            &[
                &status,
                &PredefinedMenuItem::separator(app)?,
                &open,
                &new_window,
                &PredefinedMenuItem::separator(app)?,
                &start,
                &stop,
                &PredefinedMenuItem::separator(app)?,
                &sign_in,
                &PredefinedMenuItem::separator(app)?,
                &quit,
            ],
        )?;

        let icon = TrayIconBuilder::with_id("tabularr")
            .icon(Image::from_bytes(STOPPED)?)
            .menu(&menu)
            .on_menu_event(move |app, event| on_menu(app, event.id().as_ref()))
            .build(app)?;

        app.manage(Indicator { icon, status, start, stop, sign_in, shown: Mutex::new(None) });

        Ok(())
    }

    /// Show whether the Server answers on `port`. Only a change is drawn.
    pub fn show_state(app: &AppHandle, answering: bool, port: u16) {
        let Some(indicator) = app.try_state::<Indicator>() else {
            return;
        };
        if let Ok(mut shown) = indicator.shown.lock() {
            if *shown == Some(answering) {
                return;
            }
            *shown = Some(answering);
        }

        if let Ok(image) = Image::from_bytes(if answering { RUNNING } else { STOPPED }) {
            let _ = indicator.icon.set_icon(Some(image));
        }
        let _ = indicator.status.set_text(status_text(answering, port));
        let _ = indicator.start.set_enabled(!answering);
        let _ = indicator.stop.set_enabled(answering);
    }

    /// Check the sign-in item when the setting is on. A click toggles the item before the
    /// setting is written, so this compares with the item rather than with what it last drew.
    pub fn show_sign_in(app: &AppHandle, on: bool) {
        let Some(indicator) = app.try_state::<Indicator>() else {
            return;
        };
        if indicator.sign_in.is_checked().ok() != Some(on) {
            let _ = indicator.sign_in.set_checked(on);
        }
    }

    /// The menu's first line, in the Windows tray's words.
    pub fn status_text(answering: bool, port: u16) -> String {
        if answering {
            format!("Running on port {port}")
        } else {
            "Not running".into()
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The menu's first line reads as the Windows tray's does.
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    #[test]
    fn the_linux_status_line_names_the_port_or_says_not_running() {
        assert_eq!(indicator::status_text(true, 7676), "Running on port 7676");
        assert_eq!(indicator::status_text(false, 7676), "Not running");
    }

    /// Both states decode, so a broken file fails here rather than leaving the tray blank.
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    #[test]
    fn the_linux_tray_states_are_pngs() {
        for bytes in [indicator::RUNNING, indicator::STOPPED] {
            let image = tauri::image::Image::from_bytes(bytes).expect("a PNG");
            assert_eq!((image.width(), image.height()), (40, 40));
        }
    }

    /// The order is the indicator crate's, so the probe and the load agree.
    #[cfg(target_os = "linux")]
    #[test]
    fn the_probe_asks_for_the_libraries_tauri_loads() {
        assert_eq!(indicator::LIBRARIES, ["libayatana-appindicator3.so.1", "libappindicator3.so.1"]);
    }

    /// The one shape whose Server this process starts is the one whose Server it has to
    /// keep represented on screen.
    #[test]
    fn only_a_desktop_install_starts_the_icon() {
        assert!(should_start(InstallShape::Desktop, false));
        assert!(
            !should_start(InstallShape::Service, false),
            "A service Server starts at boot and is not this window's to announce.",
        );
        assert!(
            !should_start(InstallShape::None, false),
            "Nothing registered means there is no Server to report on.",
        );
    }

    /// A developer's window points at a checkout's dev server while the icon it would start
    /// reads the installed app's port, so the two would disagree on screen.
    #[test]
    fn a_developer_window_starts_nothing() {
        assert!(!should_start(InstallShape::Desktop, true));
    }

    /// The name is shared with the build, the installer, and `stop-install-processes.ps1`.
    #[test]
    fn the_program_is_the_one_the_installer_ships() {
        assert_eq!(TRAY_PROGRAM, "TabularrTray.exe");
    }
}
