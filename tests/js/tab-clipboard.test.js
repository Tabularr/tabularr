/**
 * Tests for tab-clipboard.js: Copy Files, Cut Files and Paste Files in a browser tab, pressed
 * through app/shortcuts with the shipped bindings.
 *
 * The selection model and the in-app clipboard's storage are real. The paste dialog in
 * app/drop-import and the text clipboard are mocked, and only their calls are checked.
 *
 * Mirrors: web/assets/js/app/tab-clipboard.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/grid-row-element", () => import("./support/grid-row-copies-fixture.js"));
vi.mock("app/media-grid", async (importOriginal) => ({...(await importOriginal()), getMediaGrid: () => ({})}));
vi.mock("app/toast", () => ({
    toast: {error: vi.fn(), success: vi.fn(), warning: vi.fn(), info: vi.fn()},
}));
vi.mock("app/clipboard", () => ({copyText: vi.fn(() => Promise.resolve(true))}));
vi.mock("app/drop-import", () => ({
    itemPhrase: (folders, files) => [folders > 0 ? `${folders} folders` : "", files > 0 ? `${files} files` : ""].filter(Boolean).join(" and "),
    pasteRowsInto: vi.fn(() => Promise.resolve("move")),
}));

import {copyText} from "app/clipboard";
import {pasteRowsInto} from "app/drop-import";
import {clearRowFocus, focusRowKey} from "app/row-focus";
import {selectFile} from "app/selection-model";
import {appState} from "app/state";
import {TAB_CLIPBOARD_KEY, clearTabClipboard, installTabClipboard, readClipboard} from "app/tab-clipboard";
import {toast} from "app/toast";
import {installShippedShortcuts} from "./support/keyboard-shortcuts-fixture.js";

describe("tab clipboard", () => {
    /** Renders a folder view of `/media/Shows` with two files and a folder, none checked. */
    function mountTable(folder = "/media/Shows") {
        document.body.innerHTML = `
            <input id="path-nav-input" value="${folder}">
            <div id="media-table-wrapper"><table><tbody>
                <tr class="folder-row" data-path="/media/Shows/Anime"></tr>
                <tr class="media-row" data-row-id="7" data-file-path="/media/Shows/a.mkv"></tr>
                <tr class="media-row" data-row-id="8" data-file-path="/media/Shows/b.mkv"></tr>
            </tbody></table></div>`;
    }

    /** @param {string} key @param {Partial<KeyboardEventInit>} [init] */
    function press(key, init = {}) {
        const event = new KeyboardEvent("keydown", {key, ctrlKey: true, bubbles: true, cancelable: true, ...init});
        document.body.dispatchEvent(event);
        return event;
    }

    async function flush() {
        for (let i = 0; i < 10; i++) {
            await Promise.resolve();
        }
    }

    function tick(id, path) {
        selectFile(id, path);
        document.querySelector(`[data-row-id="${id}"]`)?.classList.add("is-selected");
    }

    beforeAll(() => {
        installShippedShortcuts();
        installTabClipboard(null);
    });

    beforeEach(() => {
        mountTable();
        clearTabClipboard();
    });

    afterEach(() => {
        appState.selectedRowIds.clear();
        appState.selectedFolderPaths.clear();
        appState.selectedFileIdToPath.clear();
        appState.selectAllMatching = false;
        window.getSelection()?.removeAllRanges();
        clearRowFocus();
        vi.clearAllMocks();
    });

    it("stays out of the desktop app, where the shell's clipboard has the keys", () => {
        expect(installTabClipboard({core: {invoke: () => Promise.resolve()}})).toBe(false);
    });

    it("records the checked files and folders on Ctrl+C, and copies their paths as text", async () => {
        tick(7, "/media/Shows/a.mkv");
        appState.selectedFolderPaths.add("/media/Shows/Anime");

        expect(press("c").defaultPrevented).toBe(true);
        await flush();

        expect(readClipboard()).toEqual({intent: "copy", fileIds: [7], folderPaths: ["/media/Shows/Anime"]});
        expect(copyText).toHaveBeenCalledWith("/media/Shows/Anime\n/media/Shows/a.mkv");
        expect(toast.success).toHaveBeenCalledWith(expect.stringContaining("1 folders and 1 files copied"));
    });

    it("records the highlighted row when nothing is checked", async () => {
        focusRowKey("8");

        press("x");
        await flush();

        expect(readClipboard()).toEqual({intent: "cut", fileIds: [8], folderPaths: []});
        expect(copyText).not.toHaveBeenCalled();
        expect(toast.info).toHaveBeenCalledWith(expect.stringContaining("move it there"));
    });

    it("leaves Ctrl+C to the browser with no rows to copy, or with text highlighted", () => {
        expect(press("c").defaultPrevented).toBe(false);

        tick(7, "/media/Shows/a.mkv");
        const text = document.createElement("p");
        text.textContent = "a.mkv";
        document.body.appendChild(text);
        window.getSelection()?.selectAllChildren(text);

        expect(press("c").defaultPrevented).toBe(false);
        expect(readClipboard()).toBeNull();
    });

    it("leaves Ctrl+V to the browser while the clipboard is empty", () => {
        expect(press("v").defaultPrevented).toBe(false);
        expect(pasteRowsInto).not.toHaveBeenCalled();
    });

    it("pastes a copy into the open folder with Copy Here first", () => {
        localStorage.setItem(TAB_CLIPBOARD_KEY, JSON.stringify({intent: "copy", fileIds: [7], folderPaths: []}));
        mountTable("/media/Films");

        expect(press("v").defaultPrevented).toBe(true);

        expect(pasteRowsInto).toHaveBeenCalledWith({intent: "copy", fileIds: [7], folderPaths: []}, "/media/Films", "copy", document);
    });

    it("pastes a cut with Move Here first, and spends it once the move starts", async () => {
        localStorage.setItem(TAB_CLIPBOARD_KEY, JSON.stringify({intent: "cut", fileIds: [], folderPaths: ["/media/Shows/Anime"]}));

        press("v");
        await flush();

        expect(vi.mocked(pasteRowsInto).mock.calls[0][2]).toBe("move");
        expect(readClipboard()).toBeNull();
    });

    it("keeps a cut that the paste dialog canceled", async () => {
        vi.mocked(pasteRowsInto).mockResolvedValueOnce("");
        localStorage.setItem(TAB_CLIPBOARD_KEY, JSON.stringify({intent: "cut", fileIds: [7], folderPaths: []}));

        press("v");
        await flush();

        expect(readClipboard()).toEqual({intent: "cut", fileIds: [7], folderPaths: []});
    });

    it("asks for a folder when none is open", () => {
        localStorage.setItem(TAB_CLIPBOARD_KEY, JSON.stringify({intent: "copy", fileIds: [7], folderPaths: []}));
        mountTable("");

        expect(press("v").defaultPrevented).toBe(true);

        expect(pasteRowsInto).not.toHaveBeenCalled();
        expect(toast.info).toHaveBeenCalledWith("Open a folder to paste into.");
    });

    it("ignores a stored clipboard it cannot read", () => {
        localStorage.setItem(TAB_CLIPBOARD_KEY, "{not json");
        expect(readClipboard()).toBeNull();

        localStorage.setItem(TAB_CLIPBOARD_KEY, JSON.stringify({intent: "drop", fileIds: [7]}));
        expect(readClipboard()).toBeNull();

        localStorage.setItem(TAB_CLIPBOARD_KEY, JSON.stringify({intent: "copy", fileIds: ["x", -1, 3], folderPaths: [4, ""]}));
        expect(readClipboard()).toEqual({intent: "copy", fileIds: [3], folderPaths: []});
    });
});
