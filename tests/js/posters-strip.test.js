/**
 * The Posters view's strip: its own column preset, what a press on a name sorts by, and the sort a
 * request of its own reads first.
 *
 * Mirrors: web/assets/js/app/control-registry.js, posters-view.js, table-sort.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

const refreshMediaTable = vi.fn();
const setMediaTableLoading = vi.fn();
vi.mock("app/filters", () => ({refreshMediaTable, chooseView: vi.fn(), setAdditionalFiles: vi.fn()}));
vi.mock("app/table-layout", () => ({setMediaTableLoading}));
vi.mock("app/media-grid", () => ({getMediaGrid: () => null}));
vi.mock("app/row-focus", () => ({focusRowKey: vi.fn(), getFocusedKey: () => ""}));
vi.mock("app/temp-filter", () => ({setTempFilterRules: vi.fn()}));
vi.mock("app/toast", () => ({toast: {error: vi.fn()}}));
vi.mock("app/csrf", () => ({postForm: vi.fn(() => Promise.resolve({ok: true})), postJson: vi.fn(), csrfHeaders: () => ({})}));

const CONTROLS = [
    {key: "column_preset", domId: "filter-column-preset-id", queryParam: "column_preset_id", settingKey: "a", scope: "persistent", gate: "ui.default_column_preset", multiValue: false, inShareableUrl: false, default: ""},
    {key: "posters_column_preset", domId: "filter-posters-column-preset-id", queryParam: "posters_column_preset_id", settingKey: "b", scope: "persistent", gate: null, multiValue: false, inShareableUrl: false, default: ""},
];

/** The table as the server draws it: the Posters view's strip, or a table of files. */
function table(view, preset = "__none__") {
    const name = (key, extra = "") => `<th class="posters-head__cell" data-column-key="${key}" ${extra}><button class="posters-head__sort" data-action="posters-view.sort">${key}</button></th>`;
    return `<div class="virtual-table-shell" data-view="${view}" data-column-preset-id="${preset}" data-posters-sort="file.filename" data-posters-dir="asc" data-total-rows="4">
        <table><thead class="posters-head"><tr><th class="col-select"></th>${name("file.filename", 'aria-sort="ascending"')}${name("title.release_year")}</tr></thead></table>
        <script class="media-grid-block" type="application/json">{}</script></div>`;
}

const value = (id) => document.getElementById(id).value;

beforeEach(() => {
    vi.resetModules();
    vi.clearAllMocks();
    document.body.innerHTML = `<div id="media-table-wrapper">${table("posters")}</div>
        <input id="column-preset-id" value="__none__"><input id="filter-column-preset-id" value="5"><input id="filter-posters-column-preset-id" value="__none__">
        <input id="filter-posters-sort" value="file.filename"><input id="filter-posters-dir" value="asc"><input id="filter-page" value="3">`;
    window.mediaUiBootstrap = {...window.mediaUiBootstrap, controlRegistry: CONTROLS, controlGates: {"ui.default_column_preset": "last_used"}, showsTitles: true};
});

afterEach(() => {
    delete window.mediaUiBootstrap.showsTitles;
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

describe("the column preset of what is on screen", () => {
    it("goes into the request as the Posters view's, beside the other views' own", async () => {
        const {collectPersistedPayload, collectRequestParams} = await import("app/control-registry");
        document.getElementById("column-preset-id").value = "9";
        expect(Object.fromEntries(collectRequestParams())).toEqual({column_preset_id: "5", posters_column_preset_id: "9"});
        document.getElementById("column-preset-id").value = "8";
        expect(Object.fromEntries(collectPersistedPayload())).toEqual({column_preset_id: "5", posters_column_preset_id: "8"});
        document.getElementById("column-preset-id").value = "9";
        expect(Object.fromEntries(collectPersistedPayload())).toEqual({column_preset_id: "5", posters_column_preset_id: "9"});
    });

    it("changes with the table, and each view keeps its own", async () => {
        const {collectRequestParams, followShownColumnPreset} = await import("app/control-registry");
        document.getElementById("column-preset-id").value = "9";
        document.getElementById("media-table-wrapper").innerHTML = table("folder", "5");
        expect(followShownColumnPreset()).toBe("5");
        expect(value("column-preset-id")).toBe("5");
        expect(followShownColumnPreset()).toBeNull();

        document.getElementById("column-preset-id").value = "6";
        expect(Object.fromEntries(collectRequestParams())).toEqual({column_preset_id: "6", posters_column_preset_id: "9"});

        document.getElementById("media-table-wrapper").innerHTML = table("posters", "9");
        expect(followShownColumnPreset()).toBe("9");
        expect(value("filter-column-preset-id")).toBe("6");
    });

    it("is the Posters view's on a page drawn without its rows", async () => {
        document.getElementById("media-table-wrapper").innerHTML = "";
        const {collectRequestParams} = await import("app/control-registry");
        expect(collectRequestParams().get("column_preset_id")).toBe("5");
    });
});

describe("a press on a name", () => {
    /** @returns {Promise<(key: string) => void>} presses a name */
    async function strip() {
        const {installActionDelegation} = await import("app/actions");
        await import("app/posters-view");
        installActionDelegation();
        return (key) => document.querySelector(`th[data-column-key="${key}"] button`).dispatchEvent(new MouseEvent("click", {bubbles: true}));
    }

    it("sorts by the column, then turns it, from the first page", async () => {
        const press = await strip();
        press("title.release_year");
        expect([value("filter-posters-sort"), value("filter-posters-dir"), value("filter-page")]).toEqual(["title.release_year", "asc", "1"]);
        expect(document.querySelector('th[data-column-key="title.release_year"]').getAttribute("aria-sort")).toBe("ascending");
        expect(document.querySelector('th[data-column-key="file.filename"]').hasAttribute("aria-sort")).toBe(false);
        expect(refreshMediaTable).toHaveBeenCalledWith("tableSort");
        press("title.release_year");
        expect(value("filter-posters-dir")).toBe("desc");
        press("file.filename");
        expect([value("filter-posters-sort"), value("filter-posters-dir")]).toEqual(["file.filename", "asc"]);
    });

    it("takes up the sort the server resolved, with the marks at the edges", async () => {
        const {startPostersStrip} = await import("app/posters-view");
        document.getElementById("filter-posters-sort").value = "gone.column";
        const shell = document.querySelector(".virtual-table-shell");
        Object.defineProperty(shell, "scrollWidth", {value: 900});
        Object.defineProperty(shell, "clientWidth", {value: 600});
        startPostersStrip();
        expect(value("filter-posters-sort")).toBe("file.filename");
        expect(document.querySelector(".posters-head").classList.contains("has-more-end")).toBe(true);
        expect(document.querySelector("th.col-select").classList.contains("is-before-pinned")).toBe(true);
    });

    it("scrolls the sorted name into sight", async () => {
        const {startPostersStrip} = await import("app/posters-view");
        const shell = document.querySelector(".virtual-table-shell");
        Object.defineProperty(shell, "clientWidth", {value: 300});
        const sorted = document.querySelector("th[aria-sort]");
        Object.defineProperty(sorted, "offsetLeft", {value: 500});
        Object.defineProperty(sorted, "offsetWidth", {value: 100});
        startPostersStrip();
        expect(shell.scrollLeft).toBe(300);
    });
});

describe("a slow sort", () => {
    const answers = (...states) => {
        const queue = [...states];
        const fetched = vi.fn((url, init) => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, state: queue.shift() ?? "ready"}), url, init}));
        vi.stubGlobal("fetch", fetched);
        return fetched;
    };

    async function load() {
        const csrf = await import("app/csrf");
        csrf.postForm.mockImplementation((url, fields, headers, fetchImpl) => (fetchImpl ?? fetch)(url, {method: "POST", body: fields, headers: {}}));
        return import("app/table-sort");
    }

    it("is read, then the table is fetched in place of the entry", async () => {
        answers("ready");
        const {prepareTableSort} = await load();
        const {appState} = await import("app/state");
        appState._historyReplaceNext = false;
        await prepareTableSort(new URLSearchParams({view: "posters"}));
        expect(setMediaTableLoading).toHaveBeenCalledWith(true, "Sorting…", 500);
        expect(refreshMediaTable).toHaveBeenCalledWith("tableSort");
        expect(appState._historyReplaceNext).toBe(true);
    });

    it("waits while another page's sort is read", async () => {
        vi.useFakeTimers();
        const fetched = answers("busy", "busy", "ready");
        const {prepareTableSort} = await load();
        const done = prepareTableSort(new URLSearchParams({view: "posters"}));
        await vi.advanceTimersByTimeAsync(2000);
        await done;
        expect(fetched).toHaveBeenCalledTimes(3);
        expect(refreshMediaTable).toHaveBeenCalledTimes(1);
    });

    it("is ended by a new request for the table and by leaving the page", async () => {
        let settle = () => {};
        vi.stubGlobal("fetch", vi.fn((url) => url.endsWith("/end") ? Promise.resolve({ok: true}) : new Promise((resolve) => {
            settle = () => resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, state: "ended"})});
        })));
        const {endTableSort, prepareTableSort} = await load();
        const done = prepareTableSort(new URLSearchParams({view: "posters"}));
        await Promise.resolve();
        expect(fetch).toHaveBeenCalledTimes(1);
        endTableSort();
        expect(fetch.mock.calls.at(-1)[0]).toBe("/ui/media/table-sort/end");
        expect(fetch.mock.calls.at(-1)[1].keepalive).toBe(true);
        settle();
        await done;
        expect(refreshMediaTable).not.toHaveBeenCalled();

        void prepareTableSort(new URLSearchParams({view: "posters"}));
        await Promise.resolve();
        const asked = fetch.mock.calls.length;
        window.dispatchEvent(new Event("pagehide"));
        expect(fetch.mock.calls.slice(asked).map(([url]) => url)).toContain("/ui/media/table-sort/end");
    });

    it("puts the sort on screen back when it fails", async () => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve({ok: false, status: 500, json: () => Promise.resolve({ok: false, error: "No."})})));
        const {prepareTableSort} = await load();
        document.getElementById("filter-posters-sort").value = "plex_file.library_title";
        await prepareTableSort(new URLSearchParams({view: "posters"}));
        expect(value("filter-posters-sort")).toBe("file.filename");
        expect(refreshMediaTable).not.toHaveBeenCalled();
        const {toast} = await import("app/toast");
        expect(toast.error).toHaveBeenCalled();
    });
});
