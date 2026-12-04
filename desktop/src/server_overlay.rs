//! The not-running overlay on a page that loads none of the app's scripts.
//!
//! The app's own pages draw the overlay themselves, in `app/desktop-server`. The claim page, the
//! sign-in page, and a plain error response load no module, because a visitor who has not signed
//! in is served none, so the shell brings the overlay to them. Without it a stopped Server leaves
//! such a page as it was, and its button does nothing.
//!
//! A page that marks window buttons with `data-window-controls` is the app's or the splash, which
//! both speak for themselves. It is the marker `title_bar.rs` reads.

/// The overlay, a function in parentheses that takes the Tauri handle, the window's label, and
/// whether the Server has gone already. `desktop-server-overlay.test.js` runs it.
const OVERLAY: &str = include_str!("server_overlay.js");

/// Put the overlay's listener into the page in view, and raise it at once when the Server has
/// gone. It runs when a page finishes loading, and does nothing on a page that draws its own.
pub fn install(window: &tauri::WebviewWindow, lost: bool) {
    let _ = window.eval(script(window.label(), lost));
}

fn script(label: &str, lost: bool) -> String {
    let label = serde_json::Value::from(label);

    format!("{}(window.__TAURI__, {label}, {lost});", OVERLAY.trim_end())
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The file is one function in parentheses, so the call around it is valid.
    #[test]
    fn the_script_calls_the_overlay_with_the_label_and_the_state() {
        let script = script("win-2", true);

        assert!(OVERLAY.contains("
(function (tauri, label, lost) {
"), "the call passes three arguments to it");
        assert!(script.ends_with("})(window.__TAURI__, \"win-2\", true);"), "{script}");
    }

    /// It listens for the shell's own events and calls the commands the shell registers.
    #[test]
    fn the_overlay_speaks_the_shells_vocabulary() {
        for word in [
            crate::SERVER_GONE_EVENT,
            crate::SERVER_BACK_EVENT,
            crate::SERVER_STOPPED_EVENT,
            crate::SERVER_RESTARTING_EVENT,
            "shell://starting",
            "shell://failed",
            "start_server",
            "close_this_window",
            "[data-window-controls]",
        ] {
            assert!(OVERLAY.contains(word), "{word} is missing from the overlay");
        }
    }
}
