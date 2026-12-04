/**
 * The desktop app's window: its title bar buttons, moving it by the top bar, and its theme.
 *
 * When the shell hides the system's title bar, the top bar takes its place. desktop/src/title_bar.rs
 * marks <html> with `has-app-title-bar`, which shows Minimize, Maximize and Close from
 * `partials/topbar-window-controls.php`. A press on the bar's own background moves the window, and
 * a double press maximizes it, as on a system title bar. The window's theme follows the app's, so
 * the system's title bar matches the page whenever it is shown.
 *
 * An open dialog's backdrop covers the top bar, so each backdrop gets a band over the title bar,
 * as the power overlay has. The band moves the window and holds a copy of the window buttons, and
 * it lies under the dialog itself, so a dialog that reaches the top of the window keeps its own
 * buttons. The top bar's other buttons stay under the backdrop, out of reach while the dialog is
 * open.
 *
 * It does nothing in a browser, which has no `window.__TAURI__` to hand it.
 */

/**
 * The bar's own background, which moves the window, and the bar over the power overlay.
 *
 * A press is matched on its target alone, so one on any control, field, menu or popover inside
 * these elements stays with that control.
 */
const DRAG_SURFACES = ".topbar, .brand, .topbar-history, .topbar-actions, .power-overlay-bar, .topbar-window-band";

/** The backdrop every dialog draws, from layouts, partials and app/confirm alike. */
const BACKDROP = "modal-backdrop";

/** The band over the title bar that `bandDialogs` puts in each backdrop. */
const BAND = "topbar-window-band";

/** How far a press travels, in pixels, before it moves the window. Windows' own threshold is 4. */
const DRAG_THRESHOLD = 4;

/** The class desktop/src/title_bar.rs puts on <html> while the page is the title bar. */
const APP_TITLE_BAR = "has-app-title-bar";

/**
 * Wires the window buttons, dragging and the theme, when there is a shell to wire to.
 *
 * @param {any} tauri `window.__TAURI__`, or null/undefined in a browser tab.
 * @param {Document} [doc]
 * @returns {boolean} Whether a window was there to wire to.
 */
export function installDesktopWindow(tauri, doc = document) {
    const current = currentWindow(tauri);
    if (!current) {
        return false;
    }

    wireButtons(current, doc);
    wireDragging(current, doc);
    bandDialogs(doc);
    trackMaximized(current, doc);
    followTheme(current, doc);

    return true;
}

/**
 * Returns the shell's handle on this window, or null outside the shell.
 *
 * @param {any} tauri
 * @returns {any}
 */
function currentWindow(tauri) {
    try {
        return tauri?.window?.getCurrentWindow?.() ?? null;
    } catch {
        return null;
    }
}

/**
 * Runs one window call and drops its failure, because a refused call leaves the window as it was.
 *
 * @param {() => unknown} call
 */
function attempt(call) {
    try {
        Promise.resolve(call()).catch(() => {});
    } catch {
        // A host that throws on the call itself is the same as a rejection.
    }
}

/**
 * Answers the window buttons of the top bar and of the power overlay, which is made later.
 *
 * @param {any} current
 * @param {Document} doc
 */
function wireButtons(current, doc) {
    doc.addEventListener("click", (event) => {
        const target = event.target;
        const button = target instanceof Element ? target.closest("[data-window-action]") : null;
        const action = button?.getAttribute("data-window-action");
        if (action === "minimize") {
            attempt(() => current.minimize());
        } else if (action === "maximize") {
            attempt(() => current.toggleMaximize());
        } else if (action === "close") {
            // The shell's close path decides what closing does, as it does for Alt+F4.
            attempt(() => current.close());
        }
    });
}

/**
 * Moves the window once a press on the bar's background travels, and maximizes it on a double press.
 *
 * The move starts only after the pointer travels `DRAG_THRESHOLD` pixels. A move started on the
 * press hands the mouse to the window manager, which on X11 swallows the release, so the page never
 * counts the second press of a double click.
 *
 * @param {any} current
 * @param {Document} doc
 */
function wireDragging(current, doc) {
    /** @type {{x: number, y: number} | null} */
    let held = null;

    doc.addEventListener("mousedown", (event) => {
        const pressed = /** @type {MouseEvent} */ (event);
        if (!doc.documentElement.classList.contains(APP_TITLE_BAR) || pressed.button !== 0) {
            return;
        }
        const target = pressed.target;
        if (!(target instanceof Element) || !target.matches(DRAG_SURFACES)) {
            return;
        }

        pressed.preventDefault();
        if (pressed.detail === 2) {
            held = null;
            attempt(() => current.toggleMaximize());

            return;
        }
        held = {x: pressed.screenX, y: pressed.screenY};
    });

    doc.addEventListener("mousemove", (event) => {
        const moved = /** @type {MouseEvent} */ (event);
        if (!held) {
            return;
        }
        if ((moved.buttons & 1) === 0) {
            held = null;

            return;
        }
        if (Math.abs(moved.screenX - held.x) + Math.abs(moved.screenY - held.y) < DRAG_THRESHOLD) {
            return;
        }
        held = null;
        attempt(() => current.startDragging());
    });

    doc.addEventListener("mouseup", () => {
        held = null;
    });
}

/**
 * Gives every dialog's backdrop, now and later, a band over the title bar.
 *
 * Backdrops are rendered with their page, built by scripts, swapped in by HTMX and morphed, so one
 * observer of the body bands each one it sees, and bands it again when a swap takes the band away.
 * CSS shows the band only while the page is the title bar, so a window that goes back to the
 * system's title bar hides them.
 *
 * @param {Document} doc
 */
function bandDialogs(doc) {
    const controls = doc.querySelector("[data-window-controls]");
    if (!controls || !doc.body) {
        return;
    }

    /** @param {Node} node */
    const bandWithin = (node) => {
        // nodeType rather than instanceof, because a record can arrive after its page is gone.
        if (node.nodeType !== 1) {
            return;
        }
        const element = /** @type {Element} */ (node);
        if (element.classList.contains(BACKDROP)) {
            band(element, controls, doc);
        }
        Array.from(element.getElementsByClassName(BACKDROP)).forEach((backdrop) => band(backdrop, controls, doc));
    };

    bandWithin(doc.body);
    new MutationObserver((records) => {
        records.forEach((record) => {
            const target = /** @type {Element} */ (record.target);
            if (target.nodeType === 1 && target.classList.contains(BACKDROP)) {
                band(target, controls, doc);
            }
            record.addedNodes.forEach(bandWithin);
        });
    }).observe(doc.body, {childList: true, subtree: true});
}

/**
 * Puts a band in one backdrop that has none: a copy of the window buttons, after the dialog in the
 * backdrop so that CSS can lay it under the dialog.
 *
 * The copy is hidden from a screen reader and out of the Tab order, because the band is the mouse's
 * way to the window, as a system title bar is, and the keyboard keeps the system's own shortcuts.
 *
 * @param {Element} backdrop
 * @param {Element} controls
 * @param {Document} doc
 */
function band(backdrop, controls, doc) {
    if (Array.from(backdrop.children).some((child) => child.classList.contains(BAND))) {
        return;
    }
    const bar = doc.createElement("div");
    bar.className = BAND;
    bar.setAttribute("aria-hidden", "true");
    const copy = /** @type {Element} */ (controls.cloneNode(true));
    copy.removeAttribute("role");
    copy.removeAttribute("aria-label");
    copy.querySelectorAll("button").forEach((button) => {
        button.tabIndex = -1;
    });
    bar.appendChild(copy);
    backdrop.appendChild(bar);
}

/**
 * Swaps Maximize for Restore while the window is maximized.
 *
 * @param {any} current
 * @param {Document} doc
 */
function trackMaximized(current, doc) {
    if (!doc.querySelector("[data-window-controls]")) {
        return;
    }

    const refresh = () => {
        attempt(() => Promise.resolve(current.isMaximized()).then((maximized) => {
            const isMaximized = maximized === true;
            // The power overlay's copy is made later, so the buttons are looked up each time.
            doc.querySelectorAll("[data-window-controls]").forEach((controls) => {
                controls.classList.toggle("is-maximized", isMaximized);
            });
            doc.querySelectorAll('[data-window-action="maximize"]').forEach((button) => {
                const name = isMaximized ? "Restore" : "Maximize";
                button.setAttribute("data-tooltip", name);
                button.setAttribute("aria-label", name);
            });
        }));
    };

    refresh();
    attempt(() => current.onResized(refresh));
}

/**
 * Keeps the window's theme on the app's, and on the system's while the app follows the system.
 *
 * The scheme is read from the theme's own `color-scheme`, so a new theme needs nothing here. The
 * General page changes `data-theme` without a navigation, which the observer catches.
 *
 * @param {any} current
 * @param {Document} doc
 */
function followTheme(current, doc) {
    /** @type {string | null | undefined} */
    let applied;

    const apply = () => {
        const theme = windowTheme(doc);
        if (theme === applied) {
            return;
        }
        applied = theme;
        attempt(() => current.setTheme(theme));
    };

    apply();

    const Observer = doc.defaultView?.MutationObserver;
    if (typeof Observer === "function") {
        new Observer(apply).observe(doc.documentElement, {attributes: true, attributeFilter: ["data-theme"]});
    }
}

/**
 * Returns the window theme the page's theme asks for: "dark", "light", or null to follow the system.
 *
 * @param {Document} doc
 * @returns {"dark" | "light" | null}
 */
export function windowTheme(doc) {
    const root = doc.documentElement;
    if (root.getAttribute("data-theme") === "auto") {
        return null;
    }

    const scheme = doc.defaultView?.getComputedStyle(root).colorScheme ?? "";
    if (scheme.includes("dark")) {
        return "dark";
    }
    if (scheme.includes("light")) {
        return "light";
    }

    return null;
}
