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
