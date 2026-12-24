// TabularrShell.exe, the desktop shell.
//
// A native window hosting the system webview, pointed at this machine's Tabularr.
// Opening it starts the app and closing it stops the app. Everything else here makes those two
// sentences true when something is already running, when nothing is running, or when a task is
// halfway through a library scan.
//
// The shell does not own the Server, and the scheduled task does. Starting runs that task with
// `schtasks /Run`, in endpoint.rs, which records why it is not start-app.ps1. Stopping is a
// POST the page makes to /ui/system/power/quit, which writes a power intent that
// deploy\run-app.ps1 acts on. This process never kills frankenphp, never sweeps orphans and
// never touches the port, because all of that belongs to the supervisor, which is the only
// thing positioned to do it correctly. A shell that crashes leaves a working app behind, and a
// relaunch reattaches to it.
//
// The page is the app, unchanged. Everything in the window is the PHP-rendered HTML the browser
// gets. The desktop affordances are additive and reach the page through `window.__TAURI__`,
// which a browser tab does not have. See web/assets/js/app/desktop-shell.js. Nothing here forks
// the server's output.
//
// On Linux the binary ships as /opt/tabularr/desktop/tabularr-desktop, the Server is
// the package's systemd unit, and the window is only its client. It starts and stops the
// Server there only when a person asks, through polkit, in service.rs, and it draws its own
// tray icon. See docs/DESKTOP.md "Linux".
//
// On macOS the binary is `Tabularr.app/Contents/MacOS/Tabularr`, and the Server is the user's
// launchd agent, which this process registers and starts as the Windows window runs its
// scheduled task, in launch_agent.rs. Closing the last window leaves the app in the Dock and the
// menu bar, as Mac apps do, and never stops the Server. See docs/DESKTOP.md "macOS".
//
// The launch id is not tracked here. The page's own JavaScript watches /api/health across an
// in-app Restart and reloads itself when the id changes. The page is never navigated away
// during a restart, so the webview shows no error page and there is nothing for this process to
// do. A second implementation would fight the first.

#![cfg_attr(not(debug_assertions), windows_subsystem = "windows")]

#[cfg(target_os = "macos")]
mod appkit;
mod args;
mod claim;
mod clipboard;
mod commands;
mod download;
mod drag_out;
mod drop_in;
mod endpoint;
#[cfg(target_os = "linux")]
mod gtk_window;
mod internal_drag;
#[cfg(windows)]
mod jump_list;
mod listener;
mod notice;
#[cfg(target_os = "macos")]
mod launch_agent;
#[cfg(target_os = "macos")]
mod on_screen;
#[cfg(any(windows, test))]
mod open_windows;
#[cfg(target_os = "linux")]
mod open_with;
mod paste_witness;
#[cfg(any(target_os = "linux", test))]
mod pkexec;
mod program_files;
mod quit;
mod server_overlay;
#[cfg(any(target_os = "linux", target_os = "macos"))]
mod service;
#[cfg(windows)]
mod session_end;
mod settings;
mod shape;
#[cfg(any(target_os = "macos", test))]
mod signature;
#[cfg(target_os = "macos")]
mod single_instance;
mod text;
mod timeline;
mod title_bar;
mod tray;
mod user_agent;
mod window_place;
#[cfg(windows)]
mod window_scale;

use std::path::PathBuf;
use std::sync::Arc;
use std::time::Duration;

use endpoint::{Endpoint, StartAnswer};
use quit::{Answer, BusyChoice, BusyQuestion, BusyReply, QuitState};
use settings::SettingsStore;
use shape::InstallShape;
use tauri::{Emitter, Listener, Manager, WebviewUrl, WebviewWindow, WebviewWindowBuilder};
use tauri_plugin_dialog::{DialogExt, MessageDialogButtons, MessageDialogKind};

/// Everything the window and the commands share.
pub struct Shell {
    endpoint: Endpoint,
    quit: QuitState,
    settings: SettingsStore,
    /// The label of the window that was focused most recently.
    ///
    /// It is kept because `webview_windows()` is a hash map with no order, so bringing the
    /// app forward would front whichever window the hasher yielded first, which is not stable
    /// between two clicks. It is written on every focus gain and read by every later launch
    /// and by the tray's Open.
    focused: std::sync::Mutex<Option<String>>,
    /// The task notifications already raised, so a second window does not raise one again.
    /// See `notify_task`.
    notified: std::sync::Mutex<std::collections::HashSet<String>>,
    /// The tray's Stop Server while it runs. See `service::TrayStop`.
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    tray_stop: service::TrayStop,
    /// A restart the watcher has not taken up yet, with the launch the asker saw, or "" when
    /// it did not know. See `RestartWait`.
    restart_asked: std::sync::Mutex<Option<String>>,
    /// The windows whose Start Server was clicked, whose splash then keeps that start's words.
    /// See `wait_after_a_failed_start`.
    start_clicked: std::sync::Mutex<std::collections::HashSet<String>>,
    /// The windows with a Linux start under way, once for each. See `wait_for_the_service`.
    #[cfg(target_os = "linux")]
    service_starting: std::sync::Mutex<Vec<String>>,
    /// Whether the Server has gone and the windows were told, so a page that loads meanwhile
    /// opens under the overlay. The watcher keeps it.
    server_lost: std::sync::atomic::AtomicBool,
    /// The ports whose origin holds the shell's commands. See `Shell::allow_the_servers_port`.
    granted_ports: std::sync::Mutex<std::collections::HashSet<u16>>,
    /// A navigation that was not made because the Server does not hold its port. Its window was
    /// told at once. The watcher tells the others, and all of them when the Server is back.
    navigation_held: std::sync::atomic::AtomicBool,
    /// Whether this is the first start after Install Update replaced the Mac app, until a window
    /// has said that the new Server could not be set up. See `say_the_earlier_server_runs_on`.
    #[cfg(target_os = "macos")]
    after_update: std::sync::atomic::AtomicBool,
}

impl Shell {
    /// Give the Server's own origin the shell's commands, on the port it was last found on.
    ///
    /// The port is known at launch where this account can read it. Where it cannot, the Server is
    /// found later, and it may come back on another port. A grant cannot be taken back, so a page
    /// of the origin left behind holds the commands until its window is moved, and no window loads
    /// that origin again.
    fn allow_the_servers_port(&self, app: &tauri::AppHandle) {
        let port = self.endpoint.port();
        let Ok(mut granted) = self.granted_ports.lock() else {
            return;
        };
        if granted.contains(&port) {
            return;
        }
        match this_machines_app_capability(port).map(|capability| app.add_capability(capability)) {
            Ok(Ok(())) => {
                granted.insert(port);
            }
            Ok(Err(error)) => eprintln!("[shell] the Server's page was not given its commands: {error}"),
            Err(error) => eprintln!("[shell] the Server's page was not given its commands: {error}"),
        }
    }

    /// Is this URL on an origin the Server was on before it moved to its port?
    fn is_a_left_origin(&self, url: &tauri::Url) -> bool {
        let Some(port) = url.port_or_known_default().filter(|port| *port != self.endpoint.port()) else {
            return false;
        };

        is_the_servers_origin(url, Some(port)) && self.granted_ports.lock().is_ok_and(|granted| granted.contains(&port))
    }

    /// Tells the watcher that a restart is under way, so it says the Server is back only once
    /// another launch answers or the port was lost first.
    fn ask_restart(&self, launch: String) {
        if let Ok(mut asked) = self.restart_asked.lock() {
            // The page's own launch is the better baseline than none, whichever arrives last.
            if launch.is_empty() && asked.as_deref().is_some_and(|known| !known.is_empty()) {
                return;
            }
            *asked = Some(launch);
        }
    }

    fn take_restart(&self) -> Option<String> {
        self.restart_asked.lock().ok().and_then(|mut asked| asked.take())
    }

    /// Whether Start Server was clicked in a window, and the marking of it. A poisoned lock
    /// reads as a click, which only stops a reason from being told again.
    fn start_was_clicked(&self, label: &str) -> bool {
        self.start_clicked.lock().map_or(true, |clicked| clicked.contains(label))
    }

    fn mark_start_clicked(&self, label: &str, clicked: bool) {
        if let Ok(mut labels) = self.start_clicked.lock() {
            if clicked {
                labels.insert(label.to_string());
            } else {
                labels.remove(label);
            }
        }
    }

    #[cfg(target_os = "linux")]
    fn service_is_starting(&self, label: &str) -> bool {
        self.service_starting.lock().is_ok_and(|starting| starting.iter().any(|held| held == label))
    }

    #[cfg(target_os = "linux")]
    fn mark_service_starting(&self, label: &str, starting: bool) {
        if let Ok(mut labels) = self.service_starting.lock() {
            if starting {
                labels.push(label.to_string());
            } else if let Some(at) = labels.iter().position(|held| held == label) {
                labels.remove(at);
            }
        }
    }

    fn remember_focus(&self, label: &str) {
        // A poisoned lock costs the memo rather than the window, because `focus_a_window`
        // falls back to any open window, which still shows the app.
        if let Ok(mut held) = self.focused.lock() {
            *held = Some(label.to_string());
        }
    }

    fn last_focused(&self) -> Option<String> {
        self.focused.lock().ok().and_then(|held| held.clone())
    }
}

/// How long the supervisor gets to answer on a cold start.
///
/// It renders php.ini, clears orphaned servers and pre-flights the ports before frankenphp
/// binds anything, so it is not instant on a cold disk. 90 seconds matches start-app.ps1's
/// own wait.
const START_TIMEOUT: Duration = Duration::from_secs(90);

/// How often a start asks the port, which is how soon the page follows the Server's first
/// answer. A poll while nothing listens costs [`endpoint::LOOPBACK_CONNECT`] on top.
const START_POLL: Duration = Duration::from_millis(200);

/// When a start still waiting says so, once. The splash's moving logo already shows the window is
/// alive, so a count of seconds adds nothing, and a cold start after an upgrade can take this long.
const SLOW_START_AFTER: Duration = Duration::from_secs(20);

/// What the splash says once a start passes [`SLOW_START_AFTER`].
const SLOW_START_NOTE: &str = "Still starting. The first start can take a minute.";

/// What the splash says while the previous Server is still going down.
const SHUTTING_DOWN_NOTE: &str = "Tabularr is still shutting down. Waiting for it to finish...";

/// How often a window asks a Server that is not answering: after a failed start, or on Linux a
/// service it does not start.
const START_INTERVAL: Duration = Duration::from_millis(600);
const ANSWER_PROBE: Duration = Duration::from_millis(400);

/// How long to wait before asking the supervisor to start again.
///
/// A start issued while the previous supervisor is still shutting down is refused by the
/// scheduled task's `MultipleInstancesPolicy=IgnoreNew`, and the refusal is indistinguishable
/// from a slow start. Re-asking is what gets past it once the old instance has gone, and
/// costs one `schtasks` spawn per 6 seconds on a start that is merely slow.
const START_RETRY_AFTER: Duration = Duration::from_secs(6);

/// `--selftest` proves the page-to-shell bridge on this machine.
///
/// The bridge is the one part of the shell that cannot be checked by reading code. Whether
/// `window.__TAURI__` is injected into a remote page, and whether the capability lets that page
/// invoke a command, depends on the runtime and the capability file agreeing. A working bridge
/// writes its answer to `tabularr-shell-selftest.txt` in the temp folder through
/// `selftest_report`. A broken one navigates to /api/health with its verdict, a request the
/// server logs, which is readable from outside the window, and that is the only channel out of a
/// webview nobody can attach a debugger to.
///
/// /api/health is public, through PublicRouteRegistry, so this works on the login page.
const SELFTEST: &str = r#"
(async function () {
  var verdict = 'no-bridge';
  var detail = '';
  try {
    var core = window.__TAURI__ && window.__TAURI__.core;
    if (core && typeof core.invoke === 'function') {
      var info = await core.invoke('shell_info');
      await core.invoke('selftest_report', {
        verdict: 'bridge-ok',
        detail: info.platform + ' v' + info.version + ' desktop=' + info.desktop
      });
      return;
    }
    detail = 'window.__TAURI__ = ' + JSON.stringify(Object.keys(window.__TAURI__ || {}));
  } catch (error) {
    verdict = 'bridge-error';
    detail = String(error).slice(0, 200);
  }
  // The bridge could not carry the answer, so the window becomes the report. This navigates
  // somewhere the verdict is legible on screen and in the server's access log.
  window.location.replace('/api/health?shell_selftest=' + encodeURIComponent(verdict + ' ' + detail));
})();
"#;

fn main() {
    timeline::mark_process_start();
    // The file this process runs is noted now, so a later look can tell an upgrade replaced it.
    #[cfg(target_os = "macos")]
    let _ = this_binary_was_replaced();

    // An argument this process does not understand stops the launch rather than being
    // skipped. The fallback is the installed app on 7676 rather than doing nothing, so a
    // mistyped --port opened a window onto a different installation that looked like the one
    // asked for. args.rs records the measurement before loosening this.
    let launch = match args::texts(std::env::args_os().skip(1)).and_then(args::parse) {
        Ok(launch) => launch,
        Err(complaint) => {
            args::refuse(&complaint);

            return;
        }
    };

    let selftest = launch.selftest;
    let server_stopped = launch.server_stopped;
    let server_restarting = launch.server_restarting;
    // `--port=N` is what makes this window a developer's, and both of these have to know.
    // The endpoint refuses to stop the installed app, and the settings store refuses to
    // reconfigure it. One flag, two guards, because they protect two different files.
    let borrowed = launch.port.is_some();
    let shell = Arc::new(Shell {
        endpoint: Endpoint::resolve(launch.port),
        quit: QuitState::default(),
        settings: SettingsStore::new(borrowed),
        focused: std::sync::Mutex::new(None),
        notified: std::sync::Mutex::new(std::collections::HashSet::new()),
        #[cfg(any(target_os = "linux", target_os = "macos"))]
        tray_stop: service::TrayStop::default(),
        restart_asked: std::sync::Mutex::new(None),
        start_clicked: std::sync::Mutex::new(std::collections::HashSet::new()),
        #[cfg(target_os = "linux")]
        service_starting: std::sync::Mutex::new(Vec::new()),
        server_lost: std::sync::atomic::AtomicBool::new(false),
        granted_ports: std::sync::Mutex::new(std::collections::HashSet::new()),
        navigation_held: std::sync::atomic::AtomicBool::new(false),
        #[cfg(target_os = "macos")]
        after_update: std::sync::atomic::AtomicBool::new(launch.after_update.is_some()),
    });
    let tray_start = launch.tray || launch.after_update == Some(args::AfterUpdate::MenuBar);
    #[cfg(windows)]
    let after_update = launch.after_update.is_some();

    // The Mac app was quit when an update replaced it, so its new Server is set up with nothing on
    // the screen, before anything here asks macOS for a Dock icon.
    #[cfg(target_os = "macos")]
    if launch.after_update == Some(args::AfterUpdate::Nothing) {
        set_up_the_new_server(&shell);

        return;
    }

    // The still-running notification's Don't Show Again button. This process writes the key
    // whether or not the app is running, and the single-instance plugin below then hands the
    // launch to a running instance, whose open settings page rereads it. Writing here rather
    // than there keeps a running `--port=N` window from writing its throwaway file instead.
    // A failed write is not reported, because there is no window to report it in, and the
    // next close raises the notification again.
    let silence_notice = launch.silence_notice;
    if silence_notice {
        let _ = shell.settings.silence_still_running_notice();
    }

    // The Windows tray icon's sign-in check item, written here for the same reasons. A failure
    // is said in a dialog, because the icon that asked has no other way to hear why, and it
    // reads the shortcut again afterwards to draw its check.
    let sign_in_start = launch.start_at_sign_in;
    if let Some(wanted) = sign_in_start {
        if let Err(error) = shell.settings.set_start_at_logon(wanted) {
            args::tell(&format!("Tabularr could not change whether it starts when you sign in. {error}"));
        }
    }

    // On macOS the plugin's socket sits in `/tmp`, which every account shares, so this module
    // takes its place there. See single_instance.rs.
    #[cfg(target_os = "macos")]
    let instance = match single_instance::claim() {
        single_instance::Claim::First(instance) => Some(instance),
        single_instance::Claim::HandedOn => return,
        single_instance::Claim::Unchecked(reason) => {
            eprintln!("[shell] {reason}, so this launch runs on its own");
            None
        }
    };

    let builder = tauri::Builder::default();
    // A second launch reaches the process that is already running. On Windows it opens another
    // window there, as a launch of Chrome, Edge, or File Explorer does, and on Linux it brings the
    // open window forward, or opens one when none is open, as the Mac app does. The tray's Open
    // brings the open window forward on every system. `what_a_later_launch_asks` says why.
    //
    // It is one process, as DESKTOP.md "Windows" requires. Every window is a client of
    // the same server, like two browser tabs. The process owns the close contract, and two of
    // them would each believe they were the last window.
    #[cfg(not(target_os = "macos"))]
    let builder = builder.plugin(tauri_plugin_single_instance::init(|app, argv, _cwd| {
        answer_another_launch(app, &argv);
    }));

    builder
        .plugin(tauri_plugin_dialog::init())
        // Where the window was last time: position, size, maximized state.
        //
        // Its interaction with the close handler below is checked and correct. This window
        // does not close when the user clicks the X, because `on_window_event` cancels the
        // close, asks the page, and closes for real seconds later, or not at all. The plugin
        // snapshots on `CloseRequested`, so it sees the geometry as it was at the click, and
        // keeps a live cache from every Moved and Resized, so a canceled close followed by a
        // resize records the later size. The plugin itself writes at `RunEvent::Exit`, which happens
        // once the window has gone, and a process that Setup ends never gets there. So
        // window_place.rs has it write whenever the windows have stood still for a moment. A write
        // between the click and the answer holds the place at the click, and the resize after a
        // canceled close is written like any other.
        //
        // The state file is `.window-state.json` in Tauri's app config directory, keyed by the
        // bundle identifier. It is not under the app's data root, which belongs to the server
        // and travels with a backup, and where a window sat on this monitor is not something
        // to restore onto another machine. See docs/DATA_DIRECTORY.md.
        .plugin(
            tauri::plugin::Builder::<tauri::Wry>::new("window-place")
                .setup(|app, _| {
                    // Before the plugin below reads its file.
                    if let Ok(folder) = app.path().app_config_dir() {
                        window_place::mend(&folder);
                    }

                    Ok(())
                })
                .build(),
        )
        // After an update on Windows it restores no visibility, because it gives a window it shows the
        // keyboard, and every window is shown anyway.
        .plugin(
            tauri_plugin_window_state::Builder::default()
                .with_state_flags(if cfg!(windows) && launch.after_update.is_some() {
                    tauri_plugin_window_state::StateFlags::all() - tauri_plugin_window_state::StateFlags::VISIBLE
                } else {
                    tauri_plugin_window_state::StateFlags::all()
                })
                .build(),
        )
        // Windows says that a long conversion finished, because the app is behind something
        // else and cannot say it itself. The page decides when, in desktop-notify.js, which
        // never notifies while the window has focus, and this makes the command reachable.
        //
        // On Windows this needs a registered AppUserModelID, and a missing one raises no
        // error. The plugin sets the toast's AUMID to the bundle identifier,
        // `com.tabularr.tabularr.shell`. Windows 10 and 11 show a toast only for an AUMID
        // that some Start-menu shortcut carries, and show nothing otherwise. The installer's
        // App-mode Start-menu entry therefore sets `AppUserModelID:` to that string, in
        // deploy/windows/installer/tabularr.iss, and the two stay equal.
        //
        // A toast cannot appear from a `cargo run` build. The plugin skips the AUMID when the
        // exe sits in target/debug or target/release, so a dev build that does not notify
        // proves nothing.
        .plugin(tauri_plugin_notification::init())
        .manage(shell.clone())
        .manage(commands::PickedPrograms::default())
        .invoke_handler(tauri::generate_handler![
            commands::shell_info,
            selftest_report,
            commands::open_path,
            commands::open_with,
            commands::reveal_in_file_manager,
            commands::pick_import_sources,
            commands::pick_directory,
            commands::pick_user_app_program,
            list_user_apps,
            add_user_app,
            remove_user_app,
            launch_user_app,
            clipboard::copy_files_to_clipboard,
            clipboard::files_from_clipboard,
            drag_out::start_native_drag,
            quit_verdict,
            quit_busy_reply,
            shutdown_notice,
            get_shell_settings,
            set_shell_settings,
            title_bar_for_page,
            new_window,
            open_in_browser,
            start_server,
            enter_claim_code,
            close_this_window,
            notify_task,
        ])
        .setup(move |app| {
            // The account's later launches reach this process from here on.
            #[cfg(target_os = "macos")]
            if let Some(instance) = instance {
                let handle = app.handle().clone();
                instance.serve(move |argv| answer_another_launch(&handle, &argv));
            }

            // The tray's Stop Server or Restart Server reached a process with no window open.
            // There is no window to tell, and opening one over a Server that is going away is
            // the opposite of what was asked.
            if server_stopped || server_restarting {
                app.handle().exit(0);

                return Ok(());
            }

            // The notification's button or the tray's check item reached a machine with no
            // window open, and neither asked for a window. The setting is already written.
            if silence_notice || sign_in_start.is_some() {
                app.handle().exit(0);

                return Ok(());
            }

            // Every window of this process and every dialog it raises carries the app's icon.
            #[cfg(target_os = "linux")]
            if let Some(icon) = app.default_window_icon() {
                gtk_window::set_default_icon(icon);
            }

            // Before any window, so the app's first page already holds the commands.
            shell.allow_the_servers_port(app.handle());

            // A page that asked for a restart says so to every window, and the watcher hears it
            // too, carrying the launch that served that page.
            let asker = shell.clone();
            app.listen_any(SERVER_RESTARTING_EVENT, move |event| {
                asker.ask_restart(restart_baseline(event.payload()));
            });
            watch_the_server(app.handle().clone(), shell.clone());

            // Sign-in's autostart asks for the tray alone. See `start_in_the_tray`.
            #[cfg(any(target_os = "linux", target_os = "macos"))]
            {
                if tray_start {
                    start_in_the_tray(app.handle().clone(), shell.clone());

                    return Ok(());
                }
            }
            // The Service shape's sign-in shortcut asks for the tray icon beside the window,
            // because the icon does not start itself for a service.
            #[cfg(windows)]
            if tray_start && shell.settings.manages_this_machine() {
                tray::start_icon();
            }

            // The taskbar menu's New Window, and the id Windows keeps it under, which the process
            // takes before its first window opens. See jump_list.rs.
            #[cfg(windows)]
            {
                let app_id = app.config().identifier.clone();
                jump_list::take_the_app_id(&app_id);
                jump_list::write_in_the_background(app_id);
            }

            // Setup ended this app's windows for an update, so each opens again on its page.
            #[cfg(windows)]
            if after_update && open_the_windows_again(app.handle(), &shell)? {
                return Ok(());
            }

            let window = build_window(app.handle(), FIRST_WINDOW, selftest, !cfg!(windows) || launch.after_update.is_none())?;
            #[cfg(windows)]
            if after_update {
                raise_without_the_keyboard(&window);
            }
            watch_for_the_app(window, shell.clone(), None);
            #[cfg(any(target_os = "linux", target_os = "macos"))]
            show_the_tray(app.handle().clone(), shell.clone());
            // macOS shows its question about notifications only to an app in front, and the page
            // raises a notification only while the window is behind, so Tabularr asks as its
            // first window opens. After the first answer macOS answers at once and asks nothing.
            #[cfg(target_os = "macos")]
            appkit::ask_to_notify();

            Ok(())
        })
        .on_window_event(on_window_event)
        .build(tauri::generate_context!())
        .expect("Tabularr's window could not be created")
        .run(|app, event| {
            // The last window closed. Tauri asks before it ends the process, and on Linux the
            // process stays as its tray icon when the user asked for that.
            if let tauri::RunEvent::ExitRequested { code: None, api, .. } = &event {
                if stays_in_the_tray(app) {
                    api.prevent_exit();
                }
            }

            // A Mac app with no window open shows one when its Dock icon is clicked.
            #[cfg(target_os = "macos")]
            if let tauri::RunEvent::Reopen { has_visible_windows: false, .. } = &event {
                let handle = app.clone();
                std::thread::spawn(move || {
                    let inner = handle.clone();
                    let _ = handle.run_on_main_thread(move || {
                        answer_a_second_launch(&inner, true, Asker::ThisProcess);
                    });
                });
            }

            // A cut still on the clipboard dies with this process unless it is flushed first.
            if let tauri::RunEvent::Exit = event {
                paste_witness::flush_on_exit();
                // The plugin has written the last places by now, because Tauri asks the plugins first.
                window_place::written(app);
            }
        });
}

// The Linux tray, which is the menu bar icon on macOS.

/// How long a sign-in start waits for a tray host before it opens a window instead.
///
/// Plasma starts its panel, which owns the host, beside the autostart entries, so the host can
/// answer a few seconds after this process starts.
#[cfg(any(target_os = "linux", target_os = "macos"))]
const TRAY_HOST_WAIT: Duration = Duration::from_secs(20);

/// Have the agent run the Server this app holds.
///
/// An app that starts after it was replaced finds the agent still running the old Server, because
/// quitting the window leaves it serving. Registering again restarts it from the new files.
///
/// It returns what to tell the person when that failed, which leaves the old Server running.
#[cfg(target_os = "macos")]
fn run_this_apps_server(shell: &Shell) -> Result<(), String> {
    if !shell.settings.manages_this_machine() {
        return Ok(());
    }

    launch_agent::ensure_registered().inspect_err(|reason| eprintln!("[shell] the Server could not be registered: {reason}"))
}

/// Set up the Server of an app that was quit when an update replaced it, with nothing on the
/// screen. The app opens, and its window says why, when that Server does not come up.
#[cfg(target_os = "macos")]
fn set_up_the_new_server(shell: &Shell) {
    if run_this_apps_server(shell).is_ok() && the_server_comes_up(shell) {
        return;
    }
    let Some(app) = launch_agent::this_app() else {
        return;
    };
    let opened = std::process::Command::new("/usr/bin/open").arg(&app).args(["--args", AFTER_UPDATE_IN_A_WINDOW]).status();
    if let Err(error) = opened {
        eprintln!("[shell] Tabularr could not be opened: {error}");
    }
}

/// How [`set_up_the_new_server`] opens the app, so its window says what went wrong.
#[cfg(target_os = "macos")]
const AFTER_UPDATE_IN_A_WINDOW: &str = "--after-update=window";

/// Wait as long as a window waits for a start, and say whether the Server answered.
#[cfg(target_os = "macos")]
fn the_server_comes_up(shell: &Shell) -> bool {
    let asked_at = std::time::Instant::now();
    while asked_at.elapsed() < START_TIMEOUT {
        if shell.endpoint.is_answering(ANSWER_PROBE) {
            return true;
        }
        std::thread::sleep(START_POLL);
    }

    false
}

/// Say over the window that the new Server could not be set up after an update, once.
///
/// The Server that answers then is the earlier version's, so its page looks as it did before the
/// update, and nothing else would tell the person that the update is not finished.
#[cfg(target_os = "macos")]
fn say_the_earlier_server_runs_on(app: &tauri::AppHandle, shell: &Shell, reason: &str) {
    if shell.after_update.swap(false, std::sync::atomic::Ordering::Relaxed) {
        tell_in_a_dialog(app, &earlier_server_runs_on(reason));
    }
}

/// The words of [`say_the_earlier_server_runs_on`]. Start Server is a button of the splash, which
/// is not on the screen here, so a full disk asks for Tabularr to be opened again instead.
#[cfg(target_os = "macos")]
fn earlier_server_runs_on(reason: &str) -> String {
    let reason = if reason == launch_agent::NO_ROOM {
        "There is not enough free space on this Mac. Free up some space, quit Tabularr, and then open it again."
    } else {
        reason
    };

    format!("The Tabularr app was updated, but its server could not be set up, so the server of the earlier version is still running.\n\n{reason}")
}

/// Start with the tray icon and no window, for sign-in's autostart entry.
///
/// A window opens instead when no tray host answers in [`TRAY_HOST_WAIT`] or the indicator
/// library is missing, because a process with no window and no icon is one nobody can see or
/// quit.
#[cfg(any(target_os = "linux", target_os = "macos"))]
fn start_in_the_tray(app: tauri::AppHandle, shell: Arc<Shell>) {
    std::thread::spawn(move || {
        // No window opens to do this, and an app replaced while it was closed may next start here.
        #[cfg(target_os = "macos")]
        let set_up = run_this_apps_server(&shell);

        let asked_at = std::time::Instant::now();
        let mut shows = tray::indicator::can_show();
        while !shows && asked_at.elapsed() < TRAY_HOST_WAIT {
            std::thread::sleep(Duration::from_millis(500));
            shows = tray::indicator::can_show();
        }

        let handle = app.clone();
        #[cfg(target_os = "macos")]
        let (after, after_shell) = (app.clone(), shell.clone());
        let _ = app.run_on_main_thread(move || {
            if shows && install_the_tray(&handle) {
                #[cfg(target_os = "macos")]
                on_screen::note(!handle.webview_windows().is_empty());

                return;
            }

            match build_window(&handle, FIRST_WINDOW, false, true) {
                Ok(window) => watch_for_the_app(window, shell, None),
                Err(error) => {
                    eprintln!("[shell] the window could not be opened: {error}");
                    handle.exit(1);
                }
            }
        });

        // After an update the icon alone would leave a Server that does not come up untold.
        #[cfg(target_os = "macos")]
        if after_shell.after_update.load(std::sync::atomic::Ordering::Relaxed) {
            if set_up.is_ok() && the_server_comes_up(&after_shell) {
                after_shell.after_update.store(false, std::sync::atomic::Ordering::Relaxed);
            } else {
                let handle = after.clone();
                let _ = after.run_on_main_thread(move || {
                    answer_a_second_launch(&handle, true, Asker::ThisProcess);
                });
            }
        }
    });
}

/// Show the tray icon beside the first window, where this desktop shows one.
///
/// A developer's `--port=N` window shows none, because the icon reports on and starts the
/// installed Server, not the one that window shows. The check runs off the main thread,
/// because it asks the session bus.
///
/// The first open on a desktop with a tray also turns Start in the Tray When I Sign In on, once,
/// because a tray app there comes back at sign-in by default. A Mac app adds no login item it
/// was not asked for, so the macOS window leaves the setting as it is.
#[cfg(any(target_os = "linux", target_os = "macos"))]
fn show_the_tray(app: tauri::AppHandle, shell: Arc<Shell>) {
    if !shell.settings.manages_this_machine() {
        return;
    }

    std::thread::spawn(move || {
        if !tray::indicator::can_show() {
            return;
        }
        #[cfg(target_os = "linux")]
        if let Err(error) = shell.settings.set_sign_in_start_once() {
            eprintln!("[shell] Start in the Tray When I Sign In could not be turned on: {error}");
        }

        let handle = app.clone();
        let _ = app.run_on_main_thread(move || {
            install_the_tray(&handle);
        });
    });
}

/// Build the icon on the main thread, and say whether it is up.
#[cfg(any(target_os = "linux", target_os = "macos"))]
fn install_the_tray(app: &tauri::AppHandle) -> bool {
    if let Err(error) = tray::indicator::install(app, on_tray_menu) {
        eprintln!("[shell] the tray icon could not be shown: {error}");

        return false;
    }

    if let Some(shell) = app.try_state::<Arc<Shell>>() {
        let answering = shell.endpoint.is_answering(ANSWER_PROBE);
        tray::indicator::show_state(app, answering, shell.endpoint.port());
        tray::indicator::show_sign_in(app, shell.settings.starts_at_sign_in());
    }

    true
}

/// What the tray's menu items do. It runs on the main thread, so anything that waits or opens
/// a window is handed on, for the reason the single-instance callback gives.
#[cfg(any(target_os = "linux", target_os = "macos"))]
fn on_tray_menu(app: &tauri::AppHandle, id: &str) {
    use tray::indicator::{NEW_WINDOW, OPEN, QUIT, SIGN_IN, START, STOP};

    let handle = app.clone();
    match id {
        OPEN | NEW_WINDOW => {
            let focus = id == OPEN;
            std::thread::spawn(move || {
                let inner = handle.clone();
                let _ = handle.run_on_main_thread(move || {
                    answer_a_second_launch(&inner, focus, Asker::ThisProcess);
                });
            });
        }
        START => {
            std::thread::spawn(move || start_from_the_tray(&handle));
        }
        STOP => {
            std::thread::spawn(move || stop_from_the_tray(&handle));
        }
        SIGN_IN => {
            std::thread::spawn(move || sign_in_from_the_tray(&handle));
        }
        QUIT => {
            // The Server is the system's and keeps running. Agreeing first lets every window
            // close without the quit question.
            if let Some(shell) = handle.try_state::<Arc<Shell>>() {
                shell.quit.agree();
            }
            handle.exit(0);
        }
        _ => {}
    }
}

/// The tray's Start Server. Open windows follow the Server once it answers, through the
/// watcher, so only a failure has anything to say.
#[cfg(any(target_os = "linux", target_os = "macos"))]
fn start_from_the_tray(app: &tauri::AppHandle) {
    if let service::Outcome::Failed(said) = service::request(service::Verb::Start) {
        tell_in_a_dialog(app, &said);
    }
}

/// Whether the tray's Stop Server question is open, so a second choice of Stop Server does not ask
/// again while it is.
#[cfg(any(target_os = "linux", target_os = "macos", test))]
static STOP_QUESTION_OPEN: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(false);

/// The tray's Stop Server question while it is open. It closes when dropped.
#[cfg(any(target_os = "linux", target_os = "macos", test))]
struct StopQuestion;

#[cfg(any(target_os = "linux", target_os = "macos", test))]
impl StopQuestion {
    /// The question, or None while another is open.
    fn open() -> Option<Self> {
        use std::sync::atomic::Ordering;

        STOP_QUESTION_OPEN.compare_exchange(false, true, Ordering::AcqRel, Ordering::Acquire).ok().map(|_| Self)
    }
}

#[cfg(any(target_os = "linux", target_os = "macos", test))]
impl Drop for StopQuestion {
    fn drop(&mut self) {
        STOP_QUESTION_OPEN.store(false, std::sync::atomic::Ordering::Release);
    }
}

/// The tray's Stop Server, after the Windows tray's confirmation.
#[cfg(any(target_os = "linux", target_os = "macos"))]
fn stop_from_the_tray(app: &tauri::AppHandle) {
    // A second Stop Server chosen while the question is open asks nothing more, because each choice
    // runs on a thread of its own and two questions would each stop the Server on their own answer.
    let Some(_asking) = StopQuestion::open() else {
        return;
    };
    if !agreed_to_stop(app) {
        return;
    }

    let Some(shell) = app.try_state::<Arc<Shell>>().map(|state| state.inner().clone()) else {
        return;
    };
    shell.tray_stop.begin();
    let outcome = service::request(service::Verb::Stop);
    if outcome == service::Outcome::Done && shell.tray_stop.claim() {
        tell_every_window(app, SERVER_STOPPED_EVENT);
    }
    shell.tray_stop.end();
    if let service::Outcome::Failed(said) = outcome {
        tell_in_a_dialog(app, &said);
    }
}

/// Ask before the tray's Stop Server stops it. Cancel is the default, so Enter stops nothing.
///
/// The dialog is GTK's own, because the dialog plugin's gives Enter to the first button, which
/// is Stop Server.
#[cfg(target_os = "linux")]
fn agreed_to_stop(app: &tauri::AppHandle) -> bool {
    gtk_window::ask(
        app,
        "Stop Tabularr Server?",
        "It stays stopped until it is started again from this menu or at the next reboot. If a \
         task is running, stopping the server ends it.",
        "Stop Server",
    )
}

/// The menu bar's Stop Server question on macOS.
#[cfg(target_os = "macos")]
const MAC_STOP_QUESTION: &str = "Stop Tabularr Server?";

/// The sentence under [`MAC_STOP_QUESTION`].
#[cfg(any(target_os = "macos", test))]
const MAC_STOP_DETAIL: &str =
    "It stays stopped until it is started again from this menu or at your next sign-in. If a task is running, stopping the server ends it.";

/// Ask before the menu bar's Stop Server stops it. Keep Running comes first, so Return and Escape
/// stop nothing.
///
/// The question is an alert of Tabularr's own, asked on the main thread with Tabularr brought to the
/// front, because rfd shows a question without a parent window through macOS's UserNotificationCenter
/// process, which macOS 27 opens without the keyboard while another app is in front, and Tabularr
/// cannot bring another process to the front. See `appkit::ask_to_stop`.
#[cfg(target_os = "macos")]
fn agreed_to_stop(app: &tauri::AppHandle) -> bool {
    let (answer, answered) = std::sync::mpsc::channel();
    let asked = app.run_on_main_thread(move || {
        let _ = answer.send(appkit::ask_to_stop(MAC_STOP_QUESTION, MAC_STOP_DETAIL));
    });
    if asked.is_err() {
        return false;
    }

    answered.recv().unwrap_or(false)
}

/// The tray's sign-in check item. It turns the setting to the opposite of what is on disk,
/// which is what the item showed before the click, and then every window and the item show
/// what the machine looks like now.
#[cfg(any(target_os = "linux", target_os = "macos"))]
fn sign_in_from_the_tray(app: &tauri::AppHandle) {
    let Some(shell) = app.try_state::<Arc<Shell>>().map(|state| state.inner().clone()) else {
        return;
    };

    let wanted = !shell.settings.starts_at_sign_in();
    if let Err(error) = shell.settings.set_start_at_logon(wanted) {
        tell_every_window_the_settings(app);
        tell_in_a_dialog(app, &format!("Starting at sign-in could not be changed. {error}"));

        return;
    }

    tell_every_window_the_settings(app);
}

/// A native message, for a tray action with no window of its own to say it in.
#[cfg(any(target_os = "linux", target_os = "macos"))]
fn tell_in_a_dialog(app: &tauri::AppHandle, said: &str) {
    app.dialog()
        .message(said)
        .title("Tabularr Server")
        .kind(MessageDialogKind::Error)
        .buttons(MessageDialogButtons::Ok)
        .blocking_show();
}

/// Whether closing the last window leaves this process running as its tray icon.
///
/// It does on Linux when the icon is on screen and Keep in the Tray is on, which is the default,
/// and the notification then says so once per close. Windows has no icon of this process's own,
/// so the process ends there as it always has.
///
/// A Mac app stays in the Dock when its last window closes, so the macOS process always stays,
/// and the Dock icon or the menu bar icon opens a window again. It says nothing, as Mac apps do.
fn stays_in_the_tray(app: &tauri::AppHandle) -> bool {
    #[cfg(target_os = "macos")]
    {
        if this_binary_was_replaced() && tray::indicator::is_shown(app) {
            restart_in_the_tray();
        }

        true
    }

    #[cfg(target_os = "linux")]
    {
        let Some(shell) = app.try_state::<Arc<Shell>>() else {
            return false;
        };
        let stored = shell.settings.stored();
        if !tray::indicator::is_shown(app) || !stored.keep_in_tray {
            return false;
        }
        if this_binary_was_replaced() {
            restart_in_the_tray();
        }
        if stored.still_running_notice {
            say_it_is_in_the_tray(app);
        }

        true
    }

    #[cfg(windows)]
    {
        let _ = app;

        false
    }
}

/// The Linux counterpart of the Windows still-running toast.
///
/// The process stays alive in the tray, and the call blocks on the session bus, so it runs on a
/// thread of its own rather than in Tauri's exit callback.
#[cfg(target_os = "linux")]
fn say_it_is_in_the_tray(_app: &tauri::AppHandle) {
    std::thread::spawn(|| {
        notice::desktop(
            "Tabularr is still running",
            "The window is closed, and Tabularr keeps running in the background. Open it again from its tray icon.",
        );
    });
}

/// Whether the window can start the Linux Server itself, through polkit, or the macOS agent.
#[cfg_attr(not(target_os = "linux"), allow(dead_code))]
fn can_start_the_service() -> bool {
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    {
        service::is_available()
    }

    #[cfg(windows)]
    {
        false
    }
}

/// What a later launch of the app asks of the process that is already running.
#[derive(Debug, PartialEq, Eq)]
enum LaterLaunch {
    /// Sign-in's autostart, `--tray`, reached a process that already has its tray icon.
    Nothing,
    /// The tray's Stop Server or Restart Server, which every open window is told.
    TellEveryWindow(&'static str),
    /// The notification's button or the tray's sign-in item wrote a setting in its own process.
    SettingsChanged,
    /// Show the app, by bringing the open window forward or opening one when none is open.
    ShowTheApp,
    /// Open another window, beside any that are open.
    AnotherWindow,
}

/// Whether a plain later launch opens another window, which it does on Windows alone.
///
/// On Windows a program that supports several windows opens a new one at every launch, from the
/// Start menu, the desktop icon, a jump list, or Shift+click on its taskbar button, as Chrome,
/// Edge, and File Explorer do, and a plain click on the taskbar button switches to the open
/// window without starting the program at all. So a launch there is a request for a window, and
/// bringing the open one forward instead left Shift+click unable to open a second one. A Linux
/// dock or app menu and the macOS Dock bring a running program forward, so a launch there shows
/// the app.
const A_LAUNCH_OPENS_ANOTHER_WINDOW: bool = cfg!(windows);

/// Read what a later launch asks for from its whole argument list, its own path first.
///
/// It goes through the parser main() uses rather than a hand-rolled scan of argv, because
/// there is one authority on what this command line means, and a second reading of it is how
/// the two drift. argv[0] is this exe's own path, as it is for any process, so it is skipped,
/// or a shell installed under a directory called "--focus" would answer for the user.
///
/// A parse failure cannot reach here, because the second process parses its own command line
/// in main() and refuses before Tauri is initialized, so this sees only argv that already
/// passed. A plain launch is the safe reading either way, because it shows a window, which is
/// what a launch asked for.
///
/// The tray's Open passes `--focus`, which shows the app on every system: the open window comes
/// forward, restored if it was minimized, and a window opens only when none is open, because
/// closing the window to the tray is the default and Open is how a person returns to it. Every
/// other launch, from the Start menu, the desktop icon, the taskbar, a Linux menu, or the Dock,
/// opens another window when `opens_another_window` is true, which it is on Windows, and shows
/// the app everywhere else, for the reason `A_LAUNCH_OPENS_ANOTHER_WINDOW` gives.
fn what_a_later_launch_asks(argv: &[String], opens_another_window: bool) -> LaterLaunch {
    let launch = args::parse(argv.iter().skip(1).cloned()).unwrap_or_default();

    if launch.tray || matches!(launch.after_update, Some(args::AfterUpdate::MenuBar | args::AfterUpdate::Nothing)) {
        return LaterLaunch::Nothing;
    }
    if launch.server_stopped {
        return LaterLaunch::TellEveryWindow(SERVER_STOPPED_EVENT);
    }
    if launch.server_restarting {
        return LaterLaunch::TellEveryWindow(SERVER_RESTARTING_EVENT);
    }
    if launch.silence_notice || launch.start_at_sign_in.is_some() {
        return LaterLaunch::SettingsChanged;
    }
    // Setup opens Tabularr again after an update. A person who opened it first has their window.
    if launch.after_update.is_some() {
        return LaterLaunch::ShowTheApp;
    }
    if opens_another_window && !launch.focus {
        return LaterLaunch::AnotherWindow;
    }

    LaterLaunch::ShowTheApp
}

/// How a person has the port a later launch asked for: every window of the open process closes,
/// and the next launch is a first one, which honors `--port=N`.
#[cfg(windows)]
const TO_HAVE_THE_PORT: &str = "close every Tabularr window, and then open Tabularr again";

/// The same on Linux and macOS, where the process stays in the tray or the menu bar once its
/// windows close.
#[cfg(not(windows))]
const TO_HAVE_THE_PORT: &str = "quit Tabularr from its icon in the tray or the menu bar, and then open it again";

/// What the window says to a later launch that asked for a port other than the one this process
/// keeps, or None when it asked for none or for the same one.
///
/// A later launch is handed to the open process, which serves every launch on the one port it
/// opened on, so a developer's `--port=N` there would otherwise seem to be ignored.
fn kept_port_note(argv: &[String], own: u16) -> Option<String> {
    let asked = args::parse(argv.iter().skip(1).cloned()).ok()?.port.filter(|asked| *asked != own)?;

    Some(format!(
        "Tabularr is already open on port {own}, so this window shows that one rather than the server on port {asked} that this launch asked for. To open the server on port {asked}, {TO_HAVE_THE_PORT} with --port={asked}."
    ))
}

/// Answer a later launch of the app, which handed its arguments to this process.
///
/// The single-instance plugin calls it on Windows and Linux, and single_instance.rs on macOS.
/// `argv` is the later launch's whole argument list, its own path first.
fn answer_another_launch(app: &tauri::AppHandle, argv: &[String]) {
    let kept = app.try_state::<Arc<Shell>>().and_then(|shell| kept_port_note(argv, shell.endpoint.port()));
    // The launch's activation token, taken now so a later raise that no launch asked for gets
    // none. Only Linux carries one. See `focus_a_window`.
    #[cfg(not(target_os = "macos"))]
    let token = tauri_plugin_single_instance::activation_token(app);
    #[cfg(target_os = "macos")]
    let token: Option<String> = None;
    let front_first = match what_a_later_launch_asks(argv, A_LAUNCH_OPENS_ANOTHER_WINDOW) {
        LaterLaunch::Nothing => return,
        LaterLaunch::TellEveryWindow(event) => {
            if event == SERVER_RESTARTING_EVENT {
                if let Some(shell) = app.try_state::<Arc<Shell>>() {
                    shell.ask_restart(String::new());
                }
            }
            let handle = app.clone();
            std::thread::spawn(move || tell_every_window(&handle, event));

            return;
        }
        // The open windows are told, so a settings page on screen does not save the old value
        // back.
        LaterLaunch::SettingsChanged => {
            let handle = app.clone();
            std::thread::spawn(move || tell_every_window_the_settings(&handle));

            return;
        }
        LaterLaunch::ShowTheApp => true,
        LaterLaunch::AnotherWindow => false,
    };

    // The answer runs on a later turn of the event loop, never in this callback.
    //
    // This runs inside the single-instance plugin's own window procedure, where tao
    // does not buffer nested window messages. Building a window here runs
    // tauri-plugin-window-state's restore while Tauri holds its plugin-store lock, and
    // a restored position sends WM_MOVE straight back into the event handler, which
    // takes the same lock. A std Mutex is not reentrant, so the main thread waits on
    // itself and every window stops responding. A thread that asks the event loop for
    // a turn is how `new_window` and `on_new_window` open theirs.
    let handle = app.clone();
    std::thread::spawn(move || {
        let _ = handle.clone().run_on_main_thread(move || {
            let shown = answer_a_second_launch(&handle, front_first, Asker::LaterLaunch(token));
            if let (Some(window), Some(kept)) = (shown, kept) {
                say_which_port_was_kept(&window, kept);
            }
        });
    });

    // A window brought forward inside a Mac app that is not in front stays behind the app in
    // front, so the app as a whole comes forward too.
    #[cfg(target_os = "macos")]
    appkit::bring_to_front();
}

/// What asks for a window to come forward.
enum Asker {
    /// A later launch of the app, with the activation token it carried on Linux. Only Linux
    /// reads the token, and the other systems carry none.
    LaterLaunch(#[cfg_attr(not(target_os = "linux"), allow(dead_code))] Option<String>),
    /// This process itself: an item of the Linux tray's menu, or the Dock icon of the Mac app.
    /// The Windows tray icon is the supervisor's, which reaches the window by a launch.
    #[cfg_attr(target_os = "windows", allow(dead_code))]
    ThisProcess,
}

/// Front a window or open another, for a launch or a tray item while this process is running.
///
/// `front_first` is true for everything that shows the app, which opens a window only when none
/// is open, and false for a request for another window, which always opens one: a plain launch on
/// Windows, and the New Window item of the Linux and macOS tray.
///
/// It returns the window it opened or brought forward.
fn answer_a_second_launch(app: &tauri::AppHandle, front_first: bool, asker: Asker) -> Option<WebviewWindow> {
    if front_first {
        if let Some(window) = focus_a_window(app, &asker) {
            return Some(window);
        }
    }

    // A failure here is reported. The user pressed something and expects a window, and a
    // swallowed error looks like the launch doing nothing, which is the symptom the
    // single-instance plugin produces when it works.
    match open_window(app) {
        Ok(window) => Some(window),
        Err(error) => {
            eprintln!("[shell] a second window could not be opened: {error}");

            // Fall back to fronting a window, so the launch does something.
            focus_a_window(app, &asker)
        }
    }
}

/// Say on `window`, the one a later launch opened or brought forward, which port it shows.
fn say_which_port_was_kept(window: &WebviewWindow, kept: String) {
    use tauri_plugin_dialog::{DialogExt, MessageDialogButtons, MessageDialogKind};

    window
        .dialog()
        .message(kept)
        .title("Tabularr Kept Its Port")
        .kind(MessageDialogKind::Info)
        .buttons(MessageDialogButtons::Ok)
        .parent(window)
        .show(|_| {});
}

/// The first window's label.
///
/// It is frozen as `main`. `tauri-plugin-window-state` keys its saved geometry by label, so
/// renaming it forgets where every window was, and the capability file lists it explicitly.
/// Later windows are `win-2`, `win-3` and on, which the capability's `win-*` pattern covers.
const FIRST_WINDOW: &str = "main";

/// Open another window onto the same app.
///
/// The label is the lowest free slot rather than a counter, so closing `win-2` and opening a
/// new window reuses that name, and with it the size and position
/// `tauri-plugin-window-state` saved for it. A monotonic counter hands every new window a label
/// nothing has geometry for, and they all open at the same default size however the user had
/// arranged them.
fn open_window(app: &tauri::AppHandle) -> Result<WebviewWindow, Box<dyn std::error::Error>> {
    open_window_at(app, None)
}

/// The same window, optionally opened straight onto one page of the app.
///
/// `Some(url)` is the link case and skips the start path. A URL reaches here only from a link
/// on a page that is already loaded, so the Server is answering, there is nothing to start and
/// nothing to wait for. Running `watch_for_the_app` anyway navigates the new window to the
/// app's home a moment after this sent it to the page the user clicked. `None` is every other
/// window and takes the full start-or-attach path.
fn open_window_at(
    app: &tauri::AppHandle,
    at: Option<tauri::Url>,
) -> Result<WebviewWindow, Box<dyn std::error::Error>> {
    let taken = app.webview_windows();

    let mut slot = 2;
    let label = loop {
        let candidate = format!("win-{slot}");
        if !taken.contains_key(&candidate) {
            break candidate;
        }
        slot += 1;
    };

    let Some(shell) = app.try_state::<Arc<Shell>>() else {
        return Err("the shell's state is not available".into());
    };
    let shell = shell.inner().clone();

    // `selftest` is false here, because the probe reports through a fixed file and a second
    // window running it would overwrite the first window's verdict.
    let window = build_window(app, &label, false, true)?;

    match at {
        Some(url) => {
            let _ = window.navigate(url);
        }
        // The same start-or-attach path the first window takes. It short-circuits when the
        // port already answers, which is the case for every window after the first, so this
        // costs one connect and then navigates.
        None => watch_for_the_app(window.clone(), shell, None),
    }

    Ok(window)
}

/// Open the windows Setup ended for an update again, each on the page it showed, and say whether
/// there were any. An update from a version that kept no note has none, and its one window then opens
/// on the first page.
#[cfg(windows)]
fn open_the_windows_again(app: &tauri::AppHandle, shell: &Arc<Shell>) -> Result<bool, Box<dyn std::error::Error>> {
    let left = open_windows::left_open(app);
    for open_windows::OpenWindow { label, page } in &left {
        let window = build_window(app, label, false, false)?;
        raise_without_the_keyboard(&window);
        watch_for_the_app(window, shell.clone(), Some(page.clone()));
    }

    Ok(!left.is_empty())
}

/// Put a window in front of the others and leave the keyboard where it is.
///
/// Setup opens Tabularr again about half a minute after the person asked for the update. Windows opens
/// a program's window behind the one a person works in, where nobody would see that Tabularr is
/// back. A window that took the keyboard then would get the keys the person is typing, so this only
/// raises it, by making it topmost and then not, which leaves it above every ordinary window.
#[cfg(windows)]
fn raise_without_the_keyboard(window: &WebviewWindow) {
    use windows_sys::Win32::UI::WindowsAndMessaging::{
        SetWindowPos, HWND_NOTOPMOST, HWND_TOPMOST, SWP_NOACTIVATE, SWP_NOMOVE, SWP_NOSIZE,
    };

    if let Ok(handle) = window.hwnd() {
        for place in [HWND_TOPMOST, HWND_NOTOPMOST] {
            unsafe { SetWindowPos(handle.0.cast(), place, 0, 0, 0, 0, SWP_NOACTIVATE | SWP_NOMOVE | SWP_NOSIZE) };
        }
    }
}

/// Bring a window that is already open to the front. False when there is none.
///
/// It fronts the most recently focused window, remembered on the way past in
/// `on_window_event`. A hash map has no order, so the first one would be whichever the hasher
/// yielded and would not be the same window twice running. A window whose label is no longer in
/// the map, because it was closed since, falls back to any open one, because the caller asked
/// to see the app and any window is the app.
///
/// All three calls run, in this order: `unminimize` for a window minimized to the taskbar,
/// `show` for one hidden outright, and `set_focus` to raise it. Each is a no-op when it does
/// not apply, and skipping any of them leaves a case where Open appears to do nothing. On Linux
/// a later launch raises the window with its activation token in place of `set_focus`.
fn focus_a_window(app: &tauri::AppHandle, asker: &Asker) -> Option<WebviewWindow> {
    let windows = app.webview_windows();

    let preferred = app
        .try_state::<Arc<Shell>>()
        .and_then(|shell| shell.inner().last_focused());

    let window = preferred
        .and_then(|label| windows.get(&label).cloned())
        .or_else(|| windows.values().next().cloned());

    let window = window?;
    let _ = window.unminimize();
    let _ = window.show();
    // On Linux a later launch raises the window with its own activation token, because KWin
    // refuses `set_focus`, which carries this process's last input time, and marks the taskbar
    // button instead. See `gtk_window::raise_for_launch`.
    #[cfg(target_os = "linux")]
    if let Asker::LaterLaunch(token) = asker {
        if gtk_window::raise_for_launch(&window, token.as_deref()) {
            return Some(window);
        }
    }
    #[cfg(not(target_os = "linux"))]
    let _ = asker;
    let _ = window.set_focus();

    Some(window)
}

// When the Server goes away under an open window.

/// The Server stopped answering, and nothing here asked it to. The page says it is not running
/// and offers Start and Close.
const SERVER_GONE_EVENT: &str = "shell://server-gone";

/// The Server answers again after the watcher saw it go. A page showing the not-running overlay
/// reloads.
const SERVER_BACK_EVENT: &str = "shell://server-back";

/// The tray's Stop Server. The page says the Server is stopping, then that it is not running.
const SERVER_STOPPED_EVENT: &str = "shell://server-stopped";

/// The tray's Restart Server. The page shows the restart overlay and reloads into the new
/// Server.
const SERVER_RESTARTING_EVENT: &str = "shell://server-restarting";

/// How often the watcher checks that the Server is still there.
const WATCH_INTERVAL: Duration = Duration::from_secs(1);

/// How many checks in a row have to find the port closed before the windows are told.
///
/// One refused connection is also what a Server rebinding its port looks like, and saying the
/// Server is not running over one that is costs the user a reload they did not need.
const GONE_AFTER_MISSES: u32 = 2;

/// Tell every window one thing about the Server.
///
/// It is addressed to each window by label, for the reason `set_shell_settings` gives. A
/// developer's `--port=N` window hears the tray too, which is harmless, because its page polls
/// its own server and reloads only once that one answers.
fn tell_every_window(app: &tauri::AppHandle, event: &str) {
    for (label, window) in app.webview_windows() {
        let _ = window.emit_to(&label, event, ());
    }
}

/// Tell one window at once that a page it asked for was not loaded, because the Server does not
/// hold its port. A press that does nothing and says nothing reads as a broken window.
///
/// It runs inside the webview's navigation callback, so the event goes from a thread.
fn say_the_server_is_gone(app: &tauri::AppHandle, shell: &Arc<Shell>, label: &str) {
    if shell.quit.is_stopping() || shell.quit.agreed() {
        return;
    }
    shell.navigation_held.store(true, std::sync::atomic::Ordering::Relaxed);
    // The watcher has the tray's own words for a stop, within a second.
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    if shell.tray_stop.is_running() {
        return;
    }

    let app = app.clone();
    let label = label.to_string();
    std::thread::spawn(move || {
        if let Some(window) = app.get_webview_window(&label) {
            let _ = window.emit_to(&label, SERVER_GONE_EVENT, ());
        }
    });
}

/// Watch the Server for the life of this process, and tell every window when it goes.
///
/// It catches what nobody announces: a crash, a stop from Task Manager or a service console,
/// an uninstall. The tray's own Stop and Restart arrive by second launch first, and the page
/// keeps whichever overlay it raised first, so this repeating them changes nothing.
///
/// The steady check is a TCP connect whose holder is asked of the system, which costs the
/// Server no request and no log line. A port another program holds reads as the Server gone.
/// A full `/api/health` answer from the Server arms it, so a window still starting the
/// Server, or one already told it has gone, is not told again until the Server has answered in
/// between. That answer after a loss is also what tells the windows the Server is back, so a
/// page showing an overlay reloads only into the Server this process judged.
///
/// A restart is followed apart, through `RestartWait`, because the old launch still answers
/// for a moment after it was asked to go.
///
/// Nothing is said while this process is stopping the Server itself, because the windows are
/// about to close and the shutdown has its own words.
fn watch_the_server(app: tauri::AppHandle, shell: Arc<Shell>) {
    std::thread::spawn(move || {
        let mut armed = false;
        let mut lost = false;
        let mut misses = 0;
        let mut last_launch = String::new();
        let mut restart: Option<RestartWait> = None;
        #[cfg(any(target_os = "linux", target_os = "macos"))]
        let mut relaunch = RelaunchWatch::new();
        #[cfg(target_os = "macos")]
        let mut upgrade_followed = false;
        let mut sign_in: Option<(bool, bool)> = None;
        let mut port = shell.endpoint.port();

        loop {
            std::thread::sleep(WATCH_INTERVAL);

            // The sign-in start can change outside the app, in Explorer or in the desktop's own
            // autostart settings. A change is told to every window and the tray's check item.
            let fingerprint = shell.settings.sign_in_fingerprint();
            if sign_in.is_some_and(|last| last != fingerprint) {
                tell_every_window_the_settings(&app);
            }
            sign_in = Some(fingerprint);

            #[cfg(any(target_os = "linux", target_os = "macos"))]
            if relaunch.tray_is_due() && is_only_in_the_tray(&app) && this_binary_was_replaced() {
                restart_in_the_tray();
            }

            #[cfg(target_os = "macos")]
            if shell.settings.manages_this_machine() {
                follow_an_upgrade(&mut upgrade_followed);
            }

            if let Some(asked) = shell.take_restart() {
                let baseline = if asked.is_empty() { last_launch.clone() } else { asked };
                restart = Some(RestartWait::new(baseline));
            }

            // A page that could not be loaded proves the Server gone sooner than two missed
            // checks do.
            let held = shell.navigation_held.swap(false, std::sync::atomic::Ordering::Relaxed);
            if held && restart.is_none() {
                armed = false;
                lost = true;
                misses = 0;
                tell_of_a_lost_server(&app, &shell);
                continue;
            }

            if let Some(waiting) = restart.as_mut() {
                let launch = shell.endpoint.launch(ANSWER_PROBE);
                match waiting.after(launch.as_deref()) {
                    RestartStep::Wait => {}
                    RestartStep::GaveUp => {
                        restart = None;
                        armed = false;
                        lost = true;
                        shell.server_lost.store(true, std::sync::atomic::Ordering::Relaxed);
                    }
                    RestartStep::Back(launch) => {
                        restart = None;
                        armed = true;
                        lost = false;
                        shell.server_lost.store(false, std::sync::atomic::Ordering::Relaxed);
                        misses = 0;
                        last_launch = launch.clone();
                        say_the_server_is_back_to_all(&app, &shell, &mut port);
                        #[cfg(any(target_os = "linux", target_os = "macos"))]
                        {
                            tray::indicator::show_state(&app, true, shell.endpoint.port());
                            relaunch.saw(&app, launch);
                        }
                    }
                }
                continue;
            }

            if !armed {
                let launch = shell.endpoint.launch(ANSWER_PROBE);
                armed = launch.is_some();
                misses = 0;
                if armed && lost {
                    lost = false;
                    shell.server_lost.store(false, std::sync::atomic::Ordering::Relaxed);
                    say_the_server_is_back_to_all(&app, &shell, &mut port);
                } else if armed {
                    port = shell.endpoint.port();
                }
                if let Some(launch) = &launch {
                    last_launch = launch.clone();
                }
                #[cfg(any(target_os = "linux", target_os = "macos"))]
                {
                    tray::indicator::show_state(&app, armed, shell.endpoint.port());
                    if let Some(launch) = launch {
                        relaunch.saw(&app, launch);
                    }
                }
                continue;
            }

            // A window that opened meanwhile found the Server on another port.
            if shell.endpoint.port() != port {
                say_the_server_is_back_to_all(&app, &shell, &mut port);
            }

            if shell.endpoint.is_held_by_the_server(ANSWER_PROBE) {
                misses = 0;
                #[cfg(any(target_os = "linux", target_os = "macos"))]
                if relaunch.is_due() {
                    if let Some(launch) = shell.endpoint.launch(ANSWER_PROBE) {
                        last_launch = launch.clone();
                        relaunch.saw(&app, launch);
                    }
                }
                continue;
            }

            misses += 1;
            #[cfg(any(target_os = "linux", target_os = "macos"))]
            relaunch.missed();
            if misses < GONE_AFTER_MISSES {
                continue;
            }

            armed = false;
            lost = true;
            tell_of_a_lost_server(&app, &shell);
        }
    });
}

/// Tell every window that the Server is back, as [`say_the_server_is_back`] tells one. `port` is
/// the one the windows were last shown.
fn say_the_server_is_back_to_all(app: &tauri::AppHandle, shell: &Arc<Shell>, port: &mut u16) {
    *port = shell.endpoint.port();
    for window in app.webview_windows().into_values() {
        say_the_server_is_back(&window, shell);
    }
}

/// The same address on the port the Server is on.
fn on_port(url: &tauri::Url, port: u16) -> Option<tauri::Url> {
    let mut url = url.clone();

    url.set_port(Some(port)).ok().map(|()| url)
}

/// Open, on the Server's own port, the address a window was about to load from the port it left.
///
/// It runs inside the webview's navigation callback, so the navigation goes from a thread.
fn take_to_the_servers_port(app: &tauri::AppHandle, shell: &Arc<Shell>, label: &str, url: tauri::Url) {
    let (app, shell, label) = (app.clone(), Arc::clone(shell), label.to_string());
    std::thread::spawn(move || {
        shell.allow_the_servers_port(&app);
        if let (Some(window), Some(url)) = (app.get_webview_window(&label), on_port(&url, shell.endpoint.port())) {
            let _ = window.navigate(url);
        }
    });
}

/// Tell every window that the Server has gone, unless this process is the one taking it down.
fn tell_of_a_lost_server(app: &tauri::AppHandle, shell: &Arc<Shell>) {
    shell.server_lost.store(true, std::sync::atomic::Ordering::Relaxed);
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    {
        tray::indicator::show_state(app, false, shell.endpoint.port());
        // systemd closes the port as soon as the tray's stop begins, seconds before
        // `systemctl stop` returns, so the windows hear that the Server is stopping now
        // rather than that it went, followed later by the tray's own report.
        if shell.tray_stop.is_running() {
            if shell.tray_stop.claim() {
                tell_every_window(app, SERVER_STOPPED_EVENT);
            }
            return;
        }
    }
    if !shell.quit.is_stopping() && !shell.quit.agreed() {
        tell_every_window(app, SERVER_GONE_EVENT);
    }
}

/// How long the watcher follows a restart before it goes back to its steady check. It is the
/// two minutes the page's restart overlay waits before it says the app has not come back.
const RESTART_WAIT: Duration = Duration::from_secs(120);

/// The launch that served the page which asked for a restart, from the event's payload, or ""
/// when it named none.
fn restart_baseline(payload: &str) -> String {
    serde_json::from_str::<serde_json::Value>(payload)
        .ok()
        .and_then(|value| value.get("launch").and_then(|launch| launch.as_str()).map(str::to_owned))
        .unwrap_or_default()
}

/// What the watcher does after one judged health probe during a restart.
#[derive(Debug, PartialEq)]
enum RestartStep {
    Wait,
    /// The Server answers as another launch, or again after it was gone. Carries its launch.
    Back(String),
    /// Nothing answered for the whole wait, and the steady check takes over.
    GaveUp,
}

/// A restart the watcher follows from the moment someone asked for it.
///
/// The old launch still answers for a moment after the request, so an answer counts as the
/// Server back only when it names another launch than `baseline`, or after two probes in a row
/// found no Server. Every probe is `Endpoint::launch`, which asks who holds the connection, so
/// a program that took the port in the gap never ends the wait.
struct RestartWait {
    baseline: String,
    misses: u32,
    saw_down: bool,
    started: std::time::Instant,
}

impl RestartWait {
    fn new(baseline: String) -> Self {
        Self { baseline, misses: 0, saw_down: false, started: std::time::Instant::now() }
    }

    fn after(&mut self, launch: Option<&str>) -> RestartStep {
        self.step(launch, self.started.elapsed())
    }

    fn step(&mut self, launch: Option<&str>, elapsed: Duration) -> RestartStep {
        let Some(launch) = launch else {
            self.misses += 1;
            self.saw_down |= self.misses >= GONE_AFTER_MISSES;

            return if elapsed >= RESTART_WAIT { RestartStep::GaveUp } else { RestartStep::Wait };
        };
        self.misses = 0;
        let another_launch = !self.baseline.is_empty() && !launch.is_empty() && launch != self.baseline;
        // A Server that answers as the same launch after the whole wait never restarted, and
        // the page is better reloaded into it than left waiting.
        if self.saw_down || another_launch || elapsed >= RESTART_WAIT {
            return RestartStep::Back(launch.to_owned());
        }

        RestartStep::Wait
    }
}

/// The Server answers again as a different launch, which an upgrade's restart is. The payload is
/// the new launch id, and a page served by another launch reloads.
#[cfg(any(target_os = "linux", target_os = "macos"))]
const SERVER_RELAUNCHED_EVENT: &str = "shell://server-relaunched";

/// How often the Linux watcher asks which launch answers while the port never closed.
///
/// A package upgrade restarts the service with `try-restart`, and the port can be closed for less
/// than the second between two connects, so a gap alone misses it. One health request every ten
/// seconds catches it.
#[cfg(any(target_os = "linux", target_os = "macos"))]
const LAUNCH_CHECK: Duration = Duration::from_secs(10);

/// Which launch of the Server the windows were last told about, for the Linux watcher.
///
/// Windows does not meet this case, because its installer closes the window before it replaces
/// the Server.
#[cfg(any(target_os = "linux", target_os = "macos"))]
struct RelaunchWatch {
    seen: Option<String>,
    checked_at: std::time::Instant,
    /// A connect failed since the last check, so the next answer may be a new launch.
    missed: bool,
    /// The notification that this process's own binary was replaced has been raised.
    said_update: bool,
    /// When the watcher last asked whether a tray with no window runs a replaced binary.
    tray_checked_at: std::time::Instant,
}

#[cfg(any(target_os = "linux", target_os = "macos"))]
impl RelaunchWatch {
    fn new() -> Self {
        let now = std::time::Instant::now();

        Self { seen: None, checked_at: now, missed: false, said_update: false, tray_checked_at: now }
    }

    fn tray_is_due(&mut self) -> bool {
        if self.tray_checked_at.elapsed() < LAUNCH_CHECK {
            return false;
        }
        self.tray_checked_at = std::time::Instant::now();

        true
    }

    fn missed(&mut self) {
        self.missed = true;
    }

    fn is_due(&self) -> bool {
        self.missed || self.checked_at.elapsed() >= LAUNCH_CHECK
    }

    /// Note the launch that answered, and tell every window when it is a new one.
    fn saw(&mut self, app: &tauri::AppHandle, launch: String) {
        self.checked_at = std::time::Instant::now();
        self.missed = false;

        if !is_a_relaunch(self.seen.as_deref(), &launch) {
            if !launch.is_empty() {
                self.seen = Some(launch);
            }
            return;
        }

        self.seen = Some(launch.clone());
        for (label, window) in app.webview_windows() {
            let _ = window.emit_to(&label, SERVER_RELAUNCHED_EVENT, launch.clone());
        }

        if !self.said_update && !app.webview_windows().is_empty() && this_binary_was_replaced() {
            self.said_update = true;
            say_the_window_was_updated(app);
        }
    }
}

/// Whether `launch` is a different launch from the one seen before. The first answer and an
/// unsupervised Server, whose launch is empty, are not.
#[cfg(any(target_os = "linux", target_os = "macos"))]
fn is_a_relaunch(seen: Option<&str>, launch: &str) -> bool {
    !launch.is_empty() && seen.is_some_and(|seen| seen != launch)
}

/// Whether a package upgrade replaced this process's own file. The kernel marks the link once
/// the file it ran from is gone.
#[cfg(target_os = "linux")]
fn this_binary_was_replaced() -> bool {
    std::fs::read_link("/proc/self/exe").is_ok_and(|path| path.to_string_lossy().ends_with(" (deleted)"))
}

/// Whether a new `Tabularr.app` replaced the file this process started from. macOS has no
/// `/proc`, so the file's identity at start is kept and compared with the file at that path now.
#[cfg(target_os = "macos")]
fn this_binary_was_replaced() -> bool {
    static AT_START: std::sync::OnceLock<Option<FileIdentity>> = std::sync::OnceLock::new();

    let then = AT_START.get_or_init(running_file_identity);
    let now = running_file_identity();

    then.is_some() && now.is_some() && then != &now
}

/// A file's device, inode and modification time, which an upgrade changes.
#[cfg(target_os = "macos")]
type FileIdentity = (u64, u64, Option<std::time::SystemTime>);

#[cfg(target_os = "macos")]
fn running_file_identity() -> Option<FileIdentity> {
    use std::os::unix::fs::MetadataExt;

    let metadata = std::fs::metadata(installed_path()?).ok()?;

    Some((metadata.dev(), metadata.ino(), metadata.modified().ok()))
}

/// The pages reload by themselves, and the window's own process runs the old file until it ends.
/// A tray that stays after the last close restarts into the new file then.
#[cfg(target_os = "linux")]
fn say_the_window_was_updated(_app: &tauri::AppHandle) {
    notice::desktop(
        "Tabularr was updated",
        "To finish the update, close every Tabularr window and open Tabularr again.",
    );
}

/// A new `Tabularr.app` replaced this one while it runs. Registering the agent again restarts the
/// Server from the new files, and the watcher's launch check then reloads every window into it
/// and says the window itself was updated. It runs once per process, off the watcher's thread.
#[cfg(target_os = "macos")]
fn follow_an_upgrade(followed: &mut bool) {
    if *followed || !this_binary_was_replaced() {
        return;
    }
    *followed = true;

    std::thread::spawn(|| {
        if let Err(reason) = launch_agent::ensure_registered() {
            eprintln!("[shell] the upgraded Server could not be registered: {reason}");
        }
    });
}

/// The macOS words. A Mac app stays open with no window, so it is quitting that ends the old one.
#[cfg(target_os = "macos")]
fn say_the_window_was_updated(_app: &tauri::AppHandle) {
    notice::desktop(
        "Tabularr was updated",
        "To finish the update, quit Tabularr and open it again.",
    );
}

/// Whether this process is its tray icon alone, with no window open.
#[cfg(any(target_os = "linux", target_os = "macos"))]
fn is_only_in_the_tray(app: &tauri::AppHandle) -> bool {
    app.webview_windows().is_empty() && tray::indicator::is_shown(app)
}

/// Replace this process with the new binary an upgrade installed, started in the tray.
///
/// The tray icon and the single-instance name belong to this process's session bus connection,
/// which closes with the old image. `sh` waits a second before it runs the new file, so the bus
/// has released the name by then, and a new process that found it taken would hand its launch to
/// nobody and exit. It returns only when `sh` cannot be run, and the old process carries on.
#[cfg(any(target_os = "linux", target_os = "macos"))]
fn restart_in_the_tray() {
    use std::os::unix::process::CommandExt;

    let Some(path) = installed_path() else {
        return;
    };
    let error = std::process::Command::new("/bin/sh")
        .arg("-c")
        .arg(RESTART_SCRIPT)
        .arg(&path)
        .arg(args::TRAY_FLAG)
        .exec();
    eprintln!("[shell] the tray could not restart into {}: {error}", path.display());
}

/// What the restart runs: `$0` is the binary and `$1` the tray flag.
#[cfg(any(target_os = "linux", target_os = "macos"))]
const RESTART_SCRIPT: &str = "sleep 1; exec \"$0\" \"$1\"";

/// The path this process was started from, which now holds the upgraded file.
#[cfg(target_os = "linux")]
fn installed_path() -> Option<std::path::PathBuf> {
    let link = std::fs::read_link("/proc/self/exe").ok()?;

    Some(std::path::PathBuf::from(running_path(&link.to_string_lossy())))
}

/// The path this process was started from. macOS reports the path it was launched by, which an
/// upgrade fills with the new app's file.
#[cfg(target_os = "macos")]
fn installed_path() -> Option<std::path::PathBuf> {
    std::env::current_exe().ok()
}

/// The kernel's link for a replaced file, without the mark it adds.
#[cfg(target_os = "linux")]
fn running_path(link: &str) -> &str {
    link.strip_suffix(" (deleted)").unwrap_or(link)
}

/// Is this URL this machine's app on this window's port, or one of the shell's own bundled pages?
///
/// It is one reading, shared by the two guards that need it. `on_navigation` asks it whether to
/// let a navigation happen, and `on_new_window` asks it whether a `target="_blank"` becomes
/// another app window or a trip to the user's browser. Two copies answer the same question
/// differently the first time either is touched, and the symptom, an app page opening in
/// Firefox or an external site opening chromeless with no way back, points at the guard that
/// was not edited.
///
/// Only the Server's own port on 127.0.0.1 is the app. Another local web service, such as a
/// media manager on 8989 or anything a script names, opens in the user's browser, because a
/// page in this window holds the shell's commands. `localhost` is not the app either, because
/// it may resolve to `::1`, which the port check does not judge. `None` is a window with no shell state, which gets the
/// bundled pages alone.
///
/// Tauri's own pages are not on a `tauri:` scheme on Windows. The bundled splash is served from
/// `http://tauri.localhost/` there, and from `tauri://localhost/` elsewhere. Matching the scheme
/// alone let the navigation guard eject the shell's own splash into the user's browser, and a
/// stray tauri.localhost window opened at every launch.
///
/// The bundle has no port. WebView2 sends `tauri.localhost` with a port to this machine's
/// loopback, where any program may listen, and Tauri grants that origin the bundled pages'
/// commands whatever its port. No asset protocol is built, so `asset.localhost` is not ours.
fn is_this_machines_app(url: &tauri::Url, port: Option<u16>) -> bool {
    is_the_servers_origin(url, port) || is_bundled_page(url)
}

/// Is this URL on the Server's own origin, `127.0.0.1` on this window's port?
fn is_the_servers_origin(url: &tauri::Url, port: Option<u16>) -> bool {
    url.scheme() == "http"
        && url.host_str() == Some("127.0.0.1")
        && port.is_some()
        && url.port_or_known_default() == port
}

/// Is this URL one of the shell's own bundled pages? `is_this_machines_app` says how each
/// platform serves them.
fn is_bundled_page(url: &tauri::Url) -> bool {
    if cfg!(windows) {
        url.scheme() == "http" && url.host_str() == Some("tauri.localhost") && url.port().is_none()
    } else {
        url.scheme() == "tauri"
    }
}

/// What the window does with a navigation its page or the user started.
#[derive(Debug, PartialEq)]
enum Navigation {
    /// The bundled pages, and the Server's origin while the Server holds its port.
    Load,
    /// The Server's origin while another program holds the port, or nothing does. The page
    /// stays as it is, and the watcher tells it when the Server has gone or come back.
    Hold,
    /// Anything else, which opens in the user's browser.
    Browser,
}

/// Decides a navigation in this window.
///
/// The watcher asks who holds the port once a second, so for up to that long after the
/// Server goes the page does not know. A reload or a redirect in that gap would load what
/// another program serves on the port, as the Server's own origin, with the shell's commands.
/// So a navigation to the Server's origin asks the system first, as the watcher does.
///
/// A `blob:` address of the Server's origin is a file one of its pages built, such as a CSV
/// fetched and offered as a download. WebKitGTK asks this guard about it before it becomes a
/// download, and the browser could not open it, so it loads, which hands it to download.rs. It
/// never reaches the port, so the port is not asked about.
fn navigation_for(url: &tauri::Url, port: Option<u16>, server_holds_port: impl FnOnce() -> bool) -> Navigation {
    if is_bundled_page(url) {
        return Navigation::Load;
    }
    // A blob is judged by the origin inside it, `blob:http://127.0.0.1:7676/<id>`.
    let is_blob = url.scheme() == "blob";
    let inner = if is_blob { tauri::Url::parse(url.path()).ok() } else { None };
    let origin = if is_blob { inner.as_ref() } else { Some(url) };
    if !origin.is_some_and(|origin| is_the_servers_origin(origin, port)) {
        return Navigation::Browser;
    }
    if is_blob {
        return Navigation::Load;
    }

    if server_holds_port() {
        Navigation::Load
    } else {
        Navigation::Hold
    }
}

/// The capability file, whose permissions the Server's own origin is also given.
const CAPABILITY_FILE: &str = include_str!("../capabilities/default.json");

/// The claim page's own permission, which only a Linux Server's origin holds.
const CLAIM_PERMISSION: &str = "allow-enter-claim-code";

/// The capability that gives the Server's own origin, `127.0.0.1` on its port alone, the
/// shell's commands.
///
/// The port is known only at launch, from `--port=N` or config.json, so the capability file
/// cannot name it, and it grants the bundled pages alone. This one is added at startup with
/// the file's windows and permissions, so the two lists cannot differ.
fn this_machines_app_capability(port: u16) -> Result<tauri::ipc::CapabilityBuilder, String> {
    let file: serde_json::Value = serde_json::from_str(CAPABILITY_FILE)
        .map_err(|error| format!("capabilities/default.json is not JSON: {error}"))?;
    let names = |key: &str| -> Result<Vec<String>, String> {
        file[key]
            .as_array()
            .ok_or_else(|| format!("capabilities/default.json has no {key} list"))?
            .iter()
            .map(|value| {
                value
                    .as_str()
                    .map(str::to_owned)
                    .ok_or_else(|| format!("capabilities/default.json has a {key} entry that is not a name"))
            })
            .collect()
    };

    let mut capability = tauri::ipc::CapabilityBuilder::new("this-machines-app")
        .local(false)
        .remote(format!("http://127.0.0.1:{port}"))
        .windows(names("windows")?);
    for permission in names("permissions")? {
        capability = capability.permission(permission);
    }
    // The bundled pages have no claim page and Windows and macOS no button, so the file grants it
    // to neither.
    if cfg!(target_os = "linux") {
        capability = capability.permission(CLAIM_PERMISSION);
    }

    Ok(capability)
}

/// The least of a window the app's pages fit in, in logical pixels.
const MINIMUM_SIZE: (f64, f64) = (720.0, 520.0);

/// How much of the screen a window leaves free along each side, in logical pixels.
const SCREEN_MARGIN: f64 = 80.0;

/// The window, sized for the app rather than for a default.
///
/// It is big enough for the media table's own 1200 px responsive breakpoint, and clamped so
/// that a small laptop screen still gets a window that fits.
///
/// A window that must leave the keyboard where it is asks for no focus as it is made, because tao
/// otherwise presses and releases Alt to be allowed to take it, and that Alt goes to the program the
/// person types in.
///
/// It takes no endpoint. The window opens on the bundled splash and `watch_for_the_app`
/// navigates it to the app once the port answers, so there is nothing here to point at.
fn build_window(
    app: &tauri::AppHandle,
    label: &str,
    selftest: bool,
    takes_the_keyboard: bool,
) -> Result<WebviewWindow, Box<dyn std::error::Error>> {
    // It is owned, because `on_new_window` outlives this call and may open a window of its
    // own.
    let new_window_handle = app.clone();
    // The navigation guard asks who holds the port, and it outlives this call.
    let navigation_shell = app.try_state::<Arc<Shell>>().map(|shell| Arc::clone(shell.inner()));
    let navigation_handle = app.clone();
    let navigation_label = label.to_string();
    let link_shell = navigation_shell.clone();

    let (width, height) = app
        .primary_monitor()
        .ok()
        .flatten()
        .map(|monitor| {
            let scale = monitor.scale_factor();
            let size = monitor.size().to_logical::<f64>(scale);

            (
                1420.0_f64.min(size.width - SCREEN_MARGIN),
                900.0_f64.min(size.height - SCREEN_MARGIN),
            )
        })
        .unwrap_or((1280.0, 800.0));

    // The splash draws its own title bar, so the window opens without the system's when that is
    // the user's choice. Every later page decides again through `title_bar::ask`.
    let title_bar = app
        .try_state::<Arc<Shell>>()
        .map(|shell| shell.inner().settings.stored().title_bar)
        .unwrap_or_default();

    let builder = WebviewWindowBuilder::new(app, label, WebviewUrl::App("index.html".into()))
        .title("Tabularr")
        .inner_size(width, height)
        .min_inner_size(MINIMUM_SIZE.0, MINIMUM_SIZE.1)
        .center()
        .decorations(title_bar::decorated(title_bar, true))
        .visible(true)
        .focused(takes_the_keyboard)
        // Ctrl with plus, minus or 0 and Ctrl with the wheel zoom the page, as they do in a
        // browser tab. Tauri leaves them off by default. The drop target divides by
        // `devicePixelRatio`, which carries the zoom, so a drop still lands on the right row.
        .zoom_hotkeys_enabled(true);

    // The handler is off on Windows, and it is not a preference.
    //
    // Tauri's documentation on this method says it is required to use HTML5 drag and drop
    // APIs on the frontend on Windows. Twelve of this app's modules depend on those APIs,
    // including the column builder, track ordering, and the schedule and style builders,
    // so losing them to gain a file drop target is a bad trade. Inbound OS drops get their
    // own drop target instead. See docs/DESKTOP.md "Drop in".
    //
    // Dragging out is unaffected, because it does not go through this handler.
    //
    // It stays on off Windows, where it costs an in-page drag only its `drop`, and only when
    // that drag carries `text/uri-list`. No builder's does. drop_in.rs relays its events.
    #[cfg(windows)]
    let builder = builder.disable_drag_drop_handler();

    // The webview's user agent carries the word the Server reads to let the page call the shell.
    // On macOS it goes in through the configuration WebKit is made with. See user_agent.rs.
    #[cfg(target_os = "macos")]
    let builder = match user_agent::configuration() {
        Some(configuration) => builder.with_webview_configuration(configuration),
        None => builder,
    };

    // A Linux window takes its page's title, so two windows on two pages read apart in the task
    // manager. KWin otherwise numbers every window after the first, "Tabularr <2>". A Mac window
    // takes it too, because the Window menu lists windows by title. The Windows windows keep the
    // app's name.
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    let builder = builder.on_document_title_changed(|window, title| {
        if !title.trim().is_empty() {
            let _ = window.set_title(&title);
        }
    });

    let window = builder
        // Anything not on this machine's app goes to the user's browser. A webview window has
        // no address bar and no back button, which is a poor place to land on an external
        // site, and worse on a Servarr instance the user wants to keep using.
        .on_navigation(move |url: &tauri::Url| {
            let held = || {
                navigation_shell
                    .as_ref()
                    .is_some_and(|shell| shell.endpoint.is_held_by_the_server(endpoint::LOOPBACK_CONNECT))
            };
            let port = navigation_shell.as_ref().map(|shell| shell.endpoint.port());
            // A reload of a page the Server served before it moved asks the port it left.
            if let Some(shell) = navigation_shell.as_ref().filter(|shell| shell.is_a_left_origin(url)) {
                take_to_the_servers_port(&navigation_handle, shell, &navigation_label, url.clone());

                return false;
            }
            match navigation_for(url, port, held) {
                Navigation::Load => true,
                Navigation::Hold => {
                    eprintln!("[shell] a page was not loaded: the Server does not hold its port");
                    if let Some(shell) = &navigation_shell {
                        say_the_server_is_gone(&navigation_handle, shell, &navigation_label);
                    }
                    false
                }
                Navigation::Browser => {
                    commands::open_external(url);
                    false
                }
            }
        })
        // `target="_blank"` and `window.open()` do not come through `on_navigation`, and
        // without this handler they do nothing.
        //
        // WebView2 raises them as NewWindowRequested, a separate event, and wry denies it when
        // no handler is registered. Every external link in the app was therefore inert in the
        // window and worked in a browser tab, with nothing logged either way: the TVDB, TMDB
        // and IMDB ids, the MusicBrainz chips, and the chips that open Sonarr, Plex and
        // Jellyfin, all of them `target="_blank"` in media-detail-panel.php.
        //
        // The two destinations are not the same answer, which is why this does not send
        // everything to the browser. `/media?task_result_job_id=N` is this app's and
        // opens as another app window, and anything else is another site and belongs in the
        // user's browser. One predicate decides, shared with `on_navigation` above, because two
        // readings of the same question drift the moment either changes.
        //
        // The window is built off this callback. This runs inside WebView2's own event handler,
        // on the UI thread, across a C ABI frame, where a panic aborts the process whatever the
        // panic strategy says, as the `panic` setting in Cargo.toml records. Creating a window
        // there would also nest a `CreateWindowExW` inside a COM callback. Handing it to a
        // thread that asks the event loop for a turn costs an imperceptible delay and removes
        // both hazards.
        .on_new_window(move |url: tauri::Url, _features| {
            let port = link_shell.as_ref().map(|shell| shell.endpoint.port());
            let url = link_shell
                .as_ref()
                .filter(|shell| shell.is_a_left_origin(&url))
                .and_then(|shell| on_port(&url, shell.endpoint.port()))
                .unwrap_or(url);
            match link_target(&url, port) {
                LinkTarget::AppWindow => {
                    let handle = new_window_handle.clone();
                    std::thread::spawn(move || {
                        let _ = handle.clone().run_on_main_thread(move || {
                            if let Err(error) = open_window_at(&handle, Some(url)) {
                                eprintln!("[shell] a link could not be opened in a window: {error}");
                            }
                        });
                    });
                }
                LinkTarget::Browser => commands::open_external(&url),
            }

            // It is denied either way, because the popup WebView2 offers is a chromeless
            // window with no address bar and no back button, which is the wrong container for
            // both answers.
            tauri::webview::NewWindowResponse::Deny
        })
        // Every download a page starts: a link with `download`, a blob the page built, or a
        // response the Server sends as an attachment. The webview writes it to a folder of its
        // own, and the system's Save dialog then asks where it goes. See download.rs.
        .on_download(|webview, event| download::handle(&webview, event))
        .on_page_load(move |webview, payload| {
            if matches!(payload.event(), tauri::webview::PageLoadEvent::Finished) {
                title_bar::ask(&webview);
                let lost = webview
                    .try_state::<Arc<Shell>>()
                    .is_some_and(|shell| shell.server_lost.load(std::sync::atomic::Ordering::Relaxed));
                server_overlay::install(&webview, lost);
                if let Some(shell) = webview.try_state::<Arc<Shell>>() {
                    claim::offer(&webview, shell.inner());
                }
                // WebView2 makes its windows again while a page loads, so the drop targets are
                // registered again. See drop_in::register_again.
                if let Some(window) = webview.app_handle().get_webview_window(webview.label()) {
                    drop_in::register_again(&window);
                }
            }
            // A page load takes the busy question's modal with it, so the native dialog asks.
            if matches!(payload.event(), tauri::webview::PageLoadEvent::Started) {
                if let Some(shell) = webview.try_state::<Arc<Shell>>() {
                    shell.quit.lose_busy_question(webview.label());
                }
            }
            if selftest {
                let outcome = webview.eval(SELFTEST);
                let _ = std::fs::write(
                    std::env::temp_dir().join("tabularr-shell-pageload.txt"),
                    format!("{:?} {} eval={:?}\n", payload.event(), payload.url(), outcome.is_ok()),
                );
            }
        })
        .build()?;

    // Before the window leaves its splash for the Server. See user_agent.rs.
    user_agent::install(&window);

    // Tauri's default macOS title bar style lays the title bar over the webview, and WebKit
    // then sometimes insets the page below it and sometimes not. Inset, every drop landed 32
    // points low and the title bar stayed white. The webview starts below the title bar here,
    // on macOS 15 as well, which leaves the content view under the bar unless it is resized.
    #[cfg(target_os = "macos")]
    {
        let target = window.clone();
        let _ = window.run_on_main_thread(move || crate::appkit::keep_content_below_title_bar(&target));
        // WKWebView shows a CSV or a JSON file the Server sends as an attachment rather than
        // downloading it. See appkit::download_attachments.
        let _ = window.with_webview(|webview| crate::appkit::download_attachments(webview.inner()));
    }

    // On Wayland tao gives the window a title bar whose buttons take no press. See gtk_window.rs.
    #[cfg(target_os = "linux")]
    {
        let target = window.clone();
        let _ = window.run_on_main_thread(move || gtk_window::let_the_title_bar_take_presses(&target));
    }

    #[cfg(target_os = "macos")]
    on_screen::note(true);

    // The window title follows the page, so a task running in a background window is legible
    // from the taskbar, where the app already puts progress.
    //
    // Nothing emits this yet, and whatever does uses `emitTo` with its own window's label
    // rather than `emit`. Tauri's plain emit reaches every window in the process, so one page
    // renaming itself renames all of them, and the symptom is three windows all claiming to be
    // running the scan that one of them started.
    let titled = window.clone();
    window.listen("shell://title", move |event: tauri::Event| {
        let title = event.payload().trim_matches('"').to_string();
        if !title.is_empty() {
            let _ = titled.set_title(&title);
        }
    });

    // The plugin restored the window's pixels. At another display scale they are another size.
    #[cfg(windows)]
    window_scale::fit(&window);

    // The page the window shows, for an update that ends it. See open_windows.rs.
    #[cfg(windows)]
    {
        open_windows::opened(app, label);
        open_windows::watch(&window);
    }

    // Files dragged in from Explorer. It is best effort, because a window without a drop
    // target is a window without drag-in rather than one that failed to open. See drop_in.rs.
    drop_in::install(&window);

    // Recover the close reason Tauri does not report. See session_end.rs.
    #[cfg(windows)]
    if let Ok(handle) = window.hwnd() {
        session_end::watch(handle.0 as isize);
    }

    Ok(window)
}

/// Is Windows tearing the session down right now?
///
/// It is always false off Windows, because X11 and Wayland logout do not ask a window for
/// permission the way `WM_QUERYENDSESSION` does, so there is no veto to avoid. A macOS sign-out
/// ends the app through its own quit, which this process does not veto either.
fn session_is_ending() -> bool {
    #[cfg(windows)]
    {
        session_end::session_is_ending()
    }

    #[cfg(any(target_os = "linux", target_os = "macos"))]
    {
        false
    }
}

/// Start the app if it is not up, tell the splash how it is going, then navigate.
///
/// `page` is the page to open, for a window that comes back after an update, and `None` is the
/// app's first page.
#[cfg_attr(not(windows), allow(unused_variables))]
fn watch_for_the_app(window: WebviewWindow, shell: Arc<Shell>, page: Option<String>) {
    std::thread::spawn(move || {
        let endpoint = &shell.endpoint;

        // A window that takes a closed one's label starts with no click of its own.
        shell.mark_start_clicked(window.label(), false);

        // The shape the last ask used, so the notification-area icon below reuses it instead
        // of spawning `schtasks.exe` a second time on one launch. A launch that found the
        // Server already serving never asked, and detects there.
        let mut asked_with: Option<InstallShape> = None;

        // The start below then waits for the Server this restarts. A failure is said by that start
        // when the Server is down, and only logged while the old one still answers.
        #[cfg(target_os = "macos")]
        let set_up = run_this_apps_server(&shell);

        // A port that already serves makes this launch a request to show the app rather than
        // to start it, so a user who left the tray running gets the page rather than a start
        // attempt.
        let answering = endpoint.is_answering(ANSWER_PROBE);
        #[cfg(target_os = "macos")]
        if let (true, Err(reason)) = (answering, &set_up) {
            say_the_earlier_server_runs_on(window.app_handle(), &shell, reason);
        }

        // On Linux systemd owns the Server and this window never starts it.
        #[cfg(target_os = "linux")]
        if !answering && !wait_for_the_service(&window, &shell) {
            return;
        }

        // On Windows and macOS this window starts the Server, through Task Scheduler or launchd.
        if !answering && cfg!(any(windows, target_os = "macos")) {
            match start_the_server(&window, endpoint) {
                Ok(shape) => asked_with = Some(shape),
                Err(failure) => {
                    let failed_at = std::time::Instant::now();
                    if !wait_after_a_failed_start(&window, &shell, &failure) {
                        return;
                    }
                    let shape = InstallShape::detect();
                    endpoint.note_start(
                        shape,
                        &format!(
                            "the Server answered {} s after the start failed; the window shows Tabularr",
                            failed_at.elapsed().as_secs(),
                        ),
                    );
                    asked_with = Some(shape);
                }
            }
        }

        // The Server is up and this window is about to show it, so the icon that reports on
        // it belongs on screen too. A launch that found the Server already serving reaches
        // here without starting anything, which is the case where the icon is most likely
        // missing: the user exited it and started the app again from the Start menu.
        tray::ensure_running(
            asked_with.unwrap_or_else(InstallShape::detect),
            !shell.settings.manages_this_machine(),
        );

        // A new install whose claim code was turned on waits for it, and this window's user may
        // read it, because they are at the machine. An account that cannot read it gets the claim
        // page instead.
        match endpoint.claim_if_pending(Duration::from_secs(5)) {
            Some(Ok(())) => eprintln!("[shell] entered this install's claim code"),
            Some(Err(reason)) => eprintln!("[shell] the claim code was not entered: {reason}"),
            None => {}
        }

        shell.allow_the_servers_port(window.app_handle());
        if let Ok(url) = endpoint.url().parse::<tauri::Url>() {
            #[cfg(windows)]
            let url = page.and_then(|page| open_windows::address(&url, &page)).unwrap_or(url);
            let _ = window.navigate(url);
        }
    });
}

/// Adds one `drag-in:` line about `window`'s drop targets to the start log, which only the
/// Desktop shape keeps. See drop_in.rs.
///
/// It is called from inside the drag loop and from the main thread, so the shape is read once
/// per process and the line is written on a thread of its own, because asking Task Scheduler
/// and appending to a file must not hold a drag.
#[cfg_attr(not(windows), allow(dead_code))]
pub(crate) fn note_drag_in(window: &WebviewWindow, message: &str) {
    static SHAPE: std::sync::OnceLock<InstallShape> = std::sync::OnceLock::new();

    let Some(shell) = window.try_state::<Arc<Shell>>() else {
        return;
    };
    let shell = Arc::clone(shell.inner());
    let message = message.to_string();
    std::thread::spawn(move || {
        let shape = *SHAPE.get_or_init(InstallShape::detect);
        shell.endpoint.note_start(shape, &message);
    });
}

/// Start the Server and wait for it to answer, telling `window` how it is going.
///
/// The splash at launch and the not-running overlay's Start both come here, so a start reads
/// the same from either. It returns the install shape it asked with once the port answers, and
/// `Err` once it has told the window why it gave up.
fn start_the_server(window: &WebviewWindow, endpoint: &Endpoint) -> Result<InstallShape, StartFailure> {
    // A program of this account that holds the port without Tabularr's signature is never shown,
    // so the splash says so, rather than starting a Server that cannot take the port or saying
    // that nothing is set up.
    #[cfg(target_os = "macos")]
    if let Some(reason) = endpoint.unsigned_holder_report() {
        let failure = StartFailure { reason, startable: true, asked_at: std::time::SystemTime::now() };
        failure.tell(window);

        return Err(failure);
    }

    // A stop asked for moments ago is still being carried out, and this launch has
    // to wait it out rather than read as a start that failed. Said before the first
    // attempt, because that is the whole of what the user is owed here. An ordinary
    // start says nothing, and the splash shows the moving logo alone.
    let start_note = |waited: Duration| {
        if endpoint.shutdown_is_in_progress() {
            SHUTTING_DOWN_NOTE
        } else if waited >= SLOW_START_AFTER {
            SLOW_START_NOTE
        } else {
            ""
        }
    };
    let mut said = start_note(Duration::ZERO);
    let _ = window.emit_to(window.label(), "shell://starting", said);

    // The one place the app is started, asked again below while the port stays
    // silent.
    //
    // The shape is detected inside this, so every ask answers it afresh. A window can
    // be open across an installer run that switches the machine from one shape to the
    // other, and a latched answer starts the wrong supervisor, or complains about a
    // scheduled task that a service install never had.
    //
    // A person is asked for approval once per start, however often the Server is asked for.
    let mut approval = endpoint::Approval::default();
    let mut ask_to_start = || {
        let shape = InstallShape::detect();

        (shape, endpoint.start(shape, &mut approval))
    };

    // A complaint here is not yet a failure. "An instance of this task is already
    // running" arrives as a non-zero exit and is the ordinary answer to two launches in
    // quick succession. It is held for the timeout message below, where it is the only
    // thing that explains a start that never happened.
    let launch_requested_at = std::time::SystemTime::now();
    let asked_at = std::time::Instant::now();
    let (shape, first_ask) = ask_to_start();
    let mut asked_with = shape;
    let ask_took = asked_at.elapsed();
    let reply = match &first_ask {
        Ok(StartAnswer::Complained(said) | StartAnswer::Declined(said)) => {
            format!(" and was told: {}", said.replace(['\r', '\n'], " "))
        }
        Ok(StartAnswer::Asked) => String::new(),
        Err(error) => format!(" and failed: {error}"),
    };
    endpoint.note_start(
        shape,
        &format!(
            "asked {} to start the Server {} ms after this window's process started; \
             the ask took {} ms{reply}",
            if cfg!(target_os = "macos") { "launchd" } else { "Task Scheduler" },
            timeline::since_process_start().saturating_sub(ask_took).as_millis(),
            ask_took.as_millis(),
        ),
    );
    // Each failure keeps its reason on the splash and offers Start, except where nothing is
    // registered to start.
    let fail = |reason: String, startable: bool| -> Result<InstallShape, StartFailure> {
        let failure = StartFailure { reason, startable, asked_at: launch_requested_at };
        failure.tell(window);

        Err(failure)
    };

    let mut complaint = match first_ask {
        Ok(StartAnswer::Asked) => None,
        Ok(StartAnswer::Complained(said)) => Some(said),
        // The person has answered, so nothing asks again until Start Server is clicked.
        Ok(StartAnswer::Declined(said)) => return fail(said, true),
        Err(error) => return fail(format!("Tabularr Server could not be started.\n\n{error}"), true),
    };

    // Nothing is registered to run the Server, so no amount of waiting brings it up.
    // The complaint already says why and what to do, and saying it now beats saying it
    // after the full countdown.
    if shape == InstallShape::None {
        return fail(complaint.unwrap_or_default(), false);
    }

    // A Mac app opened from its disk image, or from the copy macOS runs a downloaded app from,
    // copies no Server, so it is the same: the splash says at once to move the app, where it
    // used to show the moving logo for the whole countdown. Start Server would only ask again. It
    // helps on a full disk alone, once the person has freed up space.
    #[cfg(target_os = "macos")]
    if complaint.as_deref().is_some_and(launch_agent::is_final) {
        let reason = complaint.unwrap_or_default();
        let startable = reason == launch_agent::NO_ROOM;

        return fail(reason, startable);
    }

    let mut answered = false;
    let mut last_asked_at = asked_at;
    while asked_at.elapsed() < START_TIMEOUT {
        if endpoint.is_answering(ANSWER_PROBE) {
            answered = true;
            break;
        }
        if let Some(issue) = endpoint.startup_issue_after(launch_requested_at) {
            return fail(issue, true);
        }
        // The first ask is refused outright while the previous supervisor is still
        // going down, so the port never answers and nothing retries it. Asking
        // again is what lands once the old instance has gone.
        if last_asked_at.elapsed() >= START_RETRY_AFTER {
            last_asked_at = std::time::Instant::now();
            let (shape, said) = ask_to_start();
            asked_with = shape;
            match said {
                Ok(StartAnswer::Asked) => complaint = None,
                Ok(StartAnswer::Complained(said)) => complaint = Some(said),
                Ok(StartAnswer::Declined(said)) => return fail(said, true),
                Err(_) => {}
            }
        }
        // Only a change is sent, so the splash is not rewritten five times a second.
        let note = start_note(asked_at.elapsed());
        if note != said {
            said = note;
            let _ = window.emit_to(window.label(), "shell://starting", said);
        }
        std::thread::sleep(START_POLL);
    }

    if answered {
        endpoint.note_start(
            asked_with,
            &format!("the Server answered {} ms after the start was asked", asked_at.elapsed().as_millis()),
        );
    } else {
        endpoint.note_start(
            asked_with,
            &format!("the Server did not answer in {} s; the window gave up", asked_at.elapsed().as_secs()),
        );
    }

    if !answered {
        // The complaint comes first and the log path is the fallback. A start that
        // failed before the supervisor ran leaves that log untouched, so pointing at
        // it is worse than saying nothing, because its newest lines come from an
        // earlier successful run and read as the app having started.
        let reason = match complaint {
            Some(said) if cfg!(target_os = "macos") => format!("\n\nmacOS said:\n{said}"),
            Some(said) => format!("\n\nWindows said:\n{said}"),
            None => format!(" The reason is in:\n{}", endpoint.start_log().display()),
        };

        return fail(format!("Tabularr did not start.{reason}"), true);
    }

    Ok(asked_with)
}

/// The splash text for a Server that does not answer on Linux, where the window cannot ask
/// polkit to start it. It names the command, because a system service needs an administrator.
#[cfg(target_os = "linux")]
const SERVICE_DOWN: &str =
    "Tabularr Server is not running.\n\nStart it from a terminal:\nsudo systemctl start tabularr";

/// The same text where the splash offers Start Server, which asks polkit for an administrator.
#[cfg(target_os = "linux")]
const SERVICE_DOWN_STARTABLE: &str =
    "Tabularr Server is not running.\n\nStart it here, or from a terminal:\nsudo systemctl start tabularr";

/// Tells the splash whether to show its Start Server button. The page's own overlay has a Start
/// button already and does not listen.
const CAN_START_EVENT: &str = "shell://can-start";

/// Why a start failed, and whether the splash offers to start again.
#[derive(Clone, Debug)]
struct StartFailure {
    reason: String,
    startable: bool,
    /// When this window asked for the start, so a startup issue written after it is this start's.
    asked_at: std::time::SystemTime,
}

impl StartFailure {
    fn tell(&self, window: &WebviewWindow) {
        let _ = window.emit_to(window.label(), "shell://failed", &self.reason);
        let _ = window.emit_to(window.label(), CAN_START_EVENT, self.startable);
    }

    /// The failure to show now that the startup issue on file is `issue`, or None while the
    /// splash already shows what it says.
    ///
    /// The supervisor writes its report again while it waits, and names the program that holds
    /// the port at each check, so a holder that ends and another that takes the port is a new
    /// report, and the splash shows it rather than a program that is gone.
    fn as_it_stands(&self, issue: Option<String>) -> Option<StartFailure> {
        let issue = issue?;
        (issue != self.reason).then(|| StartFailure { reason: issue, ..self.clone() })
    }
}

/// How long a failure is told again for, until Start Server is clicked.
///
/// A start that fails at once, as one on a service this account may not read does, fails before
/// the splash page listens, and an event nobody listens for is lost. A first WebView2 start took
/// 43 s on a loaded Windows 11 guest.
const SPLASH_LISTENS_WITHIN: Duration = Duration::from_secs(120);

/// Waits for the Server to answer after a start that failed, and returns false once the window
/// closes.
///
/// The splash keeps the reason and its Start Server button. The supervisor goes on trying by
/// itself, so a port that frees brings the Server up with nothing clicked, and the window then
/// shows the app, as the Linux window's wait does. The startup issue the supervisor writes after
/// this start was asked is read at each turn, and a change is told whenever it comes, so a splash
/// that names the program holding the port names the one that holds it now, as the Linux window's
/// does. After a click on Start Server the splash keeps that start's words.
fn wait_after_a_failed_start(window: &WebviewWindow, shell: &Shell, failure: &StartFailure) -> bool {
    let failed_at = std::time::Instant::now();
    let mut failure = failure.clone();
    loop {
        if shell.endpoint.is_answering(ANSWER_PROBE) {
            return true;
        }
        if window.app_handle().get_webview_window(window.label()).is_none() {
            return false;
        }
        if !shell.start_was_clicked(window.label()) {
            if let Some(now) = failure.as_it_stands(shell.endpoint.startup_issue_after(failure.asked_at)) {
                failure = now;
                failure.tell(window);
            }
        }
        if failed_at.elapsed() < SPLASH_LISTENS_WITHIN && !shell.start_was_clicked(window.label()) {
            failure.tell(window);
        }

        std::thread::sleep(START_INTERVAL);
    }
}

/// The words for a Server that is down, and whether the splash offers to start it.
#[cfg(target_os = "linux")]
fn service_down() -> (&'static str, bool) {
    if can_start_the_service() {
        (SERVICE_DOWN_STARTABLE, true)
    } else {
        (SERVICE_DOWN, false)
    }
}

/// The first sentence of [`held_port_report`] when every holder is a Tabularr runtime's FrankenPHP,
/// with `%s` standing for Tabularr and `%d` for the port, which ends with a colon and the holders.
/// It says a copy of Tabularr's server program rather than another copy of Tabularr, which
/// `PortConflictReport.php` writes on Windows and macOS, because the account can run the package's
/// own file under another name with a site of its own, so the program is Tabularr's and the page it
/// serves may not be.
#[cfg(any(target_os = "linux", test))]
const HELD_BY_A_COPY: &str = "A copy of %s's server program is using port %d, so this one cannot start";

/// The first way out [`held_port_report`] lists when every holder is a FrankenPHP, the same text
/// as `PortConflictReport.php`'s.
#[cfg(any(target_os = "linux", test))]
const OPEN_THAT_COPY: &str = "- Open that copy instead of this one.";

/// The list item [`held_port_report`] gives after [`OPEN_THAT_COPY`], the same text as
/// `PortConflictReport.php`'s.
#[cfg(any(target_os = "linux", test))]
const STOP_THAT_COPY: &str = "- Stop that copy.";

/// What the Linux splash says when programs of the window's own account hold the Server's port,
/// in the words and the layout the Server's own port check writes on Windows and macOS, which
/// `PortConflictReport.php` describes: short paragraphs, a list item for each way out, and the
/// path and the command each on a line of its own, indented by four spaces. The package's data
/// root belongs to its own account, so the setting is changed as root.
///
/// A holder that is a Tabularr runtime's FrankenPHP, such as the package's started by hand, is a
/// copy of Tabularr's server program, so when every holder is one the report says so.
/// Any other holder is another program, also one named frankenphp, because the account can run
/// any program under that name from a folder of its own.
#[cfg(any(target_os = "linux", test))]
fn held_port_report(port: u16, holders: &[listener::PortHolder], config: &std::path::Path) -> String {
    let free = if port < u16::MAX { port + 1 } else { port - 1 };
    let mut named: Vec<&str> = Vec::new();
    for holder in holders {
        if !named.contains(&holder.named.as_str()) {
            named.push(&holder.named);
        }
    }
    let config = config.display();
    let a_copy = !holders.is_empty() && holders.iter().all(|holder| holder.tabularr);
    // Each way out is one item of one list, so a choice is said once.
    let (first, ways) = if a_copy {
        (
            HELD_BY_A_COPY.replace("%s", "Tabularr").replace("%d", &port.to_string()),
            format!("To start this one, do one of these:\n{OPEN_THAT_COPY}\n{STOP_THAT_COPY}"),
        )
    } else if named.len() > 1 {
        (format!("Other programs are using port {port}, so Tabularr cannot start"), "To start Tabularr, do one of these:\n- Close those programs.".to_string())
    } else {
        (format!("Another program is using port {port}, so Tabularr cannot start"), "To start Tabularr, do one of these:\n- Close that program.".to_string())
    };
    // Each program stands on a line of its own, as in the Server's own report, so a name is never
    // broken inside a sentence.
    let who = if named.is_empty() {
        ".".to_string()
    } else {
        named.iter().fold(":".to_string(), |lines, one| format!("{lines}\n    {one}"))
    };

    format!(
        "{first}{who}\n\n{ways}\n- Give Tabularr another port. Set \"server.port\" to a free one, such as {free}, in this file, which you open as root, and then start Tabularr again:\n    {config}\n\nFor example, this command opens the file as root:\n    sudoedit {config}"
    )
}

/// What the Mac splash says when a program of this account holds the Server's port but its running
/// code does not carry the Developer ID signature of Tabularr's team, so the window does not open
/// its page. `holder` names it, `program` is the file it runs, `signed` is whether this window
/// knows the team at all, which a development build may not, and `homebrew` is whether the program
/// runs from a Homebrew keg of Tabularr, which a release before the signed Homebrew tarball left
/// unsigned and which `brew upgrade` replaces.
#[cfg(any(target_os = "macos", test))]
fn unsigned_holder_report(port: u16, holder: &str, program: &std::path::Path, config: &std::path::Path, signed: bool, homebrew: bool) -> String {
    let free = if port < u16::MAX { port + 1 } else { port - 1 };
    let program = program.display();
    if !signed {
        return format!(
            "This copy of Tabularr carries no Developer ID signature, so it trusts no Server and opens none. The program using port {port} is {holder}, and it runs this file:
    {program}

To open a server of your own account, open this window with --port={port}."
        );
    }
    if homebrew {
        return format!(
            "Tabularr Server on port {port} was installed with Homebrew before Tabularr signed it, so this window does not open it. It is {holder}, and it runs this file:
    {program}

To update it, run this command in Terminal, and then choose Start Server:
    brew upgrade tabularr"
        );
    }
    let config = config.display();

    format!(
        "A program that Tabularr did not sign is using port {port}, so this window does not open it. It is {holder}, and it runs this file:
    {program}

This window opens only a Server that carries Tabularr's own signature, because any program of your account can answer on the port.

To start Tabularr, do one of these:
- Close that program.
- Give Tabularr another port. Set \"server.port\" to a free one, such as {free}, in this file, and then start Tabularr again:
    {config}"
    )
}

/// The line the Linux splash adds to [`held_port_report`] while systemd runs the unit, which waits
/// for the port as the Server does on Windows and macOS.
#[cfg(target_os = "linux")]
const HELD_PORT_WAITING: &str = "Tabularr Server is waiting, and starts by itself once the port is free.";

/// How often the wait asks systemd whether it runs the unit, while there is a reason to show.
#[cfg(target_os = "linux")]
const UNIT_CHECK: Duration = Duration::from_secs(3);

/// What the splash says about a Server with a reason for being down, and whether it offers Start.
///
/// A unit systemd runs is waiting or trying again by itself, so there is nothing to start.
#[cfg(target_os = "linux")]
fn service_reason(issue: &str, active: bool) -> (String, bool) {
    if active {
        return (issue.to_string(), false);
    }
    let (down, startable) = service_down();

    (format!("{issue}\n\n{down}"), startable)
}

/// Wait for the systemd service to answer, naming how to start it while it does not.
///
/// The probe runs until the window closes, so starting the service from a terminal brings this
/// window to the app without a relaunch. The first few seconds say nothing, because a window
/// opened at boot can beat the service to its port and the moving logo says enough. A reason the
/// Server left is shown at once. False means the window closed.
#[cfg(target_os = "linux")]
fn wait_for_the_service(window: &WebviewWindow, shell: &Shell) -> bool {
    let endpoint = &shell.endpoint;
    let opened_at = std::time::SystemTime::now();
    let waiting_since = std::time::Instant::now();
    let mut said = String::new();
    let mut unit: Option<(std::time::Instant, bool)> = None;

    for attempt in 0_u32.. {
        if endpoint.is_answering(ANSWER_PROBE) {
            return true;
        }
        if window.app_handle().get_webview_window(window.label()).is_none() {
            return false;
        }

        // A program of this window's own account on the port is named, as the Server's own port
        // check names one on Windows and macOS. The Server runs as the package's account, which
        // may not read this account's processes, so its own report cannot name the program.
        let holders = listener::own_listeners(endpoint.port());
        let issue = if holders.is_empty() {
            endpoint.public_issue_after(std::time::UNIX_EPOCH).or_else(|| endpoint.startup_issue_after(opened_at))
        } else {
            Some(held_port_report(endpoint.port(), &holders, &endpoint.data_dir.join("config.json")))
        };
        let (event, text, startable) = match issue {
            Some(issue) => {
                if !matches!(unit, Some((asked_at, _)) if asked_at.elapsed() < UNIT_CHECK) {
                    unit = Some((std::time::Instant::now(), service::is_active()));
                }
                let active = matches!(unit, Some((_, true)));
                let issue = if active && !holders.is_empty() { format!("{issue}\n\n{HELD_PORT_WAITING}") } else { issue };
                let (text, startable) = service_reason(&issue, active);
                ("shell://failed", text, startable)
            }
            None if attempt < 8 => ("shell://starting", String::new(), false),
            None => {
                let (down, startable) = service_down();
                ("shell://failed", down.into(), startable)
            }
        };
        // A reason can be there before the splash listens, so it is told again for a while, until
        // a click. A change is told whenever it comes, but not over this window's own start, whose
        // words stay until something changes after it.
        let again = event == "shell://failed"
            && waiting_since.elapsed() < SPLASH_LISTENS_WITHIN
            && !shell.start_was_clicked(window.label());
        if (text != said || again) && !shell.service_is_starting(window.label()) {
            let _ = window.emit_to(window.label(), event, &text);
            let _ = window.emit_to(window.label(), CAN_START_EVENT, startable);
        }
        said = text;

        std::thread::sleep(START_INTERVAL);
    }

    false
}

// Closing the window.

fn on_window_event(window: &tauri::Window, event: &tauri::WindowEvent) {
    // Which window to bring forward when the app is asked for. It is recorded here rather
    // than asked for later, because Tauri has no question for which window has focus and, once
    // the whole app is in the background, the answer is the last one that did.
    if matches!(event, tauri::WindowEvent::Focused(true)) {
        if let Some(shell) = window.try_state::<Arc<Shell>>() {
            shell.inner().remember_focus(window.label());
        }
        #[cfg(windows)]
        open_windows::used(window.app_handle(), window.label());

        return;
    }

    #[cfg(target_os = "macos")]
    if matches!(event, tauri::WindowEvent::Destroyed) {
        let label = window.label();
        on_screen::note(window.app_handle().webview_windows().keys().any(|other| other != label));

        return;
    }

    #[cfg(windows)]
    if matches!(event, tauri::WindowEvent::Destroyed) {
        open_windows::closed(window.app_handle(), window.label());

        return;
    }

    #[cfg(windows)]
    if window_scale::keeps_a_size(event) {
        window_scale::remember(window);
    }

    if window_place::changes_a_place(event) {
        window_place::settle(window.app_handle());

        return;
    }

    let tauri::WindowEvent::CloseRequested { api, .. } = event else {
        return;
    };

    // Windows is going down and this window gets no vote. Nothing is stopped here either,
    // because the server is a scheduled task inside this user's session, so ending the session
    // takes it too, and an interrupted task is journaled and reconciled on the next start.
    // Blocking would delay the logoff without saving that work.
    if !quit::should_intervene(session_is_ending()) {
        return;
    }

    let Some(shell) = window.try_state::<Arc<Shell>>() else {
        return;
    };
    let shell = shell.inner().clone();

    if shell.quit.agreed() {
        return;
    }

    // The app is on its way out and the user has closed the window a second time, which
    // confirms the first. The drain wait is a courtesy rather than a requirement.
    if shell.quit.is_stopping() {
        shell.quit.agree();

        return;
    }

    // Most closes stop nothing, which is the default.
    //
    // Three reasons let a window go without the Server going with it, checked in this order
    // because each makes the next irrelevant.
    //
    //   1. It is not the last window. Closing one of several closes a window, and the Server
    //      is not in the conversation. Every window lives in one process.
    //   2. This process does not own the Server. In the Service shape it belongs to the
    //      machine, starts at boot and needs elevation to stop, so a window does not end it,
    //      whatever the user's tray preference says.
    //   3. The user asked for it to keep running, which is the default and what every
    //      application with a tray icon does.
    //
    // None of them asks the page anything, because no task is interrupted when nothing is
    // stopping. The running-task dialog below covers the remaining case, where closing this
    // window is quitting the program.
    if !is_last_window(window) {
        return;
    }

    // A Mac app stays in the Dock when its last window closes, and the Server keeps serving.
    if cfg!(target_os = "macos") {
        return;
    }

    let shape = InstallShape::detect();
    if !shape.owns_the_server() || shell.settings.stored().keep_in_tray {
        say_it_is_still_running(window, &shell, shape);

        return;
    }

    // Everything below is asynchronous and this handler is not, so the close is canceled, the
    // question is asked, and the window is closed for real afterwards.
    api.prevent_close();

    // A second close while the page holds the busy question asks the page whether it is still
    // there. A page that stays silent hands the question to the native dialog, so a wedged page
    // never leaves the window unclosable.
    if !shell.quit.claim() {
        shell.quit.recheck_busy_question();

        return;
    }

    let window = window.clone();
    std::thread::spawn(move || {
        ask_and_close(window, shell, false);
    });
}

/// Is this the only window left?
///
/// It is asked during `CloseRequested`, where the closing window is still in the map, so the
/// last one is a map of exactly one. Anything more and this close is a window closing.
fn is_last_window(window: &tauri::Window) -> bool {
    window.app_handle().webview_windows().len() <= 1
}

/// Tell the user the Server is still there, because nothing else on screen will.
///
/// Closing a window is read as the program being gone, and here it is not. The Server keeps
/// serving, scheduled scans keep firing, and the only thing representing it is a tray icon the
/// user may have declined at install time. A close that leaves a server running with nothing on
/// screen saying so is the state this toast reports.
///
/// It is shown synchronously, before the close proceeds. This handler does not prevent the
/// close, so the window, and when it is the last one this whole process, goes the moment it
/// returns. `tauri-plugin-notification`'s `show()` spawns the toast onto the async runtime and
/// returns at once, and the process exits before that task runs, so `notice::show` makes the
/// WinRT call itself. It is a local call rather than a network one, so the main thread is the
/// right place for it. notice.rs says why its button is a protocol activation.
///
/// Three things have to be true, and each one is a way this would otherwise mislead.
///
///   - It is the Desktop shape. In the Service shape the Server never belonged to this window.
///     It was running before the window opened, and a user who installed a service knows it, so
///     a toast at every close there is noise. DESKTOP.md "Closing" says the same.
///   - The port answers. Reporting that a Server is still running when it is down or was never
///     up is worse than silence, under the liveness rule the quit contract is built on.
///   - It is not a developer's window, which manages nothing and would be announcing another
///     server.
fn say_it_is_still_running(window: &tauri::Window, shell: &Arc<Shell>, shape: InstallShape) {
    if shape != InstallShape::Desktop {
        return;
    }
    // It is not `settings.read()`, which re-detects the shape the caller just handed over,
    // costing a second `schtasks` spawn on the path where this process is about to exit.
    if !shell.settings.manages_this_machine() {
        return;
    }
    if !shell.endpoint.is_answering(ANSWER_PROBE) {
        return;
    }

    // The notification says the Server is still there once. The notification-area icon is what
    // still says so a minute later, and it is the way back into the app. Choosing Exit on
    // that icon's own menu and leaving the Server running removes it until the next
    // sign-in, so this close is where it comes back. Starting it twice is a no-op, which
    // tray::ensure_running relies on.
    tray::ensure_running(shape, !shell.settings.manages_this_machine());

    // Settings → Desktop and the notification's own Don't Show Again button turn it off. The
    // icon above still starts, because it is the way back rather than an announcement.
    if !shell.settings.stored().still_running_notice {
        return;
    }

    // The AppUserModelID the installer's Start-menu entry declares, which the plugin stamps on
    // the page's toasts too. Windows shows nothing for an id no shortcut carries.
    notice::show(&window.app_handle().config().identifier);
}

/// Ask the page and act on what it says. `forced` is the second pass after Quit anyway.
fn ask_and_close(window: tauri::Window, shell: Arc<Shell>, forced: bool) {
    let receiver = shell.quit.expect_answer();

    if window.emit_to(window.label(), "shell://quit-requested", forced).is_err() {
        finish_unreachable(&window, &shell, "The window could not reach the page.");

        return;
    }

    match shell.quit.await_answer(&receiver) {
        Answer::Quitting => {
            close_when_stopped(&window, &shell);
        }
        Answer::Busy { tasks } => {
            handle_busy(window, shell, &tasks);
        }
        Answer::Unreachable { detail } => {
            finish_unreachable(&window, &shell, &detail);
        }
    }
}

/// A task is running, so the person picks one of three answers.
///
/// The page asks first, in the app's own modal, because it has just answered the quit request.
/// The native dialog asks when the page cannot: the event did not reach it, it did not show the
/// question in time, it reported it could not draw it, or it started loading another page.
fn handle_busy(window: tauri::Window, shell: Arc<Shell>, tasks: &str) {
    let choice = ask_the_page_about_busy(&window, &shell, tasks)
        .unwrap_or_else(|| ask_natively_about_busy(&window, tasks));

    match choice {
        BusyChoice::Cancel => {
            shell.quit.release();
        }
        BusyChoice::KeepRunning => {
            // The server stays up. Reopening from the Start menu finds it answering and
            // attaches to it, which is what makes this a real option rather than a way of
            // losing the app.
            close_for_real(&window, &shell);
        }
        BusyChoice::QuitAnyway => {
            // The same drain as an ordinary quit, because this is the ordinary quit with one
            // extra field: force=1 goes past the running-task check and writes the same intent.
            ask_and_close(window, shell, true);
        }
    }
}

/// Ask the busy question in the page's modal. None means the native dialog must ask it.
fn ask_the_page_about_busy(window: &tauri::Window, shell: &Arc<Shell>, tasks: &str) -> Option<BusyChoice> {
    let (id, receiver) = shell.quit.open_busy_question(window.label());
    let question = BusyQuestion {
        id,
        tasks: tasks.to_string(),
    };

    // A minimized window would hold a modal nobody sees, so it comes forward first, and again
    // on every recheck.
    let choice = quit::await_busy_choice(&receiver, quit::BUSY_SHOWN_TIMEOUT, || {
        if window.is_minimized().unwrap_or(false) {
            let _ = window.unminimize();
        }
        let _ = window.set_focus();

        window.emit_to(window.label(), "shell://quit-busy", &question).is_ok()
    });
    shell.quit.close_busy_question(id);

    // A page that shows its question after the bound would leave two questions on screen, so
    // the fallback takes the page's down first.
    if choice.is_none() {
        let _ = window.emit_to(window.label(), "shell://quit-busy-closed", id);
    }

    choice
}

/// The native three-button dialog, for a page that cannot draw the question.
fn ask_natively_about_busy(window: &tauri::Window, tasks: &str) -> BusyChoice {
    let prompt = quit::busy_prompt(tasks);
    let [first, second, third] = prompt.buttons_in_order();

    // Three buttons, and the wording carries which is which, because a native dialog's own
    // labels cannot. A dismissal is Cancel, the safe answer.
    let choice = window
        .dialog()
        .message(&prompt.message)
        .title("Tabularr")
        .kind(MessageDialogKind::Warning)
        .buttons(MessageDialogButtons::YesNoCancelCustom(first, second, third))
        .blocking_show_with_result();

    let picked = button_label(&choice);
    if picked == prompt.quit_anyway {
        BusyChoice::QuitAnyway
    } else if picked == prompt.keep_running {
        BusyChoice::KeepRunning
    } else {
        BusyChoice::Cancel
    }
}

fn finish_unreachable(window: &tauri::Window, shell: &Arc<Shell>, detail: &str) {
    let [keep_running, stop_anyway, cancel] = quit::UNREACHABLE_BUTTONS;

    let choice = window
        .dialog()
        .message(quit::unreachable_prompt(detail))
        .title("Tabularr")
        .kind(MessageDialogKind::Warning)
        .buttons(MessageDialogButtons::YesNoCancelCustom(keep_running.into(), stop_anyway.into(), cancel.into()))
        .blocking_show_with_result();

    let picked = button_label(&choice);
    if picked == keep_running {
        close_for_real(window, shell);

        return;
    }
    if picked != stop_anyway {
        shell.quit.release();

        return;
    }

    if let Err(refused) = shell.endpoint.request_shutdown() {
        // Nothing actionable is left. The user is already closing a window because the app
        // could not be reached, and a second dialog about why the stop could not be requested
        // helps nobody. It goes where a developer will find it, and a --port= window refusing
        // to stop the installed app is the common case and is correct.
        eprintln!("[shell] the stop was not requested: {refused}");
        close_for_real(window, shell);

        return;
    }

    // It waits rather than closing on the spot. The supervisor polls for the intent twice a
    // second and then drains the server, so the app is still up for a few seconds after this
    // returns, and those are the seconds in which a user reopens the app, finds the port
    // answering, attaches, and watches it die underneath them. An ordinary quit works the same
    // way, in close_when_stopped.
    //
    // The window is never left unclosable, because close_when_stopped bounds the drain and
    // closes whether or not the port went quiet.
    close_when_stopped(window, shell);
}

/// Say the app is stopping, wait until it actually has, and only then close.
///
/// The wait is about the relaunch rather than about this window. Exiting the moment the app
/// agreed to stop releases the single-instance lock while the server is still draining. The
/// supervisor polls for the intent file twice a second and then gives the server up to ten
/// seconds to go, so a user who quits and immediately reopens gets a new window that finds the
/// port answering, attaches, and then watches the app die underneath it.
///
/// It is also the only feedback there is. Between the click and the port going silent the
/// window otherwise sits there looking normal and ignoring input, which is what closing it
/// doing nothing looks like.
fn close_when_stopped(window: &tauri::Window, shell: &Arc<Shell>) {
    shell.quit.mark_stopping();
    let _ = window.emit_to(window.label(), "shell://stopping", "Stopping Tabularr...");

    for _ in 0..quit::DRAIN_ATTEMPTS {
        if !shell.endpoint.is_answering(Duration::from_millis(300)) {
            break;
        }
        std::thread::sleep(quit::DRAIN_INTERVAL);
    }

    close_for_real(window, shell);

    // Every path that reaches here is the app stopping rather than a window closing, because
    // this is called once the Server has been asked to go. Any other window is sitting over a
    // draining server, so it goes too. It runs after close_for_real, because `agreed()` has to
    // be set before these closes reach on_window_event, or each one asks the quit question
    // again.
    close_every_window(window);
}

fn close_for_real(window: &tauri::Window, shell: &Arc<Shell>) {
    shell.quit.agree();
    shell.quit.release();
    let _ = window.close();
}

/// The app is going; take every window with it.
///
/// Quitting is not closing a window. Once the Server has been asked to stop, a second window
/// left on screen is a page whose server is draining underneath it. It sits there looking
/// normal and then starts failing every request, which reads as a crash. `agreed()` is set by
/// the time this runs, so each close passes through `on_window_event` without asking anything.
///
/// The windows are collected before closing rather than iterated live, because closing a
/// window mutates the map this walks.
fn close_every_window(window: &tauri::Window) {
    let others: Vec<_> = window
        .app_handle()
        .webview_windows()
        .into_values()
        .filter(|open| open.label() != window.label())
        .collect();

    for open in others {
        let _ = open.close();
    }
}

/// rfd reports a custom button by its label, and anything else is a dismissal.
fn button_label(result: &tauri_plugin_dialog::MessageDialogResult) -> String {
    match result {
        tauri_plugin_dialog::MessageDialogResult::Custom(label) => label.clone(),
        tauri_plugin_dialog::MessageDialogResult::Yes => "Yes".into(),
        tauri_plugin_dialog::MessageDialogResult::Ok => "Ok".into(),
        tauri_plugin_dialog::MessageDialogResult::No => "No".into(),
        tauri_plugin_dialog::MessageDialogResult::Cancel => "Cancel".into(),
    }
}

// What the page tells the shell.

/// The answer to `--selftest`, written where a person can read it without a debugger.
#[tauri::command]
fn selftest_report(verdict: String, detail: String) {
    let _ = std::fs::write(
        std::env::temp_dir().join("tabularr-shell-selftest.txt"),
        format!("{verdict} {detail}\n"),
    );
}

/// The page's answer to `shell://quit-requested`.
#[tauri::command]
fn quit_verdict(shell: tauri::State<'_, Arc<Shell>>, answer: Answer) {
    shell.quit.deliver(answer);
}

/// The page's reply to `shell://quit-busy`: shown, then the person's choice.
#[tauri::command]
fn quit_busy_reply(shell: tauri::State<'_, Arc<Shell>>, id: u64, reply: BusyReply) {
    shell.quit.reply_to_busy_question(id, reply);
}

/// Ctrl+N: another window onto the same app.
///
/// It opens through `open_window`, as the tray's New Window, the taskbar's New Window, and a
/// later launch do, so a window is the same window however it is asked for. It returns the new
/// label, which nothing reads yet and which a test would assert against.
///
/// The window is built on a later turn of the event loop, never inside this call. A plain
/// command runs on the main thread inside WebView2's `WebMessageReceived` handler, and wry
/// waits for the new controller there with a nested message pump. WebView2 does not support
/// that reentrancy, and the window it produced stayed on `about:blank` for good. `async` runs
/// the command off the main thread, and `run_on_main_thread` then queues the build, the way
/// `on_new_window` does for a link.
#[tauri::command(async)]
fn new_window(app: tauri::AppHandle) -> Result<String, String> {
    let (sender, receiver) = std::sync::mpsc::channel();
    let handle = app.clone();

    app.run_on_main_thread(move || {
        let opened = open_window(&handle)
            .map(|window| window.label().to_string())
            .map_err(|error| error.to_string());
        let _ = sender.send(opened);
    })
    .map_err(|error| error.to_string())?;

    receiver
        .recv()
        .map_err(|_| "the event loop ended before the window was opened".to_string())?
}

/// Where a link that opens a new window goes: a page of this machine's app opens in another
/// window of the app, and every other page opens in the person's own browser.
#[derive(Debug, PartialEq, Eq)]
enum LinkTarget {
    AppWindow,
    Browser,
}

/// The one reading of "is this us" that both `on_new_window` and `open_in_browser` go by, so a
/// link and the sign-in command can never disagree about the same address.
fn link_target(url: &tauri::Url, port: Option<u16>) -> LinkTarget {
    if is_this_machines_app(url, port) {
        LinkTarget::AppWindow
    } else {
        LinkTarget::Browser
    }
}

/// Opens a page of another site in the person's own browser, as a link to it does.
///
/// A sign-in on another site that comes back to Tabularr, such as Sign In with Plex, learns the
/// address of its page from the Server after the click. A link or `window.open()` reaches
/// `on_new_window`, but the macOS and Linux webviews open no window that a page asks for once it
/// waited on the Server, so the page asks the shell instead. The address goes through the same
/// predicate and the same opener as a link, by [`browser_target`].
#[tauri::command]
fn open_in_browser(shell: tauri::State<'_, Arc<Shell>>, url: String) -> Result<(), String> {
    let url = browser_target(&url, Some(shell.endpoint.port()))?;
    commands::open_external(&url);

    Ok(())
}

/// The address `open_in_browser` hands to the person's browser: a web page of another site.
///
/// A page of this machine's app is refused, because it belongs in a window of the app, as
/// `on_new_window` opens it. Every scheme but `http` and `https` is refused, because the OS
/// opener would hand it to whatever program registered it.
fn browser_target(url: &str, port: Option<u16>) -> Result<tauri::Url, String> {
    let url = tauri::Url::parse(url.trim()).map_err(|_| "The address is not a web address.".to_string())?;
    if !matches!(url.scheme(), "http" | "https") {
        return Err(format!("An address with the scheme {}: is not opened in the browser.", url.scheme()));
    }
    if link_target(&url, port) == LinkTarget::AppWindow {
        return Err("A page of Tabularr opens in a Tabularr window, not in the browser.".into());
    }
    if is_this_computer(&url) {
        return Err("A page of this computer is not opened in the browser.".into());
    }

    Ok(url)
}

/// Is this URL's host this computer: a loopback or unspecified address, in any spelling the URL
/// parser reads as one, or `localhost` and the names under it?
///
/// A sign-in page is on another computer, and a service on this one, such as a media manager on
/// 8989, answers the browser with the person's own sessions there, so `open_in_browser` refuses
/// every address of this computer, which a link the person clicks still opens.
///
/// The parser writes every address in its plain form, so `2130706433` and `0x7f.1` arrive here
/// as `127.0.0.1`, and an IPv6 address arrives in brackets.
fn is_this_computer(url: &tauri::Url) -> bool {
    let Some(host) = url.host_str() else {
        return true;
    };
    match host.trim_start_matches('[').trim_end_matches(']').parse::<std::net::IpAddr>() {
        Ok(std::net::IpAddr::V4(address)) => address.is_loopback() || address.is_unspecified(),
        Ok(std::net::IpAddr::V6(address)) => {
            address.is_loopback()
                || address.is_unspecified()
                || address.to_ipv4_mapped().is_some_and(|mapped| mapped.is_loopback() || mapped.is_unspecified())
        }
        Err(_) => {
            let name = host.trim_end_matches('.').to_ascii_lowercase();
            name == "localhost" || name.ends_with(".localhost")
        }
    }
}

/// What Settings then Desktop shows: the stored knobs, plus what this machine and this window
/// are.
///
/// It is read fresh every call rather than handed over once at startup. The shape can change
/// underneath a window that has been open for hours, through an installer run or an uninstall,
/// and the Startup shortcut can be deleted by hand in Explorer while the page is on screen.
#[tauri::command]
fn get_shell_settings(app: tauri::AppHandle, shell: tauri::State<'_, Arc<Shell>>) -> settings::ShellSettings {
    with_the_tray(&app, shell.settings.read())
}

/// The settings with whether this process shows its own tray icon, which only the app knows.
fn with_the_tray(app: &tauri::AppHandle, settings: settings::ShellSettings) -> settings::ShellSettings {
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    {
        settings::ShellSettings { tray: tray::indicator::is_shown(app), ..settings }
    }

    #[cfg(windows)]
    {
        let _ = app;

        settings
    }
}

/// Apply what the user just checked, and hand back what the machine actually looks like now.
///
/// It returns the re-read state rather than an echo of the request. `start_at_logon` is the
/// Startup shortcut's existence, so the only way to answer whether the write worked is to look
/// again, and a page that rendered the requested value would show a check mark for a shortcut that
/// failed to write. The page renders what comes back.
///
/// It is told to every window rather than to the one that wrote. The settings page is one
/// window and a media table may be open in another, so this uses `emit_to` in a loop over
/// `webview_windows()` rather than a plain `emit`. See
/// `testEveryShellEventIsAddressedToOneWindow`.
#[tauri::command]
fn set_shell_settings(
    app: tauri::AppHandle,
    shell: tauri::State<'_, Arc<Shell>>,
    keep_in_tray: bool,
    still_running_notice: bool,
    start_at_logon: bool,
    title_bar: settings::TitleBar,
) -> Result<settings::ShellSettings, String> {
    let settings = with_the_tray(
        &app,
        shell.settings.write(keep_in_tray, still_running_notice, start_at_logon, title_bar)?,
    );

    for (label, window) in app.webview_windows() {
        let _ = window.emit_to(&label, "shell-settings-changed", settings);
        title_bar::ask(&window);
    }
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    tray::indicator::show_sign_in(&app, settings.start_at_logon);

    Ok(settings)
}

/// This machine's own apps, for the Default Apps rule editor's app picker.
///
/// Each PC answers for itself: the Server names an app only by this name, and asks every PC
/// it reaches, so two machines can list a different set.
#[tauri::command]
fn list_user_apps(shell: tauri::State<'_, Arc<Shell>>) -> Vec<settings::UserAppInfo> {
    user_app_infos(&shell)
}

fn user_app_infos(shell: &Shell) -> Vec<settings::UserAppInfo> {
    shell.settings.list_user_apps().iter().map(settings::UserAppInfo::of).collect()
}

/// What the page is told when it names a program the person did not pick in this window.
const USER_APP_NOT_PICKED: &str = "Choose the program with Add App or Change Program.";

/// Names a program on this machine, from `pick_user_app_program`'s own file dialog, and is
/// also Change Program: a name already used on this machine is replaced rather than
/// duplicated, because the name, not the program, is what a Default Apps rule addresses.
///
/// It refuses any program that dialog did not return in this process, so a script on a page
/// can name an app but never choose what it runs.
#[tauri::command]
fn add_user_app(
    app: tauri::AppHandle,
    shell: tauri::State<'_, Arc<Shell>>,
    picked: tauri::State<'_, commands::PickedPrograms>,
    name: String,
    program: String,
) -> Result<(), String> {
    let program = PathBuf::from(program);
    if !picked.was_picked(&program) {
        return Err(USER_APP_NOT_PICKED.into());
    }
    shell.settings.add_user_app(name, program.clone())?;
    picked.forget(&program);
    tell_every_window_the_user_apps(&app, &shell);

    Ok(())
}

/// Removes a named app from this machine.
#[tauri::command]
fn remove_user_app(app: tauri::AppHandle, shell: tauri::State<'_, Arc<Shell>>, name: String) -> Result<(), String> {
    shell.settings.remove_user_app(&name)?;
    tell_every_window_the_user_apps(&app, &shell);

    Ok(())
}

/// The Settings page lives in one window and a media table may be open in another, whose
/// Open menu lists these apps, so a change reaches every window, each addressed by label.
fn tell_every_window_the_user_apps(app: &tauri::AppHandle, shell: &Shell) {
    let apps = user_app_infos(shell);
    for (label, window) in app.webview_windows() {
        let _ = window.emit_to(&label, "user-apps-changed", &apps);
    }
}

/// Runs a user-named app on one file, with no shell.
///
/// The page already falls back to the rule's browser choice whenever `list_user_apps` does
/// not carry the name a rule chose, so a name this call cannot find is a defect upstream
/// rather than the ordinary case of a PC with no app of that name.
#[tauri::command]
async fn launch_user_app(shell: tauri::State<'_, Arc<Shell>>, name: String, path: String) -> Result<(), String> {
    let target = commands::validated(&path)?;
    let program = shell
        .settings
        .program_for_user_app(&name)
        .ok_or_else(|| format!("No app named \"{name}\" is on this computer."))?;
    if !settings::is_program(&program) {
        return Err(format!(
            "{name}'s program is no longer on this computer: {}. Choose it again on {}.",
            program.display(),
            text::settings_path(&["Desktop", "Your Apps"])
        ));
    }

    // The file is data for the app the person picked, so a picked interpreter never gets a script.
    tauri::async_runtime::spawn_blocking(move || {
        program_files::refuse_unopenable(&target)?;
        commands::launch_program(&program, &target)
    })
    .await
    .map_err(|error| error.to_string())?
}

/// Start the Server from the not-running overlay.
///
/// It is the launch's own start, `start_the_server`, with this window's page listening in
/// place of the splash, so the progress and the reason for a failure read the same. The page
/// reloads once the Server answers, because it polls while its overlay is up.
///
/// A developer's `--port=N` window starts nothing, and says how to start its server instead. On
/// Linux the splash's Start Server comes here too, and the start goes through polkit in
/// `start_the_service`.
#[tauri::command]
fn start_server(window: WebviewWindow, shell: tauri::State<'_, Arc<Shell>>) {
    let shell = shell.inner().clone();
    shell.mark_start_clicked(window.label(), true);

    std::thread::spawn(move || {
        if !shell.settings.manages_this_machine() {
            let said = endpoint::not_set_up(true, shell.endpoint.port(), None);
            let _ = window.emit_to(window.label(), "shell://failed", said);

            return;
        }

        #[cfg(target_os = "linux")]
        {
            shell.mark_service_starting(window.label(), true);
            let answered = start_the_service(&window, &shell.endpoint);
            shell.mark_service_starting(window.label(), false);
            if answered {
                say_the_server_is_back(&window, &shell);
            }
        }

        #[cfg(windows)]
        if let Ok(shape) = start_the_server(&window, &shell.endpoint) {
            say_the_server_is_back(&window, &shell);
            tray::ensure_running(shape, false);
        }

        #[cfg(target_os = "macos")]
        if start_the_server(&window, &shell.endpoint).is_ok() {
            say_the_server_is_back(&window, &shell);
        }
    });
}

/// Enter this install's claim code from the claim page's own button, on Linux alone.
///
/// The command takes nothing from the page. The window decides whether the page in view may ask,
/// and the page hears only how it went. See `claim.rs`.
#[tauri::command]
async fn enter_claim_code(
    window: WebviewWindow,
    shell: tauri::State<'_, Arc<Shell>>,
) -> Result<(), claim::NotEntered> {
    let shell = shell.inner().clone();

    // It waits for a person, and the IPC threads must not.
    tauri::async_runtime::spawn_blocking(move || claim::enter(&window, &shell))
        .await
        .map_err(|error| claim::NotEntered::saying(error.to_string()))?
}

/// Tell one window that the Server is back, and bring it along when the Server came back on
/// another port, where a reload of the page in view would ask the port it left.
///
/// The watcher tells every window, but only of a Server it saw go, and a page can open its overlay
/// over one that was back already. A splash is on no port and is left to its own start.
fn say_the_server_is_back(window: &WebviewWindow, shell: &Shell) {
    let moved = window
        .url()
        .ok()
        .filter(|url| shell.is_a_left_origin(url))
        .and_then(|url| on_port(&url, shell.endpoint.port()));
    match moved {
        Some(url) => {
            shell.allow_the_servers_port(window.app_handle());
            let _ = window.navigate(url);
        }
        None => {
            let _ = window.emit_to(window.label(), SERVER_BACK_EVENT, ());
        }
    }
}

/// Start the Linux service through polkit and wait for it to answer, telling `window` how it
/// goes, in the words the Windows start uses.
///
/// The splash and the not-running overlay both listen. The splash's own wait navigates once the
/// Server answers, and the overlay reloads on the watcher's word. A closed password dialog puts
/// the not-running text back, with the button. True means the Server answered.
#[cfg(target_os = "linux")]
fn start_the_service(window: &WebviewWindow, endpoint: &Endpoint) -> bool {
    let say = |event: &str, text: &str, startable: bool| {
        let _ = window.emit_to(window.label(), event, text);
        let _ = window.emit_to(window.label(), CAN_START_EVENT, startable);
    };
    say("shell://starting", "Starting Tabularr Server...", false);

    // A unit that runs already is waiting or trying again. A start changes nothing about it, so
    // its reason is said and nobody is asked for a password.
    if let Some(issue) = endpoint.public_issue_after(std::time::UNIX_EPOCH).filter(|_| service::is_active()) {
        let (text, startable) = service_reason(&issue, true);
        say("shell://failed", &text, startable);

        return false;
    }

    let asked_for = std::time::SystemTime::now();
    match service::request(service::Verb::Start) {
        service::Outcome::Done => {}
        service::Outcome::Dismissed => {
            let (text, startable) = match endpoint.public_issue_after(std::time::UNIX_EPOCH) {
                Some(issue) => service_reason(&issue, service::is_active()),
                None => {
                    let (down, startable) = service_down();
                    (down.into(), startable)
                }
            };
            say("shell://failed", &text, startable);

            return false;
        }
        service::Outcome::Failed(said) => {
            say("shell://failed", &said, can_start_the_service());

            return false;
        }
    }

    let asked_at = std::time::Instant::now();
    let mut noted = false;
    while asked_at.elapsed() < START_TIMEOUT {
        if endpoint.is_answering(ANSWER_PROBE) {
            return true;
        }
        if let Some(issue) = endpoint.public_issue_after(asked_for) {
            let (text, startable) = service_reason(&issue, service::is_active());
            say("shell://failed", &text, startable);

            return false;
        }
        if !noted && asked_at.elapsed() >= SLOW_START_AFTER {
            noted = true;
            say("shell://starting", SLOW_START_NOTE, false);
        }
        std::thread::sleep(START_POLL);
    }

    say(
        "shell://failed",
        &format!(
            "Tabularr Server started but has not answered within {} seconds. This shows its log:\n\
             sudo journalctl -u tabularr -n 50 --no-pager",
            START_TIMEOUT.as_secs()
        ),
        can_start_the_service(),
    );

    false
}

/// Close this window from the not-running overlay.
///
/// There is no Server to ask, so the last window agrees the quit before it closes, and the
/// close neither asks the quit question nor says the Server is still running. It runs off the
/// IPC handler for the reason `shutdown_notice` does.
#[tauri::command]
fn close_this_window(window: tauri::Window, shell: tauri::State<'_, Arc<Shell>>) {
    let shell = shell.inner().clone();

    std::thread::spawn(move || {
        if is_last_window(&window) {
            shell.quit.agree();
        }
        let _ = window.close();
    });
}

/// How many notification keys are remembered before the set starts again, so a window open for
/// months does not keep every job id.
const NOTIFIED_CAP: usize = 500;

/// Raise the notification for a finished task, once, while no window has focus. It returns
/// whether it was raised.
///
/// Each page hears every finished task, so without the claim two windows raise two
/// notifications, and a window in the background raises one while another window is in front.
/// `key` is the job and its status. The Linux page calls it, and the Windows page keeps the
/// notification plugin's command, so on Windows it claims and shows nothing.
#[tauri::command(async)]
fn notify_task(app: tauri::AppHandle, shell: tauri::State<'_, Arc<Shell>>, key: String, title: String, body: String) -> bool {
    if !claim_notification(&app, &shell, key) {
        return false;
    }

    #[cfg(any(target_os = "linux", target_os = "macos"))]
    notice::desktop(&title, &body);
    #[cfg(windows)]
    let _ = (title, body);

    true
}

/// Yes once per key, and only while no window of this process has focus.
fn claim_notification(app: &tauri::AppHandle, shell: &Shell, key: String) -> bool {
    if app.webview_windows().values().any(|window| window.is_focused().unwrap_or(false)) {
        return false;
    }

    let Ok(mut notified) = shell.notified.lock() else {
        return true;
    };
    if notified.len() >= NOTIFIED_CAP {
        notified.clear();
    }

    notified.insert(key)
}

/// Send every window the settings as they are on disk now, after a write from another process
/// or from the tray's check item, and check that item to match.
///
/// It rereads rather than echoing, for the reason `set_shell_settings` does, and it is called
/// off the main thread because the reread spawns `schtasks` to fill in the shape.
fn tell_every_window_the_settings(app: &tauri::AppHandle) {
    let Some(shell) = app.try_state::<Arc<Shell>>() else {
        return;
    };
    let settings = with_the_tray(app, shell.settings.read());

    for (label, window) in app.webview_windows() {
        let _ = window.emit_to(&label, "shell-settings-changed", settings);
    }
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    tray::indicator::show_sign_in(app, settings.start_at_logon);
}

/// The page's answer to `title_bar::ask`: whether it draws a title bar of its own.
///
/// It sets the window's decorations from the stored setting and that answer, and returns the
/// setting so the page can mark itself. It is async so the frame change runs outside WebView2's
/// message handler, which is where a plain command runs. A page reports on every load, so an
/// unchanged frame is left alone rather than redrawn.
#[tauri::command(async)]
fn title_bar_for_page(
    window: tauri::WebviewWindow,
    shell: tauri::State<'_, Arc<Shell>>,
    drawn: bool,
) -> settings::TitleBar {
    let mode = title_bar::effective(shell.settings.stored().title_bar);
    let wanted = title_bar::decorated(mode, drawn);

    if window.is_decorated().ok() != Some(wanted) {
        let _ = window.set_decorations(wanted);
    }

    mode
}

/// The app's OWN Shut down button has just succeeded.
///
/// Without this the window sits over a server that has gone. In a browser tab that overlay is
/// right, because the app is down and the tab is what is left, and here the shutdown is the
/// program quitting, so the window goes with it. The page cannot be asked afterwards either,
/// because by the time the server has drained there is nothing to ask.
#[tauri::command]
fn shutdown_notice(window: tauri::Window, shell: tauri::State<'_, Arc<Shell>>) {
    let shell = shell.inner().clone();

    // It is not inline, because this is inside an IPC handler and tearing the window down
    // from inside one turns a clean quit into a crash on the way out.
    std::thread::spawn(move || {
        close_when_stopped(&window, &shell);
    });
}

#[cfg(test)]
mod tests {
    use super::*;

    /// A start screen that names the program holding the port names the one that holds it now.
    /// The supervisor writes its report again while it waits, and names a new holder when one
    /// takes the port, so the splash shows each new report and none it shows already.
    #[test]
    fn a_failed_start_shows_the_startup_issue_as_it_stands() {
        let first = "Another program is using port 7676 on this computer: powershell.exe (pid 12256).";
        let shown = StartFailure { reason: first.into(), startable: true, asked_at: std::time::UNIX_EPOCH };

        assert!(shown.as_it_stands(None).is_none(), "No report on file leaves the reason shown.");
        assert!(shown.as_it_stands(Some(first.into())).is_none(), "The same report is not told again.");

        let second = "Another program is using port 7676 on this computer: powershell.exe (pid 5304).";
        let now = shown.as_it_stands(Some(second.into())).expect("A new holder is named.");
        assert_eq!(now.reason, second);
        assert!(now.startable);
        assert_eq!(now.asked_at, shown.asked_at);
        assert!(now.as_it_stands(Some(second.into())).is_none());
    }

    fn later_launch(arguments: &[&str], opens_another_window: bool) -> LaterLaunch {
        let mut argv = vec![String::from(r"C:\Program Files\Tabularr\TabularrShell.exe")];
        argv.extend(arguments.iter().map(|argument| argument.to_string()));

        what_a_later_launch_asks(&argv, opens_another_window)
    }

    /// On Windows every launch opens another window, from the Start menu, the desktop icon, the
    /// taskbar's New Window, or Shift+click on the taskbar button, as Chrome, Edge, and File
    /// Explorer do. Only the tray's Open, which passes `--focus`, brings the open window forward.
    #[test]
    fn a_plain_later_launch_opens_another_window_on_windows() {
        assert!(A_LAUNCH_OPENS_ANOTHER_WINDOW == cfg!(windows));
        assert_eq!(later_launch(&[], true), LaterLaunch::AnotherWindow);
        assert_eq!(later_launch(&["--port=8080"], true), LaterLaunch::AnotherWindow);
        assert_eq!(later_launch(&["--focus"], true), LaterLaunch::ShowTheApp);
    }

    /// Setup opens Tabularr again once an update is in place. A person who opened it a moment before
    /// keeps that one window rather than getting a second.
    #[test]
    fn the_launch_after_an_update_opens_no_second_window() {
        assert_eq!(later_launch(&["--after-update=window"], true), LaterLaunch::ShowTheApp);
    }

    /// On Linux and macOS a launch shows the app, as their docks and app menus do for a running
    /// program: the open window comes forward, and a window opens only when none is open.
    #[test]
    fn a_plain_later_launch_shows_the_app_on_linux_and_macos() {
        assert_eq!(later_launch(&[], false), LaterLaunch::ShowTheApp);
        assert_eq!(later_launch(&["--focus"], false), LaterLaunch::ShowTheApp);
        assert_eq!(later_launch(&["--port=8080"], false), LaterLaunch::ShowTheApp);
    }

    /// The flags that only tell the running process something open no window and front none.
    #[test]
    fn a_later_launch_that_tells_the_process_something_shows_nothing() {
        for opens_another_window in [true, false] {
            assert_eq!(later_launch(&["--tray"], opens_another_window), LaterLaunch::Nothing);
            assert_eq!(later_launch(&["--after-update=menu-bar"], opens_another_window), LaterLaunch::Nothing);
            assert_eq!(later_launch(&["--server-stopped"], opens_another_window), LaterLaunch::TellEveryWindow(SERVER_STOPPED_EVENT));
            assert_eq!(later_launch(&["--server-restarting"], opens_another_window), LaterLaunch::TellEveryWindow(SERVER_RESTARTING_EVENT));
            assert_eq!(later_launch(&["--start-at-sign-in=off"], opens_another_window), LaterLaunch::SettingsChanged);
        }
    }

    /// A Mac app replaced while it was closed may next start at sign-in with its menu bar icon
    /// alone. Only a window registered the new Server then, so the old one ran on under the new app.
    #[test]
    fn a_mac_start_with_the_tray_alone_runs_the_new_server_as_a_window_does() {
        let main = include_str!("main.rs");
        for start in ["fn start_in_the_tray(", "fn watch_for_the_app("] {
            let body = main.split(start).nth(1).expect("the start");
            let body = &body[..body.find("\n}\n").expect("its end")];
            assert!(body.contains("\n        let set_up = run_this_apps_server(&shell);\n"), "{start} leaves the old Server running");
        }
    }

    /// After an update a Server that does not come up is told in a window, whatever the app had on
    /// the screen, because otherwise nobody would learn of it.
    #[test]
    fn a_mac_update_whose_server_does_not_come_up_is_told_in_a_window() {
        let main = include_str!("main.rs");
        let body_of = |start: &str| {
            let body = main.split(start).nth(1).expect("the function");
            body[..body.find("\n}\n").expect("its end")].to_string()
        };

        let alone = body_of("fn set_up_the_new_server(");
        assert!(alone.contains("run_this_apps_server(shell).is_ok() && the_server_comes_up(shell)"));
        assert!(alone.contains("\"/usr/bin/open\"") && alone.contains("AFTER_UPDATE_IN_A_WINDOW"));
        let tray = body_of("fn start_in_the_tray(");
        assert!(tray.contains("set_up.is_ok() && the_server_comes_up(&after_shell)") && tray.contains("answer_a_second_launch(&handle, true"));
        let window = body_of("fn watch_for_the_app(");
        assert!(window.contains("say_the_earlier_server_runs_on(window.app_handle(), &shell, reason)"));
    }

    /// The menu bar's Stop Server question is an alert of Tabularr's own process, asked on the main
    /// thread with Tabularr in front, and Escape keeps the Server running. A question rfd shows
    /// without a parent window opens in macOS's UserNotificationCenter process, which macOS 27
    /// opened without the keyboard, so Return and Escape did nothing until it was clicked.
    #[test]
    fn the_mac_stop_question_is_an_alert_of_tabularrs_own_with_the_keyboard() {
        let main = include_str!("main.rs");
        let asked = main.split("#[cfg(target_os = \"macos\")]
fn agreed_to_stop").nth(1).expect("the macOS question");
        let asked = &asked[..asked.find("
}
").expect("its end")];
        assert!(!asked.contains("rfd::"), "the question is shown by another process");
        assert!(asked.contains("run_on_main_thread") && asked.contains("appkit::ask_to_stop"));

        let appkit = include_str!("appkit.rs");
        let alert = appkit.split("pub fn ask_to_stop").nth(1).expect("the alert");
        let alert = &alert[..alert.find("
}
").expect("its end")];
        assert!(alert.contains("app.activate();"), "Tabularr does not come to the front");
        assert!(alert.find("\"Keep Running\"") < alert.find("\"Stop Server\""), "Return presses Stop Server");
        assert!(alert.contains("ESCAPE_KEY") && alert.contains("stopModalWithCode(NSAlertFirstButtonReturn)"), "Escape does nothing");
    }

    /// No text in the window's sources has a run of spaces inside a sentence, which an alert or a
    /// page shows as a gap. A string literal broken over two lines without its backslash keeps the
    /// next line's indent, and the Mac's Stop Server question showed fourteen spaces that way.
    #[test]
    fn no_text_has_a_run_of_spaces_inside_a_sentence() {
        let sources = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("src");
        let mut found = Vec::new();
        for entry in std::fs::read_dir(&sources).expect("the sources") {
            let path = entry.expect("a source").path();
            if path.extension().is_none_or(|extension| extension != "rs") {
                continue;
            }
            let text = std::fs::read_to_string(&path).expect("a readable source");
            for (number, line) in text.lines().enumerate() {
                if !line.trim_start().starts_with("//") && line_has_a_run_of_spaces_in_a_literal(line) {
                    found.push(format!("{}:{}", path.file_name().unwrap().to_string_lossy(), number + 1));
                }
            }
        }

        assert!(found.is_empty(), "a run of spaces inside a sentence at {found:?}");
        assert!(!MAC_STOP_DETAIL.contains("  "), "the Stop Server question has a gap");
        let gap = " ".repeat(14);
        assert!(line_has_a_run_of_spaces_in_a_literal(&format!("say(\"If a task is{gap}running, it ends.\")")));
        assert!(!line_has_a_run_of_spaces_in_a_literal(&format!("let x = \"a\\n{gap}b\";{gap}let y = 1;")));
    }

    /// Whether a string literal on `line` has a letter or a mark that ends a word, two or more
    /// spaces, and then a letter, outside an indent that follows a `\n` escape.
    fn line_has_a_run_of_spaces_in_a_literal(line: &str) -> bool {
        let mut inside = false;
        let mut escaped = false;
        let mut literal = String::new();
        for character in line.chars() {
            if !inside {
                if character == '"' {
                    inside = true;
                    literal.clear();
                }
                continue;
            }
            if escaped {
                escaped = false;
                literal.push(if character == 'n' { '\n' } else { 'x' });
                continue;
            }
            match character {
                '\\' => escaped = true,
                '"' => {
                    inside = false;
                    let characters: Vec<char> = literal.chars().collect();
                    for (index, &first) in characters.iter().enumerate() {
                        let spaces = characters[index + 1..].iter().take_while(|&&next| next == ' ').count();
                        let after = characters.get(index + 1 + spaces);
                        if (first.is_alphabetic() || ".,;:!?)".contains(first))
                            && spaces >= 2
                            && after.is_some_and(|after| after.is_alphabetic() || *after == '(')
                        {
                            return true;
                        }
                    }
                }
                _ => literal.push(character),
            }
        }

        false
    }

    /// The Linux splash names the programs of the window's own account that hold the port, once
    /// each, and says how to give Tabularr another port, as the Server's own check does elsewhere,
    /// in short paragraphs the splash wraps, with each way out as a list item and the path and the
    /// command each on a line of its own, indented by four spaces.
    #[test]
    fn the_linux_splash_names_the_program_that_holds_the_port() {
        let config = std::path::Path::new("/var/lib/tabularr/config.json");
        let one = held_port_report(7676, &[program("python3 (pid 2829)"), program("python3 (pid 2829)")], config);
        assert_eq!(
            one,
            "Another program is using port 7676, so Tabularr cannot start:\n    python3 (pid 2829)\n\nTo start Tabularr, do one of these:\n- Close that program.\n- Give Tabularr another port. Set \"server.port\" to a free one, such as 7677, in this file, which you open as root, and then start Tabularr again:\n    /var/lib/tabularr/config.json\n\nFor example, this command opens the file as root:\n    sudoedit /var/lib/tabularr/config.json"
        );
        let two = held_port_report(7676, &[program("python3 (pid 1)"), program("node (pid 2)")], config);
        assert!(
            two.starts_with("Other programs are using port 7676, so Tabularr cannot start:\n    python3 (pid 1)\n    node (pid 2)\n\n") && two.contains("\n- Close those programs.\n"),
            "{two}"
        );
        let three = held_port_report(65535, &[program("a (pid 1)"), program("b (pid 2)"), program("c (pid 3)")], config);
        assert!(three.contains(":\n    a (pid 1)\n    b (pid 2)\n    c (pid 3)\n\n") && three.contains("such as 65534"), "{three}");
        let none = held_port_report(7676, &[], config);
        assert!(none.starts_with("Another program is using port 7676, so Tabularr cannot start.\n\n"), "{none}");
        for line in one.lines().chain(two.lines()) {
            assert!(line.is_empty() || line.starts_with("    ") || line.ends_with('.') || line.ends_with(':'), "a sentence broken by hand: {line}");
        }
    }

    /// A holder of the Linux report that is not a Tabularr runtime.
    fn program(named: &str) -> listener::PortHolder {
        listener::PortHolder { named: named.into(), tabularr: false }
    }

    /// A Tabularr runtime's FrankenPHP of the window's own account on the port is a copy of
    /// Tabularr's server program, which may serve a site of its own, so the splash calls it that
    /// rather than another copy of Tabularr. Its ways out are the ones the Server's own port check
    /// writes on Windows and macOS, taken from the same text in `PortConflictReport.php`, each once,
    /// in one list. A port that the copy shares with another program, and a program named
    /// frankenphp that is not a Tabularr runtime, keep the first line for any program.
    #[test]
    fn the_linux_splash_calls_only_a_tabularr_runtime_a_copy_of_the_server_program() {
        let config = std::path::Path::new("/var/lib/tabularr/config.json");
        let runtime = |named: &str| listener::PortHolder { named: named.into(), tabularr: true };
        let copy = held_port_report(7676, &[runtime("frankenphp (pid 3788)")], config);
        assert!(
            copy.starts_with("A copy of Tabularr's server program is using port 7676, so this one cannot start:\n    frankenphp (pid 3788)\n\nTo start this one, do one of these:\n- Open that copy instead of this one.\n- Stop that copy.\n- Give Tabularr another port."),
            "{copy}"
        );
        assert!(!copy.contains("Close"), "{copy}");
        let shared = held_port_report(7676, &[runtime("frankenphp (pid 1)"), program("python3 (pid 2)")], config);
        assert!(shared.starts_with("Other programs are using port 7676, so Tabularr cannot start:\n"), "{shared}");
        assert!(!shared.contains("Open that copy"), "{shared}");
        let named_alike = held_port_report(7676, &[program("frankenphp (pid 4120)")], config);
        assert!(
            named_alike.starts_with("Another program is using port 7676, so Tabularr cannot start:
    frankenphp (pid 4120)

To start Tabularr, do one of these:
- Close that program.
"),
            "{named_alike}"
        );

        let php = include_str!("../../src/Core/Diagnostics/PortConflictReport.php");
        for words in [OPEN_THAT_COPY, STOP_THAT_COPY] {
            assert!(php.contains(&format!("'{words}'")), "PortConflictReport.php no longer says {words}");
        }
    }

    /// The Mac splash names a program that holds the port without Tabularr's signature and the
    /// file it runs, says why the window does not open it, and lists the ways out, in the layout of
    /// the other start screen reports. A development build that knows no team says so instead.
    #[test]
    fn the_mac_splash_says_why_a_program_without_tabularrs_signature_is_not_opened() {
        let program = std::path::Path::new("/opt/homebrew/Cellar/tabularr/0.1.0.20490-beta/libexec/runtime/frankenphp/frankenphp");
        let config = std::path::Path::new("/Users/a/Library/Application Support/Tabularr/config.json");
        let refused = unsigned_holder_report(7676, "frankenphp (pid 89327)", program, config, true, false);
        assert_eq!(
            refused,
            "A program that Tabularr did not sign is using port 7676, so this window does not open it. It is frankenphp (pid 89327), and it runs this file:
    /opt/homebrew/Cellar/tabularr/0.1.0.20490-beta/libexec/runtime/frankenphp/frankenphp

This window opens only a Server that carries Tabularr's own signature, because any program of your account can answer on the port.

To start Tabularr, do one of these:
- Close that program.
- Give Tabularr another port. Set \"server.port\" to a free one, such as 7677, in this file, and then start Tabularr again:
    /Users/a/Library/Application Support/Tabularr/config.json"
        );
        let unsigned = unsigned_holder_report(7676, "frankenphp (pid 89327)", program, config, false, false);
        assert!(
            unsigned.starts_with("This copy of Tabularr carries no Developer ID signature, so it trusts no Server and opens none. The program using port 7676 is frankenphp (pid 89327), and it runs this file:
    /opt/"),
            "{unsigned}"
        );
        assert!(unsigned.ends_with("open this window with --port=7676."), "{unsigned}");
        for line in refused.lines().chain(unsigned.lines()) {
            assert!(line.is_empty() || line.starts_with("    ") || line.ends_with('.') || line.ends_with(':'), "a sentence broken by hand: {line}");
        }
    }

    /// A Server Homebrew installed before Tabularr signed its Homebrew tarball is refused as any
    /// unsigned program is, and the splash says to update it with Homebrew rather than to close it.
    /// A window with no Developer ID signature says what it says for every program.
    #[test]
    fn the_mac_splash_tells_an_older_homebrew_server_to_update_with_brew() {
        let program = std::path::Path::new("/Users/a/Library/Application Support/Tabularr/runtime/frankenphp/3641082649-164887825.noindex/Tabularr.app/Contents/MacOS/frankenphp");
        let config = std::path::Path::new("/Users/a/Library/Application Support/Tabularr/config.json");
        let refused = unsigned_holder_report(7676, "frankenphp (pid 9736)", program, config, true, true);
        assert_eq!(
            refused,
            "Tabularr Server on port 7676 was installed with Homebrew before Tabularr signed it, so this window does not open it. It is frankenphp (pid 9736), and it runs this file:
    /Users/a/Library/Application Support/Tabularr/runtime/frankenphp/3641082649-164887825.noindex/Tabularr.app/Contents/MacOS/frankenphp

To update it, run this command in Terminal, and then choose Start Server:
    brew upgrade tabularr"
        );
        for line in refused.lines() {
            assert!(line.is_empty() || line.starts_with("    ") || line.ends_with('.') || line.ends_with(':'), "a sentence broken by hand: {line}");
        }
        let unsigned = unsigned_holder_report(7676, "frankenphp (pid 9736)", program, config, false, true);
        assert!(unsigned.starts_with("This copy of Tabularr carries no Developer ID signature"), "{unsigned}");
    }

    /// A later launch is handed to the open process, which keeps its own port, so a launch that
    /// asked for another one is told which it got and how to have the one it asked for. On
    /// Windows that launch still opens a window, as every launch there does.
    #[test]
    fn a_later_launch_that_asked_for_another_port_is_told_which_one_the_window_keeps() {
        let argv = |list: &[&str]| -> Vec<String> { list.iter().map(|arg| arg.to_string()).collect() };
        let note = kept_port_note(&argv(&["TabularrShell.exe", "--port=9"]), 7676).expect("a note");
        assert!(
            note.starts_with("Tabularr is already open on port 7676, so this window shows that one rather than the server on port 9 that this launch asked for. To open the server on port 9, "),
            "{note}"
        );
        assert!(note.ends_with(" with --port=9."), "{note}");
        #[cfg(windows)]
        assert!(note.contains("close every Tabularr window, and then open Tabularr again with --port=9."), "{note}");
        for same in [&["TabularrShell.exe"][..], &["TabularrShell.exe", "--port=7676"], &["TabularrShell.exe", "--focus"], &["TabularrShell.exe", "--port"]] {
            assert_eq!(kept_port_note(&argv(same), 7676), None, "{same:?}");
        }
        assert_eq!(what_a_later_launch_asks(&argv(&["TabularrShell.exe", "--port=9"]), true), LaterLaunch::AnotherWindow);
    }

    /// The tray's Stop Server asks once at a time: a second choice while the question is open asks
    /// nothing, and the question can be asked again once it closes.
    #[test]
    fn a_second_stop_server_while_the_question_is_open_asks_nothing() {
        let first = StopQuestion::open().expect("the first question opens");
        assert!(StopQuestion::open().is_none(), "a second question opened beside the first");
        drop(first);
        assert!(StopQuestion::open().is_some(), "the question did not open again after it closed");
    }

    /// A sign-in page of another site opens in the browser, and nothing else does: no page of
    /// this app, which belongs in its window, and no scheme the OS opener would hand to another
    /// program.
    #[test]
    fn only_a_web_page_of_another_site_opens_in_the_browser() {
        let port = Some(7676);
        let url = browser_target("https://app.plex.tv/auth#?clientID=abc&code=xyz", port).expect("a sign-in page opens");
        assert_eq!(url.host_str(), Some("app.plex.tv"));
        assert!(browser_target("http://192.0.2.10:8096/web/", port).is_ok(), "a server on the LAN opens");

        for refused in [
            "http://127.0.0.1:7676/settings/connections",
            "ms-settings:privacy",
            "file:///C:/Windows/System32/calc.exe",
            "mailto:someone@example.com",
            "javascript:alert(1)",
            "not a web address",
        ] {
            assert!(browser_target(refused, port).is_err(), "{refused} must not open in the browser");
        }
    }

    /// A page of this computer never opens in the browser by the command, whatever its port or
    /// spelling, because a sign-in page is on another computer and a local service, such as a
    /// media manager on 8989, answers the browser with the person's own sessions there.
    #[test]
    fn no_address_of_this_computer_opens_in_the_browser() {
        let port = Some(7676);
        for refused in [
            "http://127.0.0.1:8989/system/status",
            "http://127.0.0.2:7676/",
            "http://localhost:7676/settings",
            "https://LOCALHOST./",
            "http://app.localhost/",
            "http://tauri.localhost:9000/",
            "http://[::1]:8096/web/",
            "http://[::ffff:127.0.0.1]:8989/",
            "http://0.0.0.0:7676/",
            "http://[::]:7676/",
            "http://2130706433:8989/",
            "http://0x7f.1/",
        ] {
            assert!(browser_target(refused, port).is_err(), "{refused} must not open in the browser");
        }
        assert!(browser_target("https://plex.tv/link", port).is_ok(), "a site on the internet still opens");
    }

    /// The predicate both link guards read. It decides two things: whether a navigation is
    /// allowed in this webview, and whether a `target="_blank"` becomes another app window or a
    /// trip to the user's browser. Being wrong either way is visible to the user and raises no
    /// error, as an app page opening in Firefox, or an external site opening in a chromeless
    /// window with no address bar and no way back.
    #[test]
    fn our_own_pages_are_recognized_and_nobody_else_is() {
        let port = Some(7676);
        let ours = [
            // The app, on the address and port this window's Server answers on.
            "http://127.0.0.1:7676/media",
            "http://127.0.0.1:7676/settings/desktop",
            // Open Full Page while a dialog is open under the help panel, at a heading.
            "http://127.0.0.1:7676/help/guides/your-library/add-a-library#create-the-library",
        ];
        for url in ours.iter().chain(&BUNDLED) {
            assert!(
                is_this_machines_app(&url.parse().expect("a valid URL"), port),
                "{url} is one of ours",
            );
        }

        let theirs = [
            // The external links in the media detail panel, which is why on_new_window
            // exists.
            "https://www.imdb.com/title/tt0111161/",
            "https://thetvdb.com/series/breaking-bad",
            "https://musicbrainz.org/release/abc",
            // A Servarr or media server on the LAN is somebody else's web UI, not this app.
            "http://192.0.2.10:8989/series/foo",
            "http://media-server.example.com:32400/web",
            // Another local web service, such as a connection's local Web URL or anything a
            // script names, holds no shell command.
            "http://localhost:8989/",
            "http://127.0.0.1:8000/",
            "http://localhost/",
            // `localhost` may resolve to `::1`, which another account can hold beside a
            // Server on IPv4 alone, so the window keeps the address its port check judged.
            "http://localhost:7676/media",
            "http://[::1]:7676/",
            // A host that contains one of these names is not one of them.
            "http://localhost.evil.example/",
            "https://localhost:7676/",
            // A bundled host under another scheme is the OS opener's, not the bundle.
            "s66mark://tauri.localhost/",
            // The bundle's host with a port is a program on this machine's loopback, and
            // Tauri would grant it the bundled pages' commands.
            "http://tauri.localhost:8000/",
            "https://tauri.localhost/",
            "http://ipc.localhost:8000/",
            // No asset protocol is built, so this host reaches a program on port 80.
            "http://asset.localhost/icon.png",
        ];
        for url in theirs.iter().chain(&OTHER_PLATFORMS_BUNDLE) {
            assert!(
                !is_this_machines_app(&url.parse().expect("a valid URL"), port),
                "{url} belongs in the user's own browser",
            );
        }

        // A window with no shell state has no port, and keeps only the bundled pages.
        assert!(!is_this_machines_app(&"http://127.0.0.1:7676/".parse().expect("a valid URL"), None));
        assert!(is_this_machines_app(&BUNDLED[0].parse().expect("a valid URL"), None));
    }

    /// A reload or a redirect loads the Server's origin only while the Server holds its port,
    /// and the bundled pages and other sites never wait on that question.
    #[test]
    fn a_navigation_to_the_servers_origin_loads_only_while_the_server_holds_its_port() {
        let port = Some(7676);
        let app: tauri::Url = "http://127.0.0.1:7676/media".parse().expect("a valid URL");

        assert_eq!(navigation_for(&app, port, || true), Navigation::Load);
        assert_eq!(navigation_for(&app, port, || false), Navigation::Hold);
        assert_eq!(navigation_for(&app, None, || true), Navigation::Browser, "a window with no shell state has no Server origin");
        for url in BUNDLED {
            assert_eq!(navigation_for(&url.parse().expect("a valid URL"), port, || panic!("{url} asked")), Navigation::Load);
        }
        for url in ["https://www.imdb.com/title/tt0111161/", "http://localhost:7676/media", "http://127.0.0.1:8000/"] {
            assert_eq!(navigation_for(&url.parse().expect("a valid URL"), port, || panic!("{url} asked")), Navigation::Browser);
        }
    }

    /// A file a page built and offers as a download is a `blob:` address of the page's own
    /// origin, which WebKitGTK passes through the navigation guard before it becomes a download.
    /// The app's own blob loads, so the download goes on, and the Server's port is not asked,
    /// because a blob never reaches it. A blob of any other origin still goes nowhere near the
    /// window.
    #[test]
    fn a_file_the_apps_page_built_is_downloaded_rather_than_sent_to_the_browser() {
        let port = Some(7676);
        for url in ["blob:http://127.0.0.1:7676/5f0c6d6e-1b2a-4c3d-9e8f-0a1b2c3d4e5f", "blob:http://127.0.0.1:7676/x"] {
            assert_eq!(navigation_for(&url.parse().expect("a valid URL"), port, || panic!("{url} asked")), Navigation::Load, "{url}");
        }
        for url in [
            "blob:http://127.0.0.1:8000/5f0c6d6e",
            "blob:http://localhost:7676/5f0c6d6e",
            "blob:https://www.imdb.com/5f0c6d6e",
            "blob:null/5f0c6d6e",
        ] {
            assert_eq!(navigation_for(&url.parse().expect("a valid URL"), port, || panic!("{url} asked")), Navigation::Browser, "{url}");
        }
        assert_eq!(
            navigation_for(&"blob:http://127.0.0.1:7676/x".parse().expect("a valid URL"), None, || true),
            Navigation::Browser,
            "a window with no shell state has no Server origin",
        );
    }

    /// A restart ends on another launch or on an answer after the Server was gone, never on
    /// the old launch still answering, and never on one stray failed probe.
    #[test]
    fn a_restart_ends_only_on_the_server_answering_again() {
        let early = Duration::from_secs(5);

        let mut wait = RestartWait::new("old".into());
        assert_eq!(wait.step(Some("old"), early), RestartStep::Wait, "the old launch is still draining");
        assert_eq!(wait.step(Some("new"), early), RestartStep::Back("new".into()));

        let mut wait = RestartWait::new("old".into());
        assert_eq!(wait.step(None, early), RestartStep::Wait);
        assert_eq!(wait.step(Some("old"), early), RestartStep::Wait, "one failed probe is not the Server gone");
        assert_eq!(wait.step(None, early), RestartStep::Wait);
        assert_eq!(wait.step(None, early), RestartStep::Wait);
        assert_eq!(wait.step(Some(""), early), RestartStep::Back(String::new()), "an unsupervised Server back after a gap");

        let mut wait = RestartWait::new(String::new());
        assert_eq!(wait.step(Some("any"), early), RestartStep::Wait, "an unknown baseline needs the gap");

        let mut wait = RestartWait::new("old".into());
        assert_eq!(wait.step(None, RESTART_WAIT), RestartStep::GaveUp);
        let mut wait = RestartWait::new("old".into());
        assert_eq!(wait.step(Some("old"), RESTART_WAIT), RestartStep::Back("old".into()));
    }

    #[test]
    fn the_restart_baseline_is_the_launch_the_page_named() {
        assert_eq!(restart_baseline(r#"{"from":"main","launch":"abc"}"#), "abc");
        assert_eq!(restart_baseline(r#"{"from":"main"}"#), "");
        assert_eq!(restart_baseline("null"), "");
        assert_eq!(restart_baseline("not json"), "");
    }

    /// Tauri's own bundled pages, at the address Tauri serves them from on this platform.
    /// Matching the `tauri:` scheme alone ejected the shell's own splash into the user's
    /// browser at every launch on Windows.
    #[cfg(windows)]
    const BUNDLED: [&str; 2] = ["http://tauri.localhost/index.html", "http://tauri.localhost:80/index.html"];
    #[cfg(not(windows))]
    const BUNDLED: [&str; 1] = ["tauri://localhost/index.html"];

    /// The bundle's address on the other platforms, which nothing serves on this one.
    #[cfg(windows)]
    const OTHER_PLATFORMS_BUNDLE: [&str; 1] = ["tauri://localhost/index.html"];
    #[cfg(not(windows))]
    const OTHER_PLATFORMS_BUNDLE: [&str; 1] = ["http://tauri.localhost/index.html"];

    /// The capability Tauri reads for the Server's origin, as `add_capability` receives it.
    fn capability_for(port: u16) -> tauri::utils::acl::capability::Capability {
        use tauri::ipc::RuntimeCapability;

        match this_machines_app_capability(port).expect("the capability builds").build() {
            tauri::utils::acl::capability::CapabilityFile::Capability(capability) => capability,
            _ => panic!("one capability is built"),
        }
    }

    /// A page follows the Server to its new port at the same address.
    #[test]
    fn an_address_keeps_its_page_on_the_servers_new_port() {
        let url: tauri::Url = "http://127.0.0.1:7676/media?folder=3#row".parse().expect("a valid URL");

        assert_eq!(on_port(&url, 9191).expect("a port").as_str(), "http://127.0.0.1:9191/media?folder=3#row");
    }

    /// Only the Server's own port gets the shell's commands, and it gets every one the file
    /// grants the bundled pages.
    #[test]
    fn the_commands_reach_the_servers_own_port_and_no_other() {
        let capability = capability_for(7676);
        let patterns: Vec<tauri::utils::url::UrlPattern> = capability
            .remote
            .expect("the Server's origin is remote")
            .urls
            .iter()
            .map(|url| url.parse().expect("a URL pattern"))
            .collect();
        let granted = |url: &str| {
            let url: tauri::Url = url.parse().expect("a valid URL");
            patterns.iter().any(|pattern| pattern.test(&url))
        };

        for url in ["http://127.0.0.1:7676/media", "http://127.0.0.1:7676/settings/desktop?x=1#y"] {
            assert!(granted(url), "{url} holds the commands");
        }
        for url in [
            "http://localhost:7676/media",
            "http://[::1]:7676/",
            "http://localhost:8000/",
            "http://127.0.0.1:8989/",
            "http://localhost/",
            "https://localhost:7676/",
            "http://192.0.2.10:7676/",
        ] {
            assert!(!granted(url), "{url} holds no command");
        }
        assert!(!capability.local, "the bundled pages keep the file's capability");

        let file: serde_json::Value = serde_json::from_str(CAPABILITY_FILE).expect("JSON");
        assert!(file.get("remote").is_none(), "the file names no remote origin");
        let listed = |key: &str| -> Vec<String> {
            file[key].as_array().expect("a list").iter().map(|v| v.as_str().expect("a name").to_owned()).collect()
        };
        assert_eq!(capability.windows, listed("windows"));
        let permissions: Vec<String> = capability
            .permissions
            .iter()
            .map(|entry| entry.identifier().get().to_owned())
            .collect();
        // A Linux Server has the claim page's command besides, and no other origin holds it.
        let mut expected = listed("permissions");
        assert!(!expected.contains(&CLAIM_PERMISSION.to_owned()), "the bundled pages have no claim page");
        if cfg!(target_os = "linux") {
            expected.push(CLAIM_PERMISSION.to_owned());
        }
        assert_eq!(permissions, expected);
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn a_replaced_binary_restarts_from_the_path_it_was_started_from() {
        assert_eq!(running_path("/opt/tabularr/desktop/tabularr-desktop (deleted)"), "/opt/tabularr/desktop/tabularr-desktop");
        assert_eq!(running_path("/opt/tabularr/desktop/tabularr-desktop"), "/opt/tabularr/desktop/tabularr-desktop");
    }

    #[cfg(any(target_os = "linux", target_os = "macos"))]
    #[test]
    fn the_restart_hands_sh_the_binary_and_the_tray_flag() {
        let out = std::process::Command::new("/bin/sh")
            .arg("-c")
            .arg(RESTART_SCRIPT.replace("sleep 1; ", ""))
            .arg("/bin/echo")
            .arg(args::TRAY_FLAG)
            .output()
            .unwrap();

        assert_eq!(String::from_utf8_lossy(&out.stdout), "--tray
");
    }
}
