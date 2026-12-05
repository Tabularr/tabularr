//! Which title bar a window has, decided again for every page it shows.
//!
//! With `TitleBar::App` the system's title bar is hidden and the page's top bar takes its
//! place, with the window buttons at its right end. The page marks those buttons with
//! `data-window-controls`. A page that draws none, such as the sign-in page or a plain error
//! response, gets the system's title bar back, so a window is never left with no way to move
//! or close it. The page answers whether it draws one, because only the page knows, and the
//! shell decides, because only the shell reads the setting. docs/DESKTOP.md "The title bar".

use crate::settings::TitleBar;

/// The `localStorage` key that carries the last answer into the next page's first paint.
///
/// The layout's head script reads it before the body is parsed, which is earlier than any
/// answer from the shell can arrive. `LayoutTopbarFirstPaintTest` holds both sides to it.
pub const STORAGE_KEY: &str = "tabularr.title-bar";

/// Whether a window shows the system's title bar for a page.
pub fn decorated(mode: TitleBar, page_draws_one: bool) -> bool {
    !(effective(mode) == TitleBar::App && page_draws_one)
}

/// The title bar a window uses for a stored choice.
///
/// A Mac window always keeps the system's, whose buttons sit at the left where a Mac user looks
/// for them, so `App` applies on Windows and Linux alone. The page disables the choice there.
pub fn effective(mode: TitleBar) -> TitleBar {
    if cfg!(target_os = "macos") {
        TitleBar::System
    } else {
        mode
    }
}

/// Ask the page in view whether it draws a title bar, and apply the answer.
///
/// It runs when a page finishes loading and when the setting changes. `title_bar_for_page`
/// sets the window's decorations, and the page then marks `<html>` with `has-app-title-bar`
/// and stores the mode for the next page's first paint.
pub fn ask(window: &tauri::WebviewWindow) {
    let _ = window.eval(script());
}

/// Where a Mac window's bottom edge goes, in AppKit's coordinates that count up from the bottom of
/// the screen, so that its top edge stays where it was when its height changes.
///
/// `keep_content_below_title_bar` takes the full-size content flag off a window that is already
/// placed, and AppKit then grows the frame by the title bar from a bottom edge it keeps. The
/// window-state plugin has put the top edge where the window was last time by then, because tao
/// 0.37 places a Mac window at once, so a window that kept its bottom edge opened a title bar
/// higher at every start.
#[cfg(any(target_os = "macos", test))]
pub fn bottom_keeping_the_top(bottom: f64, height: f64, new_height: f64) -> f64 {
    bottom + height - new_height
}

fn script() -> String {
    format!(
        r#"(function () {{
  var core = window.__TAURI__ && window.__TAURI__.core;
  if (!core || typeof core.invoke !== 'function') {{ return; }}
  var drawn = document.querySelector('[data-window-controls]') !== null;
  core.invoke('title_bar_for_page', {{drawn: drawn}}).then(function (mode) {{
    try {{ window.localStorage.setItem('{STORAGE_KEY}', mode); }} catch (error) {{}}
    var root = document.documentElement;
    if (root) {{ root.classList.toggle('has-app-title-bar', mode === 'app' && drawn); }}
  }}).catch(function () {{}});
}})();"#
    )
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The system's title bar is hidden only when the user chose the app's and the page in
    /// view draws one. Every other case keeps a way to move and close the window.
    #[cfg(not(target_os = "macos"))]
    #[test]
    fn only_a_page_that_draws_its_own_title_bar_hides_the_systems() {
        assert!(!decorated(TitleBar::App, true));
        assert!(decorated(TitleBar::App, false));
        assert!(decorated(TitleBar::System, true));
        assert!(decorated(TitleBar::System, false));
    }

    /// A Mac window never hides the system's title bar, whatever was stored.
    #[cfg(target_os = "macos")]
    #[test]
    fn a_mac_window_always_keeps_the_systems_title_bar() {
        assert!(decorated(TitleBar::App, true));
        assert!(decorated(TitleBar::System, true));
        assert_eq!(effective(TitleBar::App), TitleBar::System);
    }

    /// A window that grows by a title bar of 32 points keeps its top edge, so its bottom edge
    /// moves 32 points down, which is a lower number in AppKit's coordinates.
    #[test]
    fn a_window_that_grows_keeps_its_top_edge() {
        assert_eq!(bottom_keeping_the_top(328.0, 620.0, 652.0), 296.0);
        assert_eq!(bottom_keeping_the_top(296.0, 652.0, 652.0), 296.0);
        assert_eq!(bottom_keeping_the_top(0.0, 652.0, 620.0), 32.0);
    }

    /// The script names the command the shell registers, the marker the layout renders and the
    /// key the head script reads. A rename on one side alone fails with no error.
    #[test]
    fn the_script_speaks_the_pages_vocabulary() {
        let script = script();

        for word in ["title_bar_for_page", "[data-window-controls]", "has-app-title-bar", STORAGE_KEY] {
            assert!(script.contains(word), "{word} is missing from the script");
        }
    }
}
