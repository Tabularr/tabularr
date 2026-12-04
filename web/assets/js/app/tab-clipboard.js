/**
 * Copy Files, Cut Files and Paste Files in a browser tab, which carry rows to another folder.
 *
 * A page cannot put files on the system clipboard, so a copy or a cut records the rows in an
 * in-app clipboard kept in `localStorage`, which every tab of this installation shares. A copy
 * also puts their paths on the system clipboard as text. A paste asks whether to move or copy
 * the rows into the folder on screen, in the dialog a drag of rows onto a folder opens, and
 * starts the Move Files or Copy Files task.
 *
 * It does nothing in the desktop app, where app/file-clipboard carries real files under the
 * same command ids. docs/KEYBOARD_SHORTCUTS.md "Copy, cut and paste" is the design.
 */

import {copyText} from "app/clipboard";
import {itemPhrase, pasteRowsInto} from "app/drop-import";
import {forClientForm, hasRowsToCopy, hasTextSelection, selectedEntries} from "app/file-clipboard";
import {fileCount} from "app/selection-paths";
import {registerShortcut} from "app/shortcuts";
import {toast} from "app/toast";

/** Where the in-app clipboard lives in `localStorage`. */
export const TAB_CLIPBOARD_KEY = "mediaUi.fileClipboard";

/** The path bar's input, which holds the open folder in server form. */
const PATH_INPUT_ID = "path-nav-input";

/**
 * What a copy or a cut recorded. Files go by their database id and folders by their stored
 * path, which is how the move and copy endpoints take them.
 *
 * @typedef {{intent: "copy"|"cut", fileIds: number[], folderPaths: string[]}} TabClipboard
 */

/**
 * Registers the three commands in a browser tab.
 *
 * @param {any} tauri `window.__TAURI__`, which is present only in the desktop app.
 * @param {Document} [doc]
 * @returns {boolean} whether it registered, which is in a browser tab alone
 */
export function installTabClipboard(tauri, doc = document) {
    if (tauri && tauri.core && typeof tauri.core.invoke === "function") {
        return false;
    }

    registerShortcut("files.copy", "tab-clipboard", {run: () => copyOrCut(doc, "copy")});
    registerShortcut("files.cut", "tab-clipboard", {run: () => copyOrCut(doc, "cut")});
    registerShortcut("files.paste", "tab-clipboard", {run: () => paste(doc)});

    return true;
}

/**
 * Records the selected rows, or the highlighted row, and answers whether it took the key.
 *
 * Highlighted text wins, and so does a page with no rows checked or highlighted, which leave
 * Ctrl+C to the browser as app/file-clipboard does.
 *
 * @param {Document} doc
 * @param {"copy"|"cut"} intent
 * @returns {boolean}
 */
function copyOrCut(doc, intent) {
    if (hasTextSelection(doc) || !hasRowsToCopy()) {
        return false;
    }
    void record(doc, intent);

    return true;
}

/**
 * @param {Document} doc
 * @param {"copy"|"cut"} intent
 * @returns {Promise<void>}
 */
async function record(doc, intent) {
    const {entries, missing, refusal} = await selectedEntries();
    if (refusal !== "") {
        toast.error(refusal);

        return;
    }
    /** @type {TabClipboard} */
    const clip = {intent, fileIds: [], folderPaths: []};
    for (const entry of entries) {
        if (entry.id === null) {
            clip.folderPaths.push(entry.path);
        } else {
            clip.fileIds.push(entry.id);
        }
    }
    if (clip.fileIds.length + clip.folderPaths.length === 0) {
        return;
    }
    if (!writeClipboard(doc, clip)) {
        toast.error("The browser refused to keep the clipboard, so nothing was copied.");

        return;
    }

    const count = clip.fileIds.length + clip.folderPaths.length;
    const them = count === 1 ? "it" : "them";
    const leftOut = missing > 0
        ? ` ${fileCount(missing)} in the selection ${missing === 1 ? "is" : "are"} no longer in the library and ${missing === 1 ? "was" : "were"} left out.`
        : "";
    const subject = itemPhrase(clip.folderPaths.length, clip.fileIds.length);
    if (intent === "cut") {
        toast.info(`${subject} cut. Paste in another folder to move ${them} there.` + leftOut);

        return;
    }

    const asText = await copyText(entries.map((entry) => forClientForm(entry.path)).join("\n"));
    toast.success(
        `${subject} copied. Paste in another folder to copy ${them} there`
        + (asText ? `, or anywhere else for ${count === 1 ? "its path" : "their paths"}.` : ".")
        + leftOut,
    );
}

/**
 * Asks to put the recorded rows into the folder on screen, and answers whether it took the key.
 *
 * An empty clipboard leaves Ctrl+V to the browser. A cut is spent once a paste launches it.
 *
 * @param {Document} doc
 * @returns {boolean}
 */
function paste(doc) {
    const clip = readClipboard(doc);
    if (clip === null) {
        return false;
    }
    const input = doc.getElementById(PATH_INPUT_ID);
    const destination = input instanceof HTMLInputElement ? input.value.trim() : "";
    if (destination === "") {
        toast.info("Open a folder to paste into.");

        return true;
    }

    void pasteRowsInto(clip, destination, clip.intent === "cut" ? "move" : "copy", doc).then((launched) => {
        if (launched !== "" && clip.intent === "cut") {
            clearTabClipboard(doc);
        }
    });

    return true;
}

/**
 * Returns the recorded rows, or null when there are none.
 *
 * Another tab or an older version wrote what is stored, so nothing in it is trusted to be
 * present or of the right type.
 *
 * @param {Document} [doc]
 * @returns {TabClipboard|null}
 */
export function readClipboard(doc = document) {
    let parsed;
    try {
        parsed = JSON.parse(doc.defaultView?.localStorage.getItem(TAB_CLIPBOARD_KEY) || "null");
    } catch {
        return null;
    }
    if (!parsed || (parsed.intent !== "copy" && parsed.intent !== "cut")) {
        return null;
    }
    const fileIds = Array.isArray(parsed.fileIds)
        ? parsed.fileIds.map(Number).filter((id) => Number.isInteger(id) && id > 0)
        : [];
    const folderPaths = Array.isArray(parsed.folderPaths)
        ? parsed.folderPaths.filter((path) => typeof path === "string" && path !== "")
        : [];
    if (fileIds.length === 0 && folderPaths.length === 0) {
        return null;
    }

    return {intent: parsed.intent, fileIds, folderPaths};
}

/**
 * @param {Document} doc
 * @param {TabClipboard} clip
 * @returns {boolean} whether the storage took it
 */
function writeClipboard(doc, clip) {
    try {
        doc.defaultView?.localStorage.setItem(TAB_CLIPBOARD_KEY, JSON.stringify(clip));

        return true;
    } catch {
        return false;
    }
}

/**
 * Empties the in-app clipboard.
 *
 * @param {Document} [doc]
 */
export function clearTabClipboard(doc = document) {
    try {
        doc.defaultView?.localStorage.removeItem(TAB_CLIPBOARD_KEY);
    } catch {
        // A storage the page cannot reach holds nothing to clear.
    }
}
