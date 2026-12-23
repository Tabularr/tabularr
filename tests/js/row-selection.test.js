/**
 * Tests for row-selection.js: the header checkbox, select all, clearing, Select mode, the
 * selection a finished task clears and how the selection is described to a task.
 *
 * The canvas grid is a selection view registered with app/selection-model, which these tests
 * stand in for with a list of rows. app/grid-selection's own tests cover checking rows on the
 * grid.
 *
 * Mirrors: web/assets/js/app/row-selection.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {appState} from "app/state";
import {
    clearSelection,
    clearSelectionForTerminalJob,
    doEagerIdFetch,
    getRowIdFromElement,
    getSelectedRowIds,
    getUnifiedSelection,
    initRowSelectionEvents,
    markJobLaunchedFromSelection,
    selectMatchingFiles,
    setSelectMode,
} from "app/row-selection";
import {setSelectionView} from "app/selection-model";
import {confirmDialog} from "app/confirm";
import {setActionsStatus} from "app/task-picker";
import {applyPinnedColumnOffsets, updateTableWidth} from "app/table-layout";

vi.mock("app/confirm", async (importOriginal) => ({
    ...(await importOriginal()),
    confirmDialog: vi.fn(() => Promise.resolve(false)),
}));
vi.mock("app/panel-layout", () => ({updatePanelLayout: vi.fn()}));
vi.mock("app/row-focus", () => ({clearRowFocus: vi.fn(), focusRow: vi.fn(), getFocusedRow: vi.fn(() => null)}));
vi.mock("app/task-picker", () => ({setActionsStatus: vi.fn()}));
vi.mock("app/table-layout", async (importOriginal) => ({
    ...(await importOriginal()),
    applyPinnedColumnOffsets: vi.fn(),
    updateTableWidth: vi.fn(),
}));
vi.mock("app/presets", async (importOriginal) => ({
    ...(await importOriginal()),
    collectFilterParams: () => new URLSearchParams({path: "/media", sort: "name", dir: "asc", ext: "mkv", context: "title"}),
}));

/** @type {HTMLElement} */
let wrapper;

/**
 * Registers a selection view over these rows. With `total` past the rows, the view does not
 * hold every row of the table.
 *
 * @param {Array<{kind: "file" | "folder", id: number | string, path: string, filterMatch?: boolean}>} rows
 * @param {number} [total]
 */
function holdRows(rows, total = rows.length) {
    const view = {
        fileRows: () => rows.filter((row) => row.kind === "file"),
        allRows: () => (total > rows.length ? null : rows),
        totalRows: () => total,
        applied: vi.fn(),
    };
    setSelectionView(view);
    return view;
}

const masterCb = () => /** @type {HTMLInputElement} */ (document.getElementById("select-all-cb"));

beforeEach(() => {
    wrapper = document.createElement("div");
    wrapper.id = "media-table-wrapper";
    wrapper.innerHTML = "<div class=\"virtual-table-shell\"><table class=\"media-table\"><thead><tr><th>"
        + "<input type=\"checkbox\" id=\"select-all-cb\" class=\"row-select-cb-master\" aria-label=\"Select all\">"
        + "</th></tr></thead></table></div>";
    document.body.appendChild(wrapper);
    appState.selectedRowIds = new Set();
    appState.selectedFolderPaths = new Set();
    appState.selectedFileIdToPath = new Map();
    appState.selectAllMatching = false;
    appState.selectMode = false;
    appState.lastCheckedRowId = null;
    appState.activeDetailRowId = null;
});

afterEach(() => {
    setSelectionView(null);
    document.querySelectorAll("#media-table-wrapper").forEach((element) => element.remove());
    vi.clearAllMocks();
    vi.unstubAllGlobals();
});

describe("getRowIdFromElement()", () => {
    it("returns the id of a copy of a grid row as a number", () => {
        const row = document.createElement("tr");
        row.dataset.rowId = "42";
        expect(getRowIdFromElement(row)).toBe(42);
    });

    it("returns null when no row id is found", () => {
        expect(getRowIdFromElement(document.createElement("div"))).toBeNull();
    });

    it("returns null for an empty row id rather than coercing it to 0", () => {
        const row = document.createElement("tr");
        row.dataset.rowId = "";
        expect(getRowIdFromElement(row)).toBeNull();
    });
});

describe("clearSelection()", () => {
    it("clears selectedRowIds, selectedFolderPaths and selectAllMatching", () => {
        appState.selectedRowIds = new Set([1, 2, 3]);
        appState.selectedFolderPaths = new Set(["/media/Show"]);
        appState.selectAllMatching = true;

        clearSelection();

        expect(appState.selectedRowIds.size).toBe(0);
        expect(appState.selectedFolderPaths.size).toBe(0);
        expect(appState.selectAllMatching).toBe(false);
    });

    it("drops the last checked row", () => {
        appState.lastCheckedRowId = 1;
        clearSelection();
        expect(appState.lastCheckedRowId).toBeNull();
    });

    it("ends Select mode when the selection is cleared", () => {
        appState.selectMode = true;
        clearSelection();
        expect(appState.selectMode).toBe(false);
    });

    it("has the grid draw the empty selection", () => {
        const view = holdRows([{kind: "file", id: 1, path: "/media/e1.mkv"}]);
        appState.selectedRowIds = new Set([1]);

        clearSelection();

        expect(view.applied).toHaveBeenCalled();
        expect(masterCb().checked).toBe(false);
    });
});

describe("selection-launched terminal jobs", () => {
    it("does not clear the selection for an unmarked job", () => {
        appState.selectedRowIds = new Set([1, 2]);

        expect(clearSelectionForTerminalJob("123")).toBe(false);
        expect(appState.selectedRowIds).toEqual(new Set([1, 2]));
    });

    it("clears once for a marked job and deduplicates terminal events", () => {
        appState.selectedRowIds = new Set([1, 2]);
        markJobLaunchedFromSelection("123");

        expect(clearSelectionForTerminalJob("123")).toBe(true);
        expect(appState.selectedRowIds.size).toBe(0);
        expect(clearSelectionForTerminalJob("123")).toBe(false);
    });

    it("ignores an empty job id", () => {
        appState.selectedRowIds = new Set([1]);

        markJobLaunchedFromSelection("");

        expect(clearSelectionForTerminalJob("")).toBe(false);
        expect(appState.selectedRowIds).toEqual(new Set([1]));
    });

    it("matches on the trimmed job id, as the event payload delivers it", () => {
        appState.selectedRowIds = new Set([1]);
        markJobLaunchedFromSelection("  777  ");

        expect(clearSelectionForTerminalJob("777")).toBe(true);
    });
});

describe("getSelectedRowIds()", () => {
    it("hands back a copy, so a caller cannot mutate the model through it", () => {
        appState.selectedRowIds = new Set([1, 2]);

        const ids = getSelectedRowIds();
        ids.add(3);

        expect(appState.selectedRowIds.has(3)).toBe(false);
    });
});

describe("master checkbox", () => {
    it("selects every file and folder when the grid holds the whole table", () => {
        holdRows([
            {kind: "folder", id: "/media/A", path: "/media/A"},
            {kind: "file", id: 1, path: "/media/A/e1.mkv"},
            {kind: "file", id: 2, path: "/media/A/e2.mkv"},
        ]);
        initRowSelectionEvents();

        masterCb().click();

        expect([...appState.selectedRowIds].sort()).toEqual([1, 2]);
        expect(appState.selectedFolderPaths.has("/media/A")).toBe(true);
        expect(masterCb().indeterminate).toBe(false);
    });

    /** Unchecking clears the whole model, files the grid does not hold included. */
    it("clears the whole model on uncheck", () => {
        holdRows([{kind: "file", id: 1, path: "/media/e1.mkv"}], 5);
        initRowSelectionEvents();
        appState.selectedRowIds = new Set([1, 2, 3, 4, 5]);
        appState.selectedFolderPaths = new Set(["/media/A"]);
        appState.selectAllMatching = true;

        masterCb().checked = true;
        masterCb().click();

        expect(appState.selectedRowIds.size).toBe(0);
        expect(appState.selectedFolderPaths.size).toBe(0);
        expect(appState.selectAllMatching).toBe(false);
    });

    it("fetches every matching id when the grid does not hold the whole table", async () => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ok: true, ids: [1, 2, 3, 4, 5]}),
        })));
        holdRows([{kind: "file", id: 1, path: "/media/e1.mkv"}], 5);
        initRowSelectionEvents();

        masterCb().click();
        await vi.waitFor(() => expect(appState.selectedRowIds.size).toBe(5));

        expect(appState.selectAllMatching).toBe(true);
        expect(confirmDialog).not.toHaveBeenCalled();
    });

    /**
     * Half a million rows is a round trip worth warning about. The box is unchecked while the
     * confirm is up so the header does not claim a selection the user has not agreed to yet.
     */
    it("asks first before an enormous eager fetch, and unchecks itself meanwhile", () => {
        holdRows([{kind: "file", id: 1, path: "/media/e1.mkv"}], 500000);
        initRowSelectionEvents();

        masterCb().click();

        expect(confirmDialog).toHaveBeenCalled();
        expect(masterCb().checked).toBe(false);
        expect(vi.mocked(confirmDialog).mock.calls[0][0].message).toContain("500,000");
        expect(vi.mocked(confirmDialog).mock.calls[0][0].variant).toBe("warning");
    });

    it("does not fetch IDs when the large-selection warning is canceled", async () => {
        const fetchMock = vi.fn();
        vi.stubGlobal("fetch", fetchMock);
        holdRows([{kind: "file", id: 1, path: "/media/e1.mkv"}], 500000);
        initRowSelectionEvents();

        masterCb().click();
        await Promise.resolve();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(masterCb().checked).toBe(false);
    });

    it("does not warn just below the threshold", () => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve({
            ok: true, json: () => Promise.resolve({ok: true, ids: []}),
        })));
        holdRows([{kind: "file", id: 1, path: "/media/e1.mkv"}], 499999);
        initRowSelectionEvents();

        masterCb().click();

        expect(confirmDialog).not.toHaveBeenCalled();
    });

    it("binds once, so a second call does not check twice and cancel itself out", () => {
        holdRows([{kind: "file", id: 1, path: "/media/e1.mkv"}]);
        initRowSelectionEvents();
        initRowSelectionEvents();

        masterCb().click();

        expect(appState.selectedRowIds.has(1)).toBe(true);
    });

    it("is a no-op with no media table on the page", () => {
        wrapper.remove();
        expect(() => initRowSelectionEvents()).not.toThrow();
    });
});

describe("setSelectMode() and hidden checkboxes", () => {
    it("measures the table again when the mode draws or hides the checkboxes", () => {
        wrapper.setAttribute("data-row-checkboxes", "0");

        setSelectMode(true);
        expect(updateTableWidth).toHaveBeenCalledTimes(1);
        expect(applyPinnedColumnOffsets).toHaveBeenCalledTimes(1);

        setSelectMode(false);
        expect(updateTableWidth).toHaveBeenCalledTimes(2);
    });

    it("leaves the layout alone while the checkboxes show either way", () => {
        wrapper.setAttribute("data-row-checkboxes", "1");

        setSelectMode(true);
        setSelectMode(false);

        expect(updateTableWidth).not.toHaveBeenCalled();
    });
});

describe("selectMatchingFiles()", () => {
    it("selects the held matches and drops the selection it replaces", async () => {
        const fetchMock = vi.fn();
        vi.stubGlobal("fetch", fetchMock);
        appState.selectedRowIds.add(99);
        holdRows([
            {kind: "file", id: 1, path: "/media/e1.mkv", filterMatch: true},
            {kind: "file", id: 2, path: "/media/e2.mkv", filterMatch: false},
            {kind: "file", id: 4, path: "/media/e4.mkv", filterMatch: true},
        ]);

        await selectMatchingFiles();

        expect([...appState.selectedRowIds].sort()).toEqual([1, 4]);
        expect(appState.selectedFileIdToPath.get(4)).toBe("/media/e4.mkv");
        expect(appState.selectAllMatching).toBe(false);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    /** Select all with the Also Show mode left out is the filter alone within the same scopes. */
    it("asks select all without the Also Show mode while the grid does not hold every row", async () => {
        const fetchMock = vi.fn(() => Promise.resolve({ok: true, json: () => Promise.resolve({ok: true, ids: [7, 8]})}));
        vi.stubGlobal("fetch", fetchMock);
        holdRows([{kind: "file", id: 1, path: "/media/e1.mkv", filterMatch: true}], 9407);

        await selectMatchingFiles();

        const url = String(fetchMock.mock.calls[0][0]);
        expect(url).toContain("/ui/media/ids?");
        expect(url).toContain("ext=mkv");
        expect(url).not.toContain("additional_files=");
        expect(url).not.toContain("sort=");
        expect([...appState.selectedRowIds].sort()).toEqual([7, 8]);
        expect(appState.selectAllMatching).toBe(false);
    });

    it("says so and selects nothing when the request fails", async () => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve({ok: true, json: () => Promise.resolve({ok: false, error: "Query too broad"})})));
        holdRows([], 9407);
        appState.selectedRowIds.add(99);

        await selectMatchingFiles();

        expect(appState.selectedRowIds.size).toBe(0);
        expect(vi.mocked(setActionsStatus).mock.calls.at(-1)?.[0]).toContain("No files are selected.");
    });
});

describe("doEagerIdFetch()", () => {
    it("selects every id the server returns and marks the run as select-all", async () => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ok: true, ids: [10, 11, 12]}),
        })));

        await doEagerIdFetch(masterCb());

        expect([...appState.selectedRowIds].sort()).toEqual([10, 11, 12]);
        expect(appState.selectAllMatching).toBe(true);
        expect(masterCb().checked).toBe(true);
        expect(masterCb().indeterminate).toBe(false);
    });

    /**
     * The IDs endpoint has no ORDER BY, so sort/dir are stripped before the request. The filter
     * params that decide which ids come back must survive.
     */
    it("sends the filters but not the sort", async () => {
        const fetchMock = vi.fn(() => Promise.resolve({
            ok: true, json: () => Promise.resolve({ok: true, ids: []}),
        }));
        vi.stubGlobal("fetch", fetchMock);

        await doEagerIdFetch(masterCb());

        const url = String(fetchMock.mock.calls[0][0]);
        expect(url).toContain("path=");
        expect(url).toContain("ext=mkv");
        expect(url).not.toContain("sort=");
        expect(url).not.toContain("dir=");
    });

    it("re-enables the checkbox afterwards", async () => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve({
            ok: true, json: () => Promise.resolve({ok: true, ids: [1]}),
        })));

        await doEagerIdFetch(masterCb());

        expect(masterCb().disabled).toBe(false);
    });

    /**
     * A failed fetch must not leave the user with an empty selection and no explanation. It
     * degrades to the held rows and says so, rather than sending the next task launch at zero
     * files.
     */
    it("falls back to the held rows and warns when the fetch fails", async () => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.reject(new Error("offline"))));
        vi.spyOn(console, "warn").mockImplementation(() => {});
        holdRows([{kind: "file", id: 1, path: "/media/e1.mkv"}, {kind: "file", id: 2, path: "/media/e2.mkv"}], 5);

        await doEagerIdFetch(masterCb());

        expect([...appState.selectedRowIds].sort()).toEqual([1, 2]);
        expect(appState.selectAllMatching).toBe(false);
        expect(masterCb().disabled).toBe(false);
        expect(vi.mocked(setActionsStatus).mock.calls[0][0]).toContain("Only the visible rows are selected");
    });

    it("treats a non-OK HTTP status as a failure", async () => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve({ok: false, status: 500})));
        vi.spyOn(console, "warn").mockImplementation(() => {});

        await doEagerIdFetch(masterCb());

        expect(appState.selectAllMatching).toBe(false);
        expect(setActionsStatus).toHaveBeenCalled();
    });

    it("treats an ok:false body as a failure even on HTTP 200", async () => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve({
            ok: true, json: () => Promise.resolve({ok: false, error: "Query too broad"}),
        })));
        vi.spyOn(console, "warn").mockImplementation(() => {});

        await doEagerIdFetch(masterCb());

        expect(appState.selectAllMatching).toBe(false);
        expect(setActionsStatus).toHaveBeenCalled();
    });

    it("copes with a body carrying no ids array", async () => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve({
            ok: true, json: () => Promise.resolve({ok: true}),
        })));

        await doEagerIdFetch(masterCb());

        expect(appState.selectedRowIds.size).toBe(0);
        expect(appState.selectAllMatching).toBe(true);
    });
});

describe("getUnifiedSelection()", () => {
    /** A file the grid no longer holds is described from the path the model recorded. */
    it("describes a selected file from its recorded path", () => {
        appState.selectedRowIds = new Set([9]);
        appState.selectedFileIdToPath = new Map([[9, "/media/A/Season 1/e9.mkv"]]);

        expect(getUnifiedSelection()).toEqual([
            {type: "file", id: 9, path: "/media/A/Season 1/e9.mkv", name: "e9.mkv"},
        ]);
    });

    it("names a file whole whose name holds a backslash, which splits names on Windows alone", () => {
        appState.selectedRowIds = new Set([9]);
        appState.selectedFileIdToPath = new Map([[9, "/media/A/AC\\DC.mkv"]]);

        expect(getUnifiedSelection()[0].name).toBe("AC\\DC.mkv");

        appState.selectedFileIdToPath = new Map([[9, "C:\\media\\e9.mkv"]]);
        expect(getUnifiedSelection()[0].name).toBe("e9.mkv");
    });

    it("falls back to a generic name for a file it knows nothing about", () => {
        appState.selectedRowIds = new Set([9]);

        expect(getUnifiedSelection()).toEqual([{type: "file", id: 9, path: "", name: "File"}]);
    });

    it("names a selected folder from its path", () => {
        appState.selectedFolderPaths = new Set(["/media/Series/Show (2020)"]);

        expect(getUnifiedSelection()).toEqual([
            {type: "folder", path: "/media/Series/Show (2020)", name: "Show (2020)"},
        ]);
    });

    it("lists files before folders, leaving out a file its selected folder covers", () => {
        appState.selectedRowIds = new Set([1, 2]);
        appState.selectedFileIdToPath = new Map([[1, "/media/A/e1.mkv"], [2, "/media/B/e2.mkv"]]);
        appState.selectedFolderPaths = new Set(["/media/A"]);

        expect(getUnifiedSelection().map((entry) => entry.type + ":" + entry.path)).toEqual(["file:/media/B/e2.mkv", "folder:/media/A"]);
    });

    it("returns nothing for an empty selection", () => {
        expect(getUnifiedSelection()).toEqual([]);
    });
});
