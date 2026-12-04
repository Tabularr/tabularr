/**
 * Dragging rows out of the canvas grid to other programs, where a press lands on one canvas
 * for every row: the grid's hit test names the row, and the drag carries a copy of it.
 *
 * The grid is a stand-in with the surface the drag uses and a real row store. The shell, the
 * selection model and app/row-focus are the real ones, as in desktop-drag.test.js.
 *
 * Mirrors: web/assets/js/app/desktop-drag.js
 */

import {beforeEach, describe, expect, it, vi} from "vitest";

/** @type {any} */
let grid = null;

vi.mock("app/media-grid", () => ({
    getMediaGrid: () => grid,
    onMediaGrid: () => () => {},
    rowFocusKey: (/** @type {any} */ row) => row.kind === "folder" ? "path:" + String(row.id) : String(row.id),
}));
vi.mock("app/toast", () => ({toast: {error: vi.fn(), success: vi.fn(), warning: vi.fn(), info: vi.fn()}}));
vi.mock("app/filters", () => ({refreshMediaTable: vi.fn()}));

const {appState} = await import("app/state");
const {selectFile} = await import("app/selection-model");
const {installDesktopShell, resetDesktopShellForTests} = await import("app/desktop-shell");
const {resetDesktopDragForTests} = await import("app/desktop-drag");
const {clearRowFocus, getFocusedKey} = await import("app/row-focus");
const {GridStore} = await import("../../web/assets/js/app/grid-store.js");

/** A stand-in for `window.__TAURI__` that records the commands the page sends. */
function fakeShell() {
    /** @type {Array<{command: string, args: any}>} */
    const calls = [];
    return {
        calls,
        core: {
            Channel: class {
                toJSON() {
                    return "__CHANNEL__:1";
                }
            },
            invoke: (/** @type {string} */ command, /** @type {any} */ args) => {
                if (command === "shell_info") {
                    return Promise.resolve({desktop: true, platform: "windows", version: "0.1.0"});
                }
                if (command !== "get_open_action") {
                    calls.push({command, args});
                }
                return Promise.resolve(null);
            },
        },
        event: {listen: () => Promise.resolve(() => {})},
    };
}

const ROWS = [
    {id: "C:/Show", kind: "folder", attrs: {path: "C:/Show"}, cells: [""]},
    {id: 7, kind: "file", attrs: {file_path: "C:/Show/a.mkv", filename: "a.mkv"}, cells: []},
    {id: 8, kind: "file", attrs: {file_path: "C:/Show/b.mkv", filename: "b.mkv"}, cells: []},
];

/** A grid of 36 px rows from the canvas's top left at (0, 0). */
function fakeGrid() {
    const canvas = document.createElement("canvas");
    document.getElementById("media-table-wrapper")?.append(canvas);
    return {
        canvas,
        store: new GridStore(() => {}),
        hitAt: (/** @type {number} */ _x, /** @type {number} */ y) => {
            const row = ROWS[Math.floor(y / 36)];
            return row ? {index: Math.floor(y / 36), row, columnKey: "file.filename", part: null} : null;
        },
    };
}

/**
 * @param {string} type
 * @param {number} y
 * @param {number} [button]
 */
function mouse(type, y, button = 0) {
    const event = new MouseEvent(type, {bubbles: true, cancelable: true, button, buttons: button === 2 ? 2 : 1, clientX: 50, clientY: y});
    grid.canvas.dispatchEvent(event);
    return event;
}

/** @returns {Event} */
function dragStart() {
    const event = new Event("dragstart", {bubbles: true, cancelable: true});
    grid.canvas.dispatchEvent(event);
    return event;
}

/** @type {ReturnType<typeof fakeShell>} */
let shell;

beforeEach(() => {
    resetDesktopShellForTests();
    resetDesktopDragForTests();
    appState.selectedRowIds.clear();
    appState.selectedFolderPaths.clear();
    appState.selectedFileIdToPath.clear();
    appState.selectAllMatching = false;
    clearRowFocus();
    document.body.innerHTML = '<div id="media-table-wrapper"></div>';
    grid = fakeGrid();
    shell = fakeShell();
    installDesktopShell(shell);
});

describe("a drag from the canvas grid", () => {
    it("arms the canvas on a press over a row and carries that row's file", () => {
        mouse("mousedown", 36 + 10);
        expect(grid.canvas.getAttribute("draggable")).toBe("true");

        const event = dragStart();

        expect(event.defaultPrevented).toBe(true);
        expect(shell.calls[0].command).toBe("start_native_drag");
        expect(shell.calls[0].args.button).toBe("left");
        expect(shell.calls[0].args.paths).toEqual(["C:\\Show\\a.mkv"]);
        expect(JSON.parse(shell.calls[0].args.internal)).toMatchObject({fileIds: [7], folderPaths: []});
        expect(getFocusedKey()).toBe("7");
    });

    it("carries a folder row's path", () => {
        mouse("mousedown", 10);
        dragStart();

        expect(shell.calls[0].args.paths).toEqual(["C:\\Show"]);
        expect(getFocusedKey()).toBe("path:C:/Show");
    });

    it("carries the selection when the pressed row is in it", () => {
        selectFile(7, "C:/Show/a.mkv");
        selectFile(8, "C:/Show/b.mkv");

        mouse("mousedown", 72 + 10);
        dragStart();

        expect(shell.calls[0].args.paths).toEqual(["C:\\Show\\a.mkv", "C:\\Show\\b.mkv"]);
        expect([...appState.selectedRowIds]).toEqual([7, 8]);
    });

    it("drops a selection the pressed row is not in, and checks nothing in its place", () => {
        selectFile(8, "C:/Show/b.mkv");

        mouse("mousedown", 36 + 10);
        dragStart();

        expect(shell.calls[0].args.paths).toEqual(["C:\\Show\\a.mkv"]);
        expect(appState.selectedRowIds.size).toBe(0);
    });

    it("arms nothing on a press below the rows, and leaves that drag to the browser", () => {
        mouse("mousedown", 36 * 5);
        expect(grid.canvas.getAttribute("draggable")).toBeNull();

        expect(dragStart().defaultPrevented).toBe(false);
        expect(shell.calls).toEqual([]);
    });

    it("starts a right drag once the pointer travels, and keeps the menu off the canvas", () => {
        const menus = vi.fn();
        grid.canvas.addEventListener("contextmenu", menus);

        mouse("mousedown", 36 + 10, 2);
        document.dispatchEvent(new MouseEvent("mousemove", {bubbles: true, buttons: 2, clientX: 90, clientY: 36 + 10}));
        const menu = mouse("contextmenu", 36 + 10, 2);

        expect(shell.calls[0].args.button).toBe("right");
        expect(shell.calls[0].args.paths).toEqual(["C:\\Show\\a.mkv"]);
        expect(menu.defaultPrevented).toBe(true);
        expect(menus).not.toHaveBeenCalled();
    });

    it("does nothing on the canvas in a browser tab", () => {
        resetDesktopShellForTests();
        resetDesktopDragForTests();
        installDesktopShell(null);

        mouse("mousedown", 36 + 10);

        expect(grid.canvas.getAttribute("draggable")).toBeNull();
        expect(dragStart().defaultPrevented).toBe(false);
    });
});
