//! The command line: three flags, and a rule about everything else.
//!
//! An argument this module does not understand is fatal, which is the invariant the file
//! keeps.
//!
//! A permissive parser that scans for `--port=N` and skips what it does not recognize falls
//! back to 7676, the installed app. A launch that asks for a checkout's dev server and gets
//! the spelling slightly wrong then opens a window onto a different installation of Media
//! Browser, looking like the one that was asked for.
//!
//! Measured on that parser, `--port 8321`, with a space instead of an equals sign, arrives as
//! the two arguments `--port` and `8321`, neither of which matches `--port=`. Both were
//! skipped, the window opened on the installed app's older build, and its page invoked a
//! Tauri command this shell had deleted. The visible symptom was
//! `Command plugin:drag|start_drag not allowed by ACL`, which points at the drag, at the ACL
//! and at the capability file, and all three were correct. Several rounds of testing went by
//! before the ignored argument was found.
//!
//! What is accepted is `--selftest`, `--port=<1-65535>`, `--focus`, `--server-stopped`,
//! `--server-restarting`, `--tray`, `--start-at-sign-in=on|off`,
//! `--after-update=window|menu-bar|nothing` and the one URI the still-running notification's button
//! opens. Anything else earns a complaint naming what was
//! seen. The Start-menu and desktop shortcuts pass no arguments, the tray passes the four flags
//! it uses, and Windows passes the URI, so strictness costs nothing and the developer aid stops
//! misreporting which app it opened.

/// What the command line asked for.
#[derive(Debug, Default, PartialEq, Eq)]
pub struct Launch {
    /// `--port=N`: attach to a server on this machine's port instead of the configured one.
    ///
    /// It is a port and not a URL. The host is always 127.0.0.1, because this window is for
    /// this machine's Tabularr, and an argument that could point it at an arbitrary
    /// site would turn it into a browser with no chrome and no address bar.
    pub port: Option<u16>,
    /// `--selftest`: prove the page-to-shell bridge on this machine and report through the
    /// server's access log. See the SELFTEST constant in main.rs.
    pub selftest: bool,
    /// `--focus`: show the app, by bringing the open window forward or opening one when none is.
    ///
    /// The Windows tray's "Open Tabularr" passes this, and it is the only caller that should.
    /// On Windows a launch without it opens another window, because a program with several
    /// windows opens a new one at every launch there, from the Start menu, the desktop icon, or
    /// Shift+click on its taskbar button, as Chrome, Edge, and File Explorer do. Open is the
    /// ordinary way back to a window closed to the tray, so it asks for the open window instead,
    /// or a click on it through the day would stack up windows. On Linux and macOS every later
    /// launch shows the app, as `what_a_later_launch_asks` in main.rs explains, so there the flag
    /// changes nothing.
    ///
    /// It means something only to a second launch, which is why `main()` never reads it. On
    /// the first there is nothing to focus and the process goes on to build the first window,
    /// which is what the tray asked for. It is read in the single-instance callback, which
    /// parses the second process's command line through this same function.
    pub focus: bool,
    /// `--server-stopped`: the Server was stopped from outside, so every window says so.
    ///
    /// The tray's Stop Server passes this once the stop is under way. Each window covers its
    /// page with the overlay that offers Start and Close, rather than sitting over a Server
    /// that is gone. Like `focus` it means something only to a second launch. On a first
    /// launch there is no window to tell and none is opened.
    pub server_stopped: bool,
    /// `--server-restarting`: the Server is restarting from outside, so every window says so.
    ///
    /// The tray's Restart Server passes this once the restart is asked for. Each window shows
    /// the restart overlay and reloads into the new Server once it answers. On a first launch
    /// there is no window to tell and none is opened.
    pub server_restarting: bool,
    /// [`SILENCE_NOTICE_URI`]: the still-running notification's Don't Show Again button.
    ///
    /// It turns that notification off and opens no window. Windows starts this exe with the
    /// URI as its only argument, whether or not the app is running, because the process that
    /// raised the notification exited when its last window closed.
    pub silence_notice: bool,
    /// `--tray`: start with the tray icon and no window, which the Linux autostart entry asks
    /// for at sign-in.
    ///
    /// Where no tray host appears, a window opens instead, because a process with neither
    /// would be invisible. A second launch with it does nothing, because the app is already
    /// running and sign-in asked for nothing more.
    ///
    /// The Windows tray icon is a program of its own, so on Windows this starts that icon
    /// and the window opens as on any launch. The Service shape's sign-in shortcut passes it.
    pub tray: bool,
    /// `--start-at-sign-in=on` or `=off`: the Windows tray icon's check item.
    ///
    /// It turns the sign-in start on or off and opens no window, like the notification's URI.
    /// A running app's windows are told, so a settings page on screen shows the change.
    pub start_at_sign_in: Option<bool>,
    /// `--after-update=window`, `=menu-bar` or `=nothing`: the first start after an update replaced
    /// the app, with what the old app had on the screen.
    ///
    /// On macOS `deploy/macos/update-app.sh` passes it. Every start sets up the Server this app
    /// carries, and what follows differs: a window opens, the menu bar icon comes back alone, or
    /// nothing is shown and the process ends. When the new Server does not come up, a window opens
    /// in all three and says why. The script of one version starts the app of the next, so a later
    /// version reads these three too.
    ///
    /// On Windows Setup passes `=window` alone, through `deploy/windows/open-windows-again.ps1`, for
    /// each person whose window it ended. The windows then open on the pages they showed, as
    /// open_windows.rs says, and in front of the other windows.
    pub after_update: Option<AfterUpdate>,
}

/// What the app had on the screen before Install Update replaced it, which the new one shows again.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum AfterUpdate {
    Window,
    MenuBar,
    Nothing,
}

/// What to tell someone who got it wrong. Shown under every complaint.
pub const USAGE: &str = "Tabularr's window accepts:\n\n\
     \x20 --port=<number>   attach to a server already running on this machine's port,\n\
     \x20                   instead of the installed copy's configured port\n\
     \x20 --selftest        check that the page can reach this window\n\
     \x20 --focus           show a window that is already open instead of opening another\n\
     \x20 --server-stopped  tell every open window that the server was stopped\n\
     \x20 --server-restarting  tell every open window that the server is restarting\n\
     \x20 --tray            start with the tray icon and no window\n\
     \x20 --start-at-sign-in=on|off  turn starting at sign-in on or off\n\
     \x20 --after-update=window|menu-bar|nothing  open Tabularr again after an update\n\n\
    Launch it with no arguments to open the installed copy of Tabularr.";

/// The spelling both halves agree on. This file parses it, and the single-instance callback
/// in main.rs reads it off the incoming argv.
pub const FOCUS_FLAG: &str = "--focus";

/// The tray's Stop Server sends this spelling, and the single-instance callback reads it.
pub const SERVER_STOPPED_FLAG: &str = "--server-stopped";

/// The tray's Restart Server sends this spelling, and the single-instance callback reads it.
pub const SERVER_RESTARTING_FLAG: &str = "--server-restarting";

/// The Linux autostart entry sends this spelling, through the launcher.
pub const TRAY_FLAG: &str = "--tray";

/// The Windows tray icon's check item sends this spelling with `=on` or `=off`.
pub const START_AT_SIGN_IN_FLAG: &str = "--start-at-sign-in";

/// `deploy/macos/update-app.sh` and `deploy/windows/open-windows-again.ps1` send this spelling with
/// one of the values [`parse`] reads.
pub const AFTER_UPDATE_FLAG: &str = "--after-update";

/// What the still-running notification's button opens. It is the only URI accepted in the
/// `tabularr-shell` scheme the installer registers for this exe, and the installer, the
/// notification and this parser spell it the same way.
pub const SILENCE_NOTICE_URI: &str = "tabularr-shell:still-running-notice-off";

/// Read the command line, or say why it cannot be read.
///
/// The error is a whole sentence addressed to a person, because the only place it can be
/// shown is a dialog box. See `refuse`.
pub fn parse<I: IntoIterator<Item = String>>(args: I) -> Result<Launch, String> {
    let mut launch = Launch::default();

    for argument in args {
        if argument == "--selftest" {
            launch.selftest = true;
            continue;
        }

        if argument == FOCUS_FLAG {
            launch.focus = true;
            continue;
        }

        if argument == SERVER_STOPPED_FLAG {
            launch.server_stopped = true;
            continue;
        }

        if argument == SERVER_RESTARTING_FLAG {
            launch.server_restarting = true;
            continue;
        }

        if argument == TRAY_FLAG {
            launch.tray = true;
            continue;
        }

        if let Some(value) = argument.strip_prefix(START_AT_SIGN_IN_FLAG).and_then(|rest| rest.strip_prefix('=')) {
            launch.start_at_sign_in = match value {
                "on" => Some(true),
                "off" => Some(false),
                _ => return Err(format!("\"{value}\" is not on or off. {START_AT_SIGN_IN_FLAG} takes =on or =off.")),
            };
            continue;
        }

        if let Some(value) = argument.strip_prefix(AFTER_UPDATE_FLAG).and_then(|rest| rest.strip_prefix('=')) {
            launch.after_update = match value {
                "window" => Some(AfterUpdate::Window),
                "menu-bar" => Some(AfterUpdate::MenuBar),
                "nothing" => Some(AfterUpdate::Nothing),
                _ => {
                    return Err(format!(
                        "\"{value}\" is not window, menu-bar, or nothing. {AFTER_UPDATE_FLAG} takes one of the three."
                    ))
                }
            };
            continue;
        }

        // Launch Services can hand an app its process serial number, which names no option.
        if is_process_serial_number(&argument) {
            continue;
        }

        // A browser may append a slash to a URI it hands over, so that one spelling is read
        // too. Any other `tabularr-shell:` URI is refused like any other unknown argument.
        if argument.trim_end_matches('/') == SILENCE_NOTICE_URI {
            launch.silence_notice = true;
            continue;
        }

        if let Some(value) = argument.strip_prefix("--port=") {
            match value.parse::<u16>() {
                Ok(port) if port > 0 => launch.port = Some(port),
                _ => {
                    return Err(format!(
                        "\"{value}\" is not a port number. It has to be between 1 and 65535."
                    ))
                }
            }
            continue;
        }

        // This is the spelling that was measured, and it earns its own sentence rather than
        // the generic complaint below. "Unrecognized option: --port" reads as though the flag
        // did not exist, sending the reader to look for the right flag name when the flag
        // name was never the problem.
        if argument == "--port" {
            return Err(
                "--port needs its value attached with an equals sign and no space, \
                 like --port=8321."
                    .into(),
            );
        }

        return Err(format!("Unrecognized option: {argument}"));
    }

    Ok(launch)
}

/// The arguments as text, or a complaint that names the first one that is not.
///
/// The system hands a program its arguments as bytes on Linux and macOS and as UTF-16 on Windows,
/// and either can hold what is not text. `std::env::args` ends the process on such an argument, so
/// main() reads them through this and refuses the launch with a message instead.
pub fn texts<I: IntoIterator<Item = std::ffi::OsString>>(args: I) -> Result<Vec<String>, String> {
    args.into_iter()
        .map(|argument| {
            argument
                .into_string()
                .map_err(|argument| format!("The option {} is not text, so Tabularr cannot read it.", argument.to_string_lossy()))
        })
        .collect()
}

/// Whether an argument is the `-psn_` serial number macOS's Launch Services can add when Finder or
/// the Dock opens an app. It is never one of this window's own options.
pub fn is_process_serial_number(argument: &str) -> bool {
    cfg!(target_os = "macos") && argument.starts_with("-psn_")
}

/// Show the complaint where a person will actually see it, then leave.
pub fn refuse(complaint: &str) {
    platform::show(&format!("{complaint}\n\n{USAGE}"));
}

/// Say why a launch with no window could not do what it was asked, where a person sees it.
pub fn tell(message: &str) {
    platform::show(message);
}

#[cfg(windows)]
mod platform {
    use std::ffi::OsStr;
    use std::os::windows::ffi::OsStrExt;

    use windows_sys::Win32::UI::WindowsAndMessaging::{MessageBoxW, MB_ICONERROR, MB_OK};

    /// A dialog rather than `eprintln!`. A release build carries
    /// `windows_subsystem = "windows"`, so no console is attached and anything written to
    /// stderr goes nowhere. A refusal nobody can read looks the same as the exe doing nothing
    /// when it is double-clicked, which is worse than the defect this file fixes.
    pub fn show(message: &str) {
        let text = wide(message);
        let title = wide("Tabularr");

        unsafe {
            MessageBoxW(
                std::ptr::null_mut(),
                text.as_ptr(),
                title.as_ptr(),
                MB_OK | MB_ICONERROR,
            );
        }
    }

    fn wide(value: &str) -> Vec<u16> {
        OsStr::new(value)
            .encode_wide()
            .chain(std::iter::once(0))
            .collect()
    }
}

#[cfg(any(target_os = "linux", target_os = "macos"))]
mod platform {
    /// Off Windows the shell is started from a terminal, where stderr is the right channel.
    pub fn show(message: &str) {
        eprintln!("{message}");
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn parse_args(values: &[&str]) -> Result<Launch, String> {
        parse(values.iter().map(|value| value.to_string()))
    }

    #[test]
    fn no_arguments_means_the_installed_app() {
        assert_eq!(
            parse_args(&[]),
            Ok(Launch::default()),
        );
    }

    #[test]
    fn the_flags_are_read() {
        assert_eq!(
            parse_args(&["--port=8811"]),
            Ok(Launch { port: Some(8811), ..Launch::default() }),
        );
        assert_eq!(
            parse_args(&["--selftest", "--port=8321"]),
            Ok(Launch { port: Some(8321), selftest: true, ..Launch::default() }),
        );
        assert_eq!(
            parse_args(&["--focus"]),
            Ok(Launch { focus: true, ..Launch::default() }),
        );
    }

    /// The tray spells this flag in C# and the shell reads it in Rust, so the two
    /// share one constant. A launch carrying it is a valid launch rather than the refusal an
    /// unrecognized argument earns, or a message box appears every time somebody clicks Open
    /// in the tray.
    #[test]
    fn the_focus_flag_is_accepted_and_is_the_one_the_tray_sends() {
        assert_eq!(FOCUS_FLAG, "--focus");
        assert!(parse_args(&[FOCUS_FLAG]).is_ok());
    }

    /// Stop Server in the tray sends this after the stop, and a refusal would put a message
    /// box over the stop instead of closing the windows.
    #[test]
    fn the_server_stopped_flag_is_accepted_and_is_the_one_the_tray_sends() {
        assert_eq!(SERVER_STOPPED_FLAG, "--server-stopped");
        assert_eq!(
            parse_args(&[SERVER_STOPPED_FLAG]),
            Ok(Launch { server_stopped: true, ..Launch::default() }),
        );
    }

    /// Restart Server in the tray sends this, and a refusal would put a message box over the
    /// restart instead of the overlay that says it is happening.
    #[test]
    fn the_server_restarting_flag_is_accepted_and_is_the_one_the_tray_sends() {
        assert_eq!(SERVER_RESTARTING_FLAG, "--server-restarting");
        assert_eq!(
            parse_args(&[SERVER_RESTARTING_FLAG]),
            Ok(Launch { server_restarting: true, ..Launch::default() }),
        );
    }

    /// Windows hands the notification button's URI over as the only argument. A refusal would
    /// put a message box where the user asked for silence.
    #[test]
    fn the_tray_flag_is_accepted_and_is_the_one_autostart_sends() {
        assert_eq!(TRAY_FLAG, "--tray");
        assert_eq!(parse_args(&["--tray"]), Ok(Launch { tray: true, ..Launch::default() }));
    }

    /// The Windows tray's check item sends either spelling, and anything else is refused
    /// rather than read as off.
    #[test]
    fn the_sign_in_flag_reads_on_and_off_and_nothing_else() {
        assert_eq!(START_AT_SIGN_IN_FLAG, "--start-at-sign-in");
        assert_eq!(
            parse_args(&["--start-at-sign-in=on"]),
            Ok(Launch { start_at_sign_in: Some(true), ..Launch::default() }),
        );
        assert_eq!(
            parse_args(&["--start-at-sign-in=off"]),
            Ok(Launch { start_at_sign_in: Some(false), ..Launch::default() }),
        );
        for bad in ["--start-at-sign-in", "--start-at-sign-in=", "--start-at-sign-in=yes", "--start-at-sign-in=ON"] {
            assert!(parse_args(&[bad]).is_err(), "{bad} must be refused");
        }
    }

    /// The Mac's update script starts the new app with one of three values, and the script of one
    /// version starts the app of the next.
    #[test]
    fn the_update_flag_reads_the_three_values_the_mac_script_sends() {
        let script = include_str!("../../deploy/macos/update-app.sh");
        for (value, shown) in [("window", AfterUpdate::Window), ("menu-bar", AfterUpdate::MenuBar), ("nothing", AfterUpdate::Nothing)] {
            let flag = format!("{AFTER_UPDATE_FLAG}={value}");
            assert!(script.contains(&flag), "the script sends no {flag}");
            assert_eq!(parse_args(&[&flag]), Ok(Launch { after_update: Some(shown), ..Launch::default() }));
        }
        for bad in ["--after-update", "--after-update=", "--after-update=tray"] {
            assert!(parse_args(&[bad]).is_err(), "{bad} must be refused");
        }
    }

    #[test]
    fn the_notification_buttons_uri_is_accepted() {
        assert!(SILENCE_NOTICE_URI.starts_with("tabularr-shell:"));
        for spelling in [SILENCE_NOTICE_URI.to_string(), format!("{SILENCE_NOTICE_URI}/")] {
            assert_eq!(
                parse_args(&[spelling.as_str()]),
                Ok(Launch { silence_notice: true, ..Launch::default() }),
            );
        }
    }

    /// The scheme is reachable from any program on the machine, a browser included, so it
    /// does exactly one thing and every other URI in it is refused.
    #[test]
    fn any_other_uri_in_the_scheme_is_refused() {
        for other in ["tabularr-shell:", "tabularr-shell:open", "tabularr-shell://still-running-notice-off"] {
            assert!(parse_args(&[other]).is_err(), "{other} must be refused");
        }
    }

    /// This is the regression the file exists for. A space instead of an equals sign was
    /// skipped, and the window opened on the installed app, a different build of the same
    /// program that looks the same at a glance. Whatever went wrong next pointed everywhere
    /// except at the command line.
    #[test]
    fn a_space_instead_of_an_equals_sign_is_refused_by_name() {
        let complaint = parse_args(&["--port", "8321"]).expect_err("must not be accepted");

        assert!(
            complaint.contains("--port=8321"),
            "The complaint has to show the form that works, not just say no: {complaint}",
        );
    }

    /// A port that cannot be a port does not fall back either, because falling back is the
    /// failure mode. Each of these resolved to 7676 under the permissive parser.
    #[test]
    fn a_port_that_is_not_a_port_is_refused_rather_than_ignored() {
        for bad in ["--port=nope", "--port=0", "--port=70000", "--port="] {
            let complaint = parse_args(&[bad]).expect_err(bad);
            assert!(
                complaint.contains("65535"),
                "{bad} should say what a port is: {complaint}",
            );
        }
    }

    #[test]
    fn an_unknown_option_is_refused_and_named() {
        let complaint = parse_args(&["--minimized"]).expect_err("must not be accepted");

        assert!(complaint.contains("--minimized"), "must name what it saw: {complaint}");
    }

    /// A near-miss on the flag itself is the same trap wearing a different hat.
    #[test]
    fn a_misspelled_flag_does_not_quietly_open_the_installed_app() {
        assert!(parse_args(&["--Port=8321"]).is_err(), "case matters and must say so");
        assert!(parse_args(&["-port=8321"]).is_err(), "one dash");
        assert!(parse_args(&["8321"]).is_err(), "a bare number is not a flag");
    }

    /// The usage text is shown under every complaint, so it names every flag and the
    /// no-argument case. A refusal that does not say what works only blocks the user.
    #[test]
    fn the_usage_names_every_way_this_can_be_launched() {
        assert!(USAGE.contains("--port=<number>"));
        assert!(USAGE.contains("--selftest"));
        assert!(USAGE.contains(FOCUS_FLAG));
        assert!(USAGE.contains(SERVER_STOPPED_FLAG));
        assert!(USAGE.contains(SERVER_RESTARTING_FLAG));
        assert!(USAGE.contains(TRAY_FLAG));
        assert!(USAGE.contains(START_AT_SIGN_IN_FLAG));
        assert!(USAGE.contains(AFTER_UPDATE_FLAG));
        assert!(USAGE.contains("no arguments"));
    }

    /// An argument that is not text is refused with a complaint that names it, where
    /// `std::env::args` would end the process, and text arguments pass as they are.
    #[test]
    fn an_argument_that_is_not_text_is_refused() {
        #[cfg(unix)]
        let not_text = {
            use std::os::unix::ffi::OsStringExt;
            std::ffi::OsString::from_vec(b"--port=\xff".to_vec())
        };
        #[cfg(windows)]
        let not_text = {
            use std::os::windows::ffi::OsStringExt;
            std::ffi::OsString::from_wide(&[0x2D, 0x2D, 0x70, 0xD800])
        };

        let complaint = texts([std::ffi::OsString::from("--focus"), not_text]).expect_err("an argument that is not text");
        assert!(complaint.contains("is not text"), "{complaint}");
        assert_eq!(texts(["--focus".into(), "naïve ✓".into()]), Ok(vec!["--focus".to_string(), "naïve ✓".to_string()]));
    }
}
