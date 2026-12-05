//! What the Linux window asks of GTK itself, past what Tauri offers.

use std::sync::mpsc;

use gtk::gdk_pixbuf::{Colorspace, Pixbuf};
use gtk::glib;
use gtk::prelude::*;
use tauri::{AppHandle, WebviewWindow};

/// Let the buttons of the system's title bar take the pointer.
///
/// On Wayland tao puts its header bar inside an event box that sits above its own child, so the
/// box takes every press meant for Minimize, Maximize, and Close. Below its child the box shows
/// the same bar. docs/DESKTOP.md "The title bar" has the measurement.
pub fn let_the_title_bar_take_presses(window: &WebviewWindow) {
    let Ok(window) = window.gtk_window() else {
        return;
    };
    if let Some(event_box) = window.titlebar().and_then(|bar| bar.downcast::<gtk::EventBox>().ok()) {
        event_box.set_above_child(false);
    }
}

/// Give every GTK window of this process the app's icon, the dialogs included, which carry the
/// X server's own otherwise.
pub fn set_default_icon(icon: &tauri::image::Image) {
    let (width, height) = (icon.width() as i32, icon.height() as i32);
    let pixels = glib::Bytes::from(icon.rgba());

    gtk::Window::set_default_icon(&Pixbuf::from_bytes(&pixels, Colorspace::Rgb, true, 8, width, height, width * 4));
}

/// Ask a question whose `agree` button does something the person may not want, and wait for the
/// answer. Cancel is the default button, so Enter, Escape, and closing the dialog all mean no.
///
/// It blocks, so it runs off the main thread.
pub fn ask(app: &AppHandle, question: &'static str, detail: &'static str, agree: &'static str) -> bool {
    let (answer, answered) = mpsc::channel();
    let shown = app.run_on_main_thread(move || {
        let dialog = gtk::MessageDialog::new(
            None::<&gtk::Window>,
            gtk::DialogFlags::empty(),
            gtk::MessageType::Warning,
            gtk::ButtonsType::None,
            question,
        );
        dialog.set_title(question);
        dialog.set_secondary_text(Some(detail));
        dialog.add_button(agree, gtk::ResponseType::Accept);
        dialog.add_button("Cancel", gtk::ResponseType::Cancel);
        dialog.set_default_response(gtk::ResponseType::Cancel);
        dialog.connect_response(move |dialog, response| {
            let _ = answer.send(response == gtk::ResponseType::Accept);
            // SAFETY: the dialog has no parent and nothing else holds it, and GTK keeps it for
            // the rest of this signal.
            unsafe { dialog.destroy() };
        });
        dialog.show_all();
        dialog.present();
    });

    shown.is_ok() && answered.recv().unwrap_or(false)
}

/// Bring `window` over the others for a later launch, with the activation token that launch
/// carried, and return whether GTK took the request.
///
/// A window manager that prevents focus stealing, as KWin does, raises a window only for a
/// request whose user time is no older than the active window's, and otherwise marks the window's
/// taskbar button. `set_focus` asks with the time of this process's own last input, so a launch
/// from the menu or a shell lost to the window in front. GTK reads the time out of an X11 startup
/// notification ID, after its `_TIME`, and hands a Wayland token to the compositor, so the window
/// is presented with the launch's own token. A launch that carried none, such as one typed in a
/// terminal, is presented with the X server's time now, because the person started it a moment
/// ago and nothing else asks this process to come forward.
pub fn raise_for_launch(window: &WebviewWindow, token: Option<&str>) -> bool {
    let Ok(window) = window.gtk_window() else {
        return false;
    };
    let Some(gdk_window) = window.window() else {
        return false;
    };
    if let Some(token) = token {
        window.set_startup_id(token);
    }
    let time = token.and_then(time_of_startup_id).or_else(|| x11_time_now(&gdk_window)).unwrap_or(GDK_CURRENT_TIME);
    window.present_with_time(time);

    true
}

/// The time an X11 startup notification ID carries after `_TIME`, or `None` when it carries none
/// or carries 0, which launchers write when they know no time.
pub fn time_of_startup_id(id: &str) -> Option<u32> {
    let after = &id[id.rfind("_TIME")? + "_TIME".len()..];
    let digits: String = after.chars().take_while(char::is_ascii_digit).collect();

    digits.parse::<u32>().ok().filter(|time| *time != 0)
}

/// The X server's time now, read through `window`, or `None` on Wayland.
///
/// GDK reads it by changing a property of the window and waiting for the notice of the change, so
/// the window is first made to receive those notices, without which the wait never ends.
fn x11_time_now(window: &gtk::gdk::Window) -> Option<u32> {
    let x11 = window.clone().downcast::<gdkx11::X11Window>().ok()?;
    window.set_events(window.events() | gtk::gdk::EventMask::PROPERTY_CHANGE_MASK);

    Some(gdkx11::functions::x11_get_server_time(&x11)).filter(|time| *time != 0)
}

/// GDK's `GDK_CURRENT_TIME`, the time that asks GTK to use its own idea of now, which gdk 0.18
/// exports only through its FFI crate.
const GDK_CURRENT_TIME: u32 = 0;

#[cfg(test)]
mod tests {
    use super::time_of_startup_id;

    #[test]
    fn the_time_of_a_startup_id_is_read_after_its_time_mark() {
        assert_eq!(time_of_startup_id("debian;1733400000;12;3456_TIME41529871"), Some(41_529_871));
        assert_eq!(time_of_startup_id("_TIME77"), Some(77));
        assert_eq!(time_of_startup_id("kioclient5-1234-host-1_TIME812345"), Some(812_345));
    }

    #[test]
    fn a_startup_id_without_a_time_carries_none() {
        assert_eq!(time_of_startup_id("debian;1733400000;12;3456"), None);
        assert_eq!(time_of_startup_id("launch_TIME0"), None);
        assert_eq!(time_of_startup_id("a-wayland-token-without-a-mark"), None);
        assert_eq!(time_of_startup_id("_TIME"), None);
    }
}
