/**
 * Media Table. The selection band: the count and size, the pinned tasks, the Files and Totals
 * panes, and Escape.
 *
 * Mirrors: web/assets/js/app/selection-band.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";
import {installActionDelegation} from "app/actions";

vi.mock("app/row-selection", () => ({clearSelection: vi.fn()}));
vi.mock("app/task-picker", () => ({
    renderPinnedTasksStrip: vi.fn(() => {
        document.getElementById("actions-pinned-tasks").innerHTML = '<button class="btn btn--sm pinned-task-btn">Sync Subtitles</button>';
    }),
}));
vi.mock("app/csrf", () => ({csrfToken: () => "test-csrf", postJson: vi.fn()}));
vi.mock("app/selection-model", () => ({
    getSelectionPayload: vi.fn(() => ({files: [7, 8], folders: []})),
    isPathWithin: (path, folder) => path === folder || path.startsWith(folder + "/"),
}));
vi.mock("app/media-grid", () => ({
    getMediaGrid: () => ({
        indexOfId: (id) => (id === 40 ? 0 : -1),
        rowAt: () => ({path: "/media/TV/Show/S01E01.mkv"}),
    }),
}));
vi.mock("app/selection-summary", () => ({
    getSelectionSummarySnapshot: vi.fn(),
    refreshSelectionSummary: vi.fn(),
    rereadSelectionSummary: vi.fn(() => Promise.resolve(false)),
    selectionFilterParams: vi.fn(() => new URLSearchParams("library_ids=3")),
}));

/** @type {any} */ let summary;
/** @type {any} */ let state;
/** @type {any} */ let csrf;
/** @type {any} */ let rowSelection;

const BAND = `
<div id="media-actions-panel">
<section class="media-detail media-selection" data-detail-view="selection">
    <span id="actions-selection-count"></span><span id="selection-size"></span>
    <span id="selection-pinned-lead" hidden></span><span id="actions-pinned-tasks"></span>
    <span id="selection-file-count"></span>
    <div data-pane="selection-files"><div data-pane-loader="selection" data-pane-view="files"></div></div>
    <div data-pane="selection-totals" hidden><div data-pane-loader="selection" data-pane-view="totals"></div></div>
</section>
</div>`;

/**
 * @param {Partial<{files: number, folders: number, accurate: boolean, detailed: boolean, size: string, key: string}>} values
 */
function snapshot(values) {
    summary.getSelectionSummarySnapshot.mockReturnValue({
        files: 2, folders: 0, accurate: true, detailed: true, size: "15.46 GB", key: "a", ...values,
    });
}

function layout(name) {
    document.dispatchEvent(new CustomEvent("media-panel:layout", {detail: {layout: name}}));
}

beforeAll(async () => {
    installActionDelegation();
    await import("app/selection-band");
    summary = await import("app/selection-summary");
    csrf = await import("app/csrf");
    rowSelection = await import("app/row-selection");
    state = (await import("app/state")).appState;
});

beforeEach(() => {
    document.body.innerHTML = BAND;
    state.selectedRowIds = new Set([7, 8]);
    state.selectedFolderPaths = new Set();
    state.selectedFileIdToPath = new Map();
    state.selectAllMatching = false;
    csrf.postJson.mockReset();
    csrf.postJson.mockResolvedValue({text: () => Promise.resolve("<p>files</p>")});
    summary.rereadSelectionSummary.mockReset();
    summary.rereadSelectionSummary.mockResolvedValue(false);
    snapshot({});
});

afterEach(() => {
    layout("idle");
    vi.clearAllMocks();
    document.body.innerHTML = "";
});

describe("the band", () => {
    it("shows the count, the size, the file count and the pinned tasks", () => {
        snapshot({files: 12, key: "count"});
        layout("selection");

        expect(document.getElementById("actions-selection-count").textContent).toBe("12 files selected");
        expect(document.getElementById("selection-size").textContent).toBe("15.46 GB");
        expect(document.getElementById("selection-file-count").textContent).toBe("12");
        expect(document.getElementById("selection-pinned-lead").hidden).toBe(false);
    });

    it("names the files and the folders they came from once a selected folder is counted", () => {
        snapshot({files: 9, folders: 2, key: "folders"});
        layout("selection");

        expect(document.getElementById("actions-selection-count").textContent).toBe("9 files selected across 2 folders");
        expect(document.getElementById("selection-file-count").textContent).toBe("9");
    });

    /**
     * Before the server's answer only the files selected by themselves are known, which are
     * not the files a selected folder holds, so the band names no number until the answer.
     */
    it("says that it counts while a selected folder waits for its count", () => {
        snapshot({files: 1, folders: 1, accurate: false, detailed: false, size: "", key: "counting"});
        layout("selection");

        expect(document.getElementById("actions-selection-count").textContent).toBe("Counting the selected files…");
        expect(document.getElementById("selection-file-count").textContent).toBe("");
        expect(summary.refreshSelectionSummary).toHaveBeenCalled();
    });

    /** Only the server can dedupe a file selected on its own and under a selected folder. */
    it("asks for the summary while the count is a guess, and keeps the last size meanwhile", () => {
        layout("selection");
        snapshot({files: 3, accurate: false, detailed: false, size: "", key: "guess"});

        document.dispatchEvent(new CustomEvent("media-panel:selection"));

        expect(document.getElementById("actions-selection-count").textContent).toBe("3 files selected");
        expect(document.getElementById("selection-size").textContent).toBe("15.46 GB");
        expect(summary.refreshSelectionSummary).toHaveBeenCalled();
    });

    it("draws nothing while it is not shown", () => {
        document.getElementById("media-actions-panel").hidden = true;

        document.dispatchEvent(new CustomEvent("media-panel:selection"));

        expect(document.getElementById("actions-selection-count").textContent).toBe("");
    });
});

describe("the panes", () => {
    it("fetches the open pane for the selection under the table's filters", async () => {
        snapshot({key: "pane"});
        layout("selection");

        await vi.waitFor(() => expect(document.querySelector('[data-pane-view="files"]').innerHTML).toBe("<p>files</p>"));
        expect(csrf.postJson).toHaveBeenCalledWith("/partials/media-selection/files?library_ids=3", {files: [7, 8], folders: []});
    });

    it("asks for the totals view on the Totals pane's first open", async () => {
        const totals = /** @type {HTMLElement} */ (document.querySelector('[data-pane-view="totals"]'));

        totals.dispatchEvent(new CustomEvent("media-panel:load-pane", {bubbles: true}));

        await vi.waitFor(() => expect(csrf.postJson).toHaveBeenCalledWith("/partials/media-selection/files?library_ids=3&view=totals", {files: [7, 8], folders: []}));
    });

    it("fetches again when the selection changes, and drops the answer for the old one", async () => {
        snapshot({key: "first"});
        let answerFirst = () => {};
        csrf.postJson.mockImplementationOnce(() => new Promise((resolve) => {
            answerFirst = () => resolve({text: () => Promise.resolve("<p>old</p>")});
        }));
        layout("selection");

        snapshot({key: "second"});
        document.dispatchEvent(new CustomEvent("media-panel:selection"));
        const files = document.querySelector('[data-pane-view="files"]');
        await vi.waitFor(() => expect(files.innerHTML).toBe("<p>files</p>"));
        answerFirst();
        await Promise.resolve();

        expect(files.innerHTML).toBe("<p>files</p>");
        expect(csrf.postJson).toHaveBeenCalledTimes(2);
    });

    /**
     * Files and Totals load apart. A tab switched while Files is still loading once left Files
     * on its loading line for good, since its answer was dropped as stale and the pane was
     * already marked loaded.
     */
    it("keeps one pane's answer when the other pane loads meanwhile", async () => {
        snapshot({key: "both"});
        let answerFiles = () => {};
        csrf.postJson.mockImplementationOnce(() => new Promise((resolve) => {
            answerFiles = () => resolve({text: () => Promise.resolve("<p>files</p>")});
        }));
        layout("selection");
        const files = document.querySelector('[data-pane-view="files"]');
        const totals = /** @type {HTMLElement} */ (document.querySelector('[data-pane-view="totals"]'));

        csrf.postJson.mockResolvedValueOnce({text: () => Promise.resolve("<p>totals</p>")});
        totals.dispatchEvent(new CustomEvent("media-panel:load-pane", {bubbles: true}));
        await vi.waitFor(() => expect(totals.innerHTML).toBe("<p>totals</p>"));
        answerFiles();

        await vi.waitFor(() => expect(files.innerHTML).toBe("<p>files</p>"));
    });

    it("drops a hidden pane's answer for a selection that has changed since", async () => {
        snapshot({key: "before"});
        layout("selection");
        let answerTotals = () => {};
        csrf.postJson.mockImplementationOnce(() => new Promise((resolve) => {
            answerTotals = () => resolve({text: () => Promise.resolve("<p>old totals</p>")});
        }));
        const totals = /** @type {HTMLElement} */ (document.querySelector('[data-pane-view="totals"]'));
        totals.dispatchEvent(new CustomEvent("media-panel:load-pane", {bubbles: true}));

        snapshot({key: "after"});
        document.dispatchEvent(new CustomEvent("media-panel:selection"));
        answerTotals();
        await new Promise((resolve) => setTimeout(resolve));

        expect(totals.innerHTML).toBe("");
        expect(totals.hasAttribute("data-pane-loaded")).toBe(false);
    });

    it("says so when a pane cannot load", async () => {
        snapshot({key: "broken"});
        csrf.postJson.mockRejectedValueOnce(new Error("offline"));
        layout("selection");

        const files = document.querySelector('[data-pane-view="files"]');
        await vi.waitFor(() => expect(files.textContent).toBe("Could not load the selected files."));
        expect(files.hasAttribute("data-pane-loaded")).toBe(false);
    });
});

/**
 * @param {number[]} ids
 */
function redrawn(ids) {
    document.dispatchEvent(new CustomEvent("media-rows-redrawn", {detail: {ids: new Set(ids), replacedBy: new Map()}}));
}

/** Waits until every fetch of the band has answered and been written. */
async function settle() {
    for (let turn = 0; turn < 10; turn++) {
        await new Promise((resolve) => setTimeout(resolve));
    }
}

describe("a live update of a checked file", () => {
    /**
     * A sync that changes a checked file, such as its size or its title, draws the open pane
     * again in place: the node the person reads stays, keeps its scroll position and the focus,
     * and no loading line shows meanwhile.
     */
    it("draws the open pane again in place", async () => {
        snapshot({key: "live"});
        csrf.postJson.mockResolvedValue({text: () => Promise.resolve('<div class="list"><button id="row-7">7: 1.00 GB</button></div>')});
        layout("selection");
        const files = document.querySelector('[data-pane-view="files"]');
        await vi.waitFor(() => expect(files.textContent).toBe("7: 1.00 GB"));
        const list = files.querySelector(".list");
        const button = /** @type {HTMLElement} */ (files.querySelector("#row-7"));
        button.focus();
        list.scrollTop = 40;
        let answer = () => {};
        csrf.postJson.mockImplementationOnce(() => new Promise((resolve) => {
            answer = () => resolve({text: () => Promise.resolve('<div class="list"><button id="row-7">7: 2.00 GB</button></div>')});
        }));

        redrawn([7]);
        expect(files.textContent).toBe("7: 1.00 GB");
        answer();
        await settle();

        expect(files.textContent).toBe("7: 2.00 GB");
        expect(files.querySelector(".list")).toBe(list);
        expect(document.activeElement).toBe(button);
        expect(list.scrollTop).toBe(40);
        expect(csrf.postJson).toHaveBeenLastCalledWith("/partials/media-selection/files?library_ids=3", {files: [7, 8], folders: []});
    });

    it("asks nothing for a burst that names no checked file, or while the band is not shown", async () => {
        snapshot({key: "other"});
        layout("selection");
        await settle();
        csrf.postJson.mockClear();

        redrawn([99]);
        layout("idle");
        document.querySelector("#media-actions-panel").hidden = true;
        redrawn([7]);
        await settle();

        expect(csrf.postJson).not.toHaveBeenCalled();
    });

    it("asks once more after the running fetch for every burst meanwhile, never in a burst", async () => {
        snapshot({key: "burst"});
        layout("selection");
        await settle();
        csrf.postJson.mockClear();
        let answer = () => {};
        csrf.postJson.mockImplementationOnce(() => new Promise((resolve) => {
            answer = () => resolve({text: () => Promise.resolve("<p>first</p>")});
        }));

        redrawn([7]);
        redrawn([8]);
        redrawn([7, 8]);
        expect(csrf.postJson).toHaveBeenCalledTimes(1);
        answer();
        await settle();

        expect(csrf.postJson).toHaveBeenCalledTimes(2);
        expect(document.querySelector('[data-pane-view="files"]').innerHTML).toBe("<p>files</p>");
    });

    it("counts a file inside a checked folder, and any file while every matching file is checked", async () => {
        snapshot({key: "folder"});
        state.selectedRowIds = new Set();
        state.selectedFolderPaths = new Set(["/media/TV/Show"]);
        layout("selection");
        await settle();
        csrf.postJson.mockClear();

        redrawn([40]);
        await settle();
        expect(csrf.postJson).toHaveBeenCalledTimes(1);

        state.selectedFolderPaths = new Set();
        state.selectAllMatching = true;
        redrawn([41]);
        await settle();
        expect(csrf.postJson).toHaveBeenCalledTimes(2);
    });

    it("takes no answer for a selection that changed while the fetch ran", async () => {
        snapshot({key: "was"});
        layout("selection");
        await settle();
        let answer = () => {};
        csrf.postJson.mockImplementationOnce(() => new Promise((resolve) => {
            answer = () => resolve({text: () => Promise.resolve("<p>old selection</p>")});
        }));

        redrawn([7]);
        snapshot({key: "now"});
        csrf.postJson.mockResolvedValueOnce({text: () => Promise.resolve("<p>new selection</p>")});
        document.dispatchEvent(new CustomEvent("media-panel:selection"));
        await settle();
        answer();
        await settle();

        expect(document.querySelector('[data-pane-view="files"]').innerHTML).toBe("<p>new selection</p>");
    });

    it("answers for a pane still on its loading line that it takes over", async () => {
        snapshot({key: "loading"});
        let answerOpen = () => {};
        csrf.postJson.mockImplementationOnce(() => new Promise((resolve) => {
            answerOpen = () => resolve({text: () => Promise.resolve("<p>before the change</p>")});
        }));
        layout("selection");
        csrf.postJson.mockRejectedValueOnce(new Error("offline"));

        redrawn([7]);
        await settle();
        answerOpen();
        await settle();

        const files = document.querySelector('[data-pane-view="files"]');
        expect(files.textContent).toBe("Could not load the selected files.");
        expect(files.hasAttribute("data-pane-loaded")).toBe(false);
    });

    /**
     * The size line and the open pane are read again for the same change and drawn at once, so
     * the line never shows another size than the pane below it.
     */
    it("reads the size line again with the open pane and draws both at once", async () => {
        snapshot({key: "sized", size: "1.19 GB"});
        layout("selection");
        await settle();
        let answerPane = () => {};
        csrf.postJson.mockImplementationOnce(() => new Promise((resolve) => {
            answerPane = () => resolve({text: () => Promise.resolve("<p>S01E01 1.00 GB</p>")});
        }));
        let answerSummary = () => {};
        summary.rereadSelectionSummary.mockImplementationOnce(() => new Promise((resolve) => {
            answerSummary = () => {
                snapshot({key: "sized", size: "1.84 GB"});
                resolve(true);
            };
        }));
        const size = document.getElementById("selection-size");

        redrawn([7]);
        answerSummary();
        await settle();
        expect(size.textContent).toBe("1.19 GB");
        expect(document.querySelector('[data-pane-view="files"]').innerHTML).toBe("<p>files</p>");
        answerPane();
        await settle();

        expect(size.textContent).toBe("1.84 GB");
        expect(document.querySelector('[data-pane-view="files"]').innerHTML).toBe("<p>S01E01 1.00 GB</p>");
        expect(summary.rereadSelectionSummary).toHaveBeenCalledTimes(1);
    });

    it("reads the summary once more after the running read for every burst meanwhile", async () => {
        snapshot({key: "sized-burst"});
        layout("selection");
        await settle();
        let answer = () => {};
        summary.rereadSelectionSummary.mockImplementationOnce(() => new Promise((resolve) => {
            answer = () => resolve(true);
        }));

        redrawn([7]);
        redrawn([8]);
        redrawn([7, 8]);
        expect(summary.rereadSelectionSummary).toHaveBeenCalledTimes(1);
        answer();
        await settle();

        expect(summary.rereadSelectionSummary).toHaveBeenCalledTimes(2);
    });

    it("reads the size line again with no pane open, and keeps it when the read fails", async () => {
        snapshot({key: "no-pane", size: "1.19 GB"});
        layout("selection");
        await settle();
        document.querySelector('[data-pane="selection-files"]').hidden = true;
        csrf.postJson.mockClear();
        summary.rereadSelectionSummary.mockRejectedValueOnce(new Error("offline"));

        redrawn([7]);
        await settle();
        expect(document.getElementById("selection-size").textContent).toBe("1.19 GB");

        summary.rereadSelectionSummary.mockImplementationOnce(() => {
            snapshot({key: "no-pane", size: "2.00 GB"});
            return Promise.resolve(true);
        });
        redrawn([7]);
        await settle();

        expect(document.getElementById("selection-size").textContent).toBe("2.00 GB");
        expect(csrf.postJson).not.toHaveBeenCalled();
    });

    it("draws no size for a selection that changed while the summary was read", async () => {
        snapshot({key: "sized-was", size: "1.19 GB"});
        layout("selection");
        await settle();
        let answer = () => {};
        summary.rereadSelectionSummary.mockImplementationOnce(() => new Promise((resolve) => {
            answer = () => resolve(true);
        }));

        redrawn([7]);
        snapshot({key: "sized-now", size: "3.00 GB", detailed: false});
        document.dispatchEvent(new CustomEvent("media-panel:selection"));
        answer();
        await settle();

        expect(document.getElementById("selection-size").textContent).toBe("1.19 GB");
    });

    it("keeps what the pane shows when the fetch fails", async () => {
        snapshot({key: "fails"});
        layout("selection");
        await settle();
        csrf.postJson.mockRejectedValueOnce(new Error("offline"));

        redrawn([7]);
        await settle();

        expect(document.querySelector('[data-pane-view="files"]').innerHTML).toBe("<p>files</p>");
    });
});

describe("Escape", () => {
    it("clears the selection while the band shows", () => {
        layout("selection");

        document.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));

        expect(rowSelection.clearSelection).toHaveBeenCalledTimes(1);
    });

    it("leaves the selection alone once the band is gone", () => {
        layout("selection");
        layout("details");

        document.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));

        expect(rowSelection.clearSelection).not.toHaveBeenCalled();
    });
});
