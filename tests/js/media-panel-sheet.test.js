/**
 * Tests for media-panel-sheet.js: the tabs that open the sheet, the panes, the band options
 * menu, and the comparison panes' Columns menu and volume control, which folds into +N.
 *
 * Mirrors: web/assets/js/app/media-panel-sheet.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";
import {installActionDelegation} from "app/actions";
import {postForm} from "app/csrf";
import {carrySheetState, closeSheet, FILLED_PART, initMediaPanelSheet, openDrawerSheet, refreshFilledParts, restoreSheet} from "app/media-panel-sheet";
import {morphChildren} from "app/dom-morph";
import {openTitleTagDialog} from "app/title-tag-panel";

vi.mock("app/csrf", () => ({
    csrfToken: () => "test-csrf",
    postForm: vi.fn(() => Promise.resolve({ok: true})),
    postFormBeacon: vi.fn(() => true),
}));

vi.mock("app/toast", () => ({toast: {error: vi.fn(), success: vi.fn(), info: vi.fn()}}));

vi.mock("app/title-tag-panel", () => ({openTitleTagDialog: vi.fn()}));

const SHELL = `<section id="media-panel-shell" data-band="full" data-sheet="closed" data-ratings="1"
        data-id-numbers="1" data-keep-open="0">
    <div id="media-detail-panel"></div>
    <div class="menu" id="media-panel-options" hidden>
        <input type="radio" name="media-panel-band" value="full" checked
               data-action-change="media-panel.save-option" data-setting-key="ui.media_panel_band" data-shell-attribute="band">
        <input type="radio" name="media-panel-band" value="slim"
               data-action-change="media-panel.save-option" data-setting-key="ui.media_panel_band" data-shell-attribute="band">
        <div id="detail-only" data-options-detail-only>
            <input type="checkbox" id="ratings" checked
                   data-action-change="media-panel.save-option" data-setting-key="ui.media_panel_ratings" data-shell-attribute="ratings">
            <input type="checkbox" id="numbers" checked data-inverted="1"
                   data-action-change="media-panel.save-option" data-setting-key="ui.external_ids_compact_in_detail" data-shell-attribute="id-numbers">
        </div>
        <input type="checkbox" id="keep" data-action-change="media-panel.save-option"
               data-setting-key="ui.media_panel_sheet_keep_open" data-shell-attribute="keep-open">
    </div>
    <div class="menu" id="media-panel-columns" data-columns-setting="ui.media_panel_episode_columns" hidden>
        <label><input type="checkbox" id="col-size" checked data-action-change="media-panel.save-columns" data-column="size"><span class="menu-item-label">Size</span></label>
        <input type="checkbox" id="col-audio" data-action-change="media-panel.save-columns" data-column="audio">
        <input type="checkbox" id="col-video" checked data-action-change="media-panel.save-columns" data-column="video">
    </div>
    <div class="menu" id="media-panel-selection-columns" data-columns-setting="ui.media_panel_selection_columns" hidden>
        <input type="checkbox" id="sel-col-size" checked data-action-change="media-panel.save-columns" data-column="size">
        <input type="checkbox" id="sel-col-modified" data-action-change="media-panel.save-columns" data-column="modified">
    </div>
    <div id="media-actions-panel" hidden>
        <section class="media-detail" data-detail-view="selection">
            <button type="button" data-action="media-panel.tab" data-tab="selection-files" aria-selected="false">Files</button>
            <button type="button" data-action="media-panel.tab" data-tab="selection-totals" aria-selected="false">Totals</button>
            <div class="media-detail__sheet" hidden>
                <div data-pane="selection-files" data-columns="1" hidden>
                    <button type="button" data-action="media-panel.toggle-columns" aria-controls="media-panel-selection-columns"
                            aria-expanded="false">Columns</button>
                    <div data-pane-loader="selection" data-pane-view="files"></div>
                </div>
                <div data-pane="selection-totals" hidden><div data-pane-loader="selection" data-pane-view="totals"></div></div>
            </div>
        </section>
    </div>
</section>`;

const DETAIL = `<section class="media-detail">
    <button type="button" data-action="media-panel.toggle-options" aria-controls="media-panel-options" aria-expanded="false">Options</button>
    <div role="tablist">
        <button type="button" data-action="media-panel.tab" data-tab="overview" aria-selected="false">Overview</button>
        <button type="button" data-action="media-panel.tab" data-tab="sources" aria-selected="false">Sources</button>
        <button type="button" data-action="media-panel.tab" data-tab="cast" aria-selected="false">Cast</button>
        <button type="button" data-action="media-panel.tab" data-tab="members" aria-selected="false">Episodes</button>
        <button type="button" data-action="media-panel.tab" data-tab="tags" aria-selected="false">Tags</button>
    </div>
    <div class="media-detail__sheet" hidden>
        <button type="button" data-action="media-panel.close-sheet">Close</button>
        <div data-pane="overview" hidden><div id="genres" data-fold-lines="1"><span>Ambient</span><span>Drone</span><span data-fold-more hidden></span></div></div>
        <div data-pane="sources" data-source="sonarr" hidden>
            <button type="button" data-action="media-panel.source" data-source="sonarr" aria-pressed="true">Sonarr</button>
            <button type="button" data-action="media-panel.source" data-source="differences" aria-pressed="false">Where They Differ</button>
            <div data-source-body="sonarr"></div>
            <div data-source-body="differences" data-show-every="0" hidden>
                <button type="button" data-action="media-panel.show-every-field">Show Every Field</button>
            </div>
        </div>
        <div data-pane="cast" hidden><div data-pane-src="/partials/title/12/cast"></div></div>
        <div data-pane="members" data-columns="1" hidden>
            <div><div data-comparison-source="/partials/title/12/files?file=7">
                <button type="button" class="is-active" aria-pressed="true" data-action="media-panel.volume" data-volume="1">Season 1</button>
                <button type="button" data-action="media-panel.toggle-columns" aria-controls="media-panel-columns" aria-expanded="false">Columns</button>
                <button type="button" aria-pressed="false" data-action="media-panel.volume" data-volume="2">Season 2</button>
                <table><tbody><tr data-file-id="8" data-action="media-panel.open-file">
                    <td><button type="button" class="media-detail__file-open">Episode 8</button></td><td>1.2 GB</td>
                </tr></tbody></table>
            </div></div>
        </div>
        <div data-pane="tags" hidden>
            <div data-pane-src="/partials/title/12/tag-groups">
                <button type="button" data-action="media-panel.edit-tags" data-title-id="12">Edit</button>
            </div>
        </div>
    </div>
</section>`;

/** Renders a fresh detail band into the panel, as a row click does. */
function renderDetail() {
    document.getElementById("media-detail-panel").innerHTML = DETAIL;
    return document.getElementById("media-detail-panel");
}

/** @param {string} tab */
function tabButton(tab) {
    return /** @type {HTMLElement} */ (document.querySelector(`[data-tab="${tab}"]`));
}

/** @param {string} tab */
function pane(tab) {
    return /** @type {HTMLElement} */ (document.querySelector(`[data-pane="${tab}"]`));
}

function shell() {
    return /** @type {HTMLElement} */ (document.getElementById("media-panel-shell"));
}

beforeAll(() => {
    installActionDelegation();
});

beforeEach(() => {
    window.sessionStorage.clear();
    window.localStorage.clear();
    document.body.innerHTML = SHELL;
    window.htmx = {ajax: vi.fn(() => Promise.resolve())};
    initMediaPanelSheet(renderDetail());
});

afterEach(() => {
    closeSheet();
    document.body.innerHTML = "";
    delete window.htmx;
    vi.mocked(postForm).mockClear();
    vi.mocked(openTitleTagDialog).mockClear();
});

/** Shows the selection band in place of the detail, as app/panel-layout does. */
function showSelection() {
    document.getElementById("media-detail-panel").hidden = true;
    document.getElementById("media-actions-panel").hidden = false;
    document.dispatchEvent(new CustomEvent("media-panel:layout", {detail: {layout: "selection"}}));
}

/** Shows the detail again, as app/panel-layout does when the selection ends. */
function showDetail() {
    document.getElementById("media-actions-panel").hidden = true;
    document.getElementById("media-detail-panel").hidden = false;
    document.dispatchEvent(new CustomEvent("media-panel:layout", {detail: {layout: "details"}}));
}

describe("the selection band's sheet", () => {
    it("keeps an open sheet open on Files, then brings the detail's last tab back", () => {
        tabButton("sources").click();

        showSelection();
        const files = /** @type {HTMLElement} */ (document.querySelector('[data-pane="selection-files"]'));
        expect(shell().dataset.sheet).toBe("open");
        expect(files.hidden).toBe(false);
        expect(document.querySelector('[data-tab="selection-files"]').getAttribute("aria-selected")).toBe("true");

        /** @type {HTMLElement} */ (document.querySelector('[data-tab="selection-totals"]')).click();
        showDetail();
        expect(shell().dataset.sheet).toBe("open");
        expect(pane("sources").hidden).toBe(false);
        expect(window.sessionStorage.getItem("mediaPanel.sheetTab")).toBe("sources");
    });

    it("leaves a closed sheet closed across the switch", () => {
        showSelection();

        expect(shell().dataset.sheet).toBe("closed");
        expect(document.querySelector('[data-pane="selection-files"]').hidden).toBe(true);
    });

    it("asks the band's own loader for a pane once, on its first open", () => {
        const loads = [];
        const record = (event) => loads.push(event.target.dataset.paneView);
        document.addEventListener("media-panel:load-pane", record);
        showSelection();

        /** @type {HTMLElement} */ (document.querySelector('[data-tab="selection-totals"]')).click();
        /** @type {HTMLElement} */ (document.querySelector('[data-tab="selection-files"]')).click();
        /** @type {HTMLElement} */ (document.querySelector('[data-tab="selection-totals"]')).click();

        expect(loads).toEqual(["totals", "files"]);
        document.removeEventListener("media-panel:load-pane", record);
    });

    /**
     * Enter on a focused row opens its detail without clearing the checked rows, so the detail loads
     * behind the band. Its sheet once closed the band's, or with Keep open on opened the
     * detail's tab on the band, which has no such pane.
     */
    it("leaves the band's sheet alone for a detail that loads behind it", () => {
        tabButton("sources").click();
        showSelection();
        const files = /** @type {HTMLElement} */ (document.querySelector('[data-pane="selection-files"]'));

        initMediaPanelSheet(renderDetail());
        shell().dataset.keepOpen = "1";
        initMediaPanelSheet(renderDetail());

        expect(shell().dataset.sheet).toBe("open");
        expect(files.hidden).toBe(false);
        expect(document.querySelector('[data-tab="selection-files"]').getAttribute("aria-selected")).toBe("true");
        showDetail();
        expect(pane("sources").hidden).toBe(false);
    });

    it("shuts the sheet when the library band comes back", () => {
        tabButton("overview").click();

        document.dispatchEvent(new CustomEvent("media-panel:layout", {detail: {layout: "idle"}}));

        expect(shell().dataset.sheet).toBe("closed");
    });
});

describe("the sheet across the library band", () => {
    /** @param {string} layout */
    function showLayout(layout) {
        document.dispatchEvent(new CustomEvent("media-panel:layout", {detail: {layout}}));
    }

    it("hands an open sheet to the library's drawer with Keep Open on", () => {
        shell().dataset.keepOpen = "1";
        tabButton("sources").click();

        showLayout("idle");

        expect(shell().dataset.sheet).toBe("open");
        expect(document.querySelector(".media-detail__sheet").hidden).toBe(true);
        expect(tabButton("sources").getAttribute("aria-selected")).toBe("false");
    });

    it("takes the drawer back as the sheet only with Keep Open on, at the last tab", () => {
        openDrawerSheet();
        showLayout("details");
        expect(shell().dataset.sheet).toBe("closed");

        shell().dataset.keepOpen = "1";
        tabButton("cast").click();
        showLayout("idle");
        showLayout("details");
        expect(shell().dataset.sheet).toBe("open");
        expect(pane("cast").hidden).toBe(false);
    });

    it("stays open for a detail still loading, which then opens at the last tab", () => {
        shell().dataset.keepOpen = "1";
        tabButton("sources").click();
        showLayout("idle");
        document.getElementById("media-detail-panel").innerHTML = "";

        showLayout("details");
        expect(shell().dataset.sheet).toBe("open");

        initMediaPanelSheet(renderDetail());
        expect(pane("sources").hidden).toBe(false);
    });

    it("announces each change", () => {
        const seen = [];
        const listener = (/** @type {Event} */ event) => seen.push(/** @type {CustomEvent} */ (event).detail.open);
        document.addEventListener("media-panel:sheet", listener);

        tabButton("overview").click();
        closeSheet();
        document.removeEventListener("media-panel:sheet", listener);

        expect(seen).toEqual([true, false]);
    });
});

describe("a page load", () => {
    /** Leaves the browser with the sheet open or closed, as the last page left it. */
    function leftOpen(/** @type {boolean} */ open) {
        window.localStorage.setItem("mediaPanel.sheetOpen", open ? "1" : "0");
        document.getElementById("media-detail-panel").innerHTML = "";
    }

    it("keeps whether the sheet is open for the browser", () => {
        tabButton("cast").click();
        expect(window.localStorage.getItem("mediaPanel.sheetOpen")).toBe("1");
        expect(window.localStorage.getItem("mediaPanel.sheetTab")).toBe("cast");

        closeSheet();
        expect(window.localStorage.getItem("mediaPanel.sheetOpen")).toBe("0");
    });

    it("folds a wrapped list of a pane once it shows", () => {
        renderDetail();
        const [ambient, drone, more] = /** @type {HTMLElement[]} */ (Array.from(document.querySelectorAll("#genres span")));
        Object.defineProperty(drone, "offsetTop", {configurable: true, get: () => drone.closest("[hidden]") === null ? 20 : 0});

        tabButton("overview").click();

        expect([ambient.hidden, drone.hidden, more.hidden, more.textContent]).toEqual([false, true, false, "+1"]);
    });

    it("reopens it with Keep Open on, at the last tab, without the frame's animation", () => {
        window.sessionStorage.setItem("mediaPanel.sheetTab", "cast");
        leftOpen(true);
        shell().dataset.keepOpen = "1";

        restoreSheet();
        expect(shell().dataset.sheet).toBe("open");
        expect(shell().hasAttribute("data-sheet-instant")).toBe(true);

        initMediaPanelSheet(renderDetail());
        expect(pane("cast").hidden).toBe(false);
    });

    it("starts at the last tab any tab of the browser chose, in a new browser tab", () => {
        window.localStorage.setItem("mediaPanel.sheetTab", "sources");
        leftOpen(true);
        shell().dataset.keepOpen = "1";

        restoreSheet();
        initMediaPanelSheet(renderDetail());

        expect(pane("sources").hidden).toBe(false);
    });

    it("starts closed without Keep Open, or when it was left closed", () => {
        leftOpen(true);
        restoreSheet();
        expect(shell().dataset.sheet).toBe("closed");

        leftOpen(false);
        shell().dataset.keepOpen = "1";
        restoreSheet();
        expect(shell().dataset.sheet).toBe("closed");
    });

    it("starts closed when the browser refuses storage", () => {
        leftOpen(true);
        shell().dataset.keepOpen = "1";
        const getItem = vi.spyOn(Storage.prototype, "getItem").mockImplementation(() => {
            throw new Error("refused");
        });

        restoreSheet();
        getItem.mockRestore();

        expect(shell().dataset.sheet).toBe("closed");
    });
});

describe("the sheet", () => {
    it("opens at the tab clicked, shows only its pane and marks the shell open", () => {
        tabButton("sources").click();

        expect(shell().dataset.sheet).toBe("open");
        expect(document.querySelector(".media-detail__sheet").hidden).toBe(false);
        expect(pane("sources").hidden).toBe(false);
        expect(pane("overview").hidden).toBe(true);
        expect(tabButton("sources").getAttribute("aria-selected")).toBe("true");
        expect(tabButton("overview").getAttribute("aria-selected")).toBe("false");
    });

    it("closes on a click on the open tab and on the close button, and not on Escape", () => {
        tabButton("overview").click();
        tabButton("overview").click();
        expect(shell().dataset.sheet).toBe("closed");

        tabButton("overview").click();
        document.querySelector('[data-action="media-panel.close-sheet"]').click();
        expect(shell().dataset.sheet).toBe("closed");

        tabButton("overview").click();
        document.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        expect(shell().dataset.sheet).toBe("open");
        expect(document.querySelector(".media-detail__sheet").hidden).toBe(false);
    });

    /** Closing from inside the sheet would otherwise drop the focus on the page as it hides. */
    it("gives the focus to the open tab when the chevron closes the sheet from inside", () => {
        tabButton("sources").click();
        const chevron = /** @type {HTMLElement} */ (document.querySelector('[data-action="media-panel.close-sheet"]'));
        chevron.focus();
        chevron.click();
        expect(document.activeElement).toBe(tabButton("sources"));
    });

    /**
     * htmx keeps an error answer out of the page by default, which left a pane that failed on
     * the server saying it was loading. A part is also its own request's source, since htmx
     * queues requests that share one and drops all but the last.
     */
    it("fetches each part as a request of its own, and shows the server's error line", async () => {
        /** @type {Array<{source: unknown, target: HTMLElement, answer: {isError: boolean, shouldSwap: boolean}}>} */
        const calls = [];
        window.htmx.ajax = vi.fn((method, url, {source, target}) => {
            const answer = {isError: true, shouldSwap: false};
            target.dispatchEvent(new CustomEvent("htmx:beforeSwap", {detail: answer, bubbles: true}));
            calls.push({source, target, answer});
            return Promise.resolve();
        });

        tabButton("cast").click();
        await Promise.resolve();

        expect(calls).toHaveLength(1);
        expect(calls[0].source).toBe(calls[0].target);
        expect(calls[0].answer.shouldSwap).toBe(true);
        const later = {isError: true, shouldSwap: false};
        calls[0].target.dispatchEvent(new CustomEvent("htmx:beforeSwap", {detail: later, bubbles: true}));
        expect(later.shouldSwap).toBe(false);
    });

    it("loads a lazy pane once, on its first open", () => {
        tabButton("cast").click();
        tabButton("overview").click();
        tabButton("cast").click();

        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/partials/title/12/cast", expect.objectContaining({swap: "innerHTML"}));
    });

    it("closes on a row click, and stays open at the last tab when Keep open is on", () => {
        tabButton("sources").click();
        initMediaPanelSheet(renderDetail());
        expect(shell().dataset.sheet).toBe("closed");

        tabButton("sources").click();
        shell().dataset.keepOpen = "1";
        initMediaPanelSheet(renderDetail());
        expect(shell().dataset.sheet).toBe("open");
        expect(pane("sources").hidden).toBe(false);
    });

    it("keeps an open sheet open when the same row reloads", () => {
        tabButton("overview").click();
        initMediaPanelSheet(renderDetail(), {reload: true});

        expect(shell().dataset.sheet).toBe("open");
        expect(pane("overview").hidden).toBe(false);
    });

    it("keeps an open sheet at its tab for a file opened from one of its rows", () => {
        tabButton("members").click();
        initMediaPanelSheet(renderDetail(), {keepSheet: true});

        expect(shell().dataset.sheet).toBe("open");
        expect(pane("members").hidden).toBe(false);
    });

    /**
     * Renders a detail whose Episodes load on first open, as the real band's do, and answers
     * the load with the opened file's row.
     */
    function renderLazyMembers() {
        const content = renderDetail();
        pane("members").innerHTML = '<div data-pane-src="/partials/title/12/files?file=8"></div>';
        window.htmx.ajax = vi.fn((method, url, {target}) => {
            target.innerHTML = '<div data-comparison-source="/partials/title/12/files?file=8"><table><tbody>'
                + '<tr class="is-selected" data-file-id="8"><td><button type="button" class="media-detail__file-open">Episode 8</button></td></tr>'
                + "</tbody></table></div>";
            return Promise.resolve();
        });
        return content;
    }

    /** Enter on an episode's title once left the focus on the panel, far from the episodes. */
    it("gives the focus to the opened file's row once its comparison loads", async () => {
        tabButton("members").click();

        initMediaPanelSheet(renderLazyMembers(), {keepSheet: true});

        await vi.waitFor(() => expect(document.activeElement?.textContent).toBe("Episode 8"));
    });

    it("leaves the focus alone for a row clicked in the table with Keep open on", async () => {
        tabButton("members").click();
        shell().dataset.keepOpen = "1";

        initMediaPanelSheet(renderLazyMembers());
        await vi.waitFor(() => expect(document.querySelector(".media-detail__file-open")?.textContent).toBe("Episode 8"));

        expect(document.activeElement).toBe(document.body);
    });
});

describe("the panes", () => {
    it("shows the source the list picks, and Where They Differ", () => {
        tabButton("sources").click();
        document.querySelector('[data-action="media-panel.source"][data-source="differences"]').click();

        expect(pane("sources").dataset.source).toBe("differences");
        expect(document.querySelector('[data-source-body="sonarr"]').hidden).toBe(true);
        expect(document.querySelector('[data-source-body="differences"]').hidden).toBe(false);
        expect(document.querySelector('[data-action="media-panel.source"][data-source="differences"]').getAttribute("aria-pressed")).toBe("true");
    });

    it("toggles every field in the comparison", () => {
        const button = /** @type {HTMLElement} */ (document.querySelector('[data-action="media-panel.show-every-field"]'));
        button.click();

        expect(button.closest("[data-source-body]").dataset.showEvery).toBe("1");
        expect(button.textContent).toBe("Show Differences Only");
    });
});

describe("the band options", () => {
    it("opens under its button and closes on Escape", () => {
        const button = /** @type {HTMLElement} */ (document.querySelector('[data-action="media-panel.toggle-options"]'));
        button.click();
        expect(document.getElementById("media-panel-options").hidden).toBe(false);
        expect(button.getAttribute("aria-expanded")).toBe("true");

        document.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        expect(document.getElementById("media-panel-options").hidden).toBe(true);
        expect(button.getAttribute("aria-expanded")).toBe("false");
    });

    it("mirrors a check onto the shell at once and saves it", () => {
        const box = /** @type {HTMLInputElement} */ (document.getElementById("ratings"));
        box.click();

        expect(shell().dataset.ratings).toBe("0");
        expect(postForm).toHaveBeenCalledWith("/settings/save", {key: "ui.media_panel_ratings", value: "0"});
    });

    it("saves an inverted option as its opposite and shows it as checked", () => {
        const box = /** @type {HTMLInputElement} */ (document.getElementById("numbers"));
        box.click();

        expect(shell().dataset.idNumbers).toBe("0");
        expect(postForm).toHaveBeenCalledWith("/settings/save", {key: "ui.external_ids_compact_in_detail", value: "1"});
    });

    it("closes the sheet when the band turns slim", () => {
        tabButton("overview").click();
        /** @type {HTMLInputElement} */ (document.querySelector('input[value="slim"]')).click();

        expect(shell().dataset.band).toBe("slim");
        expect(shell().dataset.sheet).toBe("closed");
    });

    it("shows only the Band and Sheet sections when the library band opens it, and all of it from a band", () => {
        const library = document.createElement("button");
        library.type = "button";
        library.dataset.action = "media-panel.toggle-options";
        library.dataset.optionsScope = "library";
        library.setAttribute("aria-controls", "media-panel-options");
        library.setAttribute("aria-expanded", "false");
        shell().append(library);
        const menu = /** @type {HTMLElement} */ (document.getElementById("media-panel-options"));
        const detailOnly = /** @type {HTMLElement} */ (document.getElementById("detail-only"));

        library.focus();
        library.click();
        expect(menu.hidden).toBe(false);
        expect(detailOnly.hidden).toBe(true);
        expect(document.querySelector('input[value="slim"]')?.closest("[hidden]")).toBeNull();
        expect(document.getElementById("keep")?.closest("[hidden]")).toBeNull();

        /** @type {HTMLInputElement} */ (document.querySelector('input[value="slim"]')).click();
        expect(shell().dataset.band).toBe("slim");
        expect(postForm).toHaveBeenCalledWith("/settings/save", {key: "ui.media_panel_band", value: "slim"});

        document.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        expect(menu.hidden).toBe(true);
        expect(document.activeElement).toBe(library);

        /** @type {HTMLElement} */ (document.querySelector('.media-detail [data-action="media-panel.toggle-options"]')).click();
        expect(menu.hidden).toBe(false);
        expect(detailOnly.hidden).toBe(false);
    });

    it("puts the value back when the save fails", async () => {
        vi.mocked(postForm).mockImplementationOnce(() => Promise.resolve({ok: false}));
        const box = /** @type {HTMLInputElement} */ (document.getElementById("ratings"));
        box.click();
        await vi.waitFor(() => expect(shell().dataset.ratings).toBe("1"));

        expect(box.checked).toBe(true);
    });
});

describe("the comparison panes", () => {
    function columnsButton() {
        return /** @type {HTMLElement} */ (document.querySelector('[data-pane="members"] [data-action="media-panel.toggle-columns"]'));
    }

    it("hangs the Columns menu under the comparison's button, and closes it with the tab", () => {
        tabButton("members").click();
        columnsButton().getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 200, bottom: 228, left: 500, right: 590, width: 90, height: 28});
        const menu = /** @type {HTMLElement} */ (document.getElementById("media-panel-columns"));
        Object.defineProperty(menu, "offsetWidth", {configurable: true, value: 220});

        columnsButton().click();
        expect(menu.hidden).toBe(false);
        expect(columnsButton().getAttribute("aria-expanded")).toBe("true");
        expect(menu.style.position).toBe("fixed");
        expect(menu.style.left).toBe("370px");
        expect(menu.style.top).toBe("232px");

        tabButton("sources").click();
        expect(menu.hidden).toBe(true);
        expect(menu.style.position).toBe("");
        expect(columnsButton().getAttribute("aria-expanded")).toBe("false");
    });

    it("filters a folder's Files by kind on the list itself, so a fetched list starts at All", () => {
        const list = document.createElement("div");
        list.dataset.fileFilter = "all";
        list.innerHTML = `<span>
            <button type="button" class="segmented-control__item is-active" aria-pressed="true" data-action="media-panel.file-filter" data-filter="all">All <span class="segmented-control__count">2</span></button>
            <button type="button" class="segmented-control__item" aria-pressed="false" data-action="media-panel.file-filter" data-filter="subtitle">Subtitles <span class="segmented-control__count">1</span></button>
        </span>`;
        pane("members").append(list);
        const subtitles = /** @type {HTMLElement} */ (list.querySelector('[data-filter="subtitle"]'));

        subtitles.click();

        expect(list.dataset.fileFilter).toBe("subtitle");
        expect(subtitles.getAttribute("aria-pressed")).toBe("true");
        expect(list.querySelector('[data-filter="all"]').getAttribute("aria-pressed")).toBe("false");
    });

    it("hands the open Columns menu to the button a fetched comparison brings", async () => {
        tabButton("members").click();
        columnsButton().click();
        const place = /** @type {HTMLElement} */ (document.querySelector("[data-comparison-source]").parentElement);
        vi.mocked(window.htmx.ajax).mockImplementationOnce(() => {
            place.innerHTML = `<div data-comparison-source="/partials/title/12/files?file=7">
                <button type="button" data-action="media-panel.toggle-columns" aria-controls="media-panel-columns" aria-expanded="false">Columns</button>
            </div>`;
            return Promise.resolve();
        });

        /** @type {HTMLInputElement} */ (document.getElementById("col-audio")).click();

        await vi.waitFor(() => expect(columnsButton().getAttribute("aria-expanded")).toBe("true"));
        expect(document.getElementById("media-panel-columns").hidden).toBe(false);
    });

    it("saves the chosen columns in menu order and fetches the comparison again", async () => {
        tabButton("members").click();
        const box = /** @type {HTMLInputElement} */ (document.getElementById("col-audio"));
        box.click();

        expect(postForm).toHaveBeenCalledWith("/settings/save", {key: "ui.media_panel_episode_columns", value: "size,audio,video"});
        await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledWith(
            "GET", "/partials/title/12/files?file=7&volume=1", expect.objectContaining({swap: "innerHTML"}),
        ));
    });

    it("puts the box back and fetches nothing when the save fails", async () => {
        vi.mocked(postForm).mockImplementationOnce(() => Promise.resolve({ok: false}));
        const box = /** @type {HTMLInputElement} */ (document.getElementById("col-size"));
        box.click();
        await vi.waitFor(() => expect(box.checked).toBe(true));

        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    it("fetches the volume picked into the same place, and not the one already shown", () => {
        const season2 = /** @type {HTMLElement} */ (document.querySelector('[data-volume="2"]'));
        season2.click();

        expect(season2.getAttribute("aria-pressed")).toBe("true");
        expect(document.querySelector('[data-volume="1"]').getAttribute("aria-pressed")).toBe("false");
        const place = document.querySelector("[data-comparison-source]").parentElement;
        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/partials/title/12/files?file=7&volume=2", {
            source: place,
            target: place,
            swap: "innerHTML",
        });

        season2.click();
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
    });

    it("folds the volumes that do not fit into +N, keeps the chosen one, and fetches one picked from its menu", async () => {
        const place = /** @type {HTMLElement} */ (document.querySelector("[data-comparison-source]").parentElement);
        vi.mocked(window.htmx.ajax).mockImplementationOnce(() => {
            place.innerHTML = `<div class="media-detail__comparison" data-comparison-source="/partials/title/12/files?file=7"><div class="media-detail__filters">
                <span class="segmented-control media-detail__volumes">${[1, 2, 3, 4, 5].map((n) => `<button type="button"
                    class="segmented-control__item${n === 5 ? " is-active" : ""}" data-action="media-panel.volume"
                    data-volume="${n}">Season ${n} <span class="segmented-control__count">${n * 10}</span></button>`).join("")}</span>
            </div></div>`;
            // jsdom lays nothing out: each shown item is 100px, the +N item 40px, in a 250px row.
            const control = /** @type {HTMLElement} */ (place.querySelector(".media-detail__volumes"));
            Object.defineProperty(control, "clientWidth", {configurable: true, get: () => 250});
            Object.defineProperty(control, "scrollWidth", {
                configurable: true,
                get: () => Array.from(control.children).reduce((sum, item) => sum
                    + (/** @type {HTMLElement} */ (item).hidden ? 0 : item.classList.contains("media-detail__volume-more") ? 40 : 100), 0),
            });
            return Promise.resolve();
        });

        /** @type {HTMLElement} */ (document.querySelector('[data-volume="2"]')).click();

        const more = await vi.waitFor(() => {
            const button = place.querySelector(".media-detail__volume-more");
            expect(button).not.toBeNull();
            return /** @type {HTMLElement} */ (button);
        });
        const shown = Array.from(place.querySelectorAll('[data-action="media-panel.volume"]:not([hidden])'))
            .map((item) => item.getAttribute("data-volume"));
        expect(shown).toEqual(["1", "5"]);
        expect(more.textContent).toBe("+3");

        more.click();
        const rows = Array.from(document.querySelectorAll(".strip-fold-menu .menu-item"));
        expect(rows.map((row) => row.textContent)).toEqual(["Season 220", "Season 330", "Season 440"]);
        expect(more.getAttribute("aria-expanded")).toBe("true");

        /** @type {HTMLElement} */ (rows[1]).click();

        expect(document.querySelector(".strip-fold-menu")).toBeNull();
        expect(window.htmx.ajax).toHaveBeenLastCalledWith("GET", "/partials/title/12/files?file=7&volume=3", expect.objectContaining({swap: "innerHTML"}));
    });

    it("saves the selection's columns under its own setting and fetches its pane again", async () => {
        const loads = [];
        const record = (event) => loads.push(event.target.dataset.paneView);
        document.addEventListener("media-panel:load-pane", record);
        tabButton("members").click();
        showSelection();
        expect(loads).toEqual(["files"]);

        /** @type {HTMLElement} */ (document.querySelector('[aria-controls="media-panel-selection-columns"]')).click();
        /** @type {HTMLInputElement} */ (document.getElementById("sel-col-modified")).click();

        expect(postForm).toHaveBeenCalledWith("/settings/save", {key: "ui.media_panel_selection_columns", value: "size,modified"});
        await vi.waitFor(() => expect(loads).toEqual(["files", "files"]));
        document.removeEventListener("media-panel:load-pane", record);
    });

    it("says in the Columns menu why a chosen column is not shown, and only for the list it opened from", () => {
        tabButton("members").click();
        const comparison = /** @type {HTMLElement} */ (document.querySelector('[data-pane="members"] [data-comparison-source]'));
        const button = /** @type {HTMLElement} */ (comparison.querySelector('[data-action="media-panel.toggle-columns"]'));
        const menu = /** @type {HTMLElement} */ (document.getElementById(String(button.getAttribute("aria-controls"))));
        const box = /** @type {HTMLInputElement} */ (menu.querySelector("input[data-column]:checked"));
        comparison.dataset.emptyColumns = String(box.dataset.column);

        button.click();
        expect(menu.querySelectorAll(".media-panel-options__why")).toHaveLength(1);
        expect(box.parentElement.textContent).toContain("Not shown while empty");

        button.click();
        comparison.dataset.emptyColumns = "";
        button.click();
        expect(menu.querySelector(".media-panel-options__why")).toBeNull();
    });

    it("asks for a row's file from anywhere on the row, its title included", () => {
        const asked = [];
        const record = (event) => asked.push(event.detail);
        document.addEventListener("media-panel:show-file", record);
        tabButton("members").click();

        /** @type {HTMLElement} */ (document.querySelector('[data-file-id="8"] td:last-child')).click();
        /** @type {HTMLElement} */ (document.querySelector(".media-detail__file-open")).click();

        expect(asked).toEqual([{fileId: 8, reveal: true}, {fileId: 8, reveal: true}]);
        document.removeEventListener("media-panel:show-file", record);
    });

    /**
     * Lays the members pane out as the 200 px sheet does: the pane starts at 100 and scrolls,
     * its sticky header row is 24 tall, and each 30 px row sits at its offset less the scroll.
     */
    function layOutMembers() {
        const members = pane("members");
        let scrollTop = 0;
        Object.defineProperty(members, "scrollTop", {configurable: true, get: () => scrollTop, set: (value) => { scrollTop = value; }});
        Object.defineProperty(members, "clientHeight", {configurable: true, value: 200});
        members.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 100, bottom: 300});
        return {
            members,
            place() {
                members.querySelectorAll("thead").forEach((head) => Object.defineProperty(head, "offsetHeight", {configurable: true, value: 24}));
                members.querySelectorAll("tbody tr").forEach((row, index) => {
                    row.getBoundingClientRect = () => {
                        const top = 100 + 24 + index * 30 - scrollTop;
                        return /** @type {DOMRect} */ ({top, bottom: top + 30});
                    };
                });
            },
        };
    }

    /** @param {number} current the row index of the panel's file, of nine */
    function comparisonRows(current) {
        const rows = Array.from({length: 9}, (_, index) => index === current
            ? `<tr class="is-selected" data-file-id="${index + 1}"><td>E0${index + 1}</td></tr>`
            : `<tr data-file-id="${index + 1}"><td>E0${index + 1}</td></tr>`).join("");
        return `<div data-comparison-source="/partials/title/12/files?file=9"><table><thead><tr><th>Ep</th></tr></thead><tbody>${rows}</tbody></table></div>`;
    }

    it("opens a comparison scrolled to its current file, inside the pane only", async () => {
        const {members, place} = layOutMembers();
        window.htmx.ajax = vi.fn((method, url, {target}) => {
            target.innerHTML = comparisonRows(8);
            place();
            return Promise.resolve();
        });
        const scrolled = vi.fn();
        Element.prototype.scrollIntoView = scrolled;
        tabButton("members").click();

        /** @type {HTMLElement} */ (document.querySelector('[data-volume="2"]')).click();

        // E09 ends at 124 + 270 = 394, so the pane scrolls 94 to bring its bottom to 300.
        await vi.waitFor(() => expect(members.scrollTop).toBe(94));
        expect(scrolled).not.toHaveBeenCalled();
        delete Element.prototype.scrollIntoView;
    });

    it("leaves a comparison where it is when its current file is already in sight", async () => {
        const {members, place} = layOutMembers();
        window.htmx.ajax = vi.fn((method, url, {target}) => {
            target.innerHTML = comparisonRows(1);
            place();
            return Promise.resolve();
        });
        tabButton("members").click();

        /** @type {HTMLElement} */ (document.querySelector('[data-volume="2"]')).click();
        await new Promise((resolve) => setTimeout(resolve));

        expect(window.htmx.ajax).toHaveBeenCalledOnce();
        expect(members.scrollTop).toBe(0);
    });

    it("opens the title tag editor from the Tags pane", () => {
        /** @type {HTMLElement} */ (document.querySelector('[data-action="media-panel.edit-tags"]')).click();

        expect(openTitleTagDialog).toHaveBeenCalledWith("12", false);
    });

    /** The Tags pane shows what was saved, as the band's title tags do, open or not when Save Tags answers. */
    describe("after Save Tags", () => {
        /** Answers the title tag editor's form as htmx does once the save swapped the band's tags. */
        function saveTags(successful = true) {
            const form = document.createElement("form");
            form.className = "modal-form title-tag-editor-form";
            document.body.append(form);
            form.dispatchEvent(new CustomEvent("htmx:afterRequest", {detail: {successful}, bubbles: true}));
            form.remove();
        }

        const tagGroups = () => vi.mocked(window.htmx.ajax).mock.calls.filter(([, url]) => url === "/partials/title/12/tag-groups");

        it("fetches the open Tags pane again", () => {
            tabButton("tags").click();
            expect(tagGroups()).toHaveLength(1);

            saveTags();

            expect(tagGroups()).toHaveLength(2);
        });

        it("fetches a closed Tags pane again when it next opens", () => {
            tabButton("tags").click();
            tabButton("overview").click();
            saveTags();
            expect(tagGroups()).toHaveLength(1);

            tabButton("tags").click();

            expect(tagGroups()).toHaveLength(2);
        });

        it("keeps the pane when the save failed", () => {
            tabButton("tags").click();
            saveTags(false);

            expect(tagGroups()).toHaveLength(1);
        });
    });
});

describe("a live update of the panel", () => {
    /** Patches the panel to a fresh render of the band, as app/detail-panel does for a live update. */
    function patchDetail() {
        const panel = document.getElementById("media-detail-panel");
        const template = document.createElement("template");
        template.innerHTML = DETAIL.replace("Ambient", "Ambient Pop");
        carrySheetState(panel, template.content);
        morphChildren(panel, template.content, {opaque: FILLED_PART});
        initMediaPanelSheet(panel, {reload: true});
        return panel;
    }

    afterEach(() => vi.unstubAllGlobals());

    it("keeps the open tab and what a part of it holds, and patches that part from a fetch of its own", async () => {
        window.htmx.ajax = vi.fn((method, url, {target}) => {
            target.innerHTML = '<ul><li id="cast-1">Ann</li><li>Bo</li></ul>';
            return Promise.resolve();
        });
        tabButton("cast").click();
        await Promise.resolve();
        const part = pane("cast").querySelector("[data-pane-src]");
        const ann = document.getElementById("cast-1");
        vi.stubGlobal("fetch", vi.fn(async () => ({ok: true, text: async () => '<ul><li id="cast-1">Ann</li><li>Cy</li></ul>'})));

        patchDetail();

        expect(shell().dataset.sheet).toBe("open");
        expect(tabButton("cast").getAttribute("aria-selected")).toBe("true");
        expect(pane("cast").hidden).toBe(false);
        expect(pane("cast").querySelector("[data-pane-src]")).toBe(part);
        expect(part.textContent).toContain("Bo");
        expect(document.getElementById("genres").textContent).toContain("Ambient Pop");

        await refreshFilledParts(document.getElementById("media-detail-panel"));

        expect(fetch).toHaveBeenCalledWith("/partials/title/12/cast", expect.objectContaining({method: "GET"}));
        expect(part.textContent).toContain("Cy");
        expect(document.getElementById("cast-1")).toBe(ann);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
    });

    it("lets a part of a closed tab fetch again on its next open, and keeps a part whose fetch failed", async () => {
        window.htmx.ajax = vi.fn((method, url, {target}) => {
            target.innerHTML = "<p>Tags of before</p>";
            return Promise.resolve();
        });
        tabButton("tags").click();
        await Promise.resolve();
        tabButton("cast").click();
        await Promise.resolve();
        vi.stubGlobal("fetch", vi.fn(async () => ({ok: false, status: 503, text: async () => "Busy"})));

        patchDetail();
        await refreshFilledParts(document.getElementById("media-detail-panel"));

        expect(pane("cast").textContent).not.toContain("Busy");
        tabButton("tags").click();
        expect(window.htmx.ajax).toHaveBeenCalledTimes(3);
    });
});
