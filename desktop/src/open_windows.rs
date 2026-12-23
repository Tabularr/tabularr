//! The note of the windows this process has open on Windows, and the page each one shows.
//!
//! Setup ends the window before it replaces the program's files, and it opens Tabularr again once the
//! update is in place, with `--after-update=window`. The ended process cannot be asked anything by
//! then, so it writes the page of each window whenever one changes, and the new process opens the
//! same windows on the same pages, as a browser opens its tabs again. The path is noted without the
//! port, because the Server can come back on another one.
//!
//! The note goes when the last window closes, so one that is there was left by a process that was
//! ended, or belongs to the process that runs. A note that cannot be written or read costs the pages
//! alone, and the window then opens on the first page.

use serde::{Deserialize, Serialize};

/// The note's file name, in the folder that holds `.window-state.json`.
#[cfg(windows)]
const FILE: &str = ".open-windows.json";

/// The page a window shows until it says another one.
const FIRST_PAGE: &str = "/";

/// One open window: its label, which the window's saved size and place belong to, and its page.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct OpenWindow {
    pub label: String,
    pub page: String,
}

/// The windows of this process, the one used last at the end, because opening them again in this
/// order leaves that one in front.
#[derive(Debug, Default, PartialEq, Eq)]
struct Noted(Vec<OpenWindow>);

impl Noted {
    /// A window opened. One opened again after an update is here already, with its page.
    fn opened(&mut self, label: &str) {
        if !self.0.iter().any(|window| window.label == label) {
            self.0.push(OpenWindow { label: label.into(), page: FIRST_PAGE.into() });
        }
    }

    fn showed(&mut self, label: &str, page: &str) {
        if let Some(window) = self.0.iter_mut().find(|window| window.label == label) {
            window.page = page.into();
        }
    }

    fn used(&mut self, label: &str) {
        if let Some(at) = self.0.iter().position(|window| window.label == label) {
            let window = self.0.remove(at);
            self.0.push(window);
        }
    }

    fn closed(&mut self, label: &str) {
        self.0.retain(|window| window.label != label);
    }
}

/// The page part of `url`, or `None` when it is not a page of the Server on `port`, such as the
/// splash.
fn page_of(url: &tauri::Url, port: u16) -> Option<String> {
    if !crate::is_the_servers_origin(url, Some(port)) {
        return None;
    }
    let mut page = url.path().to_string();
    if let Some(query) = url.query() {
        page.push('?');
        page.push_str(query);
    }
    if let Some(fragment) = url.fragment() {
        page.push('#');
        page.push_str(fragment);
    }

    Some(page)
}

/// The address of a noted page on the Server at `base`, or `None` when the page does not lead there.
pub fn address(base: &tauri::Url, page: &str) -> Option<tauri::Url> {
    let url = base.join(page).ok()?;

    crate::is_the_servers_origin(&url, base.port_or_known_default()).then_some(url)
}

/// The windows a note names, each label once and only the labels this process gives its windows.
fn read(text: &str) -> Vec<OpenWindow> {
    let mut windows: Vec<OpenWindow> = Vec::new();
    for window in serde_json::from_str::<Vec<OpenWindow>>(text).unwrap_or_default() {
        if is_a_window_label(&window.label) && !windows.iter().any(|known| known.label == window.label) {
            windows.push(window);
        }
    }

    windows
}

fn is_a_window_label(label: &str) -> bool {
    label == crate::FIRST_WINDOW
        || label.strip_prefix("win-").is_some_and(|slot| slot.parse::<u32>().is_ok_and(|number| number >= 2 && number.to_string() == slot))
}

#[cfg(windows)]
pub use platform::{closed, left_open, opened, used, watch};

#[cfg(windows)]
mod platform {
    use std::path::PathBuf;
    use std::sync::{Arc, Mutex};

    use tauri::Manager;

    use super::{Noted, OpenWindow, FILE};
    use crate::Shell;

    static NOTED: Mutex<Noted> = Mutex::new(Noted(Vec::new()));

    /// What an ended process left open. This process's own windows start from it, so a Setup that
    /// ends this one while they still open finds every page noted.
    pub fn left_open(app: &tauri::AppHandle) -> Vec<OpenWindow> {
        let left = note_path(app)
            .and_then(|path| std::fs::read_to_string(path).ok())
            .map(|text| super::read(&text))
            .unwrap_or_default();
        change(app, |noted| noted.0 = left.clone());

        left
    }

    pub fn opened(app: &tauri::AppHandle, label: &str) {
        change(app, |noted| noted.opened(label));
    }

    pub fn used(app: &tauri::AppHandle, label: &str) {
        change(app, |noted| noted.used(label));
    }

    /// The process can end right after its last window closes, so the note is written before this
    /// returns.
    pub fn closed(app: &tauri::AppHandle, label: &str) {
        change(app, |noted| noted.closed(label));
    }

    /// Note each page `window` shows. WebView2 raises `SourceChanged` for a page it loads and for an
    /// address a page gives itself without a load, which is how the app's own navigation works.
    pub fn watch(window: &tauri::WebviewWindow) {
        use webview2_com::SourceChangedEventHandler;
        use windows::core::PWSTR;
        use windows::Win32::System::Com::CoTaskMemFree;

        let app = window.app_handle().clone();
        let label = window.label().to_string();
        let _ = window.with_webview(move |webview| unsafe {
            let Ok(core) = webview.controller().CoreWebView2() else {
                return;
            };
            let handler = SourceChangedEventHandler::create(Box::new(move |core, _| {
                let Some(core) = core else {
                    return Ok(());
                };
                let mut source = PWSTR::null();
                if core.Source(&mut source).is_err() || source.is_null() {
                    return Ok(());
                }
                let text = source.to_string().unwrap_or_default();
                CoTaskMemFree(Some(source.0 as *const std::ffi::c_void));
                showed(&app, &label, &text);

                Ok(())
            }));
            let mut token = 0;
            let _ = core.add_SourceChanged(&handler, &mut token);
        });
    }

    fn showed(app: &tauri::AppHandle, label: &str, source: &str) {
        let Some(shell) = app.try_state::<Arc<Shell>>() else {
            return;
        };
        let page = source.parse().ok().and_then(|url| super::page_of(&url, shell.endpoint.port()));
        if let Some(page) = page {
            change(app, |noted| noted.showed(label, &page));
        }
    }

    /// Change the list, and write the note when that changed it. The lock is held while the file is
    /// written, so the file on the disk is always the newest list.
    ///
    /// A developer's `--port=N` window is not this machine's app, so it notes nothing.
    fn change(app: &tauri::AppHandle, apply: impl FnOnce(&mut Noted)) {
        if !app.try_state::<Arc<Shell>>().is_some_and(|shell| shell.settings.manages_this_machine()) {
            return;
        }
        let Ok(mut noted) = NOTED.lock() else {
            return;
        };
        let before = noted.0.clone();
        apply(&mut noted);
        if noted.0 == before {
            return;
        }
        let Some(path) = note_path(app) else {
            return;
        };
        if noted.0.is_empty() {
            let _ = std::fs::remove_file(&path);

            return;
        }
        let partial = path.with_extension("new");
        let written = path
            .parent()
            .map_or(Ok(()), std::fs::create_dir_all)
            .and_then(|()| std::fs::write(&partial, serde_json::to_string(&noted.0).unwrap_or_default()))
            .and_then(|()| std::fs::rename(&partial, &path));
        if let Err(error) = written {
            eprintln!("[shell] the open pages were not noted: {error}");
        }
    }

    fn note_path(app: &tauri::AppHandle) -> Option<PathBuf> {
        app.path().app_config_dir().ok().map(|folder| folder.join(FILE))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn url(text: &str) -> tauri::Url {
        text.parse().expect("an address")
    }

    fn window(label: &str, page: &str) -> OpenWindow {
        OpenWindow { label: label.into(), page: page.into() }
    }

    #[test]
    fn a_page_is_noted_without_the_port_and_opens_on_the_servers_new_one() {
        let page = page_of(&url("http://127.0.0.1:7676/media/movies?view=folder&q=a%20b#row-7"), 7676).expect("a page");
        assert_eq!(page, "/media/movies?view=folder&q=a%20b#row-7");
        assert_eq!(
            address(&url("http://127.0.0.1:8080"), &page),
            Some(url("http://127.0.0.1:8080/media/movies?view=folder&q=a%20b#row-7")),
        );
    }

    #[test]
    fn the_splash_and_every_other_site_are_no_page_of_the_server() {
        for other in ["http://tauri.localhost/index.html", "about:blank", "http://127.0.0.1:8989/", "https://example.com/media"] {
            assert_eq!(page_of(&url(other), 7676), None, "{other}");
        }
    }

    /// The note is a file in the person's profile, so a page in it opens only where the Server is.
    #[test]
    fn a_noted_page_never_leads_away_from_the_server() {
        let base = url("http://127.0.0.1:7676");
        for away in ["//example.com/", "/\\example.com", "https://example.com/", "http://127.0.0.1:8989/", "javascript:alert(1)"] {
            assert_eq!(address(&base, away), None, "{away}");
        }
    }

    #[test]
    fn the_windows_are_noted_with_the_one_used_last_at_the_end() {
        let mut noted = Noted::default();
        noted.opened("main");
        noted.opened("win-2");
        noted.showed("main", "/settings/status");
        noted.showed("gone", "/media");
        noted.used("main");
        assert_eq!(noted.0, [window("win-2", "/"), window("main", "/settings/status")]);

        // A window opened again after an update keeps the page the note gave it.
        noted.opened("main");
        assert_eq!(noted.0[1], window("main", "/settings/status"));

        noted.closed("main");
        noted.closed("win-2");
        assert_eq!(noted, Noted::default());
    }

    #[test]
    fn a_note_is_read_back_and_anything_else_in_it_is_left_out() {
        let both = vec![window("win-3", "/tasks"), window("main", "/media")];
        assert_eq!(read(&serde_json::to_string(&both).unwrap()), both);
        assert_eq!(read("{not json"), []);
        assert_eq!(
            read(r#"[{"label":"main","page":"/a"},{"label":"main","page":"/b"},{"label":"win-1","page":"/"},{"label":"win-02","page":"/"},{"label":"other","page":"/"}]"#),
            [window("main", "/a")],
        );
    }
}
