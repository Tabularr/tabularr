import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {initSettingsSearch} from "app/settings-search";
import {installShippedShortcuts} from "./support/keyboard-shortcuts-fixture.js";

/**
 * The global settings search popover, and the highlight the page a result opens wears.
 *
 * HTMX and the endpoint are absent here, so the result list is written straight into
 * `#settings-search-results` the way a swap would leave it. What the module owns is the
 * keyboard: what "/" opens, what the arrows move, what Enter opens and what Escape closes,
 * plus finding the opened setting's row on arrival.
 */
describe("settings search", () => {
    /** The header box, the popover layout.php renders, and a page with two rows. */
    function render() {
        document.body.innerHTML = `
            <div class="app-layout">
                <div class="settings-page">
                    <header class="settings-action-bar">
                        <button type="button" class="btn btn--icon btn--sm btn--quiet settings-search-box" data-settings-search-open
                                aria-expanded="false"></button>
                    </header>
                    <div class="settings-page-main">
                        <section class="settings-section" id="folder-navigation">
                            <div class="settings-row" id="row-recent">
                                <input type="number" name="path_nav.recent_paths_max">
                            </div>
                            <div class="settings-row" data-setting-key="schedules.run_missed_on_startup"></div>
                        </section>
                    </div>
                </div>
                <div id="settings-search-popover" class="popover popover--sm settings-search-panel" hidden>
                    <div class="search-field search-field--fill"><input type="search" id="settings-search-input" class="search-field-input"></div>
                    <div id="settings-search-results"></div>
                </div>
            </div>`;
    }

    /** Two result rows, as a swap of the endpoint's answer leaves them. */
    function results() {
        document.getElementById("settings-search-results").innerHTML = `
            <div class="settings-search-group">
                <a class="settings-search-row" href="/settings/media-table?setting=path_nav.recent_paths_max#folder-navigation"
                   data-setting-key="path_nav.recent_paths_max" aria-selected="false">Recent Paths limit</a>
                <a class="settings-search-row" href="/settings/schedules?setting=schedules.run_missed_on_startup#scheduler"
                   data-setting-key="schedules.run_missed_on_startup" aria-selected="false">Run missed schedules</a>
            </div>`;
        document.getElementById("settings-search-results")
            .dispatchEvent(new Event("htmx:afterSwap", {bubbles: false}));
    }

    const popover = () => document.getElementById("settings-search-popover");
    const box = () => document.querySelector("[data-settings-search-open]");
    const rows = () => Array.from(document.querySelectorAll(".settings-search-row"));
    const active = () => document.querySelector(".settings-search-row.is-highlighted");

    /** @param {string} key @param {EventTarget} [target] */
    function press(key, target) {
        (target || document.body).dispatchEvent(
            new KeyboardEvent("keydown", {key, bubbles: true, cancelable: true}),
        );
    }

    beforeEach(() => {
        render();
        // jsdom lays nothing out, and the pin reads the anchor's box.
        Element.prototype.scrollIntoView = vi.fn();
        installShippedShortcuts();
        initSettingsSearch();
    });

    afterEach(() => {
        document.body.innerHTML = "";
        vi.restoreAllMocks();
    });

    it("stays closed until something opens it", () => {
        expect(popover().hidden).toBe(true);
        expect(box().getAttribute("aria-expanded")).toBe("false");
    });

    it('opens on "/" and puts the caret in the field', () => {
        press("/");

        expect(popover().hidden).toBe(false);
        expect(box().getAttribute("aria-expanded")).toBe("true");
        expect(document.activeElement).toBe(document.getElementById("settings-search-input"));
    });

    it("toggles closed when the search button is pressed again", () => {
        box().click();
        expect(popover().hidden).toBe(false);

        box().click();

        expect(popover().hidden).toBe(true);
        expect(box().getAttribute("aria-expanded")).toBe("false");
        expect(document.activeElement).toBe(box());
    });

    it('leaves "/" alone while the reader is typing in a field', () => {
        const field = document.querySelector("[name='path_nav.recent_paths_max']");
        press("/", field);

        expect(popover().hidden).toBe(true);
    });

    it("closes on Escape and gives the focus back to the box", () => {
        press("/");
        press("Escape", document.getElementById("settings-search-input"));

        expect(popover().hidden).toBe(true);
        expect(document.activeElement).toBe(box());
    });

    it("activates the best hit as each result set lands", () => {
        press("/");
        results();

        expect(active()).toBe(rows()[0]);
        expect(rows()[0].getAttribute("aria-selected")).toBe("true");
        expect(rows()[1].getAttribute("aria-selected")).toBe("false");
    });

    it("moves the active row with the arrow keys and wraps at both ends", () => {
        press("/");
        results();
        const input = document.getElementById("settings-search-input");

        press("ArrowDown", input);
        expect(active()).toBe(rows()[1]);

        press("ArrowDown", input);
        expect(active()).toBe(rows()[0]);

        press("ArrowUp", input);
        expect(active()).toBe(rows()[1]);
    });

    it("opens the active row on Enter", () => {
        const assign = vi.fn();
        vi.spyOn(window, "location", "get").mockReturnValue(
            /** @type {any} */ ({assign, search: ""}),
        );

        press("/");
        results();
        const input = document.getElementById("settings-search-input");
        press("ArrowDown", input);
        press("Enter", input);

        expect(assign).toHaveBeenCalledWith(rows()[1].href);
    });

    it("closes when something outside it is clicked", () => {
        press("/");
        document.body.dispatchEvent(new Event("pointerdown", {bubbles: true}));
        document.body.dispatchEvent(new MouseEvent("click", {bubbles: true, detail: 1}));

        expect(popover().hidden).toBe(true);
    });
});

describe("settings search arrival", () => {
    beforeEach(() => {
        Element.prototype.scrollIntoView = vi.fn();
    });

    afterEach(() => {
        document.body.innerHTML = "";
        vi.restoreAllMocks();
    });

    /** @param {string} search the query string the page was opened with */
    function openPageWith(search, hash = "") {
        vi.spyOn(window, "location", "get").mockReturnValue(/** @type {any} */ ({search, hash, assign: vi.fn()}));
        document.body.innerHTML = `
            <div class="settings-page" data-hide-advanced>
                <input type="checkbox" id="show-advanced-toggle">
                <div class="settings-page-main">
                    <div class="settings-row" id="row-recent" data-advanced>
                        <input type="number" name="path_nav.recent_paths_max">
                    </div>
                    <div class="settings-row" id="row-declared" data-setting-key="updates.channel"></div>
                    <section class="settings-section" id="run-options" data-setting-key="tasks.defaults"></section>
                    <section class="settings-section" id="plex-provider" data-advanced>
                        <button type="button" class="btn" id="add-plex" data-setting-key="plex_provider.add">Add to Plex</button>
                    </section>
                </div>
            </div>`;
        // jsdom reports offsetParent null for everything, which the module reads as hidden.
        Object.defineProperty(document.getElementById("row-declared"), "offsetParent", {
            value: document.body,
            configurable: true,
        });
    }

    it("marks the row whose control posts the opened key", () => {
        openPageWith("?setting=path_nav.recent_paths_max");
        initSettingsSearch();

        expect(document.getElementById("row-recent").classList.contains("is-search-target")).toBe(true);
        expect(document.getElementById("row-recent").scrollIntoView).toBeTypeOf("function");
    });

    it("marks a row that declares its key rather than posting it", () => {
        openPageWith("?setting=updates.channel");
        initSettingsSearch();

        expect(document.getElementById("row-declared").classList.contains("is-search-target")).toBe(true);
    });

    it("marks a linked settings section with the search arrival effect", () => {
        openPageWith("?setting=tasks.defaults");
        initSettingsSearch();

        expect(document.getElementById("run-options").classList.contains("is-search-target")).toBe(true);
    });

    it("reveals an advanced row the page is hiding, without saving the preference", () => {
        openPageWith("?setting=path_nav.recent_paths_max");
        initSettingsSearch();

        expect(document.querySelector(".settings-page").hasAttribute("data-hide-advanced")).toBe(false);
        expect(document.getElementById("show-advanced-toggle").checked).toBe(true);
    });

    it("opens a folded option list in the row it lands on", () => {
        openPageWith("?setting=updates.channel");
        document.getElementById("row-declared").innerHTML = `
            <span class="option-lines"><span class="option-lines__list">
                <span class="option-lines__line"><span class="option-name">A</span></span>
                <span class="option-lines__line" hidden><span class="option-name">B</span></span>
            </span><button type="button" class="option-lines__more">1 More</button></span>`;
        initSettingsSearch();

        expect(document.querySelectorAll(".option-lines__line[hidden]")).toHaveLength(0);
        expect(document.querySelector(".option-lines__more")).toBeNull();
    });

    it("marks a section reached by its id, and opens it when it is advanced", () => {
        openPageWith("?setting=plex-provider");
        initSettingsSearch();

        expect(document.getElementById("plex-provider").classList.contains("is-search-target")).toBe(true);
        expect(document.querySelector(".settings-page").hasAttribute("data-hide-advanced")).toBe(false);
    });

    it("marks a button that declares its key", () => {
        openPageWith("?setting=plex_provider.add");
        initSettingsSearch();

        expect(document.getElementById("add-plex").classList.contains("is-search-target")).toBe(true);
    });

    it("opens the linked section when the page does not draw the row in this state", () => {
        openPageWith("?setting=plex_provider.address", "#plex-provider");
        initSettingsSearch();

        expect(document.getElementById("plex-provider").classList.contains("is-search-target")).toBe(true);
        expect(document.querySelector(".settings-page").hasAttribute("data-hide-advanced")).toBe(false);
    });

    it("marks a row the page loads after it opens once it lands, and the section until then", async () => {
        openPageWith("?setting=database.file_history", "#run-options");
        initSettingsSearch();
        const section = document.getElementById("run-options");
        expect(section.classList.contains("is-search-target")).toBe(true);

        section.insertAdjacentHTML("beforeend", '<div class="settings-row" id="row-late" data-setting-key="database.file_history"></div>');
        await new Promise((resolve) => setTimeout(resolve, 0));

        const row = document.getElementById("row-late");
        expect(row.classList.contains("is-search-target")).toBe(true);
        expect(row.scrollIntoView).toHaveBeenCalledWith({block: "center", behavior: "smooth"});
        expect(section.classList.contains("is-search-target")).toBe(false);
    });

    it("stops watching for a row that never lands", async () => {
        vi.useFakeTimers();
        openPageWith("?setting=database.file_history", "#run-options");
        initSettingsSearch();
        vi.advanceTimersByTime(30_000);
        document.getElementById("run-options").insertAdjacentHTML("beforeend", '<div class="settings-row" id="row-late" data-setting-key="database.file_history"></div>');
        await vi.runAllTimersAsync();
        vi.useRealTimers();

        expect(document.getElementById("row-late").classList.contains("is-search-target")).toBe(false);
    });

    it("ignores a result row in the search popover that carries the same key", () => {
        openPageWith("?setting=updates.channel");
        document.body.insertAdjacentHTML("afterbegin", '<a class="settings-search-row" id="hit" data-setting-key="updates.channel"></a>');
        initSettingsSearch();

        expect(document.getElementById("hit").classList.contains("is-search-target")).toBe(false);
        expect(document.getElementById("row-declared").classList.contains("is-search-target")).toBe(true);
    });

    it("waits for the page to finish loading before it scrolls to the row", () => {
        openPageWith("?setting=updates.channel", "#updates");
        const state = vi.spyOn(document, "readyState", "get").mockReturnValue("interactive");
        const frame = vi.spyOn(window, "requestAnimationFrame").mockImplementation((callback) => {
            callback(0);
            return 0;
        });
        const row = document.getElementById("row-declared");
        initSettingsSearch();

        expect(row.scrollIntoView).not.toHaveBeenCalled();
        expect(row.classList.contains("is-search-target")).toBe(false);

        state.mockReturnValue("complete");
        window.dispatchEvent(new Event("load"));

        expect(row.scrollIntoView).toHaveBeenCalledWith({block: "center", behavior: "smooth"});
        expect(row.classList.contains("is-search-target")).toBe(true);
        frame.mockRestore();
    });

    it("leaves the page alone when the key names no row", () => {
        openPageWith("?setting=no.such.setting");
        initSettingsSearch();

        expect(document.querySelectorAll(".is-search-target")).toHaveLength(0);
        expect(document.querySelector(".settings-page").hasAttribute("data-hide-advanced")).toBe(true);
    });

    it("leaves the page alone when the parameter is not a registry key", () => {
        openPageWith("?setting=%3Cscript%3E");
        initSettingsSearch();

        expect(document.querySelectorAll(".is-search-target")).toHaveLength(0);
    });
});
