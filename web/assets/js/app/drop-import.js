/**
 * Files dragged in from the desktop, and where they land.
 *
 * The shell in `desktop/src/drop_in.rs` reads the real paths off the OS drag and forwards a
 * stream of enter, over, leave and drop. This module turns that stream into the gesture: the
 * folder under the cursor lights up, the table scrolls when the cursor holds at its edge, and
 * letting go asks whether to move or copy before anything is written.
 *
 * It does nothing in a browser, which cannot do this at all. An HTML5 drop hands JavaScript a
 * `File` with a name and some bytes and never a path, while an import is about a file that
 * already exists somewhere, so there is no fallback to write. desktop-shell.js hands
 * {@link installDropImport} the shell's API, and it returns false without one.
 *
 * The paths arrive in the client's form rather than the server's and are passed on untouched.
 * A file manager spells `C:\Downloads\Show\a.mkv`, the app stores `/`-separated paths, and a
 * deployment whose shell and server are different machines does not agree on the drive
 * letter. This module cannot know the mount map, and a path rewritten in the page has to
 * survive the trip anyway, so the endpoint translates once with
 * `MountMapResolver::mapClientToServer()` before the plan builder sees anything.
 * docs/DESKTOP.md "Drop in" has the reasoning.
 */

import {parsePayload} from "app/json-payload";
import {requestJson} from "app/json-request";
import {followJob} from "app/restore-job";
import {extractErrorMessage, isolate, isolatePath} from "app/core";
import {countText} from "app/count-formatter";
import {confirmAsk} from "app/confirm";
import {postJson} from "app/csrf";
import {detailWithRows, TRIGGER_BODY_HEADER} from "app/htmx-trigger-body";
import {forDisplay} from "app/client-paths";
import {refreshMediaTable} from "app/filters";
// A drop belongs to the window it landed on and to no other. The listener below covers it.
import {listenToThisWindow} from "app/desktop-events";
import {readOnlyReason} from "app/library-access";
// The canvas grid has no folder row elements, so its hit test names the folder under the
// cursor and its row store carries the highlight.
import {gridFolderRowElement} from "app/grid-row-element";
import {getMediaGrid} from "app/media-grid";
import {toast} from "app/toast";

/**
 * The event names `drop_in.rs` emits.
 *
 * These strings and the `{x, y, paths}` payload shape are the contract with Rust, where serde
 * spells the payload from a struct. A rename on either side says nothing and shows as drag-in
 * no longer working, so
 * `AppStartSurfaceDeploymentTest::testTheDropVocabularyMatchesOnBothSides` gates it.
 */
const DRAG_ENTER = "shell://drag-enter";
const DRAG_OVER = "shell://drag-over";
const DRAG_LEAVE = "shell://drag-leave";
const DRAG_DROP = "shell://drag-drop";

/** The endpoints. Both authenticated, both CSRF-checked, neither public. */
const PREVIEW_URL = "/ui/import/preview";
const IMPORT_URL = "/ui/import";

/**
 * Where an internal drop goes: this app's own rows, dropped back into one of its own windows.
 *
 * These are the move and copy dialog's own endpoints, reused rather than reimplemented. They
 * build the Move Files and Copy Files plan, expand a folder into its live files, check for
 * a name collision at the destination, honor the file-in-use setting and hand Sonarr and
 * Radarr their new paths. An import that happened to be internal would grow a second copy of
 * each. This module adds the gesture and the operation was already there.
 *
 * They answer 200 with an empty body and an `HX-Trigger-After-Swap` header on success, and 200
 * with the dialog's own HTML carrying the reason on a refusal. See `submitInternal()`.
 */
const INTERNAL_MOVE_URL = "/partials/ctx-dialog/move";
const INTERNAL_COPY_URL = "/partials/ctx-dialog/copy";

/**
 * The highlight the path bar wears while a drag over the table lands in the folder in view.
 * A folder row of the canvas grid wears its own, `dropTarget` in the grid's row store, which
 * the grid draws from the `is-drop-target` row style.
 */
const DROP_TARGET_CLASS = "is-drop-target";

/** The shell that scrolls the table. */
const SCROLLER = "#media-table-wrapper .virtual-table-shell";

/** The path bar, which stands in for "the folder currently in view". */
const PATH_BAR_ID = "path-nav-input-wrap";
const PATH_INPUT_ID = "path-nav-input";

/** How close to the scroller's edge starts an auto-scroll, and how fast. Both CSS pixels. */
const EDGE_BAND = 56;
const SCROLL_STEP = 22;

/**
 * What the question adds when the clipboard says these files were cut.
 *
 * A cut makes Move Here the main button, as a paste of the app's own cut rows does, and the
 * question still asks. The app moves files another program cut, because nothing on Windows or
 * Linux reliably tells the source its files were taken.
 */
const CUT_HINT = "These files were cut, so Move Here completes the move.";

/** @type {HTMLElement|null} Whatever currently carries the highlight. */
let highlighted = null;

/**
 * The canvas grid folder row that carries the highlight, by its path, and the grid it is on.
 *
 * @type {{grid: import("app/media-grid").MediaGrid, path: string}|null}
 */
let highlightedGridRow = null;

/** @type {any} The shell API, or null in a browser. */
let host = null;

/**
 * Wires the page to the shell's drop stream.
 *
 * @param {any} tauri `window.__TAURI__`, or null in a browser tab.
 * @param {Document} [doc]
 * @returns {boolean} Whether there was a shell to listen to.
 */
export function installDropImport(tauri, doc = document) {
    if (typeof tauri?.event?.listen !== "function") {
        host = null;

        return false;
    }

    host = tauri;

    // Each of the four listeners is addressed to this window. `drop_in.rs` emits with
    // `emit_to(window.label(), …)`, and a listener that declares no target is
    // `EventTarget::Any` and receives the whole process's events anyway, so dragging between
    // two Tabularr windows raises the Move and Copy question in both and answering it in
    // one leaves the other's dialog standing. The coordinates are the emitting window's client
    // pixels and mean nothing in another window. desktop-events.js has the runtime rule.
    const listen = (/** @type {string} */ event, /** @type {(e: any) => void} */ handler) =>
        listenToThisWindow(tauri, event, handler);

    listen(DRAG_ENTER, (/** @type {any} */ event) => trackDrag(event?.payload, doc));
    listen(DRAG_OVER, (/** @type {any} */ event) => trackDrag(event?.payload, doc));
    listen(DRAG_LEAVE, () => clearDropHighlight(doc));
    listen(DRAG_DROP, (/** @type {any} */ event) => {
        clearDropHighlight(doc);
        const payload = event?.payload;
        const paths = Array.isArray(payload?.paths) ? payload.paths : [];
        const target = resolveDropTarget(payload?.x, payload?.y, doc);

        // A drop that lands nowhere says so, because silence here cannot be told apart from a
        // drop the shell never delivered, and a broken bridge then reads as a gesture that
        // does nothing. Both report from the corner: the whole gesture began outside the
        // window, so the element the reader last pressed in here is not its subject.
        if (paths.length === 0) {
            toast.error("Those items could not be read as files.", {placement: "stack"});

            return;
        }
        if (target === null) {
            toast.error("Drop the files on a folder, or open the folder you want them in.", {placement: "stack"});

            return;
        }

        // This app's own rows take a different path. Everything above is about a file
        // arriving in the library for the first time, and this is the library being
        // reorganized, which is a Move Files task that keeps the database lineage rather
        // than an import that would create a second record of a known file.
        const internal = internalMark(payload?.internal);
        if (internal !== null) {
            void moveInternal(internal, target, doc);

            return;
        }

        void importDropped(paths, target);
    });

    return true;
}

/** Resets the module between tests. The app does not call it. */
export function resetDropImportForTests() {
    host = null;
    highlighted = null;
    highlightedGridRow = null;
    pendingImports.clear();
    importTaskKeys.clear();
    finishedImports.clear();
    watchingImports = false;
}

// Showing the files once they have actually arrived.

/**
 * The import jobs this page started and has not seen finish.
 *
 * An import is a background task, so refreshing on the post shows nothing. `POST /ui/import`
 * queues the work, and the files reach the destination and the rows reach the database some
 * seconds later in the task worker. A refetch at the moment the request returns asks the query
 * already on screen and gets the same answer, which reads as an import that did nothing.
 *
 * The job id comes back from the launch and the table waits for that job to finish. Waiting on
 * one id rather than on any task event keeps an unrelated scan or conversion from pulling the
 * table out from under someone.
 *
 * @type {Set<string>}
 */
const pendingImports = new Set();

/**
 * The task key of Import Files, once a launch from this page has named it.
 *
 * A run that finds a file still being written queues those files again as a new job, whose id
 * this page never saw. A finished job of the same task is that job, so it refreshes the table
 * too.
 *
 * @type {Set<string>}
 */
const importTaskKeys = new Set();

/**
 * The import jobs already refreshed for. A reconnecting subscriber replays the last terminal
 * event, and a job matched by its task key is never removed from `pendingImports`.
 *
 * @type {Set<string>}
 */
const finishedImports = new Set();

/** Whether the task-event listener is attached yet. Attached lazily, on the first import. */
let watchingImports = false;

/**
 * The statuses that mean the job is over.
 *
 * `canceled` is in the list. A canceled import has usually written some of its files, so the
 * table is stale in the same way and only fewer rows arrived. Leaving it out would make cancel
 * the one path that misreports what is on disk.
 */
const TERMINAL_STATUSES = ["completed", "completed_with_errors", "failed", "canceled"];

/**
 * Refreshes the table once `jobId` reports that it is done.
 *
 * @param {unknown} jobId the `job_id` the launch came back with
 * @param {Document} [doc]
 * @param {unknown} [taskKey] the launch's `task_key`, which also matches a job queued again
 * @returns {boolean} whether there was a job id worth waiting on
 */
export function watchImportJob(jobId, doc = document, taskKey = "") {
    const id = String(jobId ?? "").trim();

    // "0" is rejected along with "", because a job id is a positive row id and a zero means
    // the launch answered with a shape this code does not understand. Waiting on it would
    // leave the entry in the set and refresh on nothing.
    if (id === "" || id === "0") {
        return false;
    }

    pendingImports.add(id);
    const key = String(taskKey ?? "").trim();
    if (key !== "") {
        importTaskKeys.add(key);
    }

    const view = doc.defaultView;
    if (watchingImports || !view) {
        return true;
    }
    watchingImports = true;

    // The same stream desktop-notify.js reads. mercure.js redispatches every task message on
    // the window, so this needs no second subscription and works in a browser tab too.
    view.addEventListener("task-progress-event", (event) => {
        // The task payload arrives as the raw Mercure string rather than an object.
        const payload = parsePayload(/** @type {CustomEvent} */ (event)?.detail, {objectOnly: true});
        if (payload === null) {
            return;
        }

        const finished = String(payload.task_job_id ?? "").trim();
        const ofImport = importTaskKeys.has(String(payload.task_key ?? "").trim());
        if (finished === "" || finishedImports.has(finished) || !(pendingImports.has(finished) || ofImport)) {
            return;
        }
        if (!TERMINAL_STATUSES.includes(String(payload.status ?? ""))) {
            return;
        }

        finishImport(finished);
    });
    // An import that ended while live updates were down sent its end to nobody, so each one
    // still waited on is read once.
    doc.body?.addEventListener("live-updates-opened", () => {
        [...pendingImports].forEach((jobId) => followJob(jobId, () => finishImport(jobId)));
    });

    return true;
}

/**
 * Reads the table again for an import that ended, once.
 *
 * @param {string} jobId
 */
function finishImport(jobId) {
    if (finishedImports.has(jobId)) {
        return;
    }
    pendingImports.delete(jobId);
    finishedImports.add(jobId);
    refreshMediaTable("import-finished");
}

/**
 * Imports into `destinationDir` from the OS file picker rather than from a drag.
 *
 * The picker returns the same kind of paths a drop does, so the preview, the Move and Copy
 * question and the endpoint are shared. A second implementation of what happens to dropped
 * files is how the two would come to disagree about which files were about to be imported.
 *
 * The folder context menu reaches it, in the desktop shell alone. A canceled picker returns
 * nothing and this stays silent.
 *
 * @param {string} destinationDir a server-form folder path
 * @param {{folders?: boolean}} [options] picks folders rather than files
 * @returns {Promise<void>}
 */
export async function importFromPicker(destinationDir, {folders = false} = {}) {
    const invoke = host?.core?.invoke;
    if (typeof invoke !== "function" || destinationDir.trim() === "") {
        return;
    }

    let picked;
    try {
        picked = await invoke("pick_import_sources", {folders});
    } catch (error) {
        toast.error("The picker could not be opened: " + String(error?.message ?? error));

        return;
    }

    const paths = Array.isArray(picked) ? picked.filter((path) => typeof path === "string" && path !== "") : [];
    if (paths.length === 0) {
        return;
    }

    await importPathsInto(paths, destinationDir);
}

/**
 * Why files cannot be written into this folder, or "" while they can.
 *
 * An import creates files in the destination, so it is the destination's library that
 * decides. The grid's folder row is read rather than the path parsed, because the page already
 * knows which library each folder belongs to and this module does not. A destination the grid
 * holds no row of falls back to the general setting, which is what the server enforces anyway.
 *
 * @param {string} destinationPath a server-form folder path
 * @returns {string}
 */
function importRefusal(destinationPath) {
    return readOnlyReason(gridFolderRowElement(destinationPath));
}

/**
 * Imports `paths` into a folder, from any route that is not a drag.
 *
 * The picker and a clipboard paste both arrive here. Everything after the paths are known is
 * shared: the preview, the Move and Copy question and the endpoint. One place keeps the three
 * from disagreeing about what is being imported or which button is the safe one.
 *
 * @param {string[]} paths client-form paths, which the endpoint maps rather than the page
 * @param {string} destinationDir a server-form folder path. Blank means the folder on screen.
 * @param {Document} [doc]
 * @param {{cut?: boolean}} [options] whether the source cut these files. See
 *   {@link importDropped}.
 * @returns {Promise<void>}
 */
export async function importPathsInto(paths, destinationDir, doc = document, {cut = false} = {}) {
    // Nothing to import is not worth a sentence, because it is Ctrl+V on a clipboard holding
    // text, which happens constantly.
    if (paths.length === 0) {
        return;
    }

    const destination = destinationDir.trim() === ""
        ? currentFolderPath(doc)
        : destinationDir.trim();

    // Files with nowhere to put them say so. A search or filter view has no folder on screen,
    // so a paste there resolves to "" and returning in silence cannot be told apart from a
    // shortcut that is not wired up. The drop route reports the same state out loud. Only the
    // clipboard reaches this, because the picker carries its own destination.
    const refused = importRefusal(destination);
    if (refused !== "") {
        toast.error(refused + ", so no file was imported.");

        return;
    }

    if (destination === "") {
        toast.error("Open the folder you want the files in, then paste again.");

        return;
    }

    await importDropped(paths, {kind: "folder", path: destination}, {cut});
}

// Where the cursor is, and what that means.

/**
 * Returns the point the shell reported, in the CSS pixels `elementFromPoint` speaks.
 *
 * The shell sends physical pixels and can send nothing else. It converts screen coordinates
 * with `ScreenToClient`, which works in device pixels, and the factor from there to CSS pixels
 * is `devicePixelRatio`, which in a webview also carries the page zoom that the shell process
 * cannot know. The division therefore happens here.
 *
 * On a display at 100% with no zoom the ratio is 1 and this changes nothing, which is why
 * getting it wrong goes unnoticed until someone with a high-density screen tries it.
 *
 * @param {unknown} value
 * @param {{devicePixelRatio?: number}} [view]
 * @returns {number}
 */
export function toCssPixels(value, view = window) {
    const raw = Number(value);
    if (!Number.isFinite(raw)) {
        return NaN;
    }

    const ratio = Number(view?.devicePixelRatio);

    return raw / (Number.isFinite(ratio) && ratio > 0 ? ratio : 1);
}

/**
 * Where a drop lands: a folder row of the canvas grid, or the folder in view.
 *
 * @typedef {{kind: "folder"|"current", path: string}} DropTarget
 */

/**
 * Returns what a drop at this point would land in.
 *
 * A folder row of the canvas grid under the cursor, which the grid's hit test names, is the
 * target. Anything else, such as a file row, the table's background or the toolbar, means the
 * folder in view, which is what makes dropping into an open folder work without hunting for a
 * row to aim at.
 *
 * @param {unknown} physicalX
 * @param {unknown} physicalY
 * @param {Document} [doc]
 * @param {{devicePixelRatio?: number}} [view]
 * @returns {DropTarget|null} null when this page has no folder to import into
 */
export function resolveDropTarget(physicalX, physicalY, doc = document, view = window) {
    const x = toCssPixels(physicalX, view);
    const y = toCssPixels(physicalY, view);

    if (Number.isFinite(x) && Number.isFinite(y)) {
        const under = doc.elementFromPoint(x, y);
        const grid = getMediaGrid();
        const hit = grid !== null && under === grid.canvas ? grid.hitAt(x, y) : null;
        const path = hit !== null && hit.row.kind === "folder" ? String(hit.row.attrs.path ?? hit.row.id).trim() : "";
        if (path !== "") {
            return {kind: "folder", path};
        }
    }

    const current = currentFolderPath(doc);

    return current === "" ? null : {kind: "current", path: current};
}

/**
 * Returns the folder the media table is showing, in server form.
 *
 * `#path-nav-input` holds the server path rather than the displayed one, because the path bar
 * renders its crumbs separately. Reading the crumbs would hand the endpoint a client spelling
 * on any install with client mounts configured.
 *
 * @param {Document} doc
 * @returns {string}
 */
function currentFolderPath(doc) {
    const input = /** @type {HTMLInputElement|null} */ (doc.getElementById(PATH_INPUT_ID));

    return (input?.value ?? "").trim();
}

// The highlight.

/**
 * Shows where the files would go, and scrolls when the cursor asks for it.
 *
 * @param {any} payload
 * @param {Document} doc
 */
function trackDrag(payload, doc) {
    const target = resolveDropTarget(payload?.x, payload?.y, doc);

    applyDropHighlight(target, doc);
    autoScroll(toCssPixels(payload?.y), doc);
}

/**
 * Moves the highlight to `target`: the grid's folder row, or the path bar for the folder in
 * view. Null clears it.
 *
 * @param {DropTarget|null} target
 * @param {Document} [doc]
 */
export function applyDropHighlight(target, doc = document) {
    highlightGridRow(target?.kind === "folder" ? target.path : null);
    const next = target?.kind === "current" ? /** @type {HTMLElement|null} */ (doc.getElementById(PATH_BAR_ID)) : null;

    if (next === highlighted) {
        return;
    }

    highlighted?.classList.remove(DROP_TARGET_CLASS);
    highlighted = next;
    highlighted?.classList.add(DROP_TARGET_CLASS);
}

/**
 * Takes the highlight off, wherever it ended up.
 *
 * It sweeps the document rather than dropping the element it remembers, so an HTMX swap of the
 * path bar cannot leave a copy that inherited the class. A highlight left on a table nobody
 * is dragging over misstates where a drop would land.
 *
 * @param {Document} [doc]
 */
export function clearDropHighlight(doc = document) {
    highlightGridRow(null);
    highlighted = null;
    doc.querySelectorAll("." + DROP_TARGET_CLASS).forEach((element) => {
        element.classList.remove(DROP_TARGET_CLASS);
    });
}

/**
 * Moves the highlight to the canvas grid's folder row with this path, or takes it off.
 *
 * @param {string|null} path
 */
function highlightGridRow(path) {
    const grid = path === null ? null : getMediaGrid();
    if (highlightedGridRow !== null && (highlightedGridRow.grid !== grid || highlightedGridRow.path !== path)) {
        highlightedGridRow.grid.store.set(highlightedGridRow.path, {dropTarget: false});
        highlightedGridRow = null;
    }
    if (grid !== null && path !== null && highlightedGridRow === null) {
        grid.store.set(path, {dropTarget: true});
        highlightedGridRow = {grid, path};
    }
}

// Auto-scroll.

/**
 * Returns how far to scroll for a cursor at `y`, given the scroller's box.
 *
 * It reads no layout, so the edge arithmetic is testable. The cases that matter are a cursor
 * outside the box, where nothing scrolls because a drag over the sidebar does not move the
 * table, and a box shorter than two edge bands, where the nearer edge wins rather than both
 * matching.
 *
 * @param {number} y CSS pixels, relative to the viewport
 * @param {{top: number, bottom: number}} box
 * @param {number} [band]
 * @param {number} [step]
 * @returns {number} pixels to scroll, negative up, positive down, and 0 for neither
 */
export function autoScrollStep(y, box, band = EDGE_BAND, step = SCROLL_STEP) {
    if (!Number.isFinite(y) || !box) {
        return 0;
    }

    const fromTop = y - box.top;
    const fromBottom = box.bottom - y;

    if (fromTop < 0 || fromBottom < 0) {
        return 0;
    }
    if (fromTop < band && fromTop <= fromBottom) {
        return -step;
    }

    return fromBottom < band ? step : 0;
}

/**
 * @param {number} y
 * @param {Document} doc
 */
function autoScroll(y, doc) {
    const scroller = /** @type {HTMLElement|null} */ (doc.querySelector(SCROLLER));
    if (!scroller || typeof scroller.getBoundingClientRect !== "function") {
        return;
    }

    const step = autoScrollStep(y, scroller.getBoundingClientRect());
    if (step !== 0) {
        scroller.scrollTop += step;
    }
}

// Asking, then importing.

/**
 * Asks what to do with the dropped files, then queues it.
 *
 * It makes two requests and the first is required. The preview lets the question name a real
 * file count and a resolved destination, and it is where every refusal that can still be
 * acted on arrives: a folder already in the library, a name that already exists there, and a
 * batch over the cap. Asking first and failing second would put the error after the decision.
 *
 * @param {string[]} paths
 * @param {DropTarget} target
 * @param {{cut?: boolean}} [options] `cut` when the OS clipboard said the source cut these
 *                                    files, which changes what the question says and never
 *                                    what it does
 * @returns {Promise<void>}
 */
async function importDropped(paths, target, {cut = false} = {}) {
    // Asked before the preview, so nothing is built for an import that cannot land.
    const refused = importRefusal(target.path);
    if (refused !== "") {
        toast.error(refused + ", so no file was imported.");

        return;
    }

    // The preview is asked in copy mode whichever mode is chosen. The expansion, the
    // collisions and the cap are the same for both, because the mode decides only what happens
    // to the source afterwards, and asking in the mode that destroys nothing keeps a preview
    // from being the request that mattered.
    const preview = await ask(PREVIEW_URL, paths, target.path, "copy");
    if (!preview.ok) {
        toast.error(preview.error, {placement: "stack"});

        return;
    }

    const files = Number(preview.data?.files ?? 0);
    const destination = isolatePath(String(preview.data?.destination ?? forDisplay(target.path)));

    const answer = await confirmAsk({
        title: "Import Files",
        message: "Import " + countText(files, "file", "files") + " into " + destination + "?",
        variant: "primary",
        detail: describeSources(paths, files) + (cut ? " " + CUT_HINT : ""),
        // Copy is the primary button and Move the alternative after a copy or a drop. Copy
        // leaves the originals where they are, so a mis-click on the default costs disk space,
        // and the other way round it costs the files. A cut asked for a move, so Move Here is
        // the primary button then and Copy Here the alternative.
        okLabel: cut ? "Move Here" : "Copy Here",
        altOk: {label: cut ? "Copy Here" : "Move Here", variant: "secondary"},
        cancelLabel: "Cancel",
    });

    if (!answer.confirmed) {
        return;
    }

    const primary = cut ? "move" : "copy";
    const mode = answer.choice === "alt" ? (cut ? "copy" : "move") : primary;
    const launched = await ask(IMPORT_URL, paths, target.path, mode);

    // Both reports go to the corner. The last press was on the dialog's button, and the dialog
    // is closing, so a strip added to it goes with it.
    if (!launched.ok) {
        toast.error(launched.error, {placement: "stack"});

        return;
    }

    const queued = Number(launched.data?.files ?? files);
    const waiting = Number(launched.data?.waiting ?? 0);
    const work = countText(queued, "file", "files") + " into " + destination;
    if (waiting > 0) {
        // The job is queued to start after the busy files settle, so a success toast here
        // would announce a copy that is not happening yet.
        toast.info(
            countText(waiting, "file is", "files are") + " still being written, so "
            + (mode === "move" ? "moving " : "copying ") + work + " waits until "
            + (waiting === 1 ? "it has" : "they have") + " finished.",
            {placement: "stack"},
        );
    } else {
        toast.success((mode === "move" ? "Moving " : "Copying ") + work + ".", {placement: "stack"});
    }

    // The rows do not exist yet, which `pendingImports` covers. This puts them on screen
    // without anyone having to work out that the folder needs revisiting.
    watchImportJob(launched.data?.job?.job_id, document, launched.data?.job?.task_key);
}

/**
 * Returns the sentence under the question, naming what was dropped in the client's spelling.
 *
 * It names the dropped items rather than the expanded file list, because a folder of 400
 * episodes is one thing that was dragged and a 400-line dialog would hide the count that
 * matters.
 *
 * @param {string[]} paths
 * @param {number} files
 * @returns {string}
 */
function describeSources(paths, files) {
    const named = paths.slice(0, 3).map((path) => isolate(baseName(forDisplay(path)))).join(", ");
    const rest = paths.length - 3;
    const dropped = rest > 0 ? named + " and " + rest + " more" : named;

    return paths.length === files
        ? "From: " + dropped
        : "From: " + dropped + ". " + files + " files in total.";
}

/**
 * @param {string} path
 * @returns {string}
 */
function baseName(path) {
    const parts = String(path).split(/[\\/]/);

    return parts[parts.length - 1] || path;
}

// A row from this installation, dropped back into one of its own windows.

/**
 * Reads the mark the shell ferried and decides whether it belongs to this installation.
 *
 * The origin check is what the mark is for. Two installations on one machine answer on
 * different ports, and a drop from one into the other is an import, because the receiving
 * library has never seen those files and its database has no row to move. Acting on the
 * sender's row ids there would move files by id numbers that mean something else in the
 * receiving database.
 *
 * Everything here is parsed defensively. The payload crossed the OS clipboard, where another
 * process could publish the same format, so nothing in it is trusted to be present, to be the
 * right type, or to be JSON.
 *
 * @param {unknown} raw the `internal` field of a `shell://drag-drop` payload
 * @returns {{fileIds: number[], folderPaths: string[]}|null}
 */
export function internalMark(raw) {
    if (typeof raw !== "string" || raw === "") {
        return null;
    }

    let parsed;
    try {
        parsed = JSON.parse(raw);
    } catch {
        return null;
    }

    if (!parsed || parsed.origin !== window.location.origin) {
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

    return {fileIds, folderPaths};
}

/**
 * Returns how many folders and how many files in words, which is the subject of every
 * sentence below.
 *
 * Folders and files are counted separately rather than totaled as items, because two
 * different operations move them to two different outcomes: a folder keeps its name and its
 * subtree at the destination, and a file lands in the destination directly. A single total
 * would hide that at the moment the question is asked.
 *
 * @param {number} folders
 * @param {number} files
 * @returns {string}
 */
export function itemPhrase(folders, files) {
    const parts = [];
    if (folders > 0) {
        parts.push(countText(folders, "folder", "folders"));
    }
    if (files > 0) {
        parts.push(countText(files, "file", "files"));
    }

    return parts.join(" and ");
}

/**
 * Asks what the drop meant, then runs it as a move or a copy of rows the library knows.
 *
 * The question mirrors a file manager's right-drag menu, for the reason the import confirm
 * does: a drop is one gesture with two very different meanings, and guessing costs either
 * disk space or the arrangement. Move is the primary button here and Copy the alternative,
 * which is the opposite of the import dialog, and the `altOk` line below says why.
 *
 * A folder and a loose file in one drop are two launches. The endpoint decides between moving
 * folders and keeping their subtrees and moving files into the destination from one
 * `operation_mode`, and it refuses folders mode when a file id is also posted. A mixed
 * selection sent as one request therefore lands in files mode, where every file a dragged
 * folder holds is expanded into the destination, its subtree flattened and its emptied tree
 * pruned behind it. Splitting the gesture keeps each half doing what was watched.
 *
 * The two launches cannot collide, which is what makes splitting safe: folders mode writes
 * under `<destination>/<folder name>/…` and files mode writes `<destination>/<file name>`, so
 * no entry of one is an entry of the other.
 *
 * There is no preview request here, unlike the import flow. The move endpoint does its own
 * expansion and collision check and refuses with a sentence, so a preview would be a second
 * round trip for an answer that already covers it, and nothing is being read off an unknown
 * disk.
 *
 * A paste from app/tab-clipboard asks the same question. After a copy its primary button is
 * Copy Here and the alternative Move Here, the other way round from a drop.
 *
 * @param {{fileIds: number[], folderPaths: string[]}} mark
 * @param {DropTarget} target
 * @param {Document} doc
 * @param {{prefer?: "move"|"copy", title?: string}} [options] the primary button, and the title
 * @returns {Promise<"move"|"copy"|"">} what was launched, or "" for nothing
 */
async function moveInternal(mark, target, doc, {prefer = "move", title = "Move into Folder"} = {}) {
    // A folder dropped into itself leaves the gesture rather than failing it, because the
    // destination would be moved inside the thing being moved. Only that folder leaves, so a
    // drag of three folders onto one of them still moves the other two. A file landing where
    // it already is is a collision the endpoint names, and so is a folder dropped into its own
    // subfolder, which the endpoint refuses with a sentence for the typed-destination dialog
    // as well.
    const folderPaths = mark.folderPaths.filter((path) => path !== target.path);
    const fileIds = mark.fileIds;
    if (folderPaths.length === 0 && fileIds.length === 0) {
        return "";
    }

    const destination = isolatePath(forDisplay(target.path));
    const other = prefer === "copy" ? "move" : "copy";
    const buttonLabel = {move: "Move Here", copy: "Copy Here"};
    const subject = itemPhrase(folderPaths.length, fileIds.length);

    const answer = await confirmAsk({
        title,
        message: "Put " + subject + " into " + destination + "?",
        variant: "primary",
        detail: "These are already in your library, so moving them keeps their history, "
            + "artwork, and metadata.",
        okLabel: buttonLabel[prefer],
        // Move is primary here and Copy is the alternative, which is the opposite of the
        // import dialog. Dragging a row onto a folder inside the library asks for it to be put
        // there, and a copy would leave the original where it was and give two of everything.
        // In the import case the originals are files outside the library, so the safe default
        // flips.
        altOk: {label: buttonLabel[other], variant: "secondary"},
        cancelLabel: "Cancel",
    });

    if (!answer.confirmed) {
        return "";
    }

    const copying = (answer.choice === "alt" ? other : prefer) === "copy";
    const url = copying ? INTERNAL_COPY_URL : INTERNAL_MOVE_URL;

    // `operation_mode` is always sent rather than left to the endpoint's fallback. That
    // fallback reads no posted files and at least one folder as folders mode, which is right
    // for a folder-only drop, and one stray file id flips the request into files mode and the
    // flattening above. Saying which one is meant costs a field.
    const launches = [];
    if (folderPaths.length > 0) {
        launches.push({mode: "folders", folders: folderPaths.length, files: 0, fields: {
            file_ids: [],
            folder_paths: folderPaths,
        }});
    }
    if (fileIds.length > 0) {
        launches.push({mode: "files", folders: 0, files: fileIds.length, fields: {
            file_ids: fileIds,
            folder_paths: [],
        }});
    }

    const results = [];
    for (const launch of launches) {
        // The launches run one after the other rather than together, because they are two task
        // launches against one queue and a failure reported beside a success is easier to word
        // when the second request was made knowing how the first went.
        results.push({launch, result: await submitInternal(url, launch, target.path)});
    }

    const launched = results.filter((entry) => entry.result.ok);
    const refused = results.filter((entry) => !entry.result.ok);

    // This is the event the dialog's own HX-Trigger raises, so the table catches up through
    // the one handler that knows how: context-menus.js removes the moved rows and puts a
    // progress note in the actions bar. Reimplementing that here would be a second thing to
    // keep in step with a task whose outcome arrives later on its own channel.
    //
    // There is one event per launch, carrying that launch's own rows. The folders launch names
    // the folder roots and the files launch names the file ids, so each removes what it
    // started.
    for (const entry of launched) {
        doc.body.dispatchEvent(new CustomEvent(copying ? "ctx:pathCopied" : "ctx:pathMoved", {
            detail: entry.result.detail,
            bubbles: false,
        }));
    }

    if (launched.length > 0) {
        const going = itemPhrase(
            launched.reduce((total, entry) => total + entry.launch.folders, 0),
            launched.reduce((total, entry) => total + entry.launch.files, 0),
        );
        toast.success(
            (copying ? "Copying " : "Moving ") + going + " into " + destination + ".",
        );
    }

    if (refused.length > 0) {
        // A half that was refused says so even when the other half went. Reporting the success
        // alone would leave someone watching for folders that were never going to move, which
        // is the silence `submitInternal` prevents one level down.
        const reasons = refused.map((entry) => entry.result.error).join(" ");
        toast.error(
            launched.length > 0 ? "Part of that could not be done. " + reasons : reasons,
        );
    }

    if (launched.length === 0) {
        return "";
    }
    return copying ? "copy" : "move";
}

/**
 * Asks whether to put rows this installation copied or cut into a folder, and launches the
 * move or the copy. app/tab-clipboard's paste runs it.
 *
 * @param {{fileIds: number[], folderPaths: string[]}} mark
 * @param {string} destinationPath the folder in server form
 * @param {"move"|"copy"} prefer the primary button
 * @param {Document} [doc]
 * @returns {Promise<"move"|"copy"|"">} what was launched, or "" for nothing
 */
export function pasteRowsInto(mark, destinationPath, prefer, doc = document) {
    return moveInternal(mark, {kind: "folder", path: destinationPath}, doc, {prefer, title: "Paste into Folder"});
}

/**
 * Posts to a move or copy dialog endpoint and reads its two answers.
 *
 * Success is a header, with the moved files in a JSON body, and a refusal is HTML with a 200. These endpoints
 * were built for HTMX, which reads `HX-Trigger-After-Swap` on success and swaps the returned
 * dialog markup on a failure, so a plain `response.ok` check would read every refusal as a
 * success and leave someone watching for files that were never going to move.
 *
 * It always resolves, for the reason `ask()` does: a throw would land in a discarded promise
 * and the drop would appear to do nothing.
 *
 * @param {string} url
 * @param {{mode: string, fields: {file_ids: number[], folder_paths: string[]}}} launch
 * @param {string} destinationPath
 * @returns {Promise<{ok: boolean, error: string, detail?: any}>}
 */
async function submitInternal(url, launch, destinationPath) {
    let response;
    try {
        response = await postJson(url, {
            ...launch.fields,
            operation_mode: launch.mode,
            destination_path: destinationPath,
        });
    } catch (error) {
        return {ok: false, error: "That could not be requested: " + String(error?.message ?? error)};
    }

    const trigger = response.headers.get("HX-Trigger-After-Swap");
    if (response.ok && trigger) {
        let parsed = null;
        try {
            parsed = JSON.parse(trigger);
        } catch {
            // This app writes the header and it is well formed, and a malformed one costs the
            // row refresh rather than the operation, which has already been launched.
        }

        const event = parsed?.["ctx:pathMoved"] ? "ctx:pathMoved" : "ctx:pathCopied";
        const run = parsed?.[event] ?? {};
        // The files and folders a move acts on come in the body, which app/htmx-trigger-body
        // describes.
        const names = response.headers.get(TRIGGER_BODY_HEADER);
        const detail = names ? detailWithRows(event, run, names, await response.text()) : run;

        return {ok: true, error: "", detail};
    }

    // The refusal is inside the dialog markup, in the element the dialog uses to show it.
    let reason = "";
    try {
        const html = await response.text();
        const parsed = new DOMParser().parseFromString(html, "text/html");
        reason = (parsed.querySelector(".inline-status--error")?.textContent || "").trim();
    } catch {
        // Fall through to the generic sentence below.
    }

    return {
        ok: false,
        // The operation is not named, because the same function carries the copy and naming
        // the wrong one in the only sentence available is worse than naming none.
        error: reason !== "" ? reason : "That was refused (HTTP " + response.status + ").",
    };
}

/**
 * Posts a drop to one of the two import endpoints and reads the answer the same way for both.
 *
 * It always resolves. A network failure, an HTML error page and a 400 with a sentence all
 * reach the caller as `{ok: false, error}`, because a throw here would land in a discarded
 * promise and the drop would appear to do nothing.
 *
 * @param {string} url
 * @param {string[]} sources
 * @param {string} destinationDir
 * @param {"move"|"copy"} mode
 * @returns {Promise<{ok: boolean, error: string, data?: any}>}
 */
async function ask(url, sources, destinationDir, mode) {
    const response = await requestJson(url, {json: {sources, destination_dir: destinationDir, mode}});

    // A response with no JSON body is still a status worth reporting.
    const payload = response.data;

    if (response.ok && payload?.ok) {
        return {ok: true, error: "", data: payload.data};
    }

    return {
        ok: false,
        error: response.status === 0 ? response.message : extractErrorMessage(payload, "The import was refused (HTTP " + response.status + ")."),
    };
}
