//! The word every window adds to its webview's user agent, so the Server knows a page is for the
//! window.
//!
//! Tauri sends each call a page makes to the shell as a fetch to the shell's own address,
//! `http://ipc.localhost` on Windows and `ipc://localhost` on macOS and Linux, and the page's
//! Content Security Policy refused each one under `connect-src 'self'`. Tauri then fell back to
//! posting a message, so the window worked while its console logged every refusal. The Server adds
//! the shell's address to `connect-src` for a request from this computer whose user agent carries
//! [`TOKEN`], and every other client keeps the strict policy. `App\Web\Security\DesktopShellIpc` is
//! the Server's half, and docs/SECURITY.md "The Content Security Policy, enforced" says why.
//!
//! The word is added to the webview's own user agent rather than replacing it, so a page that reads
//! the system from the user agent, as the help pages do, still finds it. It is added before the
//! window leaves its bundled splash for the Server: on Windows and Linux to the webview's settings
//! once the window is built, and on macOS as the application name of the webview's configuration,
//! which WebKit appends to its own.

/// The word, which `DesktopShellIpc::USER_AGENT_TOKEN` in the Server reads.
pub const TOKEN: &str = "TabularrDesktop";

/// `agent` with [`TOKEN`] added once at its end.
#[cfg_attr(target_os = "macos", allow(dead_code))]
pub fn with_token(agent: &str) -> String {
    let agent = agent.trim_end();
    if agent.split_whitespace().any(|word| word == TOKEN) {
        agent.to_string()
    } else if agent.is_empty() {
        TOKEN.to_string()
    } else {
        format!("{agent} {TOKEN}")
    }
}

/// Add [`TOKEN`] to the window's webview. It runs on the main thread through `with_webview`, which
/// the window's first navigation to the Server comes after. A webview that does not answer keeps its
/// own user agent, and its page then logs the refusals the word avoids.
#[cfg(windows)]
pub fn install(window: &tauri::WebviewWindow) {
    use webview2_com::Microsoft::Web::WebView2::Win32::ICoreWebView2Settings2;
    use windows::core::{Interface, HSTRING, PWSTR};
    use windows::Win32::System::Com::CoTaskMemFree;

    let _ = window.with_webview(|webview| unsafe {
        let Ok(settings) = webview
            .controller()
            .CoreWebView2()
            .and_then(|core| core.Settings())
            .and_then(|settings| settings.cast::<ICoreWebView2Settings2>())
        else {
            return;
        };
        let mut agent = PWSTR::null();
        if settings.UserAgent(&mut agent).is_err() || agent.is_null() {
            return;
        }
        let current = agent.to_string().unwrap_or_default();
        CoTaskMemFree(Some(agent.0 as *const std::ffi::c_void));
        let _ = settings.SetUserAgent(&HSTRING::from(with_token(&current)));
    });
}

/// The Linux half of [`install`], through WebKitGTK's settings.
#[cfg(target_os = "linux")]
pub fn install(window: &tauri::WebviewWindow) {
    use webkit2gtk::{SettingsExt, WebViewExt};

    let _ = window.with_webview(|webview| {
        if let Some(settings) = WebViewExt::settings(&webview.inner()) {
            let current = settings.user_agent().map(|agent| agent.to_string()).unwrap_or_default();
            settings.set_user_agent(Some(&with_token(&current)));
        }
    });
}

/// On macOS the word goes in before the webview is made, see [`configuration`].
#[cfg(target_os = "macos")]
pub fn install(_window: &tauri::WebviewWindow) {}

/// The webview's configuration on macOS, whose application name WebKit appends to its own user
/// agent, or `None` off the main thread, where no configuration can be made and the window keeps
/// WebKit's own.
#[cfg(target_os = "macos")]
pub fn configuration() -> Option<objc2::rc::Retained<objc2_web_kit::WKWebViewConfiguration>> {
    let marker = objc2::MainThreadMarker::new()?;
    let configuration = unsafe { objc2_web_kit::WKWebViewConfiguration::new(marker) };
    unsafe { configuration.setApplicationNameForUserAgent(Some(&objc2_foundation::NSString::from_str(TOKEN))) };

    Some(configuration)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_word_is_added_once_at_the_end_of_the_webviews_own_agent() {
        let edge = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36 Edg/143.0.0.0";
        assert_eq!(with_token(edge), format!("{edge} TabularrDesktop"));
        assert_eq!(with_token(&with_token(edge)), format!("{edge} TabularrDesktop"));
        assert_eq!(with_token(""), "TabularrDesktop");
    }

    /// The Server reads the same word.
    #[test]
    fn the_server_reads_the_word_the_window_adds() {
        let php = include_str!("../../src/Web/Security/DesktopShellIpc.php");
        assert!(php.contains(&format!("public const string USER_AGENT_TOKEN = '{TOKEN}';")));
    }
}
