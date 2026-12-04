//! The New Window item of the menu that a right-click on Tabularr's taskbar button opens on
//! Windows, as the menus of Chrome, Edge, and File Explorer have one.
//!
//! Windows keeps that menu's own items, the app's jump list, under the app's AppUserModelID, and
//! shows them on every taskbar button that carries the id. So this process takes the id the
//! Start menu shortcut declares as its own before its first window opens, which also puts a
//! window opened from the desktop icon on the same taskbar button as one opened from the Start
//! menu, and then writes the list. Windows keeps the list after the process ends, so the item is
//! there on a pinned button too.
//!
//! The item starts this program with no argument, as the Start menu shortcut does, and on
//! Windows such a launch opens another window, as `what_a_later_launch_asks` in main.rs says. With
//! no window running it opens the first one.

use windows::core::{Error, Interface, Result, HSTRING};
use windows::Win32::Foundation::E_FAIL;
use windows::Win32::Storage::EnhancedStorage::PKEY_Title;
use windows::Win32::System::Com::StructuredStorage::{PropVariantClear, PROPVARIANT};
use windows::Win32::System::Com::{
    CoCreateInstance, CoInitializeEx, CoUninitialize, CLSCTX_INPROC_SERVER, COINIT_APARTMENTTHREADED,
};
use windows::Win32::System::Variant::VT_LPWSTR;
use windows::Win32::UI::Shell::Common::{IObjectArray, IObjectCollection};
use windows::Win32::UI::Shell::PropertiesSystem::IPropertyStore;
use windows::Win32::UI::Shell::{
    DestinationList, EnumerableObjectCollection, ICustomDestinationList, IShellLinkW,
    SetCurrentProcessExplicitAppUserModelID, SHStrDupW, ShellLink,
};

/// The item's name, as the browsers name theirs.
pub const NEW_WINDOW_TITLE: &str = "New Window";

/// The item's tooltip, which says what it does.
const NEW_WINDOW_TIP: &str = "Opens another Tabularr window.";

/// Give this process the app's AppUserModelID, which has to happen before its first window
/// opens, because a window's taskbar button takes the id the process has at that moment.
pub fn take_the_app_id(app_id: &str) {
    if let Err(error) = unsafe { SetCurrentProcessExplicitAppUserModelID(&HSTRING::from(app_id)) } {
        eprintln!("[shell] the taskbar id could not be set, so the taskbar menu may not show New Window: {error}");
    }
}

/// Write the taskbar menu's New Window item for `app_id`, on a thread of its own, because the
/// shell's COM calls take a moment and the first window should not wait for them, and because
/// the main thread has no COM apartment yet when the first window is about to open.
pub fn write_in_the_background(app_id: String) {
    std::thread::spawn(move || {
        // The thread's own apartment, which every successful CoInitializeEx owes a
        // CoUninitialize for, S_FALSE included.
        let com = unsafe { CoInitializeEx(None, COINIT_APARTMENTTHREADED) };
        if let Err(error) = write(&app_id) {
            eprintln!("[shell] the taskbar menu's New Window could not be written: {error}");
        }
        if com.is_ok() {
            unsafe { CoUninitialize() };
        }
    });
}

/// The list itself: one task, New Window, under Windows' own Tasks heading.
fn write(app_id: &str) -> Result<()> {
    let program = std::env::current_exe().map_err(|error| Error::new(E_FAIL, error.to_string()))?;

    unsafe {
        let list: ICustomDestinationList = CoCreateInstance(&DestinationList, None, CLSCTX_INPROC_SERVER)?;
        list.SetAppID(&HSTRING::from(app_id))?;
        let mut slots = 0u32;
        let _removed: IObjectArray = list.BeginList(&mut slots)?;

        let tasks: IObjectCollection = CoCreateInstance(&EnumerableObjectCollection, None, CLSCTX_INPROC_SERVER)?;
        tasks.AddObject(&new_window_link(&program)?)?;
        list.AddUserTasks(&tasks.cast::<IObjectArray>()?)?;

        list.CommitList()
    }
}

/// A shell link that starts this program with no argument, titled New Window. A jump list task
/// takes its name from the link's title property rather than from a file name.
fn new_window_link(program: &std::path::Path) -> Result<IShellLinkW> {
    let path = HSTRING::from(program.as_os_str());

    unsafe {
        let link: IShellLinkW = CoCreateInstance(&ShellLink, None, CLSCTX_INPROC_SERVER)?;
        link.SetPath(&path)?;
        link.SetArguments(&HSTRING::new())?;
        link.SetIconLocation(&path, 0)?;
        link.SetDescription(&HSTRING::from(NEW_WINDOW_TIP))?;

        // The title's string is COM's memory, from SHStrDupW, as InitPropVariantFromString makes
        // it, and PropVariantClear frees it after SetValue has taken its copy. A title in Rust's
        // own memory corrupted the process's heap within a second of every start on a Windows 11
        // guest, and this form never did.
        let mut value = PROPVARIANT::default();
        (*value.Anonymous.Anonymous).vt = VT_LPWSTR;
        (*value.Anonymous.Anonymous).Anonymous.pwszVal = SHStrDupW(&HSTRING::from(NEW_WINDOW_TITLE))?;
        let store: IPropertyStore = link.cast()?;
        let stored = store.SetValue(&PKEY_Title, &value);
        let _ = PropVariantClear(&mut value);
        stored?;
        store.Commit()?;

        Ok(link)
    }
}
