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
vi.mock("app/selection-model", () => ({getSelectionPayload: vi.fn(() => ({files: [7, 8], folders: []}))}));
vi.mock("app/selection-summary", () => ({
    getSelectionSummarySnapshot: vi.fn(),
    refreshSelectionSummary: vi.fn(),
    selectionFilterParams: vi.fn(() => new URLSearchParams("library_ids=3")),
}));

/** @type {any} */ let summary;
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
});

beforeEach(() => {
    document.body.innerHTML = BAND;
    csrf.postJson.mockResolvedValue({text: () => Promise.resolve("<p>files</p>")});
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
