/**
 * The warning under a folder field that names a share on another computer. On Windows the
 * server signs in to that computer as the account it runs as when it reads the path, so the
 * note names the host and asks for a computer the user trusts. See docs/SECURITY.md "Known
 * residual gaps".
 */
import {setInlineStatus} from "app/inline-status";

/** The folder fields the note watches: every directory control and the Copy and Move destination. */
const FIELD_SELECTOR = '[data-directory-control] input[type="text"], input[name="destination_path"]';

/** Host names that are this machine, which a share path may name without leaving it. */
const LOCAL_HOSTS = new Set([".", "?", "localhost", "127.0.0.1", "::1", "[::1]"]);

/** @type {WeakMap<HTMLInputElement, HTMLElement>} */
const notes = new WeakMap();
let installed = false;

/**
 * The computer a share path names, or "" when the path is not a share on another host.
 *
 * @param {string} path
 * @returns {string}
 */
export function shareHost(path) {
    // `\\?\UNC\nas\media` and `\\.\UNC\nas\media` are the device spellings of `\\nas\media`.
    const plain = path.trim().replace(/^[\\/]{2}[?.][\\/]unc[\\/]/i, "\\\\");
    const match = /^[\\/]{2}([^\\/]+)[\\/]+[^\\/]/.exec(plain);
    if (match === null) {
        return "";
    }
    const host = match[1].toLowerCase();
    return LOCAL_HOSTS.has(host) || host.startsWith("127.") ? "" : match[1];
}

/**
 * The note's sentence for a share on `host`.
 *
 * @param {string} host
 * @returns {string}
 */
export function shareNoteText(host) {
    return `This folder is on ${host}. Windows signs in to ${host} as the account Tabularr runs as, `
        + "so name a share only on a computer you trust.";
}

/**
 * Shows, updates or hides the note under one field.
 *
 * @param {HTMLInputElement} input
 */
export function syncShareNote(input) {
    const host = shareHost(input.value);
    let note = notes.get(input) ?? null;
    if (host === "") {
        note?.remove();
        notes.delete(input);
        return;
    }
    if (note === null || !note.isConnected) {
        note = document.createElement("div");
        note.setAttribute("data-share-note", "");
        note.setAttribute("role", "note");
        note.classList.add("inline-status--sm");
        const anchor = input.closest("[data-directory-control], .control-join") ?? input;
        anchor.after(note);
        notes.set(input, note);
    }
    setInlineStatus(note, shareNoteText(host), {tone: "warning"});
}

/**
 * Watches every folder field on the page, and those added later, when the server runs on
 * Windows. A share path reaches another computer only there.
 */
export function installShareNotes() {
    if (installed || document.body?.dataset.serverWindows !== "1") {
        return;
    }
    installed = true;
    const onEvent = (/** @type {Event} */ event) => {
        const target = event.target;
        if (target instanceof HTMLInputElement && target.matches(FIELD_SELECTOR)) {
            syncShareNote(target);
        }
    };
    for (const type of ["input", "change", "focusin"]) {
        document.addEventListener(type, onEvent);
    }
    const scan = (/** @type {ParentNode} */ root) => {
        root.querySelectorAll(FIELD_SELECTOR).forEach((input) => {
            if (input instanceof HTMLInputElement) {
                syncShareNote(input);
            }
        });
    };
    document.addEventListener("htmx:afterSettle", (event) => {
        scan(event.target instanceof Element ? event.target : document);
    });
    scan(document);
}
