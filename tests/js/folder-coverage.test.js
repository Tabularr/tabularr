/**
 * Tests for folder-coverage.js, which makes a checked folder stand for the files of it the table
 * shows while a filter hides some of its files.
 *
 * The selection model is the real one, and the server's answer is a stand-in for
 * POST /ui/media/selection/task-files.
 *
 * Mirrors: web/assets/js/app/folder-coverage.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/panel-layout", () => ({updatePanelLayout: vi.fn()}));
vi.mock("app/presets", () => ({collectFilterParams: () => new URLSearchParams(document.getElementById("filter-q")?.value ? "q=" + document.getElementById("filter-q").value + "&sort=filename" : "sort=filename")}));
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));

const {appState} = await import("app/state");
const {requestJson} = await import("app/json-request");
const {askFolderCoverage, installFolderCoverage, resetFolderCoverageForTests} = await import("../../web/assets/js/app/folder-coverage.js");
const {
    clearAll,
    deriveFolderCheckboxState,
    folderShownFilesAllChecked,
    getSelectionPayload,
    selectFolder,
    setSelectionView,
    syncMasterCheckbox,
} = await import("app/selection-model");

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

/**
 * The answer the server gives for a subtitle filter: Season 09's subtitles are shown and its
 * video is hidden, while every file of Season 10 is shown.
 */
function answer() {
    return {
        ok: true, status: 200, message: "",
        data: {
            ok: true,
            narrows: true,
            ids: [2, 3],
            folders: ["/tv/Frasier/Season 10"],
            paths: {2: "/tv/Frasier/Season 09/E01.en.srt", 3: "/tv/Frasier/Season 09/E02.en.srt"},
        },
    };
}

beforeEach(() => {
    clearAll();
    resetFolderCoverageForTests();
    installFolderCoverage();
    document.body.innerHTML = '<input type="hidden" id="filter-q" value="Frasier"><input type="checkbox" id="select-all-cb">';
    vi.mocked(requestJson).mockReset();
});

afterEach(() => {
    setSelectionView(null);
});

describe("a folder checked while the table is narrowed", () => {
    it("stands for the files of it the table shows when a filter hides some of its files", async () => {
        vi.mocked(requestJson).mockResolvedValue(answer());

        selectFolder("/tv/Frasier/Season 09");
        selectFolder("/tv/Frasier/Season 10");
        await flush();

        // Both folders checked together are asked about in one request.
        expect(requestJson).toHaveBeenCalledTimes(1);
        const [url, options] = vi.mocked(requestJson).mock.calls[0];
        expect(String(url)).toBe("/ui/media/selection/task-files?q=Frasier");
        expect(options).toEqual({json: {files: [], folders: ["/tv/Frasier/Season 09", "/tv/Frasier/Season 10"]}});

        expect(getSelectionPayload()).toEqual({files: [2, 3], folders: ["/tv/Frasier/Season 10"]});
        expect(deriveFolderCheckboxState("/tv/Frasier/Season 09")).toBe("indeterminate");
        expect(deriveFolderCheckboxState("/tv/Frasier/Season 10")).toBe("checked");
        expect(folderShownFilesAllChecked("/tv/Frasier/Season 09")).toBe(true);
        expect(folderShownFilesAllChecked("/tv/Frasier/Season 10")).toBe(false);
    });

    it("leaves a folder unchecked while the answer was on its way alone", async () => {
        /** @type {(value: any) => void} */
        let resolve = () => {};
        vi.mocked(requestJson).mockReturnValue(new Promise((done) => {
            resolve = done;
        }));

        selectFolder("/tv/Frasier/Season 09");
        await flush();
        clearAll();
        resolve(answer());
        await flush();

        expect(getSelectionPayload()).toEqual({files: [], folders: []});
    });

    it("asks nothing while no filter, search, or run narrows the table", async () => {
        document.getElementById("filter-q").value = "";

        selectFolder("/tv/Frasier/Season 09");
        await flush();

        expect(requestJson).not.toHaveBeenCalled();
        expect(getSelectionPayload()).toEqual({files: [], folders: ["/tv/Frasier/Season 09"]});
    });

    it("keeps the folder whole when the request fails, which the server checks again before an action", async () => {
        vi.mocked(requestJson).mockResolvedValue({ok: false, status: 500, message: "Down", data: null});

        selectFolder("/tv/Frasier/Season 09");
        await flush();

        expect(getSelectionPayload().folders).toEqual(["/tv/Frasier/Season 09"]);
    });

    it("draws a partial folder partly checked under a select all of the filter's matches", async () => {
        vi.mocked(requestJson).mockResolvedValue(answer());
        appState.selectAllMatching = true;

        askFolderCoverage(["/tv/Frasier/Season 09", "/tv/Frasier/Season 10"]);
        await flush();

        expect(deriveFolderCheckboxState("/tv/Frasier/Season 09")).toBe("indeterminate");
        expect(deriveFolderCheckboxState("/tv/Frasier/Season 10")).toBe("checked");
        expect(getSelectionPayload().folders).toEqual([]);
    });
});

describe("the header box", () => {
    it("reads as checked when every row shown is checked, a partial folder's shown files included", async () => {
        vi.mocked(requestJson).mockResolvedValue(answer());
        const rows = [
            {kind: "folder", id: "/tv/Frasier/Season 09", path: "/tv/Frasier/Season 09"},
            {kind: "file", id: 2, path: "/tv/Frasier/Season 09/E01.en.srt"},
            {kind: "file", id: 3, path: "/tv/Frasier/Season 09/E02.en.srt"},
        ];
        setSelectionView({fileRows: () => rows.filter((row) => row.kind === "file"), allRows: () => rows, totalRows: () => rows.length, applied: () => {}});

        selectFolder("/tv/Frasier/Season 09");
        await flush();
        syncMasterCheckbox();

        const master = /** @type {HTMLInputElement} */ (document.getElementById("select-all-cb"));
        expect([master.checked, master.indeterminate]).toEqual([true, false]);
    });
});
