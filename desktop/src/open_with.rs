//! The Linux "Open with": the desktop portal's app picker, else GTK's app chooser dialog.
//!
//! `org.freedesktop.portal.OpenURI.OpenFile` takes the file as a descriptor, so the call goes
//! through GIO, which `gtk` re-exports. See docs/DESKTOP.md "Open, Open With and reveal".

use std::collections::HashMap;
use std::fs::File;
use std::os::fd::AsRawFd;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicU32, Ordering};
use std::sync::mpsc;

use gtk::prelude::*;
use gtk::{gio, glib};
use raw_window_handle::{HasWindowHandle, RawWindowHandle};

const PORTAL_NAME: &str = "org.freedesktop.portal.Desktop";
const PORTAL_OBJECT: &str = "/org/freedesktop/portal/desktop";
const REQUEST_ROOT: &str = "/org/freedesktop/portal/desktop/request";

/// The portal starts on its first use, and its reply says only that the request was accepted.
const CALL_TIMEOUT_MS: i32 = 25_000;

/// `Response`'s code for a person pressing Cancel, which is an answer rather than a failure.
const RESPONSE_CANCELED: u32 = 1;

static NEXT_TOKEN: AtomicU32 = AtomicU32::new(0);

/// The window as the portal spells a parent, so the picker opens over it. It is empty under
/// Wayland, where a parent needs a handle exported through the compositor.
pub fn parent_handle(window: &tauri::WebviewWindow) -> String {
    match window.window_handle().map(|handle| handle.as_raw()) {
        Ok(RawWindowHandle::Xlib(handle)) => format!("x11:{:x}", handle.window),
        _ => String::new(),
    }
}

/// Shows the desktop's own picker and waits for the person's answer.
///
/// An `Err` means no portal answered, and the caller falls back. A pool thread has no main
/// context of its own, and the `Response` signal is delivered on the one current at subscribe
/// time, so this runs its own.
pub fn ask_portal(parent: &str, file: &File) -> Result<(), String> {
    let context = glib::MainContext::new();

    context
        .with_thread_default(|| open_file_and_wait(&context, parent, file))
        .map_err(|error| error.to_string())?
}

fn open_file_and_wait(context: &glib::MainContext, parent: &str, file: &File) -> Result<(), String> {
    let bus = gio::bus_get_sync(gio::BusType::Session, gio::Cancellable::NONE)
        .map_err(|error| error.to_string())?;
    let sender = bus.unique_name().ok_or("the session bus gave no unique name")?;

    let token = format!(
        "tabularr{}_{}",
        std::process::id(),
        NEXT_TOKEN.fetch_add(1, Ordering::Relaxed)
    );
    let (answer, answered) = mpsc::channel();

    // It subscribes before the call, because the portal can answer before the reply arrives.
    let subscription = bus.signal_subscribe(
        Some(PORTAL_NAME),
        Some("org.freedesktop.portal.Request"),
        Some("Response"),
        Some(&request_path(&sender, &token)),
        None,
        gio::DBusSignalFlags::NONE,
        move |_, _, _, _, _, parameters| {
            let _ = answer.send(parameters.child_value(0).get::<u32>());
        },
    );

    let outcome = send_open_file(&bus, parent, file, &token).and_then(|()| loop {
        if let Ok(code) = answered.try_recv() {
            break response_outcome(code);
        }
        context.iteration(true);
    });
    bus.signal_unsubscribe(subscription);

    outcome
}

fn send_open_file(bus: &gio::DBusConnection, parent: &str, file: &File, token: &str) -> Result<(), String> {
    let descriptors = gio::UnixFDList::new();
    let handle = descriptors
        .append(file.as_raw_fd())
        .map_err(|error| error.to_string())?;

    let options = HashMap::from([
        ("ask", true.to_variant()),
        ("handle_token", token.to_variant()),
    ]);

    // A message rather than `call_with_unix_fd_list_sync`, whose gio 0.18 binding assumes the
    // reply carries descriptors. This reply carries none.
    let message = gio::DBusMessage::new_method_call(
        Some(PORTAL_NAME),
        PORTAL_OBJECT,
        Some("org.freedesktop.portal.OpenURI"),
        "OpenFile",
    );
    message.set_body(&(parent, glib::variant::Handle(handle), options).to_variant());
    message.set_unix_fd_list(Some(&descriptors));

    let (reply, _serial) = bus
        .send_message_with_reply_sync(
            &message,
            gio::DBusSendMessageFlags::NONE,
            CALL_TIMEOUT_MS,
            gio::Cancellable::NONE,
        )
        .map_err(|error| error.to_string())?;

    reply.to_gerror().map_err(|error| error.to_string())
}

/// The object path the portal gives a request with this token, which the specification fixes.
fn request_path(sender: &str, token: &str) -> String {
    let caller = sender.trim_start_matches(':').replace('.', "_");

    format!("{REQUEST_ROOT}/{caller}/{token}")
}

fn response_outcome(code: Option<u32>) -> Result<(), String> {
    match code {
        Some(0) | Some(RESPONSE_CANCELED) => Ok(()),
        Some(other) => Err(format!("its response code was {other}")),
        None => Err("its response had no code".into()),
    }
}

/// Shows GTK's app chooser dialog over the window and launches what the person picks.
///
/// The dialog runs on the main thread, as every GTK call must, and this thread waits for it.
pub fn ask_gtk(window: &tauri::WebviewWindow, path: &Path) -> Result<(), String> {
    let (answer, answered) = mpsc::channel();
    let parent = window.clone();
    let target = path.to_path_buf();

    window
        .run_on_main_thread(move || show_gtk_chooser(&parent, target, answer))
        .map_err(|error| error.to_string())?;

    answered
        .recv()
        .map_err(|_| String::from("The Open with dialog closed without an answer."))?
}

fn show_gtk_chooser(window: &tauri::WebviewWindow, target: PathBuf, answer: mpsc::Sender<Result<(), String>>) {
    let parent = window.gtk_window().ok();
    let file = gio::File::for_path(&target);
    let dialog = gtk::AppChooserDialog::new(
        parent.as_ref(),
        gtk::DialogFlags::MODAL | gtk::DialogFlags::DESTROY_WITH_PARENT,
        &file,
    );

    dialog.connect_response(move |dialog, response| {
        let picked = if response == gtk::ResponseType::Ok { dialog.app_info() } else { None };
        let launched = picked.map_or(Ok(()), |app| {
            app.launch(&[file.clone()], gio::AppLaunchContext::NONE)
                .map_err(|error| format!("Could not open {}: {error}", target.display()))
        });

        dialog.close();
        let _ = answer.send(launched);
    });

    dialog.show();
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_request_path_follows_the_portal_specification() {
        assert_eq!(
            request_path(":1.42", "tabularr9_0"),
            "/org/freedesktop/portal/desktop/request/1_42/tabularr9_0"
        );
    }

    #[test]
    fn a_person_canceling_is_not_a_reason_to_show_a_second_picker() {
        assert_eq!(response_outcome(Some(0)), Ok(()));
        assert_eq!(response_outcome(Some(1)), Ok(()));
        assert!(response_outcome(Some(2)).is_err());
        assert!(response_outcome(None).is_err());
    }
}
