/**
 * Dragging files out of the media table to other programs, through TabularrShell.exe.
 *
 * A left drag hands the shell the rows the browser offers on `dragstart`, and a right drag,
 * which the browser never reports, is recognized here from raw mouse events. Either one
 * becomes a real OS drag carrying client-form paths, plus a mark that lets a drop back into
 * one of this app's own windows move the rows rather than import them. drop-import.js is the
 * inbound half.
 *
 * It does nothing in a browser. desktop-shell.js hands {@link installDragOut} the shell's
 * API, and every listener below checks for it, because a document-level listener outlives
 * the handle it was installed for.
 *
 * On the canvas grid a drag starts on the canvas, and carries a copy of the row under the
 * press that app/grid-row-element builds, so the rules below read it as they read a table row.
 */

import {formatCount} from "app/count-formatter";
import {forClientOs} from "app/client-paths";
// A drop that moved files changed the folder on screen, so the table is asked again.
import {refreshMediaTable} from "app/filters";
// A drag that starts on an unchecked row makes it the selection. It goes through the model
// rather than the DOM, because `.is-selected` renders appState and a class set by hand is
// wiped by the next applyModelToDom().
import {
    applyModelToDom,
    clearAll,
    deriveFolderCheckboxState,
    rowIdOf,
} from "app/selection-model";
// A drag carries the whole selection, which the model holds and the DOM does not.
import {commandKey} from "app/key-caps";
import {SELECTION_PATHS_MAX, fileCount, rootsAmong, selectionEntries} from "app/selection-paths";
import {appState} from "app/state";
// The drag highlights the row it carries without checking it. See focusOnlyThisRow().
import {focusRowKey} from "app/row-focus";
// The canvas grid has no row elements, so a drag from it carries a copy of the row pressed.
import {gridRowElement, rowElementFocusKey} from "app/grid-row-element";
import {getMediaGrid} from "app/media-grid";
import {toast} from "app/toast";

/** @type {any} The shell's API object, or null in a browser. */
let host = null;

/**
 * Whether the shell is the macOS window, whose drag already shows how many files it carries,
 * so the badge draws a page instead of the count. desktop-shell.js sets it once the shell
 * answers. @type {boolean}
 */
let macHost = false;

/**
 * Tells the module which OS the shell runs on, as `shell_info` reports it, such as `macos`.
 *
 * @param {unknown} platform
 */
export function setDragPlatform(platform) {
    macHost = platform === "macos";
}

/**
 * Wires the drag-out gestures to the shell.
 *
 * It installs nothing without a handle that can invoke, and it clears the one it held, so
 * listeners installed for an earlier handle stop acting.
 *
 * @param {any} tauri `window.__TAURI__`, or null/undefined in a browser tab.
 * @param {Document} [doc]
 * @returns {boolean} Whether a shell was there to wire to.
 */
export function installDragOut(tauri, doc = document) {
    if (!tauri || !tauri.core || typeof tauri.core.invoke !== "function") {
        host = null;

        return false;
    }

    host = tauri;

    installDragArming(doc);
    installRightDrag(doc);
    installDragStart(doc);

    return true;
}

/** Resets the module between tests. The app does not call it. */
export function resetDesktopDragForTests() {
    host = null;
    macHost = false;
    armedRow = null;
    armedGridRow = null;
    rightDrag = null;
    swallowNextContextMenu = false;
}

/**
 * Returns what a drag from `row` carries, or a sentence saying why it carries nothing.
 *
 * Dragging a row that is part of the current selection drags the whole selection, and
 * dragging one that is not drags that row alone, which is what a file manager does. A folder
 * is included, because the OS drag formats carry a directory as a first-class item and
 * dropping one moves or copies the whole tree.
 *
 * The selection is read from the model rather than from the checked rows, which are the few
 * blocks the grid holds. The drag has to start while the button is held, so there is no
 * time to ask the server for a path the page lacks. A selection holding such an id, as after
 * select all, is refused and the refusal names Ctrl+C, which can ask. So is a selection past
 * `SELECTION_PATHS_MAX`. A drag never carries part of the selection.
 *
 * @param {HTMLElement} row the row the drag started on
 * @returns {{entries: import("app/selection-paths").SelectionEntry[], refusal: string}}
 */
function dragEntriesFor(row) {
    const own = serverPathOf(row);
    if (own === "") {
        return {entries: [], refusal: ""};
    }

    const ownEntry = {path: own, id: isFolderRow(row) ? null : rowIdOf(row)};
    if (!isInSelection(row)) {
        return {entries: [ownEntry], refusal: ""};
    }

    const {entries, unknownIds} = selectionEntries();
    const count = entries.length + unknownIds.length;
    if (count > SELECTION_PATHS_MAX) {
        return {
            entries: [],
            refusal: `The selection has ${fileCount(count)}, more than the `
                + `${formatCount(SELECTION_PATHS_MAX)} a drag carries, so nothing was dragged. `
                + "Select fewer files.",
        };
    }
    if (unknownIds.length > 0) {
        return {
            entries: [],
            refusal: `${fileCount(unknownIds.length)} in the selection ${unknownIds.length === 1 ? "is" : "are"} `
                + `not loaded in the table, so nothing was dragged. Use ${commandKey()}+C or ${commandKey()}+X to copy or move `
                + "the whole selection.",
        };
    }

    // The pressed row is in the selection, and adding it again costs nothing. It covers a
    // row that select all checked after its id list was fetched, which the model lists by
    // `selectAllMatching` alone.
    return {entries: rootsAmong(entries.concat([ownEntry])), refusal: ""};
}

/**
 * Returns the client-form paths a drag from `row` carries, and why it carries none.
 *
 * @param {HTMLElement} row the row the drag started on
 * @returns {{paths: string[], refusal: string}}
 */
export function dragPathsFor(row) {
    const {entries, refusal} = dragEntriesFor(row);

    return {paths: entries.map((entry) => forClientOs(entry.path)), refusal};
}

/**
 * Says whether the model has `row` selected, which is what `.is-selected` renders.
 *
 * A folder counts when it or a folder above it is selected, the same derivation that
 * checks its checkbox.
 *
 * @param {HTMLElement} row
 * @returns {boolean}
 */
function isInSelection(row) {
    if (isFolderRow(row)) {
        return deriveFolderCheckboxState(serverPathOf(row)) === "checked";
    }

    const id = rowIdOf(row);

    return id !== null && (appState.selectAllMatching || appState.selectedRowIds.has(id));
}

/**
 * A folder row carries `data-path` and no row id; a media row is the other way around.
 *
 * @param {HTMLElement} row
 * @returns {boolean}
 */
function isFolderRow(row) {
    const id = Number(row.getAttribute("data-row-id"));

    return !(Number.isInteger(id) && id > 0);
}

/**
 * Returns the path as the server spells it, untranslated.
 *
 * @param {HTMLElement} row
 * @returns {string}
 */
function serverPathOf(row) {
    return (row.getAttribute("data-file-path") || row.getAttribute("data-path") || "").trim();
}

/**
 * Highlights the row a drag is carrying, without checking its checkbox.
 *
 * The highlight and the checkbox are two different things, and this is the one that is not
 * the checkbox. `.is-focused` in row-focus.js says the row is what the next action is about,
 * while `.is-selected` is checkbox truth that `applyModelToDom()` derives from `appState`.
 * Pressing a row to drag it is not a check, so it checks nothing. Checking it instead arms
 * multi-select on the row and the action bar, the master checkbox and every bulk action then
 * read a selection nobody made.
 *
 * The rows checked before still have to go, which is why this clears the model rather than
 * moving the focus alone. `dragPathsFor()` reads the model to decide what a drag carries,
 * so anything left checked is a set the gesture is not carrying, and a table showing five
 * rows checked while the drag carries a sixth is the result. The clear goes through the
 * model rather than by removing a class, because `.is-selected` renders `appState` and a
 * class removed by hand comes back on the next `applyModelToDom()` while the action bar goes
 * on reading the old selection.
 *
 * A row already in the selection is left alone, which is the other half of the rule:
 * dragging one of five checked rows drags all five. `dragPathsFor()` reads the same
 * distinction, and the two agree, because this runs first and acts only on a row the
 * selection did not contain.
 *
 * @param {HTMLElement} row
 */
function focusOnlyThisRow(row) {
    if (isInSelection(row)) {
        return;
    }

    clearAll();

    // No `propagateFolders`, because nothing is selected any more and there is nothing to
    // push down into a newly loaded row. Passing true would rematerialize what was just
    // cleared if the model were not empty.
    applyModelToDom();

    focusRowKey(rowElementFocusKey(row));
}

/**
 * Returns the mark that says these are this app's own rows, for a drop back into one of its
 * own windows.
 *
 * It carries ids and server paths rather than the client paths the drag carries. The
 * CF_HDROP beside it is for the OS and is in client form, such as a mapped drive, while
 * everything here is for the server, which knows a row by its database id and a folder by
 * the path it stored. Sending the client form back would ask the server about paths it has
 * never heard of. client-paths.js says why a translated path never reenters a request.
 *
 * The origin is `window.location.origin`, which is what keeps a second installation's window
 * from being taken for one of these. Two installs on one machine answer on different ports,
 * so a drop from one into the other has a different origin and falls through to the import
 * flow, and those files are foreign media as far as the receiving library is concerned. Two
 * windows of the same install share an origin, which is the case that has to work.
 *
 * The entries are already folded by `rootsAmong()`, and that decides the outcome here: a
 * folder's own file ids arriving beside it make the endpoint choose files mode and flatten
 * the folder's subtree into the destination. See moveInternal in drop-import.js.
 *
 * It returns null when nothing carried has an id or a folder path. The drag can still leave
 * for another program and arrives back unmarked, which reads as an import.
 *
 * @param {import("app/selection-paths").SelectionEntry[]} entries
 * @returns {string|null}
 */
function internalDragMark(entries) {
    /** @type {number[]} */
    const fileIds = [];
    /** @type {string[]} */
    const folderPaths = [];

    for (const entry of entries) {
        // A media row. The server knows it by id, which survives a rename or a move.
        if (entry.id !== null) {
            if (!fileIds.includes(entry.id)) {
                fileIds.push(entry.id);
            }
            continue;
        }

        // A folder. There is no id, so the server takes the path it stored, untranslated.
        if (!folderPaths.includes(entry.path)) {
            folderPaths.push(entry.path);
        }
    }

    if (fileIds.length === 0 && folderPaths.length === 0) {
        return null;
    }

    return JSON.stringify({
        origin: window.location.origin,
        fileIds,
        folderPaths,
    });
}

/**
 * Returns the reply channel the drag command answers on.
 *
 * `onEvent` is mandatory, and omitting it shows as nothing at all. It is declared as
 * `Channel<DragOutcome>` rather than `Option<Channel<…>>`, so leaving it out fails while
 * Tauri is still deserializing the command's arguments, before any drag code runs. The
 * invoke rejects, no drag image appears, no cursor changes, and nothing is logged, so the
 * gesture reads as a drag that does not work rather than as an error. The drag outlives the
 * invoke, because the command returns as soon as the gesture is dispatched, so how it ended
 * can only come back this way.
 *
 * `core.Channel` is the supported way to build one. The fallback speaks the wire contract
 * Tauri's own bundled binding uses, a `toJSON()` of `__CHANNEL__:<callback id>`, so a webview
 * that exposes the internals but not the class still gets a working drag.
 *
 * @param {(outcome: any) => void} onOutcome
 * @returns {object|null} null when this webview can carry no channel
 */
function dragChannel(onOutcome) {
    const ChannelClass = host?.core?.Channel;
    if (typeof ChannelClass === "function") {
        const channel = new ChannelClass();
        channel.onmessage = onOutcome;

        return channel;
    }

    const internals = host?.internals ?? globalThis.__TAURI_INTERNALS__;
    if (typeof internals?.transformCallback !== "function") {
        return null;
    }

    const id = internals.transformCallback((payload) => onOutcome(payload?.message ?? payload));

    return {toJSON: () => `__CHANNEL__:${id}`};
}

/**
 * The two outcomes from `drag_out.rs` the page acts on.
 *
 * The shell sends four: `dropped`, `moved`, `canceled` and `failed`. `dropped` and `canceled`
 * need no reaction, because a completed copy is the drop target's business and a cancel is
 * the person's, and a toast for either would fire on a gesture people make constantly.
 *
 * `failed` is reported, because otherwise it arrives as a closed window rather than a
 * sentence. `moved` changes the world behind the app's back, and the handler says why silence
 * there would leave the library describing files that are no longer where it says they are.
 *
 * These strings cross into Rust's serde. Renaming one on either side stops the page reacting
 * and says nothing, so
 * AppStartSurfaceDeploymentTest::testTheDragOutcomeVocabularyMatchesOnBothSides gates both
 * sides.
 */
const DRAG_FAILED = "failed";
const DRAG_MOVED = "moved";

/**
 * Which button the gesture is on, in the words `DragButton` deserializes from.
 *
 * This decides whether a drop may move the person's files. `left` offers the drop target a
 * copy alone, and `right` offers copy, move and link, which is what makes a file manager put
 * up its own menu of them. Neither side of the bridge has a default, because a page that
 * forgot to say would otherwise have one of the two chosen for it and one of them relocates
 * a real library file.
 */
const DRAG_LEFT = "left";
const DRAG_RIGHT = "right";

/**
 * Starts a real OS drag carrying those files.
 *
 * The shell owns this drag. `tauri-plugin-drag` canonicalized every path, which turns a
 * network path into a `\\?\UNC\…` spelling the shell cannot resolve, and then unwrapped the
 * failure, closing the window for every file in a library that lives on a NAS.
 * docs/DESKTOP.md "Drag out" has the account.
 *
 * @param {string[]} paths
 * @param {string} button DRAG_LEFT or DRAG_RIGHT. The constants say what rides on it.
 * @param {string|null} [internal] a JSON mark saying these are this app's own rows, carried
 *                                 in a private clipboard format so a drop back into one of
 *                                 its own windows is a move rather than an import. The shell
 *                                 only ferries it. See `internalDragMark()`.
 * @param {(outcome: any) => void} [onOutcome] told how the drag ended: dropped, moved,
 *                                             canceled or failed. Only moved and failed
 *                                             are acted on.
 * @returns {Promise<void>}
 */
export async function startNativeDrag(paths, button, internal = null, onOutcome = () => {}) {
    if (!host || paths.length === 0) {
        return;
    }

    // Checked here rather than left to serde, because the two failures look nothing alike.
    // `button` is not optional in Rust, so an omitted or misspelled one fails while Tauri is
    // still deserializing the command's arguments, before any drag code runs, with no drag
    // image, no cursor change and nothing logged. Throwing here turns that into the caller's
    // toast.
    if (button !== DRAG_LEFT && button !== DRAG_RIGHT) {
        throw new Error(`A drag has to say which button started it, not "${button}".`);
    }

    const channel = dragChannel(onOutcome);
    if (channel === null) {
        throw new Error("The drag needs a reply channel and this webview offers none.");
    }

    // The function is async, so a throw becomes a rejection. Building the badge touches the
    // canvas API, and in a plain function a throw would escape the caller's `.catch()` and
    // leave the dragstart handler, where nothing is watching for it.
    return host.core.invoke("start_native_drag", {
        paths,
        button,
        badge: dragBadge(paths.length),
        internal,
        onEvent: channel,
    });
}

/** The logo's slate, oklch(0.375 0.021 251), as the canvas takes it. */
const BADGE_SLATE = "#39424c";

/**
 * Draws a white page with a folded corner in the middle of the badge, and a second page
 * behind it, half faded, when the drag carries several files.
 *
 * @param {CanvasRenderingContext2D} pen
 * @param {number} size the badge's width and height
 * @param {boolean} several
 */
function drawBadgePages(pen, size, several) {
    const width = 22;
    const height = 28;
    const fold = 7;
    const page = (/** @type {number} */ x, /** @type {number} */ y) => {
        pen.beginPath();
        pen.moveTo(x, y);
        pen.lineTo(x + width - fold, y);
        pen.lineTo(x + width, y + fold);
        pen.lineTo(x + width, y + height);
        pen.lineTo(x, y + height);
        pen.closePath();
        pen.fill();
    };
    const x = Math.round((size - width) / 2) - (several ? 2 : 0);
    const y = Math.round((size - height) / 2) + (several ? 2 : 0);
    if (several) {
        pen.fillStyle = "rgba(255, 255, 255, 0.45)";
        page(x + 5, y - 5);
        pen.fillStyle = BADGE_SLATE;
        pen.fillRect(x - 1, y - 1, width + 2, height + 2);
    }
    pen.fillStyle = "#ffffff";
    page(x, y);
    pen.fillStyle = "#c3c8cf";
    pen.beginPath();
    pen.moveTo(x + width - fold, y);
    pen.lineTo(x + width - fold, y + fold);
    pen.lineTo(x + width, y + fold);
    pen.closePath();
    pen.fill();
}

/**
 * Returns a small badge showing how many files are being dragged, as raw pixels.
 *
 * It is the logo's slate rounded square, the ground of the app icon in every theme, because
 * it sits on the desktop rather than on the page. macOS counts the files on the drag itself,
 * so there the square holds a page, or a stack of two for several files, instead of a number.
 *
 * The pixels are raw RGBA rather than a PNG. The shell feeds them to `CreateBitmap` after
 * premultiplying them, so neither side encodes, decodes or sniffs an image format. A 64 by 64
 * badge is about 16 KB of JSON.
 *
 * It returns null rather than throwing where there is no canvas, such as jsdom or an unusual
 * webview. The badge is decoration and the drag starts without it.
 *
 * @param {number} count
 * @returns {{width: number, height: number, rgba: number[]}|null}
 */
function dragBadge(count) {
    const size = 64;
    const canvas = document.createElement("canvas");
    canvas.width = size;
    canvas.height = size;

    const pen = canvas.getContext("2d");
    if (!pen) {
        return null;
    }

    pen.fillStyle = BADGE_SLATE;
    if (typeof pen.roundRect === "function") {
        pen.beginPath();
        pen.roundRect(4, 4, size - 8, size - 8, 12);
        pen.fill();
    } else {
        // Rounded corners are not worth failing a drag over on an older webview.
        pen.fillRect(4, 4, size - 8, size - 8);
    }

    if (macHost) {
        drawBadgePages(pen, size, count > 1);
    } else {
        pen.fillStyle = "#ffffff";
        // A canvas takes no CSS, so the interface font is read from its token.
        const family = getComputedStyle(document.documentElement).getPropertyValue("--font-ui").trim();
        pen.font = `600 26px ${family || "sans-serif"}`;
        pen.textAlign = "center";
        pen.textBaseline = "middle";
        pen.fillText(String(count), size / 2, size / 2);
    }

    let pixels;
    try {
        pixels = pen.getImageData(0, 0, size, size).data;
    } catch {
        // A tainted or unreadable canvas is no reason to refuse the drag.
        return null;
    }

    // Array.from, because a Uint8ClampedArray serializes to `{"0":…}` over IPC, which serde
    // reads as a map and rejects for a Vec<u8>.
    return {width: size, height: size, rgba: Array.from(pixels)};
}

/** The canvas armed for dragging, so it can be disarmed again. @type {HTMLElement|null} */
let armedRow = null;

/**
 * The copy of the canvas grid's row a press armed the canvas for, which its `dragstart`
 * carries. @type {HTMLElement|null}
 */
let armedGridRow = null;

/**
 * Returns the row a press landed on: a copy of the canvas grid's file or folder row under the
 * pointer.
 *
 * The canvas is one element for every row, so the row comes from the grid's hit test of the
 * press rather than from the element pressed.
 *
 * @param {MouseEvent} event
 * @returns {{row: HTMLElement, element: HTMLElement}|null} the row, and the canvas a left drag
 *     starts on
 */
function pressedRow(event) {
    const target = /** @type {HTMLElement|null} */ (event.target);
    const grid = getMediaGrid();
    if (grid === null || target !== grid.canvas) {
        return null;
    }
    const hit = grid.hitAt(event.clientX, event.clientY);
    if (hit === null || (hit.row.kind !== "file" && hit.row.kind !== "folder")) {
        return null;
    }
    return {row: gridRowElement(grid, hit.row), element: grid.canvas};
}

/**
 * Makes the canvas draggable when a press lands on a row, moments before a drag would begin.
 *
 * A canvas is not draggable, and on it `dragstart` never fires and the browser falls back to
 * its default gesture. It is a drag that was never a drag rather than one that reports an
 * error, and it looks like the native handoff failing. The attribute is set on mousedown, and
 * the browser reads draggability when the gesture starts, which is after this handler has
 * run. The copy of the row under the press is what the canvas's `dragstart` carries. A press
 * off a row disarms it, so a drag from the canvas's empty part starts nothing.
 *
 * @param {Document} doc
 */
function installDragArming(doc) {
    doc.addEventListener("mousedown", (event) => {
        // The listener outlives the handle it was installed for, so a page that lost its
        // shell stops arming the canvas.
        if (!host) {
            return;
        }

        const pressed = pressedRow(event);
        const element = pressed?.element ?? null;

        if (armedRow && armedRow !== element) {
            armedRow.removeAttribute("draggable");
        }

        armedRow = element;
        armedGridRow = pressed?.row ?? null;

        if (element) {
            element.setAttribute("draggable", "true");
        }
    });
}

// The right drag, which is the only way to offer Move.

/**
 * `event.button` for the secondary button, and `event.buttons` for the same button held.
 *
 * They are two numbering schemes on two properties of the same event, and both are 2 here by
 * coincidence. `button` is an index, where 0 is primary, 1 middle and 2 secondary, and
 * `buttons` is a bit field, where 1 is primary, 2 secondary and 4 middle. One constant for
 * both would be wrong the moment either is used for another button.
 *
 * Both are logical, so on a machine with the mouse buttons swapped the secondary button is
 * the physical left one and everything below is right about it. The shell does not map this
 * back to a physical VK constant. See the latch in `DropSource`.
 */
const SECONDARY_BUTTON = 2;
const SECONDARY_BUTTON_HELD = 2;

/**
 * How far the pointer travels before a held secondary button is a drag rather than a click.
 *
 * Without a threshold every right-click becomes a drag and the context menu, which is how
 * most of this table is operated, becomes unreachable. Windows' own figure is `SM_CXDRAG`, 4
 * px by default, and 5 px is that with a pixel of room.
 */
const RIGHT_DRAG_SLOP = 5;

/** A secondary-button press on a row that has not moved far enough yet. @type {{row: HTMLElement, x: number, y: number}|null} */
let rightDrag = null;

/** Whether the context menu that follows a right drag should be swallowed. */
let swallowNextContextMenu = false;

/**
 * Recognizes a secondary-button drag, which the browser does not.
 *
 * `dragstart` never fires for the secondary button, so the HTML5 path the left drag rides on
 * does not exist here: there is no event to intercept and no `draggable` attribute that
 * would produce one. The gesture is assembled out of raw mouse events, being a press, a
 * movement past the slop, and then a direct call into the shell. That works because
 * `DoDragDrop` captures the mouse itself and never needed the browser's drag machinery.
 *
 * The context menu is headed off too. A right press that turns into a drag does not also
 * open the menu when the button comes up. Windows raises the menu on release, so the order is
 * a press, a move, a drag, a release and then the contextmenu event, and the flag set when
 * the drag starts is still standing when the menu tries to open. The listener is in the
 * capture phase, because context-menus.js listens on `document` in the bubble phase, capture
 * at the document runs first, and `stopPropagation()` there keeps the event from reaching
 * it.
 *
 * WebKitGTK raises the menu on the press rather than on the release. A menu asked for while a
 * press is still pending therefore ends the gesture, and the menu is what that press becomes.
 * The Linux window has no right drag for that reason.
 *
 * @param {Document} doc
 */
function installRightDrag(doc) {
    doc.addEventListener("mousedown", (event) => {
        // Cleared on every press rather than on a secondary one alone. A flag left standing
        // would eat the next right-click, which looks like the context menu not opening. A
        // fresh press is proof the previous gesture is over.
        swallowNextContextMenu = false;
        rightDrag = null;

        if (!host || event.button !== SECONDARY_BUTTON) {
            return;
        }

        const pressed = pressedRow(event);
        if (!pressed) {
            return;
        }

        rightDrag = {row: pressed.row, x: event.clientX, y: event.clientY};
    });

    doc.addEventListener("mousemove", (event) => {
        if (!rightDrag) {
            return;
        }

        // The button came up somewhere this listener never saw, because a menu or another
        // window took the release. Whatever this movement is, it is not the pending drag.
        if ((event.buttons & SECONDARY_BUTTON_HELD) === 0) {
            rightDrag = null;

            return;
        }

        const far = Math.abs(event.clientX - rightDrag.x) >= RIGHT_DRAG_SLOP
            || Math.abs(event.clientY - rightDrag.y) >= RIGHT_DRAG_SLOP;
        if (!far) {
            return;
        }

        const {row} = rightDrag;
        rightDrag = null;

        // Claimed before the drag is attempted, and left claimed even when there turns out to
        // be nothing to drag, because the motion was a drag and a menu on release would be a
        // surprise either way.
        swallowNextContextMenu = true;

        beginDrag(row, DRAG_RIGHT);
    });

    doc.addEventListener("mouseup", () => {
        rightDrag = null;
    });

    doc.addEventListener("contextmenu", (event) => {
        rightDrag = null;

        if (!swallowNextContextMenu) {
            return;
        }

        swallowNextContextMenu = false;
        event.preventDefault();
        event.stopPropagation();
    }, true);
}

/**
 * Hands one row's paths to the OS and reports what the person needs to know.
 *
 * Both gestures share it, the left drag the browser hands over through `dragstart` and the
 * right drag this module recognizes itself, so the reporting below cannot drift between
 * them.
 *
 * @param {HTMLElement} row
 * @param {string} button DRAG_LEFT or DRAG_RIGHT.
 * @returns {boolean} Whether the gesture was taken, to drag or to refuse with a toast.
 */
function beginDrag(row, button) {
    // Without a shell there is no gesture. It is checked here rather than left to
    // `startNativeDrag`'s own guard, because the line below changes the selection. Reaching
    // it in a browser tab would rearrange what is checked and then start no drag. The Ctrl+N
    // listener in desktop-shell.js guards for the same reason: a document-level handler
    // outlives the module's state.
    if (!host) {
        return false;
    }

    // Dragging a row that is not in the selection drops whatever was checked and highlights
    // the row being carried. Otherwise the rows checked before stay lit while a different file
    // is dragged, so the table says one thing and the gesture does another. It highlights
    // rather than checks it, which the function covers.
    //
    // It runs here rather than on mousedown. A press is not yet a drag: pressing an
    // unselected row and releasing without moving is a click, whose own handler decides what
    // the selection becomes, with Ctrl and Shift meaning what they always mean. Changing it
    // at press time would take that decision from the click handler and make Ctrl-click
    // behave differently in the desktop app than in a browser tab. By the time this runs the
    // gesture is committed, because `dragstart` has fired or the right-drag threshold is
    // crossed.
    focusOnlyThisRow(row);

    const {entries, refusal} = dragEntriesFor(row);
    if (refusal !== "") {
        // Taken rather than left to the browser, whose own drag would carry the row's HTML.
        toast.error(refusal);

        return true;
    }
    if (entries.length === 0) {
        return false;
    }

    const paths = entries.map((entry) => forClientOs(entry.path));
    const internal = internalDragMark(entries);

    // A drag that never starts is reported, and it can fail in two places.
    //
    // A cancel is the person's own doing and says nothing. Everything else is reported,
    // because left quiet it cannot be told apart from a table that cannot be dragged.
    //
    // A rejected invoke is the gesture refused before it began, such as a path that is not
    // absolute, a webview with no channel, or a button this side would not vouch for. A
    // `failed` outcome arrives later on the channel, once the shell has tried, such as a file
    // the OS cannot resolve or a COM call that would not start. The second one closes the
    // window otherwise, so it earns a toast as much as the first.
    startNativeDrag(paths, button, internal, (outcome) => {
        // WebKitGTK goes on extending its text selection until the native drag takes the
        // pointer, so the selection cleared at `dragstart` is cleared again here.
        row.ownerDocument.getSelection()?.removeAllRanges();

        if (outcome?.outcome === DRAG_FAILED) {
            toast.error(outcome.detail || "The drag could not be completed.");

            return;
        }

        if (outcome?.outcome === DRAG_MOVED) {
            announceMove(paths.length);
        }
    }).catch((error) => {
        toast.error("Could not start the drag: " + String(error?.message ?? error));
    });

    return true;
}

/**
 * Says that the files are not where the library still thinks they are.
 *
 * The app cannot fix this by itself. A drop target that answered with a move has relocated
 * the files, the rows describing them are stale, and rerunning the table query rereads the
 * same stale rows. Only a scan reconciles the library with the disk, and starting one unasked
 * is minutes of work nobody asked for, so this says what happened and names what fixes it.
 *
 * @param {number} count
 */
function announceMove(count) {
    const subject = count === 1
        ? "That file was moved out of its folder"
        : `Those ${formatCount(count)} files were moved out of their folders`;

    // The corner, not the last-pressed control. The gesture that got here is a drag, whose
    // pointerdown landed on the row being dragged rather than on anything this answers.
    toast.info(`${subject}. Run Scan & Update so the library catches up.`, {placement: "stack"});

    // The row is now wrong on screen, and asking the server again fixes that much. Whether a
    // file exists is computed when the row is rendered, so the same query returns the same row
    // with the missing marker on it. It does not make the library correct, because the row
    // still points at a path nothing is at, which is what the sentence above is for. It stops
    // the table showing a file as present a second after it was watched leaving.
    refreshMediaTable("drag-moved");
}

/**
 * One delegated listener for the whole table.
 *
 * `preventDefault()` is what hands the gesture over. The browser's own HTML5 drag would
 * otherwise start alongside the native one and carry nothing a desktop program can use, such
 * as a row of HTML. It fires on a media row, a folder row and a canvas grid a press armed
 * alone, so the in-page drag and drop the builders rely on is untouched.
 *
 * @param {Document} doc
 */
function installDragStart(doc) {
    doc.addEventListener("dragstart", (event) => {
        const row = armedGridRow !== null && event.target === armedRow ? armedGridRow : null;
        if (!row) {
            return;
        }

        if (beginDrag(row, DRAG_LEFT)) {
            event.preventDefault();
            // WebKitGTK has already started a text selection from the press by now, and
            // canceling the browser's drag leaves it highlighted on the row.
            doc.getSelection()?.removeAllRanges();
        }
    });
}
