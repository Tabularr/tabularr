//! The notification a close raises when it leaves the Server running.
//!
//! It is built from toast XML by hand, because its one button is a protocol activation and
//! neither `notify-rust` nor `tauri-winrt-notification` can write one. Their buttons are
//! foreground activations, which Windows delivers as an event to the process that raised the
//! toast. That process is this one, and it exits the moment its last window closes, so a
//! foreground button would do nothing. A COM activator would let Windows start the exe for a
//! foreground button, at the cost of a registered CLSID and a COM server in this binary.
//!
//! A protocol button needs neither. Windows opens [`crate::args::SILENCE_NOTICE_URI`], the
//! installer registers the scheme to this exe, and the fresh process turns the notification
//! off and exits. It works from Action Center hours later just as well. The toast itself still
//! needs the AppUserModelID the Start-menu shortcut declares, the same as any toast this app
//! raises.
//!
//! The toast text and XML compile on Windows and in tests only, because `show` is empty
//! elsewhere. The Linux and macOS windows' notifications are raised by `desktop`, at the end.

/// The notification's title, which is the fact.
#[cfg(any(windows, test))]
const TITLE: &str = "Tabularr is still running";

/// What closing did, and the way back.
#[cfg(any(windows, test))]
const BODY: &str = "The window is closed, and Tabularr keeps running in the background, so scans and \
                    tasks go on. Open it again from its icon in the notification area or from the \
                    Start menu.";

/// The button that turns the notification off, as Settings → Desktop can.
#[cfg(any(windows, test))]
const SILENCE_BUTTON: &str = "Don't Show Again";

/// The toast XML, with the button wired to the URI the installer registers.
#[cfg(any(windows, test))]
pub fn toast_xml() -> String {
    format!(
        "<toast>\
           <visual>\
             <binding template=\"ToastGeneric\">\
               <text>{title}</text>\
               <text>{body}</text>\
             </binding>\
           </visual>\
           <actions>\
             <action content=\"{button}\" activationType=\"protocol\" arguments=\"{uri}\"/>\
           </actions>\
         </toast>",
        title = escape(TITLE),
        body = escape(BODY),
        button = escape(SILENCE_BUTTON),
        uri = escape(crate::args::SILENCE_NOTICE_URI),
    )
}

/// Escape text for an XML text node or a double-quoted attribute.
#[cfg(any(windows, test))]
fn escape(text: &str) -> String {
    text.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
        .replace('\'', "&apos;")
}

/// Raise the notification under `app_id`, synchronously.
///
/// It returns before the toast is on screen but after Windows has it, so the process may exit
/// straight after. A failure is not worth a word, because there is no window left to say it in.
#[cfg(windows)]
pub fn show(app_id: &str) {
    let _ = platform::show(app_id, &toast_xml());
}

/// Off Windows a close never stops the Server, so nothing is left to announce. The Linux window
/// says it is still running too, in main.rs, and a Mac app stays in the Dock.
#[cfg(any(target_os = "linux", target_os = "macos"))]
pub fn show(_app_id: &str) {}

/// The name a Linux notification carries, which the desktop shows above it.
#[cfg(target_os = "linux")]
pub const APP_NAME: &str = "Tabularr";

/// The desktop entry and the icon the package installs, which share the AppStream id.
#[cfg(target_os = "linux")]
pub const DESKTOP_ENTRY: &str = "com.tabularr.tabularr";

/// Raise a Linux notification over `org.freedesktop.Notifications`, and wait for the desktop to
/// take it.
///
/// It goes through notify-rust rather than the notification plugin, which names the app after
/// the binary, `tabularr-desktop`, and sets no desktop entry, so KDE headed every notification
/// with the binary's name. The call blocks on the session bus, so it runs off the main thread.
/// A failure is not worth a word, because a notification about a notification helps nobody.
#[cfg(target_os = "linux")]
pub fn desktop(title: &str, body: &str) {
    let _ = linux_notification(title, body).show();
}

/// Raise a macOS notification through Notification Center, as `Tabularr.app`.
///
/// macOS asks the user once, and posts each one after they allow it. notify-rust takes the
/// NSUserNotification route, deprecated since macOS 11. A window outside a bundle has no
/// identity to post as, so it shows nothing.
#[cfg(target_os = "macos")]
pub fn desktop(title: &str, body: &str) {
    crate::appkit::post_notification(title, body);
}

#[cfg(target_os = "linux")]
pub fn linux_notification(title: &str, body: &str) -> notify_rust::Notification {
    let mut notification = notify_rust::Notification::new();
    notification
        .appname(APP_NAME)
        .summary(title)
        .body(body)
        .icon(DESKTOP_ENTRY)
        .hint(notify_rust::Hint::DesktopEntry(DESKTOP_ENTRY.into()));

    notification
}

#[cfg(windows)]
mod platform {
    use windows::core::HSTRING;
    use windows::Data::Xml::Dom::XmlDocument;
    use windows::UI::Notifications::{ToastNotification, ToastNotificationManager};

    pub fn show(app_id: &str, xml: &str) -> windows::core::Result<()> {
        let document = XmlDocument::new()?;
        document.LoadXml(&HSTRING::from(xml))?;
        let toast = ToastNotification::CreateToastNotification(&document)?;

        ToastNotificationManager::CreateToastNotifierWithId(&HSTRING::from(app_id))?.Show(&toast)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The button opens the one URI the parser accepts and the installer registers. A
    /// mismatch gives the user a message box, or nothing, where they asked for silence.
    #[test]
    fn the_button_opens_the_uri_the_parser_accepts() {
        let xml = toast_xml();

        assert!(xml.contains("activationType=\"protocol\""), "{xml}");
        assert!(xml.contains(&format!("arguments=\"{}\"", crate::args::SILENCE_NOTICE_URI)), "{xml}");
        assert!(crate::args::parse([crate::args::SILENCE_NOTICE_URI.to_string()]).unwrap().silence_notice);
    }

    /// A Linux notification names the app and its desktop entry, which is how KDE heads it
    /// with Tabularr rather than the binary's name.
    #[cfg(target_os = "linux")]
    #[test]
    fn a_linux_notification_names_the_app_and_its_desktop_entry() {
        let notification = linux_notification("Library Scan finished", "Scanned 4 files.");

        assert_eq!(notification.appname, "Tabularr");
        assert_eq!(notification.icon, "com.tabularr.tabularr");
        assert!(notification.hints.contains(&notify_rust::Hint::DesktopEntry("com.tabularr.tabularr".into())));
    }

    /// The apostrophe in the button's label is escaped, so the XML parses.
    #[test]
    fn the_label_is_escaped() {
        assert!(toast_xml().contains("content=\"Don&apos;t Show Again\""));
        assert_eq!(escape("a<b>&\"'"), "a&lt;b&gt;&amp;&quot;&apos;");
    }
}
