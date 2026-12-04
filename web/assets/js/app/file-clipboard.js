/**
 * Ctrl+C, Ctrl+X and Ctrl+V on the media table, carrying real files.
 *
 * The clipboard is a way in and out of the library in the format the rest of the desktop
 * speaks: copy rows here and paste them in a file manager, or copy files elsewhere and paste
 * them into a library folder. The Rust half is `desktop/src/clipboard.rs` and the format is
 * `CF_HDROP`, which is the one the drag carries, so nothing on the other side has to know
 * this app exists.
 *
 * It does nothing in a browser, where app/tab-clipboard takes these keys. A tab cannot put a
 * real file path on the system clipboard, so every handler below returns early without a
 * shell handle.
 *
 * It never takes a keystroke from an input. Ctrl+C in the search box, in the path bar and in
 * a dialog field copies text, and `app/shortcuts` runs none of these handlers while the
 * focus is anywhere editable.
 */

import {requestJson} from "app/json-request";
import {extractErrorMessage} from "app/core";
import {formatCount} from "app/count-formatter";
import {forClientOs, normalizeServerPath} from "app/client-paths";
import {listenToThisWindow} from "app/desktop-events";
import {importPathsInto} from "app/drop-import";
// The table's filters, which a copy of select all sends so the server reads the same rows.
import {collectFilterParams} from "app/presets";
import {hasAnySelection} from "app/selection-model";
import {gridFileRowElement, gridFolderRowElement} from "app/grid-row-element";
import {getMediaGrid} from "app/media-grid";
import {getFocusedKey} from "app/row-focus";
import {queueAffectedRowsForTask} from "app/row-status";
import {registerShortcut} from "app/shortcuts";
import {SELECTION_PATHS_MAX, fileCount, rootsAmong, selectionEntries} from "app/selection-paths";
import {appState} from "app/state";
import {toast} from "app/toast";

/** @type {any} The shell's API object, or null in a browser. */
let host = null;

/**
 * The words `ClipboardIntent` deserializes from.
 *
 * Neither side has a default. Copy leaves the originals alone, and Cut offers them to be
 * moved, with whatever pastes deciding whether that happens.
 * `AppStartSurfaceDeploymentTest::testTheClipboardVocabularyMatchesOnBothSides` gates it.
 */
const INTENT_COPY = "copy";
const INTENT_CUT = "cut";

/** The endpoint that answers a path for each selected id the page has no path for. */
const SELECTION_PATHS_URL = "/ui/media/selection/paths";

/**
 * The shell's event once a paste in another program took cut files away.
 *
 * Its payload is `{paths}`, the gone files in server form.
 * `AppStartSurfaceDeploymentTest::testTheClipboardVocabularyMatchesOnBothSides` gates it.
 */
const CUT_PASTED = "shell://cut-pasted";

/** The endpoint that queues a targeted scan of folders. */
const SCAN_FOLDERS_URL = "/ui/libraries/scan-folders";

/**
 * The scan a paste queues: the Library Scan preset, which the folder watcher queues too.
 *
 * Files leaving a folder are a change for the scan to find, so the follow-up costs what the
 * change costs. Scan & Update would also re-read every title in the folders from Sonarr,
 * Radarr and the media servers.
 */
const PASTE_SCAN_GATES = "scan";

/**
 * Registers Copy Files, Cut Files and Paste Files, which Ctrl+C, Ctrl+X and Ctrl+V run by default.
 *
 * `app/shortcuts` keeps them from running while the caret is in a field, which is where those
 * keys copy and paste text. Each handler answers false when it leaves the key to the browser.
 *
 * @param {any} tauri `window.__TAURI__`, or null/undefined in a browser tab.
 * @param {Document} [doc]
 * @returns {boolean} Whether a shell was there to wire to.
 */
export function installFileClipboard(tauri, doc = document) {
    if (!tauri || !tauri.core || typeof tauri.core.invoke !== "function") {
        host = null;

        return false;
    }

    host = tauri;

    listenToThisWindow(tauri, CUT_PASTED, (/** @type {any} */ event) => {
        void scanAfterPaste(event?.payload);
    });

    registerShortcut("files.copy", "file-clipboard", {run: () => copyShortcut(doc, INTENT_COPY)});
    registerShortcut("files.cut", "file-clipboard", {run: () => copyShortcut(doc, INTENT_CUT)});
    registerShortcut("files.paste", "file-clipboard", {
        run: () => {
            // The handler outlives the handle it was installed for.
            if (!host) {
                return false;
            }
            void pasteIntoCurrentFolder(doc);

            return true;
        },
    });

    return true;
}

/**
 * Copies or cuts the selected rows, and answers whether it took the key.
 *
 * A text selection wins, which is where this stops following a file manager. A file manager
 * reads a selected row as what Ctrl+C means, while in a page highlighting a filename to paste
 * into a search box is ordinary and the rows behind it are still checked from a minute ago. It
 * is checked before the row selection, because when both hold the text is what just happened.
 *
 * @param {Document} doc
 * @param {string} intent INTENT_COPY or INTENT_CUT.
 * @returns {boolean}
 */
function copyShortcut(doc, intent) {
    if (!host || hasTextSelection(doc)) {
        return false;
    }
    // Only once there are rows to copy. Taking the key on an empty selection would swallow
    // Ctrl+C from someone copying the page's text with nothing checked.
    if (!hasRowsToCopy()) {
        return false;
    }
    void copySelection(doc, intent);

    return true;
}

/** Resets the module between tests. The app does not call it. */
export function resetFileClipboardForTests() {
    host = null;
}

/**
 * Says whether text is highlighted.
 *
 * Whether a selection exists is almost always true and is not the test. A `Selection` object
 * exists at all times, and a click anywhere leaves a collapsed one at the click point, so
 * asking `getSelection()` whether it exists would disable the file copy after the first
 * click.
 *
 * What it holds is asked instead, which answers both cases at once: a collapsed caret
 * stringifies to "", and so does a range spanning only whitespace or an element boundary.
 * The browser would copy neither, so treating either as a highlight leaves Ctrl+C doing
 * nothing.
 *
 * @param {Document} [doc]
 * @returns {boolean}
 */
export function hasTextSelection(doc = document) {
    const selection = doc.defaultView?.getSelection?.();
    if (!selection) {
        return false;
    }

    return String(selection).trim() !== "";
}

/**
 * Says whether rows are checked or a row has focus, which is when a copy has something to carry.
 *
 * @returns {boolean}
 */
export function hasRowsToCopy() {
    return hasAnySelection() || focusedRowEntry() !== null;
}

/**
 * Returns the focused row as an entry in server form, or null when no row has focus.
 *
 * @returns {import("app/selection-paths").SelectionEntry|null}
 */
function focusedRowEntry() {
    const focused = focusedGridRow();
    const path = (focused?.getAttribute("data-file-path") || focused?.getAttribute("data-path") || "").trim();
    if (focused === null || path === "") {
        return null;
    }
    const id = Number(focused.getAttribute("data-row-id"));

    return {path, id: focused.matches("tr.folder-row") || !Number.isInteger(id) || id <= 0 ? null : id};
}

/**
 * The canvas grid's focused row as a copy, or null. The focus is app/row-focus's key, which a
 * click or a right-click puts on the row the last gesture was about, and which a copy falls
 * back to when nothing is checked.
 *
 * @returns {HTMLElement|null}
 */
function focusedGridRow() {
    const key = getMediaGrid() === null ? "" : getFocusedKey();
    if (key === "") {
        return null;
    }
    return key.startsWith("path:") ? gridFolderRowElement(key.slice(5)) : gridFileRowElement(key);
}

/**
 * Returns the paths a copy carries in client form, or a sentence saying why it carries none.
 *
 * The paths are in client form, because another program on this machine pastes them. The
 * drag makes the same conversion, which `forClientOs` in client-paths.js covers.
 *
 * @param {typeof fetch} [fetchImpl]
 * @returns {Promise<{paths: string[], missing: number, refusal: string}>}
 */
export async function selectedPaths(fetchImpl = globalThis.fetch) {
    const {entries, missing, refusal} = await selectedEntries(fetchImpl);

    return {paths: entries.map((entry) => forClientForm(entry.path)), missing, refusal};
}

/**
 * Returns the entries a copy carries in server form, or a sentence saying why it carries none.
 *
 * The selection is read from the model, because the checked rows the grid holds are a few
 * blocks of the table. A selected id whose row the grid never held has no path on the page, so
 * the server is asked for it, and a failed lookup refuses the copy rather than copying part
 * of the selection. A selection past `SELECTION_PATHS_MAX` is refused whole. With nothing
 * checked the focused row is the copy, because a keyboard copy has no row under the cursor.
 *
 * @param {typeof fetch} [fetchImpl]
 * @returns {Promise<{entries: import("app/selection-paths").SelectionEntry[], missing: number, refusal: string}>}
 */
export async function selectedEntries(fetchImpl = globalThis.fetch) {
    if (!hasAnySelection()) {
        const own = focusedRowEntry();

        return {entries: own === null ? [] : [own], missing: 0, refusal: ""};
    }

    const {entries, unknownIds, allMatching} = selectionEntries();
    const folders = entries.filter((entry) => entry.id === null);
    const wanted = allMatching
        ? folders.length + appState.selectedRowIds.size
        : entries.length + unknownIds.length;
    if (wanted > SELECTION_PATHS_MAX) {
        return refused(tooMany(wanted));
    }

    if (!allMatching && unknownIds.length === 0) {
        return {entries, missing: 0, refusal: ""};
    }

    const answer = await lookUpPaths(allMatching ? {all_matching: true} : {files: unknownIds}, allMatching, fetchImpl);
    if (answer === null) {
        return refused("The selected files could not be looked up, so nothing was put on the clipboard. Try again.");
    }
    if (answer.overLimit) {
        return refused(tooMany(null));
    }

    // Select all is answered whole by the server, so only the folders are kept from the page.
    const known = allMatching ? folders : entries;

    return {
        entries: rootsAmong(known.concat(answer.files)),
        missing: allMatching ? 0 : Math.max(0, unknownIds.length - answer.files.length),
        refusal: "",
    };
}

/**
 * @param {string} refusal
 * @returns {{entries: import("app/selection-paths").SelectionEntry[], missing: number, refusal: string}}
 */
function refused(refusal) {
    return {entries: [], missing: 0, refusal};
}

/**
 * Says the selection is past the cap. `count` is null when only the server counted.
 *
 * @param {number|null} count
 * @returns {string}
 */
function tooMany(count) {
    const limit = formatCount(SELECTION_PATHS_MAX);
    const subject = count === null
        ? "The selection has more files"
        : `The selection has ${fileCount(count)}, more`;

    return `${subject} than the ${limit} the clipboard takes at once, so nothing was put on it. `
        + "Select fewer files.";
}

/**
 * Asks the server for the paths of selected files the page has none for.
 *
 * Select all sends the table's filters, because the server resolves every file the table
 * matches the way `/ui/media/ids` does. Any failure answers null.
 *
 * @param {{files: number[]}|{all_matching: true}} body
 * @param {boolean} withFilters
 * @param {typeof fetch} fetchImpl
 * @returns {Promise<{files: import("app/selection-paths").SelectionEntry[], overLimit: boolean}|null>}
 */
async function lookUpPaths(body, withFilters, fetchImpl) {
    let url = SELECTION_PATHS_URL;
    if (withFilters) {
        const params = collectFilterParams();
        params.delete("sort");
        params.delete("dir");
        url += "?" + params.toString();
    }

    const response = await requestJson(url, {json: body}, fetchImpl);
    try {
        if (!response.ok) {
            throw new Error(response.message);
        }
        const data = response.data;
        if (data?.over_limit === true) {
            return {files: [], overLimit: true};
        }
        if (!response.ok || data?.ok !== true || !Array.isArray(data.files)) {
            throw new Error(extractErrorMessage(data, "Server returned " + response.status));
        }

        const files = [];
        for (const file of data.files) {
            const id = Number(file?.id);
            const path = typeof file?.path === "string" ? file.path.trim() : "";
            if (Number.isInteger(id) && id > 0 && path !== "") {
                files.push({path, id});
            }
        }

        return {files, overLimit: false};
    } catch (error) {
        console.warn("[fileClipboard] Path lookup failed:", error);

        return null;
    }
}

/**
 * The path the clipboard hands the OS. The Linux window skips `client_mounts`, which describe
 * another computer, as its drag and its Open do.
 *
 * @param {string} serverPath
 * @returns {string}
 */
export function forClientForm(serverPath) {
    return forClientOs(serverPath);
}

/**
 * Copies or cuts the selection, or says why nothing went on the clipboard.
 *
 * @param {Document} doc
 * @param {string} intent INTENT_COPY or INTENT_CUT.
 * @returns {Promise<void>}
 */
async function copySelection(doc, intent) {
    const {entries, missing, refusal} = await selectedEntries();
    const paths = entries.map((entry) => forClientForm(entry.path));
    if (refusal !== "") {
        toast.error(refusal);

        return;
    }
    if (paths.length === 0) {
        return;
    }

    await putOnClipboard(paths, entries.map((entry) => entry.path), intent, missing);
}

/**
 * Hands the paths to the OS clipboard.
 *
 * The server form of each path goes along, because the shell hands the cut ones back once a
 * paste has taken them, and the scan that follows needs the paths the server knows.
 *
 * @param {string[]} paths in client form.
 * @param {string[]} libraryPaths the same paths in server form, in the same order.
 * @param {string} intent INTENT_COPY or INTENT_CUT.
 * @param {number} missing selected files the library no longer has, which are left out.
 * @returns {Promise<void>}
 */
async function putOnClipboard(paths, libraryPaths, intent, missing) {
    try {
        await host.core.invoke("copy_files_to_clipboard", {paths, libraryPaths, intent});
    } catch (error) {
        toast.error("Could not copy to the clipboard: " + String(error?.message ?? error));

        return;
    }

    announce(paths.length, intent, missing);
}

/**
 * Says what went on the clipboard, and for a cut, what pasting it will mean.
 *
 * A cut says that the scan comes by itself, because the shell hears the paste and
 * `scanAfterPaste` queues it. A selected file the library no longer has is named as left out,
 * so a copy that carries less than the selection says so.
 *
 * @param {number} count
 * @param {string} intent
 * @param {number} missing
 */
function announce(count, intent, missing) {
    const subject = fileCount(count);
    const leftOut = missing > 0
        ? ` ${fileCount(missing)} in the selection ${missing === 1 ? "is" : "are"} no longer in the library and ${missing === 1 ? "was" : "were"} left out.`
        : "";

    if (intent === INTENT_CUT) {
        toast.info(
            `${subject} ready to move. Pasting somewhere else moves ${count === 1 ? "it" : "them"} `
            + `out of the library, and a scan of ${count === 1 ? "its" : "their"} folder follows the paste.` + leftOut,
        );

        return;
    }

    toast.success(`${subject} copied. Paste anywhere that takes files.` + leftOut);
}

/**
 * Pastes whatever files are on the clipboard into the folder on screen.
 *
 * The destination is the folder being looked at rather than a selected row, because pasting
 * here is the reading of Ctrl+V and a selected folder row would tie the destination to
 * something that is not visibly about pasting. The confirm dialog names the folder, so
 * nothing lands unseen.
 *
 * @param {Document} doc
 * @returns {Promise<void>}
 */
async function pasteIntoCurrentFolder(doc) {
    let answer;
    try {
        answer = await host.core.invoke("files_from_clipboard");
    } catch (error) {
        toast.error("Could not read the clipboard: " + String(error?.message ?? error));

        return;
    }

    const paths = answer?.paths;
    const usable = Array.isArray(paths)
        ? paths.filter((path) => typeof path === "string" && path.trim() !== "")
        : [];

    // Nothing is reported here. A clipboard holding text or an image is the ordinary result
    // of Ctrl+V pressed out of habit, and a toast for it would fire constantly.
    if (usable.length === 0) {
        return;
    }

    // Whether the source cut these files is carried through, so the question can say so. The
    // shell reads it from "Preferred DropEffect". Dropped here, the dialog's primary button
    // would read "Copy Here" right after a Ctrl+X elsewhere, and taking that default leaves
    // the originals where they are no longer expected.
    await importPathsInto(usable, "", doc, {cut: answer?.cut === true});
}

/**
 * Queues a scan of the folders a paste took cut files out of, and says so.
 *
 * The shell sends `CUT_PASTED` once another program pasted the cut and the files are gone
 * from disk. The scan is targeted at each gone path's parent, because a scan of a path that
 * no longer exists is refused. The rows under those folders follow the scan job and refetch
 * when it finishes. The table is not rendered again, because a render that sees the missing
 * rows queues a Scan & Update of the same folders when `ui.check_file_auto_scan` is on.
 *
 * @param {any} payload `{paths}` from the shell, in server form.
 * @param {typeof fetch} [fetchImpl]
 * @returns {Promise<void>}
 */
export async function scanAfterPaste(payload, fetchImpl = globalThis.fetch) {
    const paths = Array.isArray(payload?.paths)
        ? payload.paths.filter((/** @type {unknown} */ path) => typeof path === "string" && path.trim() !== "")
        : [];
    const folders = foldersLeft(paths);
    if (folders.length === 0) {
        return;
    }

    const response = await requestJson(
        SCAN_FOLDERS_URL,
        {json: {paths: folders, scan_gates: PASTE_SCAN_GATES}},
        fetchImpl,
    );
    const subject = paths.length === 1
        ? "The file you cut was pasted somewhere else"
        : `The ${formatCount(paths.length)} files you cut were pasted somewhere else`;
    const folder = folders.length === 1
        ? (paths.length === 1 ? "its old folder" : "their old folder")
        : "their old folders";

    // A 409 is a scan of the same folders already queued, which covers this paste too.
    if (response.ok || response.status === 409) {
        const data = response.data?.data;
        const queued = Array.isArray(data?.queued) ? data.queued : [];
        for (const job of queued) {
            const jobPaths = Array.isArray(job?.paths) ? job.paths : folders;
            queueAffectedRowsForTask(String(data?.task_key || ""), [], jobPaths, String(job?.job_id || ""));
        }
        toast.info(`${subject}. A scan of ${folder} is queued.`, {placement: "stack"});

        return;
    }

    toast.error(
        `${subject}, and the scan of ${folder} could not be queued: ${response.message} `
        + `Run Scan & Update on ${folders.length === 1 ? "that folder" : "those folders"}.`,
    );
}

/**
 * Returns the folders the given server paths sit in, once each, in server form.
 *
 * @param {string[]} paths
 * @returns {string[]}
 */
export function foldersLeft(paths) {
    const folders = new Set();
    for (const path of paths) {
        const normalized = normalizeServerPath(path);
        const cut = normalized.lastIndexOf("/");
        if (cut < 0) {
            continue;
        }
        const parent = normalized.slice(0, cut);
        // A file at a root keeps the root's separator, because "C:" alone names a drive's
        // current directory and "" names nothing.
        if (parent === "" || /^[A-Za-z]:$/.test(parent)) {
            folders.add(parent + "/");
        } else {
            folders.add(parent);
        }
    }

    return [...folders];
}
