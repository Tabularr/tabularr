/// The list of application commands the shell may invoke, and it is not documentation.
///
/// Tauri 2 refuses any `invoke` of an application command that has no permission behind it,
/// including from the app's own pages, with "Command <name> not allowed by ACL". The first
/// run of this shell against the real app reached the page, injected `window.__TAURI__`, and
/// then failed that way on `shell_info`.
///
/// Naming a command here autogenerates `allow-<command>` and `deny-<command>` permissions,
/// which `capabilities/default.json` then grants. A new #[tauri::command] therefore needs
/// three edits, and skipping either of the last two fails at runtime and only in the shell:
///
///   1. the function, with #[tauri::command]
///   2. `tauri::generate_handler![...]` in main.rs
///   3. this list, plus an `allow-` entry in capabilities/default.json
const COMMANDS: &[&str] = &[
    "shell_info",
    "open_path",
    "open_with",
    "reveal_in_file_manager",
    "pick_import_sources",
    "pick_directory",
    "copy_files_to_clipboard",
    "files_from_clipboard",
    "start_native_drag",
    "quit_verdict",
    "quit_busy_reply",
    "shutdown_notice",
    "selftest_report",
    "get_shell_settings",
    "set_shell_settings",
    "title_bar_for_page",
    "new_window",
    "open_in_browser",
    "start_server",
    "enter_claim_code",
    "close_this_window",
    "notify_task",
    "pick_user_app_program",
    "list_user_apps",
    "add_user_app",
    "remove_user_app",
    "launch_user_app",
];

fn main() {
    tauri_build::try_build(
        tauri_build::Attributes::new()
            .app_manifest(tauri_build::AppManifest::new().commands(COMMANDS)),
    )
    .expect("failed to run tauri-build");
}
