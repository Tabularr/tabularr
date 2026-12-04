/**
 * Shared clipboard-copy helper for a button that flashes a check or a cross icon.
 *
 * `navigator.clipboard` exists only in a secure context, which is HTTPS or localhost. On a
 * plain-HTTP LAN address it is `undefined` and calling `.writeText` on it throws an uncaught
 * TypeError, so the legacy `execCommand("copy")` textarea stands in and works in both
 * contexts.
 */

import {registerActions} from "app/actions";
import {iconClasses} from "app/icons";

// A copy button anywhere in the app, which carries the text it copies as `data-copy-text`
// rather than baked into an inline handler. The task pages, the media panel, Staged Files, the
// Script Tasks settings, and the help pages carry such buttons.
registerActions({
    "clipboard.copy": (element) => copyTextToClipboard(element, String(element.dataset.copyText || "")),
});

/**
 * Per-button flash bookkeeping, holding the true original content and the pending timer.
 *
 * Without it a rapid second click captures the flashed icon as the original and restores
 * that when the timers fire, leaving the button on the feedback icon.
 * @type {WeakMap<HTMLElement, {original: string, timer: number}>}
 */
const flashState = new WeakMap();

/**
 * Swaps the button content for a success or failure icon for 1.5 s, then restores what the
 * button held before the flash. Calling it again during a flash is safe.
 * @param {HTMLElement} btn
 * @param {boolean} ok
 */
function flash(btn, ok) {
    let state = flashState.get(btn);
    if (state) {
        window.clearTimeout(state.timer);
    } else {
        state = {original: btn.innerHTML, timer: 0};
        flashState.set(btn, state);
    }
    const current = state;

    btn.innerHTML = ok
        ? '<i class="' + iconClasses("action-succeeded") + '"></i>'
        : '<i class="' + iconClasses("status-negative") + '"></i>';
    current.timer = window.setTimeout(function () {
        btn.innerHTML = current.original;
        flashState.delete(btn);
    }, 1500);
}

/**
 * Returns the Clipboard API's writer, or null when this page cannot reach it.
 *
 * This is the one place that decision is made. Outside a secure context
 * `navigator.clipboard` is `undefined`, so reaching for `navigator.clipboard.writeText`
 * directly throws on the property access, before any `.catch` can run.
 *
 * @returns {((text: string) => Promise<void>)|null}
 */
function clipboardWriter() {
    return window.isSecureContext
        && navigator.clipboard
        && typeof navigator.clipboard.writeText === "function"
        ? navigator.clipboard.writeText.bind(navigator.clipboard)
        : null;
}

/**
 * Puts text on the clipboard, whatever the page's security context.
 *
 * It is the primitive behind {@link copyTextToClipboard}, exported for a caller that reports
 * the outcome its own way, such as a modal footer message rather than a flashed button icon.
 *
 * @param {string} text
 * @returns {Promise<boolean>} whether the text reached the clipboard
 */
export async function copyText(text) {
    if (text === "") {
        return false;
    }
    const write = clipboardWriter();
    if (write === null) {
        return legacyCopy(text);
    }
    try {
        await write(text);
        return true;
    } catch {
        return legacyCopy(text);
    }
}

/**
 * @param {HTMLElement} btn
 * @param {string} text
 */
export function copyTextToClipboard(btn, text) {
    if (text === "") {
        return;
    }

    // Not `copyText().then()`, because the legacy path is synchronous and deferring its
    // flash by a microtask would delay the feedback the button promises.
    const write = clipboardWriter();
    if (write === null) {
        flash(btn, legacyCopy(text));
        return;
    }

    write(text).then(
        function () { flash(btn, true); },
        function () { flash(btn, legacyCopy(text)); },
    );
}

/**
 * Copies through a hidden off-screen textarea and `document.execCommand("copy")`.
 *
 * It is the fallback for a context with no Clipboard API. The focus goes back to where it was,
 * so a copy from the keyboard leaves the media table with the keys.
 * @param {string} text
 * @returns {boolean} whether the copy succeeded
 */
function legacyCopy(text) {
    const previous = document.activeElement;
    const textarea = document.createElement("textarea");
    textarea.value = text;
    textarea.setAttribute("readonly", "");
    textarea.style.position = "fixed";
    textarea.style.top = "0";
    textarea.style.left = "-9999px";
    document.body.appendChild(textarea);
    textarea.focus();
    textarea.select();
    textarea.setSelectionRange(0, text.length);

    let ok = false;
    try {
        ok = document.execCommand("copy");
    } catch {
        ok = false;
    }
    document.body.removeChild(textarea);
    if (previous instanceof HTMLElement && previous !== document.body && previous.isConnected) {
        previous.focus({preventScroll: true});
    }
    return ok;
}
