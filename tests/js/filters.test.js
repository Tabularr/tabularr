/**
 * Media Table filter submission, history and URL sync.
 *
 * Mirrors: web/assets/js/app/filters.js
 *
 * Eleven other test files mock this module; none run it. What they mock away is
 * the part that decides what the table is asked next, which page, which path,
 * whether the detail panel still belongs to the row on screen. So it is
 * exercised here for real, with only its collaborators (presets, detail-panel)
 * stubbed.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {loadOnce} from "./support/load-once.js";

vi.mock("app/presets", () => ({
    dispatchLibraryPanelRefresh: vi.fn(),
    fetchTable: vi.fn(),
    initPresetDropdowns: vi.fn(),
    // The real helper's rule: equal, or one nested under the other.
    pathsShareRoot: vi.fn((a, b) => {
        const na = String(a).replace(/\/+$/, "");
        const nb = String(b).replace(/\/+$/, "");
        return na === nb || na.startsWith(nb + "/") || nb.startsWith(na + "/");
    }),
    renderFilterPresetSelect: vi.fn(),
    renderLibraryPresetSelect: vi.fn(),
    updateLibraryScopeWarning: vi.fn(),
}));
vi.mock("app/detail-panel", () => ({
    clearDetailSelectionForTableReload: vi.fn(),
    loadTitleInDetailShell: vi.fn(),
    lookupTitleIdByPath: vi.fn(() => Promise.resolve(null)),
}));
vi.mock("app/table-layout", () => ({showEmptyOverlay: vi.fn()}));

/**
 * The control registry is read from window.mediaUiBootstrap at module load, so
 * it has to be in place before the first import, and a test that changes it
 * needs a fresh module graph.
 */
const CONTROL_REGISTRY = [
    {key: "path", domId: "filter-path", queryParam: "path", settingKey: null, scope: "ephemeral",
        gate: null, multiValue: false, inShareableUrl: true, default: ""},
    {key: "title", domId: "filter-title-id", queryParam: "title_id", settingKey: null, scope: "ephemeral",
        gate: null, multiValue: false, inShareableUrl: true, default: ""},
    {key: "q", domId: "filter-q", queryParam: "q", settingKey: null, scope: "ephemeral",
        gate: null, multiValue: false, inShareableUrl: true, default: ""},
    {key: "temp_filters", domId: "filter-temp", queryParam: "temp_filters", settingKey: null,
        scope: "ephemeral", gate: null, multiValue: true, inShareableUrl: true, default: ""},
    {key: "task_results", domId: "task-result-job-id", queryParam: "task_results", settingKey: null,
        scope: "ephemeral", gate: null, multiValue: false, inShareableUrl: true, default: ""},
    {key: "column_preset", domId: "filter-column-preset-id", queryParam: "column_preset_id", settingKey: null, scope: "persistent",
        gate: "ui.default_column_preset", multiValue: false, inShareableUrl: false, default: ""},
    {key: "view", domId: "view-mode", queryParam: "view", settingKey: "view", scope: "persistent",
        gate: null, multiValue: false, inShareableUrl: true, default: "flat"},
    {key: "additional_files", domId: "additional-files", queryParam: "additional_files", settingKey: null, scope: "ephemeral",
        gate: null, multiValue: false, inShareableUrl: true, default: ""},
];

/** @type {any} */ let filters;
/** @type {any} */ let presets;
/** @type {any} */ let detailPanel;
/** @type {any} */ let tableLayout;
/** @type {any} */ let appState;

async function loadFilters() {
    vi.resetModules();
    window.mediaUiBootstrap = {...window.mediaUiBootstrap, controlRegistry: CONTROL_REGISTRY, controlGates: {}, pendingFileHighlight: null};
    presets = await import("app/presets");
    detailPanel = await import("app/detail-panel");
    tableLayout = await import("app/table-layout");
    ({appState} = await import("app/state"));
    appState.filterAutoApplyTimerId = null;
    appState._topSearchCommitPending = false;
    filters = await import("app/filters");
}

/**
 * The Media Table form as the server renders it: a visible control per
 * hidden twin, since submitFilters' whole job is copying one into the other.
 */
const FORM = `
<form id="media-filters">
  <input type="hidden" id="filter-page" value="4">
  <input type="hidden" id="filter-view" value="flat">
  <input type="hidden" id="filter-preset-id" value="__none__">
  <input type="hidden" id="filter-column-preset-id" value="">
  <input type="hidden" id="filter-q" value="">
  <input type="hidden" id="filter-path" value="">
  <input type="hidden" id="filter-title-id" value="">
  <input type="hidden" id="filter-library-ids" value="">
  <input type="hidden" id="filter-temp" value="">
  <input type="hidden" id="filter-sort" value="size">
  <input type="hidden" id="filter-dir" value="desc">
  <input type="hidden" id="task-result-job-id" value="">
  <input type="hidden" id="additional-files" value="">
  <select id="view-mode"><option value="flat">Flat</option><option value="tree">Tree</option></select>
  <select id="preset-id"><option value="__none__">Show all</option><option value="12">Big files</option></select>
  <select id="column-preset-id"><option value="">Default</option><option value="3">Wide</option></select>
</form>
<input type="search" id="top-search" value="">
<input type="text" id="path-nav-input" value="">
<div id="media-table-overlay" class="is-visible"></div>`;

function setPage(pageId) {
    document.body.setAttribute("data-page", pageId);
}

// The first test would load these modules cold inside its time limit. See support/load-once.
await loadOnce(loadFilters);

beforeEach(async () => {
    await loadFilters();
    document.body.innerHTML = FORM;
    setPage("media-table");
    history.replaceState(null, "");
});

afterEach(() => {
    vi.useRealTimers();
    vi.clearAllMocks();
});

describe("asking the table the same question again", () => {
    /**
     * The distinction in the module: a file imported into the folder on
     * screen changes what the same query would answer, but nothing about the
     * view has changed. Resetting to page one throws the user somewhere else to
     * show them a row that may not even be on page one.
     */
    it("keeps the current page when only the disk changed, and resets it when the query did", () => {
        filters.refreshMediaTable("drop-import");

        expect(document.getElementById("filter-page").value).toBe("4");
        expect(appState._nextTableFetchReason).toBe("drop-import");
        expect(presets.fetchTable).toHaveBeenCalledTimes(1);

        filters.submitFilters();

        expect(document.getElementById("filter-page").value).toBe("1");
        expect(appState._nextTableFetchReason).toBe("submitFilters");
    });

    it("records the page it was sent to, and says why", () => {
        filters.goToPage(7);

        expect(document.getElementById("filter-page").value).toBe("7");
        expect(appState._nextTableFetchReason).toBe("pagination");
        expect(presets.fetchTable).toHaveBeenCalledTimes(1);
    });
});

describe("submitting the filters", () => {
    it("shows comparison columns for a preset with a field comparison", () => {
        document.body.insertAdjacentHTML("beforeend", `
            <input id="filter-temp-filters" value="">
            <input id="show-comparison-columns" value="">
            <div data-table-options-group="columns" hidden>
                <label id="comparison-columns-control" class="table-options-row" hidden>
                    <input type="checkbox" id="comparison-columns-toggle">
                </label>
            </div>`);
        appState.filterPresets = [{id: "12", rules: [{enabled: true, compare_to: {source: "title", field: "year"}}]}];
        document.getElementById("preset-id").value = "12";

        filters.submitFilters();

        const group = document.querySelector('[data-table-options-group="columns"]');
        expect(document.getElementById("comparison-columns-control").hidden).toBe(false);
        expect(group.hidden).toBe(false);
        document.getElementById("preset-id").value = "__none__";
        filters.submitFilters();
        expect(document.getElementById("comparison-columns-control").hidden).toBe(true);
        expect(group.hidden).toBe(true);
    });

    it("copies each visible control into the hidden input the request is built from", () => {
        document.getElementById("view-mode").value = "tree";
        document.getElementById("preset-id").value = "12";
        document.getElementById("column-preset-id").value = "3";
        document.getElementById("top-search").value = "blade runner";
        document.getElementById("path-nav-input").value = "  /media/Movies  ";

        filters.submitFilters();

        expect(document.getElementById("filter-view").value).toBe("tree");
        expect(document.getElementById("filter-preset-id").value).toBe("12");
        expect(document.getElementById("filter-column-preset-id").value).toBe("3");
        expect(document.getElementById("filter-q").value).toBe("blade runner");
        expect(document.getElementById("filter-path").value).toBe("/media/Movies");
    });

    /**
     * Moving between two folders must drop the detail panel: it still shows the
     * title the previous folder resolved to, and would sit over the new one
     * until the lookup returns.
     */
    it("drops a stale detail selection when moving from one folder to another", async () => {
        document.getElementById("filter-path").value = "/media/Movies";
        document.getElementById("path-nav-input").value = "/media/Shows";

        filters.submitFilters();
        await vi.waitFor(() => expect(presets.fetchTable).toHaveBeenCalled());

        expect(detailPanel.clearDetailSelectionForTableReload).toHaveBeenCalledTimes(1);
    });

    it("keeps the detail panel when arriving at a folder from no folder at all", async () => {
        document.getElementById("path-nav-input").value = "/media/Movies";

        filters.submitFilters();
        await vi.waitFor(() => expect(presets.fetchTable).toHaveBeenCalled());

        expect(detailPanel.clearDetailSelectionForTableReload).not.toHaveBeenCalled();
    });

    it("resolves the folder's title before fetching, so the detail panel can follow", async () => {
        document.getElementById("path-nav-input").value = "/media/Movies";

        filters.submitFilters();

        expect(detailPanel.lookupTitleIdByPath).toHaveBeenCalledWith("/media/Movies");
        await vi.waitFor(() => expect(presets.fetchTable).toHaveBeenCalledTimes(1));
    });

    /** A lookup that fails must not swallow the table fetch with it. */
    it("still fetches the table when the folder's title cannot be resolved", async () => {
        detailPanel.lookupTitleIdByPath.mockRejectedValue(new Error("offline"));
        document.getElementById("path-nav-input").value = "/media/Movies";

        filters.submitFilters();

        await vi.waitFor(() => expect(presets.fetchTable).toHaveBeenCalledTimes(1));
    });

    it("fetches straight away when there is no folder to resolve", () => {
        document.getElementById("top-search").value = "blade runner";

        filters.submitFilters();

        expect(detailPanel.lookupTitleIdByPath).not.toHaveBeenCalled();
        expect(presets.fetchTable).toHaveBeenCalledTimes(1);
    });
});

describe("clearing every filter", () => {
    /**
     * Presentation is not a filter. Clearing must not throw away the view mode,
     * the columns or the sort the user set up to look at the data.
     */
    it("empties the content filters and leaves the presentation controls standing", () => {
        document.getElementById("filter-library-ids").value = "3,4";
        document.getElementById("filter-path").value = "/media/Movies";
        document.getElementById("path-nav-input").value = "/media/Movies";
        document.getElementById("filter-q").value = "blade";
        document.getElementById("top-search").value = "blade";
        document.getElementById("filter-temp").value = "size>1GB";
        document.getElementById("preset-id").value = "12";
        document.getElementById("filter-preset-id").value = "12";
        appState.currentFilterPresetId = "12";
        document.getElementById("view-mode").value = "tree";
        document.getElementById("filter-sort").value = "size";

        filters.clearAllFiltersAndSubmit();

        expect(document.getElementById("filter-library-ids").value).toBe("");
        expect(document.getElementById("filter-path").value).toBe("");
        expect(document.getElementById("path-nav-input").value).toBe("");
        expect(document.getElementById("filter-q").value).toBe("");
        expect(document.getElementById("top-search").value).toBe("");
        expect(document.getElementById("filter-temp").value).toBe("");
        expect(document.getElementById("preset-id").value).toBe("__none__");
        expect(document.getElementById("filter-preset-id").value).toBe("__none__");
        expect(appState.currentFilterPresetId).toBe("__none__");

        expect(document.getElementById("view-mode").value).toBe("tree");
        expect(document.getElementById("filter-sort").value).toBe("size");
    });

    /**
     * The job's display name rides on the control. TaskResultsChips() reads it
     * and would otherwise be reused as the label of the next results view
     * opened from the URL.
     */
    it("also drops the task-results label riding on the control", () => {
        const control = document.getElementById("task-result-job-id");
        control.value = "912";
        control.dataset.taskLabel = "Subtitle fixer — Tuesday";

        filters.clearAllFiltersAndSubmit();

        expect(control.value).toBe("");
        expect(control.dataset.taskLabel).toBe("");
    });

    it("clears the filter alone, where the table is, for a filter the server refused", async () => {
        document.getElementById("filter-library-ids").value = "3";
        document.getElementById("filter-path").value = "/media/Movies";
        document.getElementById("path-nav-input").value = "/media/Movies";
        document.getElementById("filter-q").value = "blade";
        document.getElementById("top-search").value = "blade";
        document.getElementById("filter-temp").value = "{";
        document.getElementById("preset-id").value = "12";
        document.getElementById("filter-preset-id").value = "12";
        appState.currentFilterPresetId = "12";
        const cleared = vi.fn();
        document.addEventListener("media-filters-cleared", cleared, {once: true});

        filters.clearFilterAndSubmit();

        expect(["filter-temp", "preset-id", "filter-preset-id"].map(id => document.getElementById(id).value)).toEqual(["", "__none__", "__none__"]);
        expect(appState.currentFilterPresetId).toBe("__none__");
        expect(["filter-library-ids", "filter-path", "filter-q"].map(id => document.getElementById(id).value)).toEqual(["3", "/media/Movies", "blade"]);
        expect(presets.renderFilterPresetSelect).toHaveBeenCalled();
        await vi.waitFor(() => expect(presets.fetchTable).toHaveBeenCalledTimes(1));
        expect(cleared).not.toHaveBeenCalled();
    });

    it("redraws the preset selects, hides the overlay and announces the clear", () => {
        const seen = [];
        document.addEventListener("media-filters-cleared", () => seen.push("cleared"));

        filters.clearAllFiltersAndSubmit();

        expect(presets.renderFilterPresetSelect).toHaveBeenCalled();
        expect(presets.renderLibraryPresetSelect).toHaveBeenCalled();
        expect(presets.updateLibraryScopeWarning).toHaveBeenCalled();
        expect(detailPanel.clearDetailSelectionForTableReload).toHaveBeenCalled();
        expect(document.getElementById("media-table-overlay").classList.contains("is-visible")).toBe(false);
        expect(seen).toEqual(["cleared"]);
        expect(presets.fetchTable).toHaveBeenCalledTimes(1);
    });

    it("forgets a scan result that was waiting to be reported", () => {
        appState._pendingScanPath = "/media/Movies";
        appState._pendingScanError = "Permission denied";

        filters.clearAllFiltersAndSubmit();

        expect(appState._pendingScanPath).toBeNull();
        expect(appState._pendingScanError).toBeNull();
    });

});

/**
 * The jump rules of docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings".
 * A jump drops the lenses its Keep switches allow it to, and two places that contradict
 * each other let the one just set win.
 */
describe("a jump", () => {
    const TEMP_RULES = JSON.stringify([{source: "title", field: "title_tags", operator: "has_any", values: ["anime"]}]);

    function value(id) {
        return document.getElementById(id).value;
    }

    /** Every lens and place set, with the Keep switches at their shipped defaults. */
    function standInAFilteredFolder() {
        appState.jumpKeepsFilterPreset = true;
        appState.jumpKeepsSearch = false;
        appState.jumpKeepsTempFilter = false;
        appState.filterLookupData = {libraries: [
            {id: 3, root_paths: ["/media/TV"]},
            {id: 4, root_paths: ["/media/Movies"]},
        ]};
        document.getElementById("filter-library-ids").value = "3";
        document.getElementById("filter-path").value = "/media/TV/Show";
        document.getElementById("path-nav-input").value = "/media/TV/Show";
        document.getElementById("filter-q").value = "pilot";
        document.getElementById("top-search").value = "pilot";
        document.getElementById("filter-temp").value = TEMP_RULES;
        document.getElementById("preset-id").value = "12";
        document.getElementById("filter-preset-id").value = "12";
        appState.currentFilterPresetId = "12";
    }

    it("drops the search and the temporary filter and keeps the preset by default", () => {
        standInAFilteredFolder();

        filters.beginJump("path");

        expect(value("filter-q")).toBe("");
        expect(value("top-search")).toBe("");
        expect(value("filter-temp")).toBe("");
        expect(value("preset-id")).toBe("12");
        expect(value("filter-library-ids")).toBe("3");
        expect(value("path-nav-input")).toBe("/media/TV/Show");
    });

    it.each([
        ["jumpKeepsSearch", "filter-q", "pilot", ""],
        ["jumpKeepsTempFilter", "filter-temp", TEMP_RULES, ""],
        ["jumpKeepsFilterPreset", "preset-id", "12", "__none__"],
    ])("follows %s on and off", (setting, id, kept, dropped) => {
        standInAFilteredFolder();
        appState[setting] = true;
        filters.beginJump("path");
        expect(value(id)).toBe(kept);

        standInAFilteredFolder();
        appState[setting] = false;
        filters.beginJump("path");
        expect(value(id)).toBe(dropped);
    });

    it("resets Also Show to Matching files only when it dropped a lens", () => {
        standInAFilteredFolder();
        appState.jumpKeepsSearch = true;
        appState.jumpKeepsTempFilter = true;
        document.getElementById("additional-files").value = "siblings";

        filters.beginJump("path");
        expect(value("additional-files")).toBe("siblings");

        appState.jumpKeepsSearch = false;
        filters.beginJump("path");
        expect(value("additional-files")).toBe("");
    });

    it("leaves Also Show alone when the lenses it would drop were already empty", () => {
        appState.jumpKeepsFilterPreset = false;
        document.getElementById("additional-files").value = "siblings";

        filters.beginJump("library");

        expect(value("additional-files")).toBe("siblings");
    });

    it("empties the folder and the library for every library and for task results", () => {
        for (const target of ["all_libraries", "task_results"]) {
            standInAFilteredFolder();
            filters.beginJump(target);
            expect(value("filter-library-ids")).toBe("");
            expect(value("filter-path")).toBe("");
            expect(value("path-nav-input")).toBe("");
        }
    });

    it("reloads the banner above the table whenever it empties a chosen library", () => {
        for (const leave of [
            () => filters.beginJump("all_libraries"),
            () => filters.beginJump("task_results"),
            () => filters.clearAllFiltersAndSubmit(),
            () => {
                document.getElementById("path-nav-input").value = "/media/Movies/Heat";
                filters.reconcilePlaces("path");
            },
        ]) {
            standInAFilteredFolder();
            presets.dispatchLibraryPanelRefresh.mockClear();
            leave();
            expect(value("filter-library-ids")).toBe("");
            expect(presets.dispatchLibraryPanelRefresh).toHaveBeenCalledWith("libraryChanged");
        }
    });

    it("leaves the banner alone when no library was chosen", () => {
        standInAFilteredFolder();
        document.getElementById("filter-library-ids").value = "";
        presets.dispatchLibraryPanelRefresh.mockClear();

        filters.beginJump("all_libraries");

        expect(presets.dispatchLibraryPanelRefresh).not.toHaveBeenCalled();
    });

    it("leaves the task results only when they are the target", () => {
        const control = document.getElementById("task-result-job-id");
        control.value = "912";
        filters.beginJump("task_results");
        expect(control.value).toBe("912");

        filters.beginJump("path");
        expect(control.value).toBe("");
    });

    it("follows the Opening a Title switches for a title, and always drops the search", () => {
        standInAFilteredFolder();
        appState.jumpKeepsSearch = true;
        appState.jumpKeepsTempFilter = true;
        appState.titleKeepsFilterPreset = false;
        appState.titleKeepsTempFilter = false;

        filters.beginJump("title");

        expect(value("filter-q")).toBe("");
        expect(value("filter-temp")).toBe("");
        expect(value("preset-id")).toBe("__none__");

        standInAFilteredFolder();
        appState.titleKeepsFilterPreset = true;
        appState.titleKeepsTempFilter = true;

        filters.beginJump("title");

        expect(value("filter-temp")).toBe(TEMP_RULES);
        expect(value("preset-id")).toBe("12");
        appState.titleKeepsFilterPreset = false;
        appState.titleKeepsTempFilter = false;
    });

    it("empties a title with the folder, because the two share one place", () => {
        standInAFilteredFolder();
        const title = document.getElementById("filter-title-id");
        title.value = "42";
        title.dataset.titleName = "Show";
        title.dataset.titlePath = "/media/TV/Show";

        filters.beginJump("all_libraries");

        expect(title.value).toBe("");
        expect(title.dataset.titleName).toBe("");
        expect(value("filter-path")).toBe("");
    });

    it("forgets a pending scan result and the detail selection", () => {
        appState._pendingScanPath = "/media/TV";
        appState._pendingScanError = "Permission denied";

        filters.beginJump("title");

        expect(appState._pendingScanPath).toBeNull();
        expect(appState._pendingScanError).toBeNull();
        expect(detailPanel.clearDetailSelectionForTableReload).toHaveBeenCalled();
    });

    it("selects All libraries for a path outside the chosen library", () => {
        standInAFilteredFolder();
        document.getElementById("path-nav-input").value = "/media/Movies/Heat";

        filters.reconcilePlaces("path");

        expect(value("filter-library-ids")).toBe("");
        expect(value("path-nav-input")).toBe("/media/Movies/Heat");
    });

    it("keeps the library for a path inside it", () => {
        standInAFilteredFolder();
        document.getElementById("path-nav-input").value = "/media/TV/Other Show";

        filters.reconcilePlaces("path");

        expect(value("filter-library-ids")).toBe("3");
    });

    it("keeps a folder inside a new library and drops one outside it", () => {
        standInAFilteredFolder();
        filters.reconcilePlaces("library");
        expect(value("path-nav-input")).toBe("/media/TV/Show");

        document.getElementById("filter-library-ids").value = "4";
        filters.reconcilePlaces("library");
        expect(value("path-nav-input")).toBe("");
        expect(value("filter-path")).toBe("");
    });

    it("keeps both places when the chosen library has no known root", () => {
        standInAFilteredFolder();
        document.getElementById("filter-library-ids").value = "9";

        filters.reconcilePlaces("library");
        filters.reconcilePlaces("path");

        expect(value("filter-library-ids")).toBe("9");
        expect(value("path-nav-input")).toBe("/media/TV/Show");
    });

    /**
     * The order that proves the model. A lens never clears a place and never another lens,
     * so a library, a preset and a tag combine in either order. The tag narrows the current
     * places, which is Open Tags in All Libraries off, and the library switch keeps the tag,
     * which is Keep Temporary Filter on, since with either default the jump drops the other.
     */
    describe("combines a library, a preset and a tag in either order", () => {
        function chooseLibrary(id) {
            document.getElementById("filter-library-ids").value = id;
            filters.beginJump("library");
            filters.reconcilePlaces("library");
        }

        function choosePreset(id) {
            document.getElementById("preset-id").value = id;
            document.getElementById("filter-preset-id").value = id;
        }

        function chooseTag() {
            document.getElementById("filter-temp").value = TEMP_RULES;
        }

        beforeEach(() => {
            appState.jumpKeepsFilterPreset = true;
            appState.jumpKeepsTempFilter = true;
            appState.filterLookupData = {libraries: [{id: 3, root_paths: ["/media/TV"]}]};
        });

        function expectAllThree() {
            expect(value("filter-library-ids")).toBe("3");
            expect(value("preset-id")).toBe("12");
            expect(value("filter-temp")).toBe(TEMP_RULES);
        }

        it("library, then preset, then tag", () => {
            chooseLibrary("3");
            choosePreset("12");
            chooseTag();
            expectAllThree();
        });

        it("tag, then preset, then library", () => {
            chooseTag();
            choosePreset("12");
            chooseLibrary("3");
            expectAllThree();
        });
    });
});

describe("the Also Show mode", () => {
    /** The table shell, which says whether a filter narrows the rows on screen. */
    function shell(narrows) {
        document.body.insertAdjacentHTML("beforeend", '<div id="media-table-wrapper"><div class="virtual-table-shell"'
            + (narrows ? ' data-filter-narrows="1"' : '') + "></div></div>");
    }

    /** The Also Show mode menu as filter-preset-select.php renders it, built by the combobox. */
    async function contextMenu() {
        document.body.insertAdjacentHTML("beforeend", '<div class="filter-preset-group"><div id="additional-files-combo" hidden></div></div>');
        const {createComboBox} = await import("app/combobox");
        return createComboBox({
            container: document.getElementById("additional-files-combo"),
            registryId: "additional-files-combo",
            className: "combobox--icon-menu",
            selectedValue: "matches",
            options: [
                {value: "matches", label: "Only matching files"},
                {value: "folder", label: "Files in the same folder"},
                {value: "title", label: "Files for the same title"},
            ],
        });
    }

    /** A later filter would otherwise open in a mode no chip names any more. */
    it("returns to Matching files when every filter is cleared", () => {
        document.getElementById("additional-files").value = "title";

        filters.clearAllFiltersAndSubmit();

        expect(document.getElementById("additional-files").value).toBe("");
    });

    it("shows its menu only while a filter narrows the table", async () => {
        await contextMenu();
        shell(false);
        filters.renderAdditionalFilesControl();
        const group = document.querySelector(".filter-preset-group");
        expect(document.getElementById("additional-files-combo").hidden).toBe(true);
        expect(group.classList.contains("has-additional-files")).toBe(false);

        document.getElementById("media-table-wrapper").remove();
        shell(true);
        filters.renderAdditionalFilesControl();
        expect(document.getElementById("additional-files-combo").hidden).toBe(false);
        expect(group.classList.contains("has-additional-files")).toBe(true);
    });

    it("writes the mode from its menu and reloads the table", async () => {
        const combo = await contextMenu();
        shell(true);
        filters.initMediaFilterAutoApply();

        combo.setValue("title");
        expect(document.getElementById("additional-files").value).toBe("title");
        combo.setValue("matches");
        expect(document.getElementById("additional-files").value).toBe("");

        expect(presets.fetchTable).toHaveBeenCalledTimes(2);
    });

    /**
     * An absent `additional_files` opens the preset's default, so Matching files on a preset whose
     * default is another mode is named `matches`, and a reload keeps it.
     */
    it("names Matching files in the URL only while the preset's default is another mode", async () => {
        const combo = await contextMenu();
        shell(true);
        filters.initMediaFilterAutoApply();
        appState.filterPresets = [{id: "12", name: "SD", rules: [], additional_files: "title"}, {id: "13", name: "HDR", rules: [], additional_files: ""}];
        const {collectShareableUrlParams} = await import("app/control-registry");

        document.getElementById("preset-id").value = "12";
        combo.setValue("title");
        combo.setValue("matches");
        expect(document.getElementById("additional-files").value).toBe("matches");
        expect(collectShareableUrlParams().get("additional_files")).toBe("matches");
        expect(combo.getValue()).toBe("matches");

        filters.setAdditionalFiles("");
        expect(document.getElementById("additional-files").value).toBe("matches");

        document.getElementById("preset-id").value = "13";
        filters.setAdditionalFiles("matches");
        expect(document.getElementById("additional-files").value).toBe("");
        expect(collectShareableUrlParams().has("additional_files")).toBe(false);
    });

    /** Choosing a preset opens it in its default, and a preset without one in Matching files. */
    it("follows the default of the preset chosen", () => {
        appState.filterPresets = [{id: "12", name: "SD", rules: [], additional_files: "title"}, {id: "13", name: "HDR", rules: [], additional_files: ""}];
        document.getElementById("additional-files").value = "folder";

        filters.applyFilterPresetAdditionalFiles("12");
        expect(document.getElementById("additional-files").value).toBe("title");

        filters.applyFilterPresetAdditionalFiles("13");
        expect(document.getElementById("additional-files").value).toBe("");

        document.getElementById("additional-files").value = "folder";
        filters.applyFilterPresetAdditionalFiles("__none__");
        expect(document.getElementById("additional-files").value).toBe("");
    });

    it("shows the mode in force on its menu after a table swap", async () => {
        const combo = await contextMenu();
        shell(true);
        filters.initMediaFilterAutoApply();
        document.getElementById("additional-files").value = "folder";

        document.getElementById("media-table-wrapper")
            .dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));

        expect(combo.getValue()).toBe("folder");
        expect(presets.fetchTable).not.toHaveBeenCalled();
    });
});

describe("the auto-apply debounce", () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    it("waits before submitting, and a second edit supersedes the first", () => {
        filters.queueFilterAutoApply();
        vi.advanceTimersByTime(200);
        filters.queueFilterAutoApply();
        vi.advanceTimersByTime(200);

        expect(presets.fetchTable).not.toHaveBeenCalled();

        vi.advanceTimersByTime(60);

        expect(presets.fetchTable).toHaveBeenCalledTimes(1);
    });

    /**
     * A search lives in two states before it reaches the table. Staged (still
     * inside the search area) and queued (the timer is counting). Anything that
     * supersedes it has to drop both, or the superseded search lands ~260ms
     * later and overwrites the result the user actually chose.
     */
    it("drops both the staged and the queued search when something supersedes it", () => {
        filters.queueFilterAutoApply();
        // Staged again after queueing: the user kept typing inside the search area.
        appState._topSearchCommitPending = true;

        filters.cancelFilterAutoApply();
        vi.advanceTimersByTime(1000);

        expect(presets.fetchTable).not.toHaveBeenCalled();
        expect(appState._topSearchCommitPending).toBe(false);
        expect(appState.filterAutoApplyTimerId).toBeNull();
    });

    it("is safe to cancel when nothing is queued", () => {
        expect(() => filters.cancelFilterAutoApply()).not.toThrow();
        vi.advanceTimersByTime(1000);
        expect(presets.fetchTable).not.toHaveBeenCalled();
    });
});

describe("wiring the form up", () => {
    it("submits on a view-mode change, binding the control only once", () => {
        filters.bindMediaFilterChangeHandlers();
        filters.bindMediaFilterChangeHandlers();

        document.getElementById("view-mode").dispatchEvent(new Event("change"));

        expect(presets.fetchTable).toHaveBeenCalledTimes(1);
    });

    it("submits the form itself without letting the browser navigate", () => {
        filters.initMediaFilterAutoApply();
        const event = new Event("submit", {cancelable: true});

        document.getElementById("media-filters").dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
        expect(presets.fetchTable).toHaveBeenCalledTimes(1);
        expect(presets.initPresetDropdowns).toHaveBeenCalled();
    });

    /**
     * The native clear on <input type="search"> bypasses `input` entirely, so
     * `search` is bound: it is an explicit "empty it now" that needs no blur to
     * mean what it says.
     */
    it("re-queries when the search box is cleared with its own native control", () => {
        vi.useFakeTimers();
        filters.initMediaFilterAutoApply();

        document.getElementById("top-search").dispatchEvent(new Event("search"));
        vi.advanceTimersByTime(300);

        expect(presets.fetchTable).toHaveBeenCalledTimes(1);
    });

    it("makes the view toggle write the mode, mark itself, and re-query", () => {
        document.body.insertAdjacentHTML("beforeend", `
            <button class="view-toggle-btn is-active" data-view="flat"></button>
            <button class="view-toggle-btn" data-view="tree"></button>`);
        filters.initViewToggleButtons();

        document.querySelector('.view-toggle-btn[data-view="tree"]').click();

        expect(document.getElementById("view-mode").value).toBe("tree");
        expect(document.querySelector('.view-toggle-btn[data-view="tree"]').classList.contains("is-active")).toBe(true);
        expect(document.querySelector('.view-toggle-btn[data-view="flat"]').classList.contains("is-active")).toBe(false);
        expect(presets.fetchTable).toHaveBeenCalledTimes(1);
    });

    it("re-queries and re-checks the library scope when a preset is picked", () => {
        filters.onFilterPresetChange(document.getElementById("preset-id"));

        expect(presets.updateLibraryScopeWarning).toHaveBeenCalled();
        expect(presets.fetchTable).toHaveBeenCalledTimes(1);
    });
});

describe("restoring state from the URL", () => {
    function withSearch(search, run) {
        const realLocation = window.location;
        Object.defineProperty(window, "location", {configurable: true, value: {...realLocation, search}});
        try {
            run();
        } finally {
            Object.defineProperty(window, "location", {configurable: true, value: realLocation});
        }
    }

    it("restores a title from its page address and the folder its history entry recorded", () => {
        const realLocation = window.location;
        Object.defineProperty(window, "location", {
            configurable: true,
            value: {...realLocation, pathname: "/media/title/42/the-wire", search: "?view=tree"},
        });
        history.replaceState({title: {id: 42, name: "The Wire", path: "/media/TV/The Wire"}}, "");
        try {
            filters.restoreStateFromUrl();
        } finally {
            Object.defineProperty(window, "location", {configurable: true, value: realLocation});
        }

        const title = document.getElementById("filter-title-id");
        expect(title.value).toBe("42");
        expect(title.dataset.titleName).toBe("The Wire");
        expect(document.getElementById("filter-path").value).toBe("/media/TV/The Wire");
        expect(document.getElementById("path-nav-input").value).toBe("/media/TV/The Wire");
    });

    it("leaves a title the address no longer names", () => {
        const title = document.getElementById("filter-title-id");
        title.value = "42";
        title.dataset.titleName = "The Wire";

        withSearch("?path=%2Fmedia%2FMovies", () => filters.restoreStateFromUrl());

        expect(title.value).toBe("");
        expect(title.dataset.titleName).toBe("");
        expect(document.getElementById("filter-path").value).toBe("/media/Movies");
    });

    it("writes the controls the URL carries", () => {
        withSearch("?path=%2Fmedia%2FMovies&q=blade", () => filters.restoreStateFromUrl());

        expect(document.getElementById("filter-path").value).toBe("/media/Movies");
        expect(document.getElementById("filter-q").value).toBe("blade");
        expect(document.getElementById("top-search").value).toBe("blade");
        expect(document.getElementById("path-nav-input").value).toBe("/media/Movies");
    });

    /**
     * A control whose param is absent must be cleared to its default. Left
     * alone, a stale value leaks into the URL that fetchTable builds next. A
     * path typed in the nav bar survived clicking Back.
     */
    it("clears a control the URL no longer carries instead of leaking it forward", () => {
        document.getElementById("filter-path").value = "/media/Movies";
        document.getElementById("view-mode").value = "tree";

        withSearch("?q=blade", () => filters.restoreStateFromUrl());

        expect(document.getElementById("filter-path").value).toBe("");
        expect(document.getElementById("view-mode").value).toBe("flat");
    });

    /**
     * Sort and dir are settings-driven, not registry controls, and the server
     * already rendered the user's saved choice. Overwriting them with a
     * hard-coded default can force the wrong SQLite index and turn a sub-second
     * query into a seven-second one.
     */
    it("leaves the server-rendered sort alone unless the URL names one", () => {
        withSearch("?q=blade", () => filters.restoreStateFromUrl());

        expect(document.getElementById("filter-sort").value).toBe("size");
        expect(document.getElementById("filter-dir").value).toBe("desc");

        withSearch("?sort=name&dir=asc", () => filters.restoreStateFromUrl());

        expect(document.getElementById("filter-sort").value).toBe("name");
        expect(document.getElementById("filter-dir").value).toBe("asc");
    });

    /**
     * The URL leaves the sort out and fetchTable() records it in the entry, so Forward returns
     * to the sort that entry showed rather than keeping the one on screen.
     */
    it("restores the sort the history entry recorded", () => {
        history.replaceState({sort: "filename", dir: "asc"}, "");

        withSearch("?q=blade", () => filters.restoreStateFromUrl());

        expect(document.getElementById("filter-sort").value).toBe("filename");
        expect(document.getElementById("filter-dir").value).toBe("asc");
    });

    it("prefers a sort the URL names over the one the entry recorded", () => {
        history.replaceState({sort: "filename", dir: "asc"}, "");

        withSearch("?sort=name&dir=desc", () => filters.restoreStateFromUrl());

        expect(document.getElementById("filter-sort").value).toBe("name");
        expect(document.getElementById("filter-dir").value).toBe("desc");
    });

    it("empties the visible search and path boxes when the URL carries neither", () => {
        document.getElementById("top-search").value = "blade";
        document.getElementById("path-nav-input").value = "/media/Movies";

        withSearch("", () => filters.restoreStateFromUrl());

        expect(document.getElementById("top-search").value).toBe("");
        expect(document.getElementById("path-nav-input").value).toBe("");
    });

    it("restores and re-fetches on Back, replacing rather than stacking history", () => {
        filters.initPopStateHandler();
        document.getElementById("filter-path").value = "/media/Movies";

        withSearch("?q=blade", () => window.dispatchEvent(new PopStateEvent("popstate")));

        expect(document.getElementById("filter-path").value).toBe("");
        expect(appState._historyReplaceNext).toBe(true);
        expect(presets.fetchTable).toHaveBeenCalledTimes(1);
    });

    describe("moves the library to the folder Back restores", () => {
        const ANIME = "/media/Series/ANIME";

        beforeEach(() => {
            appState.filterLookupData = {libraries: [
                {id: 1, root_paths: [ANIME]},
                {id: 6, root_paths: ["/media/Series/KIDS", "/media/Series/KIDS-4K"]},
                {id: 7, root_paths: [ANIME + "/Dubbed"]},
            ]};
            filters.initPopStateHandler();
        });

        function backTo(search, libraryIds) {
            document.getElementById("filter-library-ids").value = libraryIds;
            withSearch(search, () => window.dispatchEvent(new PopStateEvent("popstate")));
            return document.getElementById("filter-library-ids").value;
        }

        /** An Anime folder, then a Kids Shows switch that emptied it, then Back. */
        it("picks the library that owns a folder outside the chosen one", () => {
            expect(backTo("?path=%2Fmedia%2FSeries%2FANIME%2FShow", "6")).toBe("1");
            expect(document.getElementById("filter-path").value).toBe(ANIME + "/Show");
            expect(presets.renderLibraryPresetSelect).toHaveBeenCalled();
            expect(presets.dispatchLibraryPanelRefresh).toHaveBeenCalledWith("libraryChanged");
        });

        it("picks the deepest root when libraries nest", () => {
            expect(backTo("?path=%2Fmedia%2FSeries%2FANIME%2FDubbed%2FShow", "6")).toBe("7");
        });

        it("keeps a library that already holds the folder", () => {
            expect(backTo("?path=%2Fmedia%2FSeries%2FKIDS-4K%2FShow", "6")).toBe("6");
            expect(presets.dispatchLibraryPanelRefresh).not.toHaveBeenCalled();
        });

        it("changes nothing under All libraries", () => {
            expect(backTo("?path=%2Fmedia%2FSeries%2FANIME%2FShow", "")).toBe("");
            expect(presets.renderLibraryPresetSelect).not.toHaveBeenCalled();
        });

        it("reads as All libraries for a folder no library holds", () => {
            expect(backTo("?path=%2Fsrv%2Fdownloads", "6")).toBe("");
        });

        it("leaves the library alone when Back restores no folder", () => {
            expect(backTo("?q=blade", "6")).toBe("6");
        });
    });

    it("ignores Back on any page but the Media Table", () => {
        filters.initPopStateHandler();
        setPage("settings");

        withSearch("?q=blade", () => window.dispatchEvent(new PopStateEvent("popstate")));

        expect(presets.fetchTable).not.toHaveBeenCalled();
    });
});

describe("first paint of the Media Table", () => {
    function withSearch(search, run) {
        const realLocation = window.location;
        Object.defineProperty(window, "location", {configurable: true, value: {...realLocation, search}});
        try {
            return run();
        } finally {
            Object.defineProperty(window, "location", {configurable: true, value: realLocation});
        }
    }

    /**
     * The replaceState calls that rewrite the URL. Recording the sort in the entry passes no
     * URL, and leaves the address alone.
     * @param {any} replace
     * @returns {any[][]}
     */
    function urlReplacements(replace) {
        return replace.mock.calls.filter((/** @type {any[]} */ call) => call.length > 2);
    }

    it("keeps the server-resolved folder when a file URL opens its sibling rows", async () => {
        detailPanel.lookupTitleIdByPath.mockResolvedValue(null);
        const fullPath = "/media/Show/Season 01/E07.mkv";
        const dirPath = "/media/Show/Season 01";
        window.mediaUiBootstrap.pendingFileHighlight = {fullPath, dirPath, filename: "E07.mkv"};
        document.getElementById("filter-path").value = dirPath;
        document.getElementById("path-nav-input").value = dirPath;

        withSearch("?path=" + encodeURIComponent(fullPath), () => filters.initMediaTablePersistence());

        const {collectRequestParams} = await import("app/control-registry");
        expect(collectRequestParams().get("path")).toBe(dirPath);
        expect(document.getElementById("path-nav-input").value).toBe(dirPath);
        expect(detailPanel.lookupTitleIdByPath).toHaveBeenCalledWith(dirPath);
        expect(presets.fetchTable).not.toHaveBeenCalled();

        filters.initPopStateHandler();
        withSearch("?path=%2Fmedia%2FOther", () => window.dispatchEvent(new PopStateEvent("popstate")));
        expect(collectRequestParams().get("path")).toBe("/media/Other");
    });

    /**
     * The server opened a URL that names no Also Show mode in the preset's default. Restoring
     * the URL's controls must not undo that, and the URL takes the mode, so Back and a reload
     * show the same table.
     */
    it("keeps the preset's default when the URL names no Also Show mode", () => {
        appState.filterPresets = [{id: "12", name: "SD", rules: [], additional_files: "title"}];
        document.getElementById("preset-id").value = "12";
        document.getElementById("additional-files").value = "title";
        const replace = vi.spyOn(history, "replaceState").mockImplementation(() => {});

        withSearch("?path=%2Fmedia%2FMovies", () => filters.initMediaTablePersistence());

        expect(document.getElementById("additional-files").value).toBe("title");
        expect(urlReplacements(replace)).toHaveLength(1);
        expect(String(urlReplacements(replace)[0][2])).toContain("additional_files=title");
        expect(String(urlReplacements(replace)[0][2])).toContain("path=%2Fmedia%2FMovies");
        replace.mockRestore();
    });

    it("keeps the Also Show mode the URL names over the preset's default", () => {
        appState.filterPresets = [{id: "12", name: "SD", rules: [], additional_files: "title"}];
        document.getElementById("preset-id").value = "12";
        const replace = vi.spyOn(history, "replaceState").mockImplementation(() => {});

        withSearch("?path=%2Fmedia%2FMovies&additional_files=folder", () => filters.initMediaTablePersistence());

        expect(document.getElementById("additional-files").value).toBe("folder");
        expect(urlReplacements(replace)).toHaveLength(0);
        replace.mockRestore();
    });

    /** The reader chose Matching files on a preset whose default is another mode. */
    it("keeps Matching files when the URL names matches over the preset's default", () => {
        appState.filterPresets = [{id: "12", name: "SD", rules: [], additional_files: "title"}];
        document.getElementById("preset-id").value = "12";
        const replace = vi.spyOn(history, "replaceState").mockImplementation(() => {});

        withSearch("?path=%2Fmedia%2FMovies&additional_files=matches", () => filters.initMediaTablePersistence());

        expect(document.getElementById("additional-files").value).toBe("matches");
        expect(urlReplacements(replace)).toHaveLength(0);
        replace.mockRestore();
    });

    /** A results view opens on the run's findings, as the server rendered it. */
    it("keeps Matching files on a results view over the preset's default", () => {
        appState.filterPresets = [{id: "12", name: "SD", rules: [], additional_files: "title"}];
        document.getElementById("preset-id").value = "12";
        const replace = vi.spyOn(history, "replaceState").mockImplementation(() => {});

        withSearch("?task_results=42&filter_preset_id=12", () => filters.initMediaTablePersistence());

        expect(document.getElementById("additional-files").value).toBe("matches");
        expect(urlReplacements(replace)).toHaveLength(1);
        expect(String(urlReplacements(replace)[0][2])).toContain("additional_files=matches");
        replace.mockRestore();
    });

    it("leaves a results view's URL alone when the preset has no default", () => {
        appState.filterPresets = [];
        const replace = vi.spyOn(history, "replaceState").mockImplementation(() => {});

        withSearch("?task_results=42", () => filters.initMediaTablePersistence());

        expect(document.getElementById("additional-files").value).toBe("");
        expect(urlReplacements(replace)).toHaveLength(0);
        replace.mockRestore();
    });

    it("leaves the URL alone when the preset has no default", () => {
        appState.filterPresets = [{id: "12", name: "SD", rules: [], additional_files: ""}];
        document.getElementById("preset-id").value = "12";
        const replace = vi.spyOn(history, "replaceState").mockImplementation(() => {});

        withSearch("?path=%2Fmedia%2FMovies", () => filters.initMediaTablePersistence());

        expect(document.getElementById("additional-files").value).toBe("");
        expect(urlReplacements(replace)).toHaveLength(0);
        replace.mockRestore();
    });

    it("does nothing at all on another page", () => {
        setPage("settings");

        withSearch("?q=blade", () => filters.initMediaTablePersistence());

        expect(presets.fetchTable).not.toHaveBeenCalled();
        expect(document.getElementById("top-search").value).toBe("");
    });

    it("restores the URL's state and loads the folder's title into the detail panel", async () => {
        detailPanel.lookupTitleIdByPath.mockResolvedValue(42);

        withSearch("?path=%2Fmedia%2FMovies", () => filters.initMediaTablePersistence());

        expect(document.getElementById("filter-path").value).toBe("/media/Movies");
        await vi.waitFor(() => expect(detailPanel.loadTitleInDetailShell).toHaveBeenCalledWith(42, "/media/Movies"));
    });

    /**
     * Opens a title address with its place in the history entry, as a title page renders it.
     * @param {string} search
     */
    function openTitleAddress(search) {
        const realLocation = window.location;
        Object.defineProperty(window, "location", {
            configurable: true,
            value: {...realLocation, pathname: "/media/title/42/the-wire", search},
        });
        history.replaceState({title: {id: 42, name: "The Wire", path: "/media/TV/The Wire"}}, "");
        try {
            filters.initMediaTablePersistence();
        } finally {
            Object.defineProperty(window, "location", {configurable: true, value: realLocation});
        }
    }

    it("loads a title address's title into the detail panel without looking up its folder", () => {
        openTitleAddress("");

        expect(detailPanel.loadTitleInDetailShell).toHaveBeenCalledWith(42, "/media/TV/The Wire");
        expect(detailPanel.lookupTitleIdByPath).not.toHaveBeenCalled();
    });

    it("leaves the panel to the file a title address selects", () => {
        window.mediaUiBootstrap.pendingFileHighlight = {
            fullPath: "/media/TV/The Wire/Season 05/E10.mkv", dirPath: "/media/TV/The Wire", filename: "E10.mkv", fileId: 9,
        };

        openTitleAddress("?select_file=9");

        expect(detailPanel.loadTitleInDetailShell).not.toHaveBeenCalled();
        expect(detailPanel.lookupTitleIdByPath).not.toHaveBeenCalled();
    });

    it("keeps a file's detail that opened while the folder's title was looked up", async () => {
        /** @type {(id: number) => void} */
        let answer = () => {};
        detailPanel.lookupTitleIdByPath.mockReturnValue(new Promise((resolve) => {
            answer = resolve;
        }));

        withSearch("?path=%2Fmedia%2FMovies", () => filters.initMediaTablePersistence());
        appState.activeDetailRowId = 7;
        answer(42);

        await vi.waitFor(() => expect(detailPanel.lookupTitleIdByPath).toHaveBeenCalled());
        await Promise.resolve();
        expect(detailPanel.loadTitleInDetailShell).not.toHaveBeenCalled();
        appState.activeDetailRowId = null;
    });

    it("leaves the detail panel alone when the folder resolves to no title", async () => {
        detailPanel.lookupTitleIdByPath.mockResolvedValue(null);

        withSearch("?path=%2Fmedia%2FMovies", () => filters.initMediaTablePersistence());

        await vi.waitFor(() => expect(detailPanel.lookupTitleIdByPath).toHaveBeenCalled());
        expect(detailPanel.loadTitleInDetailShell).not.toHaveBeenCalled();
    });

    /**
     * A deferred shell renders no table, so it has to ask for one, and must
     * replace the history entry rather than push a second one for a page the
     * user only arrived at once.
     */
    it("asks for the first table itself when the shell deferred it", () => {
        appState.deferInitialTableFetch = true;
        try {
            withSearch("", () => filters.initMediaTablePersistence());

            expect(appState._historyReplaceNext).toBe(true);
            expect(presets.fetchTable).toHaveBeenCalledTimes(1);
        } finally {
            appState.deferInitialTableFetch = false;
        }
    });

    /**
     * The server renders a gone title's address as a deferred shell with no place. The address
     * drops the title and its file, so the page asks for the table the shell deferred.
     */
    it("drops a gone title from the address and asks for the deferred table", () => {
        const address = window.location.pathname + window.location.search;
        history.replaceState({title: {id: 42, name: "Gone", path: "/media/Gone"}}, "", "/media/title/42/gone?select_file=9");
        window.mediaUiBootstrap.titleGone = true;
        appState.deferInitialTableFetch = true;
        try {
            filters.initMediaTablePersistence();

            expect(window.location.pathname + window.location.search).toBe("/media");
            expect(history.state).toBeNull();
            expect(document.getElementById("filter-title-id").value).toBe("");
            expect(presets.fetchTable).toHaveBeenCalledTimes(1);
        } finally {
            appState.deferInitialTableFetch = false;
            delete window.mediaUiBootstrap.titleGone;
            history.replaceState(null, "", address);
        }
    });

    /**
     * The initial table is rendered by PHP, so htmx:afterSwap, which only
     * fires for an AJAX response. Never runs for it and the empty state would
     * never appear.
     */
    it("shows the empty state for a server-rendered table that holds nothing", async () => {
        document.body.insertAdjacentHTML("beforeend",
            '<div id="media-table-wrapper"><div class="virtual-table-shell" data-view="flat" data-total-rows="0"></div></div>');

        withSearch("", () => filters.initMediaTablePersistence());

        await vi.waitFor(() => expect(tableLayout.showEmptyOverlay).toHaveBeenCalled());
    });

    it("leaves an empty tree alone — its rows arrive as the branches expand", async () => {
        document.body.insertAdjacentHTML("beforeend",
            '<div id="media-table-wrapper"><div class="virtual-table-shell" data-view="tree" data-total-rows="0"></div></div>');

        withSearch("", () => filters.initMediaTablePersistence());

        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(tableLayout.showEmptyOverlay).not.toHaveBeenCalled();
    });

    /**
     * Back or Forward into the Media Table from another page builds it again with the saved
     * sort in its fields. The entry recorded the sort on screen when the page was left, and
     * the table is fetched again in it.
     */
    it.each([
        ["with a folder in the URL", "?path=%2Fmedia%2FMovies"],
        ["with no query", ""],
    ])("fetches the table again in the sort the entry recorded, %s", (_name, search) => {
        history.replaceState({sort: "filename", dir: "asc"}, "");

        withSearch(search, () => filters.initMediaTablePersistence());

        expect(document.getElementById("filter-sort").value).toBe("filename");
        expect(document.getElementById("filter-dir").value).toBe("asc");
        expect(appState._historyReplaceNext).toBe(true);
        expect(presets.fetchTable).toHaveBeenCalledTimes(1);
    });

    it.each([["audio.format", "desc"], ["", "asc"]])("takes up the order of the folders the entry recorded: %s", (sort, dir) => {
        history.replaceState({sort: "filename", dir: "asc", folderSort: sort, folderDir: dir}, "");
        document.body.insertAdjacentHTML("beforeend", '<input id="filter-folder-sort" value="file.file_size"><input id="filter-folder-dir" value="asc">');

        withSearch("", () => filters.initMediaTablePersistence());

        expect([document.getElementById("filter-folder-sort").value, document.getElementById("filter-folder-dir").value]).toEqual([sort, dir]);
    });

    it("records the sort on screen in an entry that has none, and fetches nothing", () => {
        withSearch("", () => filters.initMediaTablePersistence());

        expect(history.state).toEqual({sort: "size", dir: "desc", postersSort: "", postersDir: "", folderSort: "", folderDir: ""});
        expect(presets.fetchTable).not.toHaveBeenCalled();
    });

    it("leaves a table that has rows alone", async () => {
        document.body.insertAdjacentHTML("beforeend",
            '<div id="media-table-wrapper"><div class="virtual-table-shell" data-view="flat" data-total-rows="120"></div></div>');

        withSearch("", () => filters.initMediaTablePersistence());

        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(tableLayout.showEmptyOverlay).not.toHaveBeenCalled();
    });
});
