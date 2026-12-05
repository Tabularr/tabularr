//! The macOS window's AppKit calls: Open With's app menu, files on the pasteboard, the drag
//! source, and the private mark on a drag between windows.
//!
//! The AppKit calls here run on the main thread, which AppKit requires, and the functions
//! that must take the `MainThreadMarker` that proves it. `post_notification` may be called
//! from any thread. The commands that need one hop there with
//! `run_on_main_thread` and wait on a channel, as the Linux arms do with GTK.
//!
//! Nothing here may panic. The drag source's methods are entered by AppKit across a C ABI frame
//! during the drag, where a panic aborts the process, the law `drag_out.rs` states. There is no
//! `unwrap`, no `expect` and no indexing outside tests.

use std::cell::{Cell, RefCell};
use std::path::{Path, PathBuf};

use objc2::rc::Retained;
use objc2::runtime::{AnyObject, NSObjectProtocol, ProtocolObject};
use objc2::{define_class, msg_send, sel, AllocAnyThread, DefinedClass, MainThreadMarker, MainThreadOnly};
use objc2_app_kit::{
    NSDragOperation, NSDraggingContext, NSDraggingItem, NSDraggingSession, NSDraggingSource,
    NSEvent, NSEventModifierFlags, NSEventType, NSImage, NSMenu, NSMenuItem, NSPasteboard, NSPasteboardItem,
    NSPasteboardNameDrag, NSPasteboardTypeFileURL, NSPasteboardWriting, NSView, NSWindow, NSWindowStyleMask,
    NSWorkspace,
};
use objc2_foundation::{NSArray, NSObject, NSPoint, NSProcessInfo, NSRect, NSSize, NSString, NSURL};

/// The private pasteboard type that marks a drag as rows from a Tabularr window. Finder ignores a
/// type it does not know. internal_drag.rs says why the shell carries it.
use crate::internal_drag::PASTEBOARD_TYPE as INTERNAL_TYPE;

/// The main thread's marker, or a sentence for the page when this is somehow not it.
fn main_thread() -> Result<MainThreadMarker, String> {
    MainThreadMarker::new().ok_or_else(|| String::from("AppKit was asked from a thread other than the main one."))
}

/// A path as a `file://` URL. Foundation encodes every byte a URL cannot carry.
fn file_url(path: &Path) -> Retained<NSURL> {
    NSURL::fileURLWithPath(&NSString::from_str(&path.to_string_lossy()))
}

/// One pasteboard item carrying a file, and the private mark when it has one.
fn file_item(path: &Path, mark: Option<&str>) -> Retained<NSPasteboardItem> {
    let item = NSPasteboardItem::new();
    let url = file_url(path);
    if let Some(text) = url.absoluteString() {
        // SAFETY: the type is AppKit's own constant, read on the main thread.
        let _ = item.setString_forType(&text, unsafe { NSPasteboardTypeFileURL });
    }
    if let Some(mark) = mark {
        let _ = item.setString_forType(&NSString::from_str(mark), &NSString::from_str(INTERNAL_TYPE));
    }

    item
}

// Open With.

/// What the person chose from Open With's menu.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum OpenWithChoice {
    /// An app's bundle, which `open -a` opens the file with.
    App(PathBuf),
    /// Other..., an app the person picks from the Applications folder.
    Other,
    /// Escape, or a click outside the menu.
    Nothing,
}

/// The tag Other... carries, which no app's index can be.
const OTHER_TAG: isize = -2;

define_class!(
    // SAFETY: NSObject has no subclassing requirements, and this class implements no Drop.
    #[unsafe(super(NSObject))]
    #[thread_kind = MainThreadOnly]
    #[name = "TabularrMenuChoice"]
    #[ivars = Cell<isize>]
    struct MenuChoice;

    impl MenuChoice {
        #[unsafe(method(picked:))]
        fn picked(&self, item: &NSMenuItem) {
            self.ivars().set(item.tag());
        }
    }

    unsafe impl NSObjectProtocol for MenuChoice {}
);

impl MenuChoice {
    fn new(mtm: MainThreadMarker) -> Retained<Self> {
        let this = Self::alloc(mtm).set_ivars(Cell::new(-1));
        // SAFETY: NSObject's init on a freshly allocated object.
        unsafe { msg_send![super(this), init] }
    }
}

/// The apps that open `path`, the default first, as `NSWorkspace` lists them for Finder.
fn apps_for(path: &Path) -> Vec<Retained<NSURL>> {
    let workspace = NSWorkspace::sharedWorkspace();
    let url = file_url(path);
    let default = workspace.URLForApplicationToOpenURL(&url);
    let mut apps: Vec<Retained<NSURL>> = default.iter().cloned().collect();
    for app in workspace.URLsForApplicationsToOpenURL(&url).iter() {
        if !apps.iter().any(|known| known.isEqual(Some(&app))) {
            apps.push(app);
        }
    }

    apps
}

/// An app's name as Finder shows it, its bundle name without `.app`.
fn app_name(app: &NSURL) -> String {
    app.path()
        .map(|path| path.to_string())
        .and_then(|path| Path::new(&path).file_stem().map(|stem| stem.to_string_lossy().into_owned()))
        .unwrap_or_else(|| String::from("App"))
}

/// The key code macOS gives Escape.
const ESCAPE_KEY: u16 = 53;

/// Ask whether to stop the Server, in an alert of Tabularr's own, and answer true for Stop Server.
///
/// Tabularr comes to the front first, which macOS allows because the person has just chosen Stop
/// Server from its menu bar icon, so the alert opens with the keyboard. Keep Running is the first
/// button, which Return presses, and Escape presses it too, through a monitor of the keys while the
/// alert is open, because an alert gives Escape only to a button named Cancel. It runs on the main
/// thread.
pub fn ask_to_stop(message: &str, detail: &str) -> bool {
    use block2::RcBlock;
    use objc2_app_kit::{NSAlert, NSAlertFirstButtonReturn, NSAlertSecondButtonReturn, NSAlertStyle, NSApplication, NSEventMask};

    let Ok(mtm) = main_thread() else { return false };
    let app = NSApplication::sharedApplication(mtm);
    app.activate();
    let alert = NSAlert::new(mtm);
    alert.setAlertStyle(NSAlertStyle::Warning);
    alert.setMessageText(&NSString::from_str(message));
    alert.setInformativeText(&NSString::from_str(detail));
    alert.addButtonWithTitle(&NSString::from_str("Keep Running"));
    alert.addButtonWithTitle(&NSString::from_str("Stop Server"));

    let escape = RcBlock::new(move |event: std::ptr::NonNull<NSEvent>| -> *mut NSEvent {
        // SAFETY: AppKit hands the monitor a valid event for as long as the call lasts.
        if unsafe { event.as_ref() }.keyCode() == ESCAPE_KEY {
            NSApplication::sharedApplication(mtm).stopModalWithCode(NSAlertFirstButtonReturn);
            return std::ptr::null_mut();
        }
        event.as_ptr()
    });
    // SAFETY: the monitor is removed below, before the block it holds is dropped.
    let monitor = unsafe { NSEvent::addLocalMonitorForEventsMatchingMask_handler(NSEventMask::KeyDown, &escape) };
    let response = alert.runModal();
    if let Some(monitor) = monitor {
        // SAFETY: the monitor is the one added above.
        unsafe { NSEvent::removeMonitor(&monitor) };
    }

    response == NSAlertSecondButtonReturn
}

/// Show Open With's menu at the pointer, as Finder's Open With submenu lists the apps, and wait
/// for the choice. The menu runs its own tracking loop, so this returns once it closes.
pub fn ask_open_with(path: &Path) -> Result<OpenWithChoice, String> {
    let mtm = main_thread()?;
    let apps = apps_for(path);
    let menu = NSMenu::new(mtm);
    menu.setAutoenablesItems(false);
    let choice = MenuChoice::new(mtm);
    let workspace = NSWorkspace::sharedWorkspace();

    let add = |title: &str, tag: isize, enabled: bool, icon: Option<Retained<NSImage>>| {
        // SAFETY: a fresh item with an action the target below implements.
        let item = unsafe {
            NSMenuItem::initWithTitle_action_keyEquivalent(
                NSMenuItem::alloc(mtm),
                &NSString::from_str(title),
                Some(sel!(picked:)),
                &NSString::from_str(""),
            )
        };
        // SAFETY: the target outlives the menu's tracking, which ends before this returns.
        unsafe { item.setTarget(Some(&choice)) };
        item.setTag(tag);
        item.setEnabled(enabled);
        if let Some(icon) = icon {
            icon.setSize(NSSize::new(16.0, 16.0));
            item.setImage(Some(&icon));
        }
        menu.addItem(&item);
    };

    if apps.is_empty() {
        add("No Apps Available", -1, false, None);
    }
    for (index, app) in apps.iter().enumerate() {
        let name = app_name(app);
        let title = if index == 0 { format!("{name} (default)") } else { name };
        let icon = app.path().map(|path| workspace.iconForFile(&path));
        add(&title, index as isize, true, icon);
    }
    menu.addItem(&NSMenuItem::separatorItem(mtm));
    add("Other...", OTHER_TAG, true, None);

    let _ = menu.popUpMenuPositioningItem_atLocation_inView(None, NSEvent::mouseLocation(), None);

    let picked = choice.ivars().get();
    if picked == OTHER_TAG {
        return Ok(OpenWithChoice::Other);
    }
    let app = usize::try_from(picked).ok().and_then(|index| apps.get(index)).and_then(|app| app.path());

    Ok(app.map_or(OpenWithChoice::Nothing, |path| OpenWithChoice::App(PathBuf::from(path.to_string()))))
}

// The file pasteboard.

/// Put files on the general pasteboard, as Finder's Copy does: one item per file.
pub fn write_files(paths: &[PathBuf]) -> Result<(), String> {
    let _ = main_thread()?;
    let pasteboard = NSPasteboard::generalPasteboard();
    let items: Vec<Retained<ProtocolObject<dyn NSPasteboardWriting>>> = paths
        .iter()
        .map(|path| ProtocolObject::from_retained(file_item(path, None)))
        .collect();

    pasteboard.clearContents();
    if pasteboard.writeObjects(&NSArray::from_retained_slice(&items)) {
        Ok(())
    } else {
        Err("macOS would not take the files onto the clipboard.".into())
    }
}

/// The local files on a pasteboard, in its order. Finder writes file reference URLs, which
/// resolve to paths here.
fn files_on(pasteboard: &NSPasteboard) -> Vec<String> {
    let Some(items) = pasteboard.pasteboardItems() else {
        return Vec::new();
    };

    items
        .iter()
        .filter_map(|item| {
            // SAFETY: AppKit's own constant.
            let text = item.stringForType(unsafe { NSPasteboardTypeFileURL })?;
            let url = NSURL::URLWithString(&text)?;
            let path = url.filePathURL()?.path()?;

            Some(path.to_string())
        })
        .collect()
}

/// The files on the general pasteboard. Finder has no cut, so nothing here says one.
pub fn read_files() -> Result<Vec<String>, String> {
    let _ = main_thread()?;

    Ok(files_on(&NSPasteboard::generalPasteboard()))
}

/// The private mark on the drag in progress, read from the drag pasteboard.
pub fn drag_mark() -> Option<String> {
    let _ = main_thread().ok()?;
    // SAFETY: AppKit's own constant.
    let pasteboard = NSPasteboard::pasteboardWithName(unsafe { NSPasteboardNameDrag });
    let kind = NSString::from_str(INTERNAL_TYPE);

    pasteboard
        .pasteboardItems()?
        .iter()
        .find_map(|item| item.stringForType(&kind))
        .and_then(|mark| crate::internal_drag::decoded(mark.to_string().as_bytes()))
}

// The drag source.

/// How a drag ended, as AppKit reports it to the source.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum DragEnd {
    Canceled,
    Copied,
    Moved,
}

/// What the drag source keeps: the operations it allows and who hears the end.
pub struct SourceState {
    allowed: NSDragOperation,
    ended: RefCell<Option<Box<dyn FnOnce(DragEnd)>>>,
}

define_class!(
    // SAFETY: NSObject has no subclassing requirements, and this class implements no Drop.
    #[unsafe(super(NSObject))]
    #[thread_kind = MainThreadOnly]
    #[name = "TabularrDragSource"]
    #[ivars = SourceState]
    struct DragSource;

    unsafe impl NSObjectProtocol for DragSource {}

    unsafe impl NSDraggingSource for DragSource {
        #[unsafe(method(draggingSession:sourceOperationMaskForDraggingContext:))]
        fn operation_mask(&self, _session: &NSDraggingSession, _context: NSDraggingContext) -> NSDragOperation {
            self.ivars().allowed
        }

        #[unsafe(method(draggingSession:endedAtPoint:operation:))]
        fn ended(&self, _session: &NSDraggingSession, _point: NSPoint, operation: NSDragOperation) {
            let end = drag_end(operation);
            let taken = self.ivars().ended.try_borrow_mut().ok().and_then(|mut slot| slot.take());
            if let Some(tell) = taken {
                tell(end);
            }
            DRAGGING.with(|held| {
                if let Ok(mut held) = held.try_borrow_mut() {
                    *held = None;
                }
            });
        }
    }
);

thread_local! {
    /// The source of the drag in progress. AppKit does not keep it alive on its own.
    static DRAGGING: RefCell<Option<Retained<DragSource>>> = const { RefCell::new(None) };
}

/// AppKit's verdict as the page's. A drop that moved the files is reported, because the library
/// then lists paths that are gone.
pub fn drag_end(operation: NSDragOperation) -> DragEnd {
    if operation.contains(NSDragOperation::Move) {
        DragEnd::Moved
    } else if operation.is_empty() {
        DragEnd::Canceled
    } else {
        DragEnd::Copied
    }
}

/// Whether the primary mouse button is down now. A drag started after it came up would wait for
/// a release that has already happened.
pub fn primary_button_is_held() -> bool {
    NSEvent::pressedMouseButtons() & 1 == 1
}

/// The badge under the pointer, from the page's straight RGBA pixels.
fn badge_image(width: u32, height: u32, rgba: &[u8]) -> Option<Retained<NSImage>> {
    let expected = (width as usize).checked_mul(height as usize)?.checked_mul(4)?;
    if expected == 0 || rgba.len() != expected {
        return None;
    }

    // A tiny uncompressed TIFF would need a writer, so the pixels go through a bitmap rep.
    let rep = objc2_app_kit::NSBitmapImageRep::alloc();
    // SAFETY: a null plane pointer asks AppKit to allocate the buffer, which is filled below.
    let rep = unsafe {
        objc2_app_kit::NSBitmapImageRep::initWithBitmapDataPlanes_pixelsWide_pixelsHigh_bitsPerSample_samplesPerPixel_hasAlpha_isPlanar_colorSpaceName_bytesPerRow_bitsPerPixel(
            rep,
            std::ptr::null_mut(),
            width as isize,
            height as isize,
            8,
            4,
            true,
            false,
            objc2_app_kit::NSDeviceRGBColorSpace,
            (width * 4) as isize,
            32,
        )
    }?;
    let data = rep.bitmapData();
    if data.is_null() {
        return None;
    }
    // SAFETY: AppKit allocated width by height by 4 bytes for a 32-bit RGBA rep.
    unsafe { std::ptr::copy_nonoverlapping(rgba.as_ptr(), data, expected) };

    let image = NSImage::initWithSize(NSImage::alloc(), NSSize::new(width as f64, height as f64));
    image.addRepresentation(&rep);

    Some(image)
}

/// Start a drag of `paths` from `window`, offering `allowed`, and tell `ended` how it ended.
///
/// The event AppKit wants is the one that started the gesture. The page's `dragstart` reaches
/// this process later, over IPC, so the drag is started from a dragged event made at the
/// pointer's place now.
pub fn start_drag(
    window: &NSWindow,
    paths: &[PathBuf],
    allowed: NSDragOperation,
    badge: Option<(u32, u32, &[u8])>,
    mark: Option<&str>,
    ended: Box<dyn FnOnce(DragEnd)>,
) -> Result<(), String> {
    let mtm = main_thread()?;
    let view: Retained<NSView> = window.contentView().ok_or("The window has no view to drag from.")?;

    let at_window = window.mouseLocationOutsideOfEventStream();
    let event = NSEvent::mouseEventWithType_location_modifierFlags_timestamp_windowNumber_context_eventNumber_clickCount_pressure(
        NSEventType::LeftMouseDragged,
        at_window,
        NSEventModifierFlags::empty(),
        NSProcessInfo::processInfo().systemUptime(),
        window.windowNumber(),
        None,
        0,
        1,
        1.0,
    )
    .ok_or("macOS could not describe the drag's starting point.")?;

    let at_view = view.convertPoint_fromView(at_window, None);
    let image = badge.and_then(|(width, height, rgba)| badge_image(width, height, rgba));
    let size = image.as_ref().map_or(NSSize::new(32.0, 32.0), |image| image.size());
    let frame = NSRect::new(NSPoint::new(at_view.x - size.width / 2.0, at_view.y - size.height / 2.0), size);

    let items: Vec<Retained<NSDraggingItem>> = paths
        .iter()
        .enumerate()
        .map(|(index, path)| {
            let writer = ProtocolObject::from_retained(file_item(path, if index == 0 { mark } else { None }));
            let item = NSDraggingItem::initWithPasteboardWriter(NSDraggingItem::alloc(), &writer);
            let contents: Option<&AnyObject> = if index == 0 { image.as_deref().map(|image| image.as_ref()) } else { None };
            // SAFETY: the contents are an NSImage or nothing, which the frame draws.
            unsafe { item.setDraggingFrame_contents(frame, contents) };
            item
        })
        .collect();

    let source = DragSource::alloc(mtm).set_ivars(SourceState { allowed, ended: RefCell::new(Some(ended)) });
    // SAFETY: NSObject's init on a freshly allocated object.
    let source: Retained<DragSource> = unsafe { msg_send![super(source), init] };

    let session = view.beginDraggingSessionWithItems_event_source(
        &NSArray::from_retained_slice(&items),
        &event,
        ProtocolObject::from_ref(&*source),
    );
    session.setAnimatesToStartingPositionsOnCancelOrFail(true);
    DRAGGING.with(|held| {
        if let Ok(mut held) = held.try_borrow_mut() {
            *held = Some(source);
        }
    });

    Ok(())
}

/// Take the full-size content flag off a window, so its webview starts below the title bar.
///
/// Tauri sets the flag on every titled window, and the bar then covers the webview's top, where
/// wry's drop points and the page disagree. macOS 27 shrinks the content view when the flag goes
/// and macOS 15.6.1 keeps the whole frame, so the view is also set to the content rectangle.
/// It runs on the main thread.
pub fn keep_content_below_title_bar(window: &tauri::WebviewWindow) {
    if let Ok(window) = ns_window(window) {
        let mask = window.styleMask();
        if mask.contains(NSWindowStyleMask::FullSizeContentView) {
            let placed = window.frame();
            window.setStyleMask(mask & !NSWindowStyleMask::FullSizeContentView);
            // AppKit keeps the bottom edge when the frame grows by the title bar, and the
            // window-state plugin placed the top edge. See title_bar::bottom_keeping_the_top.
            let grown = window.frame();
            if grown.size.height != placed.size.height {
                let bottom =
                    crate::title_bar::bottom_keeping_the_top(placed.origin.y, placed.size.height, grown.size.height);
                window.setFrame_display(NSRect::new(NSPoint::new(grown.origin.x, bottom), grown.size), true);
            }
        }
        if let Some(view) = window.contentView() {
            let content = window.contentRectForFrameRect(window.frame());
            let below = NSRect::new(NSPoint::new(0.0, 0.0), content.size);
            if view.frame() != below {
                view.setFrame(below);
            }
        }
    }
}

/// The window's own `NSWindow`, from Tauri's raw pointer.
pub fn ns_window(window: &tauri::WebviewWindow) -> Result<Retained<NSWindow>, String> {
    let raw = window.ns_window().map_err(|error| error.to_string())?;
    // SAFETY: Tauri hands out the window's live NSWindow pointer, retained here for the call.
    unsafe { Retained::retain(raw.cast::<NSWindow>()) }.ok_or_else(|| String::from("The window is gone."))
}

// Downloads.

/// WebKit's `WKNavigationResponsePolicyAllow` and `WKNavigationResponsePolicyDownload`.
const RESPONSE_ALLOW: isize = 1;
const RESPONSE_DOWNLOAD: isize = 2;

/// The selector WebKit asks a navigation delegate about each response with.
fn response_selector() -> objc2::runtime::Sel {
    sel!(webView:decidePolicyForNavigationResponse:decisionHandler:)
}

/// The type of that method's implementation. Every argument is a pointer, because a method added
/// at run time takes no borrowed argument.
type DecideResponse = unsafe extern "C-unwind" fn(
    *mut AnyObject,
    objc2::runtime::Sel,
    *mut AnyObject,
    *mut AnyObject,
    *mut block2::Block<dyn Fn(isize)>,
);

/// wry's navigation delegate class, the class made from it, and wry's own answer to a response.
struct AttachmentClass {
    wry: &'static objc2::runtime::AnyClass,
    ours: &'static objc2::runtime::AnyClass,
    wry_answer: objc2::runtime::Imp,
}

static ATTACHMENT_CLASS: std::sync::OnceLock<Option<AttachmentClass>> = std::sync::OnceLock::new();

/// Makes a response the Server sends as an attachment a download in the window `webview` is,
/// the `WKWebView` Tauri hands out, whatever its type.
///
/// wry decides each response in its navigation delegate, and downloads one only when WebKit
/// cannot show its type, so a task's Download CSV and Download File in Settings Transfer, a CSV
/// and a JSON file, opened in the window in place of the Save dialog. The delegate is given a
/// class made from wry's, which answers Download for an attachment and asks wry about every other
/// response, so wry's own download path, `navigationResponse:didBecomeDownload:`, takes it on
/// from there and download.rs stages it as it stages every download. A delegate of a class this
/// was not made for is left alone, so a wry that changes its delegate keeps wry's own behavior.
pub fn download_attachments(webview: *mut std::ffi::c_void) {
    // SAFETY: Tauri hands out the window's live WKWebView, on the main thread.
    let Some(webview) = (unsafe { webview.cast::<AnyObject>().as_ref() }) else { return };
    // SAFETY: every WKWebView answers navigationDelegate, which may be nil.
    let delegate: Option<Retained<AnyObject>> = unsafe { msg_send![webview, navigationDelegate] };
    let Some(delegate) = delegate else { return };
    let class = ATTACHMENT_CLASS.get_or_init(|| attachment_class(delegate.class()));
    let Some(class) = class else { return };
    if std::ptr::eq(delegate.class(), class.wry) {
        // SAFETY: the class made from wry's adds a method and no instance variable, so the
        // delegate's memory is the same under either class.
        unsafe { AnyObject::set_class(&delegate, class.ours) };
    }
}

/// The class made from wry's delegate class `wry`, or None when `wry` has no answer to replace.
fn attachment_class(wry: &'static objc2::runtime::AnyClass) -> Option<AttachmentClass> {
    let wry_answer = wry.instance_method(response_selector())?.implementation();
    let mut builder = objc2::runtime::ClassBuilder::new(c"TabularrAttachmentDownloadDelegate", wry)?;
    // SAFETY: the signature is the one WebKit calls the selector with, and wry's own.
    unsafe { builder.add_method(response_selector(), decide_response as DecideResponse) };

    Some(AttachmentClass { wry, ours: builder.register(), wry_answer })
}

/// The delegate's answer to a response: Download for an attachment, else wry's own answer.
unsafe extern "C-unwind" fn decide_response(
    this: *mut AnyObject,
    selector: objc2::runtime::Sel,
    webview: *mut AnyObject,
    navigation: *mut AnyObject,
    handler: *mut block2::Block<dyn Fn(isize)>,
) {
    // SAFETY: WebKit passes a live decision handler, which must be called once.
    let Some(answer_with) = (unsafe { handler.as_ref() }) else { return };
    // SAFETY: WebKit passes the live WKNavigationResponse being decided.
    if unsafe { navigation.as_ref() }.is_some_and(response_is_attachment) {
        answer_with.call((RESPONSE_DOWNLOAD,));
        return;
    }
    match ATTACHMENT_CLASS.get().and_then(Option::as_ref) {
        Some(class) => {
            // SAFETY: wry_answer is wry's implementation of this same selector.
            let answer: DecideResponse = unsafe { std::mem::transmute(class.wry_answer) };
            unsafe { answer(this, selector, webview, navigation, handler) };
        }
        None => answer_with.call((RESPONSE_ALLOW,)),
    }
}

/// Whether a `WKNavigationResponse` carries an HTTP response whose Content-Disposition is attachment.
fn response_is_attachment(navigation: &AnyObject) -> bool {
    let Some(http) = objc2::runtime::AnyClass::get(c"NSHTTPURLResponse") else { return false };
    // SAFETY: WKNavigationResponse answers response, an NSURLResponse.
    let response: Option<Retained<AnyObject>> = unsafe { msg_send![navigation, response] };
    let Some(response) = response else { return false };
    // SAFETY: every NSObject answers isKindOfClass:.
    let is_http: bool = unsafe { msg_send![&*response, isKindOfClass: http] };
    if !is_http {
        return false;
    }
    let field = NSString::from_str("Content-Disposition");
    // SAFETY: an NSHTTPURLResponse answers valueForHTTPHeaderField: with a string or nil.
    let value: Option<Retained<NSString>> = unsafe { msg_send![&*response, valueForHTTPHeaderField: &*field] };

    value.is_some_and(|value| crate::download::is_attachment(&value.to_string()))
}

/// Brings Tabularr in front of the app the person is in, for a later launch that handed its
/// arguments to this process.
///
/// macOS 14 and later bring an app forward only when the app in front gives way or Launch Services
/// brings it, so the window's `set_focus` alone left the window behind Finder, measured on macOS 27
/// on 2026-12-04. Opening this app's own bundle with `open` asks Launch Services, as a click in
/// Finder or the Dock does, and it finds this process rather than starting another, because the
/// later launch exits as soon as it has handed on. A window built outside a bundle brings nothing
/// forward. It may be called from any thread, and it does not wait for `open`.
pub fn bring_to_front() {
    let Some(bundle) = std::env::current_exe()
        .ok()
        .and_then(|exe| exe.ancestors().find(|folder| folder.extension().is_some_and(|ext| ext == "app")).map(Path::to_path_buf))
    else {
        return;
    };

    std::thread::spawn(move || {
        if let Err(error) = std::process::Command::new("/usr/bin/open").arg(&bundle).status() {
            eprintln!("[shell] Tabularr could not be brought to the front: {error}");
        }
    });
}

/// Asks macOS whether Tabularr may send notifications, while Tabularr is in front.
///
/// macOS 27 refuses a request from an app in the background at once, records the app's
/// notifications as off, and shows no question, measured on 2026-12-02. A process with no
/// bundle asks nothing, as `post_notification` posts nothing.
pub fn ask_to_notify() {
    use block2::RcBlock;
    use objc2::runtime::Bool;
    use objc2_foundation::{NSBundle, NSError};
    use objc2_user_notifications::{UNAuthorizationOptions, UNUserNotificationCenter};

    if NSBundle::mainBundle().bundleIdentifier().is_none() {
        return;
    }

    let answered = RcBlock::new(|_granted: Bool, error: *mut NSError| {
        // SAFETY: macOS hands the completion handler a valid error or null.
        if let Some(error) = unsafe { error.as_ref() } {
            eprintln!("[shell] macOS did not allow notifications: {}", error.localizedDescription());
        }
    });
    UNUserNotificationCenter::currentNotificationCenter()
        .requestAuthorizationWithOptions_completionHandler(UNAuthorizationOptions::Alert | UNAuthorizationOptions::Sound, &answered);
}

/// Ask Notification Center to show one notification, after asking permission if it has not.
///
/// The authorization call answers at once once the user has decided, and after their choice the
/// first time, so the notification is added from its completion. Notification Center raises an
/// Objective-C exception for a process with no bundle, which a window built in a checkout is, so
/// that window posts nothing. Any thread may call it.
pub fn post_notification(title: &str, body: &str) {
    use block2::RcBlock;
    use objc2::runtime::Bool;
    use objc2_foundation::{NSBundle, NSError};
    use objc2_user_notifications::{
        UNAuthorizationOptions, UNMutableNotificationContent, UNNotificationRequest, UNUserNotificationCenter,
    };

    if NSBundle::mainBundle().bundleIdentifier().is_none() {
        return;
    }

    let content = UNMutableNotificationContent::new();
    content.setTitle(&NSString::from_str(title));
    content.setBody(&NSString::from_str(body));
    let id = NSString::from_str(&format!("tabularr-{}", NSProcessInfo::processInfo().globallyUniqueString()));
    let request = UNNotificationRequest::requestWithIdentifier_content_trigger(&id, &content, None);

    let center = UNUserNotificationCenter::currentNotificationCenter();
    let poster = center.clone();
    let allowed = RcBlock::new(move |granted: Bool, error: *mut NSError| {
        if granted.as_bool() {
            poster.addNotificationRequest_withCompletionHandler(&request, None);
            return;
        }
        // SAFETY: macOS hands the completion handler a valid error or null.
        if let Some(error) = unsafe { error.as_ref() } {
            eprintln!("[shell] macOS turned the notification away: {}", error.localizedDescription());
        }
    });
    center.requestAuthorizationWithOptions_completionHandler(
        UNAuthorizationOptions::Alert | UNAuthorizationOptions::Sound,
        &allowed,
    );
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_move_is_reported_and_nothing_is_a_cancel() {
        assert_eq!(drag_end(NSDragOperation::Move), DragEnd::Moved);
        assert_eq!(drag_end(NSDragOperation::Copy), DragEnd::Copied);
        assert_eq!(drag_end(NSDragOperation::empty()), DragEnd::Canceled);
    }

    #[test]
    fn an_app_is_named_without_its_extension() {
        let url = NSURL::fileURLWithPath(&NSString::from_str("/System/Applications/TextEdit.app"));
        assert_eq!(app_name(&url), "TextEdit");
    }
}
