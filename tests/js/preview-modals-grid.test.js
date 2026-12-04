/**
 * The double-click preview on the canvas grid, where a double click lands on a canvas rather
 * than a row: the grid's dblclick event opens a copy of the file row, with its cells.
 *
 * Mirrors: web/assets/js/app/preview-modals.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {Array<(grid: any) => void>} */
const binders = [];

vi.mock("app/media-grid", () => ({
    getMediaGrid: () => null,
    onMediaGrid: (/** @type {(grid: any) => void} */ bind) => {
        binders.push(bind);
        return () => {};
    },
}));
vi.mock("app/csrf", () => ({
    csrfToken: () => "test-csrf",
    postForm: vi.fn(() => Promise.resolve({ok: true})),
    postFormBeacon: vi.fn(() => true),
    postJson: vi.fn(() => Promise.resolve({ok: true})),
}));
vi.mock("app/task-picker", () => ({setActionsStatus: vi.fn()}));

const {closePreviewModal, initPreviewOnDblClick} = await import("app/preview-modals");
const {GridStore} = await import("../../web/assets/js/app/grid-store.js");
const {appState} = await import("app/state");
const {setActionsStatus} = await import("app/task-picker");

const COLUMNS = ["file.filename", "file.file_extension"];

/** @param {Record<string, unknown>} [attrs] */
const poster = (attrs = {}) => ({id: 42, kind: "file", attrs: {file_path: "/m/poster.png", filename: "poster.png", ...attrs}, cells: ["<span>poster.png</span>", ".PNG"]});

/** A grid stand-in that hands its dblclick handlers on. */
function fakeGrid() {
    /** @type {Array<(detail: any) => void>} */
    const handlers = [];
    return {
        handlers,
        store: new GridStore(() => {}),
        on(/** @type {string} */ type, /** @type {(detail: any) => void} */ handler) {
            if (type === "dblclick") {
                handlers.push(handler);
            }
            return () => {};
        },
        columnKeys: () => COLUMNS,
        cellHtml: (/** @type {any} */ row, /** @type {string} */ key) => row.cells[COLUMNS.indexOf(key)] ?? "",
    };
}

/** @type {ReturnType<typeof fakeGrid>} */
let grid;

/**
 * @param {any} row
 * @param {{act?: object | null, part?: string | null}} [where]
 */
function dblclick(row, where = {}) {
    let taken = false;
    grid.handlers.forEach((handler) => handler({
        type: "dblclick", index: 0, row, columnKey: "file.filename", act: where.act ?? null, part: where.part ?? null,
        event: new MouseEvent("dblclick"),
        preventDefault() {
            taken = true;
        },
    }));
    return taken;
}

beforeEach(() => {
    document.body.innerHTML = '<div id="media-table-wrapper"></div>';
    initPreviewOnDblClick();
    grid = fakeGrid();
    binders.forEach((bind) => bind(grid));
});

afterEach(() => {
    appState.selectMode = false;
    closePreviewModal();
    document.body.innerHTML = "";
    vi.clearAllMocks();
});

describe("a double click on the canvas grid", () => {
    it("opens the preview a file row's extension calls for", () => {
        expect(dblclick(poster())).toBe(true);

        expect(document.querySelector(".preview-modal-title")?.textContent).toBe("poster.png");
        expect(document.querySelector(".preview-image")).not.toBeNull();
    });

    it("says a missing file has been deleted", () => {
        dblclick(poster({missing: true}));

        expect(setActionsStatus).toHaveBeenCalledWith("The file is no longer in its folder, so it cannot be opened.", "error");
        expect(document.getElementById("preview-modal-overlay")).toBeNull();
    });

    it("opens nothing on a link, a checkbox, a folder row or in Select mode", () => {
        expect(dblclick(poster(), {act: {href: "/media?tag=1"}})).toBe(false);
        expect(dblclick(poster(), {part: "checkbox"})).toBe(false);
        expect(dblclick({id: "/m", kind: "folder", attrs: {path: "/m"}, cells: [""]})).toBe(false);
        appState.selectMode = true;
        expect(dblclick(poster())).toBe(false);

        expect(document.getElementById("preview-modal-overlay")).toBeNull();
    });

    it("binds each grid once however often the table is set up again", () => {
        initPreviewOnDblClick();
        initPreviewOnDblClick();

        expect(binders.length).toBe(1);
    });
});
