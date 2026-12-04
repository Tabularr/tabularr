/**
 * Tests for tree-view.js: whether the table shows a folder or tree view, and the folder a
 * double click navigates into.
 *
 * Mirrors: web/assets/js/app/tree-view.js
 */

import {afterEach, describe, expect, it, vi} from "vitest";
import {isTreeMode, navigateToFolderPath} from "app/tree-view";
import {pathNavGoTo} from "app/path-nav";

vi.mock("app/path-nav", () => ({pathNavGoTo: vi.fn()}));
vi.mock("app/detail-panel", () => ({clearDetailSelectionForTableReload: vi.fn(), loadTitleInDetailShell: vi.fn()}));

/** @param {string} shellAttributes */
function mountShell(shellAttributes) {
    document.body.innerHTML = `<div id="media-table-wrapper"><div class="virtual-table-shell" ${shellAttributes}></div></div>`;
}

afterEach(() => {
    document.body.innerHTML = "";
});

describe("isTreeMode()", () => {
    it("returns false when media-table-wrapper does not exist", () => {
        expect(isTreeMode()).toBe(false);
    });

    it("returns false when the wrapper has no virtual-table-shell", () => {
        document.body.innerHTML = "<div id=\"media-table-wrapper\"></div>";
        expect(isTreeMode()).toBe(false);
    });

    it("returns true when the shell says data-tree-mode=\"true\"", () => {
        mountShell("data-tree-mode=\"true\"");
        expect(isTreeMode()).toBe(true);
    });

    it("returns false when the shell says data-tree-mode=\"false\"", () => {
        mountShell("data-tree-mode=\"false\"");
        expect(isTreeMode()).toBe(false);
    });

    it("returns false when the shell carries no data-tree-mode at all", () => {
        mountShell("");
        expect(isTreeMode()).toBe(false);
    });
});

describe("navigateToFolderPath()", () => {
    it("goes to the folder through the path bar", () => {
        navigateToFolderPath("/media/Shows/Show");
        expect(pathNavGoTo).toHaveBeenCalledWith("/media/Shows/Show");
    });
});
