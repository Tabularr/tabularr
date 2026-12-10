import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {applyTagSelection, handleTagSelectionClick, initTitleTagSelection, syncTagSelection} from "app/settings-title-tags-selection";

/**
 * The Title Tags selection. The server renders every row unchecked and posts the checked boxes,
 * so what the module owns is which boxes are checked, the bulk bar, and the Set group popup.
 */
describe("title tag selection", () => {
    /**
     * A tag pane reduced to its selection markup, with one row per id.
     *
     * @param {string} view
     * @param {string[]} ids
     * @param {{clear?: boolean, selectable?: boolean}} [options]
     */
    function render(view, ids, options = {}) {
        const rows = ids.map((id) => `
            <tr data-tag-id="${id}">
                <td class="ttag-col-select"><input type="checkbox" data-ttag-select name="tag_ids[]" value="${id}"></td>
                <td class="ttag-cell-tag"><button class="ttag-tag-open" draggable="true" data-ttag-drag><span class="tag-chip">Tag ${id}</span></button></td>
                <td class="data-table__num">${id}</td>
            </tr>`).join("");
        document.body.innerHTML = `
            <section id="ttag-pane" data-view="${view}"${options.clear ? " data-selection=\"clear\"" : ""} hx-get="/partials/tags/view">
                <div data-ttag-bulk>
                    <span data-ttag-bulk-count></span>
                    <button type="button" data-ttag-set-group data-ttag-popup="ttag-set-group" aria-expanded="false" disabled>Set Group</button>
                    <div id="ttag-set-group" hidden>
                        <div data-ttag-set-group-title>Set Group</div>
                        <input type="search" data-ttag-group-filter>
                        <button type="button" data-ttag-group-name="Release groups">Release groups</button>
                        <button type="button" data-ttag-group-name="Kometa">Kometa</button>
                    </div>
                    <button type="button" data-ttag-clear-selection disabled>Clear</button>
                    <button type="button" data-ttag-appearance disabled>Set appearance</button>
                </div>
                <table data-ttag-selectable="${options.selectable === false ? "0" : "1"}">
                    <thead><tr><th><input type="checkbox" data-ttag-select-all></th></tr></thead>
                    <tbody>${rows}</tbody>
                </table>
                <h2 id="outside">All tags</h2>
            </section>`;
        syncTagSelection();
    }

    it("marks the pane while something is selected, and Clear leaves the focus on the master box", () => {
        render("all", ["1", "2"]);
        const pane = /** @type {HTMLElement} */ (document.querySelector("#ttag-pane"));
        expect(pane.classList.contains("is-selecting")).toBe(false);

        click(/** @type {Element} */ (document.querySelector("input[data-ttag-select]")));
        expect(pane.classList.contains("is-selecting")).toBe(true);

        const clear = /** @type {HTMLButtonElement} */ (document.querySelector("[data-ttag-clear-selection]"));
        clear.focus();
        click(clear);
        expect(pane.classList.contains("is-selecting")).toBe(false);
        expect(document.activeElement).toBe(document.querySelector("[data-ttag-select-all]"));
    });

    /** @returns {string[]} */
    function checked() {
        return [...document.querySelectorAll("input[data-ttag-select]")].filter((box) => box instanceof HTMLInputElement && box.checked)
            .map((box) => box.getAttribute("value") || "");
    }

    /**
     * Clicks an element the way a person does: the browser flips a box before the handler runs.
     *
     * @param {Element} element
     * @param {MouseEventInit} [init]
     */
    function click(element, init = {}) {
        if (element instanceof HTMLInputElement && element.type === "checkbox") {
            element.checked = !element.checked;
        }
        const event = new MouseEvent("click", {bubbles: true, cancelable: true, ...init});
        Object.defineProperty(event, "target", {value: element});
        handleTagSelectionClick(event);
    }

    /** @param {string} id */
    function box(id) {
        return /** @type {HTMLInputElement} */ (document.querySelector(`input[data-ttag-select][value="${id}"]`));
    }

    /** @param {string} id */
    function cell(id) {
        return /** @type {Element} */ (document.querySelector(`tr[data-tag-id="${id}"] .data-table__num`));
    }

    function bar() {
        return /** @type {HTMLElement} */ (document.querySelector("[data-ttag-bulk]"));
    }

    function popup() {
        return /** @type {HTMLElement} */ (document.getElementById("ttag-set-group"));
    }

    beforeEach(() => {
        // A fresh view name per test starts every test with an empty selection.
        render("reset", []);
    });

    afterEach(() => {
        document.body.innerHTML = "";
    });

    it("checks a range with Shift from the last box checked", () => {
        render("all", ["1", "2", "3", "4", "5"]);

        click(box("2"));
        click(box("4"), {shiftKey: true});

        expect(checked()).toEqual(["2", "3", "4"]);
        expect(bar().hidden).toBe(false);
        expect(document.querySelector("[data-ttag-bulk-count]")?.textContent).toBe("3 selected");
        expect(document.querySelectorAll("tr.is-selected")).toHaveLength(3);
    });

    it("enables Set appearance only while tags are selected", () => {
        render("all", ["1", "2"]);
        const controls = [...document.querySelectorAll("[data-ttag-appearance]")];
        expect(controls.every((control) => control.disabled)).toBe(true);
        click(box("1"));
        expect(controls.every((control) => !control.disabled)).toBe(true);
        click(box("1"));
        expect(controls.every((control) => control.disabled)).toBe(true);
    });

    it("leaves every non-control row click alone", () => {
        render("all", ["1", "2", "3", "4"]);

        click(cell("1"), {ctrlKey: true});
        click(cell("3"), {shiftKey: true});
        click(cell("2"), {metaKey: true});
        click(cell("4"));

        expect(checked()).toEqual([]);
    });

    it("draws the master box as partial, full and empty, and checks or clears the page with it", () => {
        render("all", ["1", "2", "3"]);
        const master = /** @type {HTMLInputElement} */ (document.querySelector("input[data-ttag-select-all]"));

        click(box("1"));
        expect(master.indeterminate).toBe(true);
        expect(master.checked).toBe(false);

        click(master);
        expect(checked()).toEqual(["1", "2", "3"]);
        expect(master.indeterminate).toBe(false);

        click(master);
        expect(checked()).toEqual([]);
        expect(bar().hidden).toBe(false);
        expect(/** @type {HTMLButtonElement} */ (document.querySelector("[data-ttag-set-group]")).disabled).toBe(true);
    });

    it("keeps the selection across a swap of the same view and drops the rows it no longer shows", () => {
        render("group:4", ["1", "2", "3"]);
        click(box("1"));
        click(box("3"));

        render("group:4", ["3", "4"]);

        expect(checked()).toEqual(["3"]);
        expect(document.querySelector("[data-ttag-bulk-count]")?.textContent).toBe("1 selected");
    });

    it("starts empty on another view and after a selection action", () => {
        render("all", ["1", "2"]);
        click(box("1"));
        render("ungrouped", ["1", "2"]);
        expect(checked()).toEqual([]);

        click(box("2"));
        render("ungrouped", ["1", "2"], {clear: true});
        expect(checked()).toEqual([]);
        expect(document.getElementById("ttag-pane")?.hasAttribute("data-selection")).toBe(false);

        click(box("1"));
        // The settle of another island reads the pane again and keeps what was checked since.
        syncTagSelection();
        expect(checked()).toEqual(["1"]);
    });

    it("Clear drops the selection and disables the actions", () => {
        render("all", ["1", "2"]);
        click(box("1"));

        click(/** @type {Element} */ (document.querySelector("[data-ttag-clear-selection]")));

        expect(checked()).toEqual([]);
        expect(bar().hidden).toBe(false);
        expect(/** @type {HTMLButtonElement} */ (document.querySelector("[data-ttag-set-group]")).disabled).toBe(true);
    });

    it("opens Set Group titled with the count, filters its groups, and closes on a click outside", () => {
        render("all", ["1", "2"]);
        click(box("1"));
        click(box("2"));
        const button = /** @type {Element} */ (document.querySelector("[data-ttag-set-group]"));

        click(button);
        expect(popup().hidden).toBe(false);
        expect(button.getAttribute("aria-expanded")).toBe("true");
        expect(document.querySelector("[data-ttag-set-group-title]")?.textContent).toBe("Set Group for 2 tags");

        const filter = /** @type {HTMLInputElement} */ (popup().querySelector("[data-ttag-group-filter]"));
        filter.value = "KOM";
        click(filter);
        expect(popup().hidden).toBe(false);

        // The menu controller hears a real click on the window, so this one is dispatched.
        document.getElementById("outside")?.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        expect(popup().hidden).toBe(true);
        expect(button.getAttribute("aria-expanded")).toBe("false");
    });

    /**
     * A connection's Imported list reduced to its selection markup: each row checks its link and,
     * in a hidden box, its tag.
     *
     * @param {Array<[string, string]>} links each link's id and its tag's id
     */
    function renderLinks(links) {
        const rows = links.map(([link, tag]) => `
            <tr data-tag-id="${link}">
                <td class="ttag-col-select"><input type="checkbox" data-ttag-select name="mapping_ids[]" value="${link}"><input type="checkbox" data-ttag-select name="tag_ids[]" value="${tag}" hidden></td>
                <td class="data-table__fill"><span class="title-tag-chip" draggable="true" data-ttag-drag="${tag}">Tag ${tag}</span></td>
            </tr>`).join("");
        document.body.innerHTML = `
            <section id="ttag-pane" data-view="app:1" hx-get="/partials/tags/view">
                <div data-ttag-bulk>
                    <span data-ttag-bulk-count></span>
                    <button type="button" data-ttag-set-group data-ttag-popup="ttag-set-group" aria-expanded="false" disabled>Set Group</button>
                    <div id="ttag-set-group" hidden><div data-ttag-set-group-title>Set Group</div></div>
                    <button type="button" data-ttag-set-direction data-ttag-popup="ttag-set-direction" aria-expanded="false" disabled>Direction</button>
                    <div id="ttag-set-direction" hidden>
                        <div data-ttag-set-direction-title>Set Direction</div>
                        <button type="button" class="menu-item">Pull</button>
                    </div>
                    <button type="button" data-ttag-unlink-selected disabled>Unlink</button>
                    <button type="button" data-ttag-clear-selection disabled>Clear</button>
                </div>
                <table data-ttag-selectable="1"><tbody>${rows}</tbody></table>
                <h2 id="outside">Sonarr</h2>
            </section>`;
        syncTagSelection();
    }

    it("checks a link and its tag together, so the bar's tag and link actions both reach the row", () => {
        renderLinks([["10", "1"], ["11", "2"]]);

        click(/** @type {Element} */ (document.querySelector("input[name='mapping_ids[]'][value='11']")));

        expect(checked()).toEqual(["11", "2"]);
        for (const selector of ["[data-ttag-set-group]", "[data-ttag-set-direction]", "[data-ttag-unlink-selected]"]) {
            expect(/** @type {HTMLButtonElement} */ (document.querySelector(selector)).disabled).toBe(false);
        }
        expect(document.querySelector("[data-ttag-set-direction-title]")?.textContent).toBe("Set Direction for 1 link");
    });

    it("opens the Direction menu with its first choice focused, and Set Group closes it", () => {
        renderLinks([["10", "1"]]);
        click(/** @type {Element} */ (document.querySelector("input[name='mapping_ids[]']")));
        const direction = /** @type {Element} */ (document.querySelector("[data-ttag-set-direction]"));
        const menu = /** @type {HTMLElement} */ (document.getElementById("ttag-set-direction"));

        click(direction);
        expect(menu.hidden).toBe(false);
        expect(direction.getAttribute("aria-expanded")).toBe("true");
        expect(document.activeElement?.textContent).toBe("Pull");

        click(/** @type {Element} */ (document.querySelector("[data-ttag-set-group]")));
        expect(menu.hidden).toBe(true);
        expect(/** @type {HTMLElement} */ (document.getElementById("ttag-set-group")).hidden).toBe(false);
    });

    /**
     * At a window 1280 pixels wide the Direction button sits near the bar's right end, and a
     * 340-pixel menu hung from its left edge ran past the window's, cutting off what each choice
     * does. The bar's menus are held inside the window as every other popover is.
     */
    it("keeps a menu opened near the window's right edge inside the window", () => {
        renderLinks([["10", "1"]]);
        click(/** @type {Element} */ (document.querySelector("input[name='mapping_ids[]']")));
        const direction = /** @type {HTMLElement} */ (document.querySelector("[data-ttag-set-direction]"));
        const menu = /** @type {HTMLElement} */ (document.getElementById("ttag-set-direction"));
        const width = window.innerWidth;
        direction.getBoundingClientRect = () => /** @type {DOMRect} */ ({
            left: width - 280, right: width - 160, top: 160, bottom: 192, width: 120, height: 32, x: width - 280, y: 160, toJSON: () => ({}),
        });
        Object.defineProperty(menu, "offsetWidth", {configurable: true, get: () => 340});

        click(direction);

        expect(menu.hidden).toBe(false);
        const left = Number.parseFloat(menu.style.left);
        expect(left + 340, "the menu's right edge stays inside the window").toBeLessThanOrEqual(width);
        expect(Number.parseFloat(menu.style.top), "the menu still opens under its button").toBeGreaterThanOrEqual(192);
    });

    it("checks nothing on a view without a selection column", () => {
        render("local", ["1", "2"], {selectable: false});

        click(cell("1"), {ctrlKey: true});
        applyTagSelection();

        expect(checked()).toEqual([]);
        expect(bar().hidden).toBe(false);
    });

    it("starts a group drag on the local tag alone", () => {
        render("all", ["1", "2"]);
        initTitleTagSelection();
        click(box("1"));
        click(box("2"));

        const moved = [];
        const transfer = {effectAllowed: "", setData: (type, value) => moved.push([type, value])};
        const start = (element) => {
            const event = new Event("dragstart", {bubbles: true, cancelable: true});
            Object.defineProperty(event, "dataTransfer", {value: transfer});
            element.dispatchEvent(event);
        };

        start(box("1"));
        start(cell("1"));
        expect(moved).toEqual([]);

        start(document.querySelector('tr[data-tag-id="1"] .tag-chip'));
        expect(moved).toEqual([["text/plain", "1,2"]]);
        expect(transfer.effectAllowed).toBe("move");
    });

    /**
     * Starts a drag on an element the way the browser does, and returns what it put on the
     * drag: each call's type and value.
     *
     * @param {Element | null} element
     * @returns {{moved: Array<[string, string]>, transfer: {effectAllowed: string}}}
     */
    function drag(element) {
        /** @type {Array<[string, string]>} */
        const moved = [];
        const transfer = {effectAllowed: "", dropEffect: "", setData: (/** @type {string} */ type, /** @type {string} */ value) => moved.push([type, value])};
        const event = new Event("dragstart", {bubbles: true, cancelable: true});
        Object.defineProperty(event, "dataTransfer", {value: transfer});
        element?.dispatchEvent(event);
        return {moved, transfer};
    }

    /**
     * Local only or Archived reduced to its drag markup: rows with no box, each tag's chip
     * carrying the tag's id.
     *
     * @param {string} view
     * @param {string[]} ids
     */
    function renderWithoutBoxes(view, ids) {
        const rows = ids.map((id) => `
            <tr data-tag-id="${id}" data-ttag-tag-id="${id}">
                <td class="ttag-cell-tag"><button class="ttag-tag-open" draggable="true" data-ttag-drag="${id}"><span class="tag-chip">Tag ${id}</span></button></td>
                <td class="data-table__num">${id}</td>
            </tr>`).join("");
        document.body.innerHTML = `
            <nav id="ttag-nav"><a class="section-nav-item" data-ttag-drop-group="4">Release groups</a></nav>
            <section id="ttag-pane" data-view="${view}" hx-get="/partials/tags/view">
                <table data-ttag-selectable="0"><tbody>${rows}</tbody></table>
            </section>`;
        syncTagSelection();
        initTitleTagSelection();
    }

    for (const view of ["local", "archived"]) {
        it(`starts a group drag on the tag alone in ${view}, which has no boxes`, () => {
            renderWithoutBoxes(view, ["7", "8"]);

            const {moved, transfer} = drag(document.querySelector('tr[data-tag-id="8"] .tag-chip'));

            expect(moved).toEqual([["text/plain", "8"]]);
            expect(transfer.effectAllowed).toBe("move");
        });
    }

    it("drags the checked rows as a live update drew them again, and never a checked row of another page", () => {
        render("all", ["1", "2", "3"]);
        initTitleTagSelection();
        click(box("1"));
        click(box("3"));

        // A live update draws the same rows again, and the checked ones stay checked and drag together.
        render("all", ["1", "2", "3"]);
        expect(checked()).toEqual(["1", "3"]);
        expect(drag(document.querySelector('tr[data-tag-id="3"] [data-ttag-drag]')).moved).toEqual([["text/plain", "1,3"]]);

        // One that drops a checked row leaves it out of the drag.
        render("all", ["1", "2"]);
        expect(drag(document.querySelector('tr[data-tag-id="1"] [data-ttag-drag]')).moved).toEqual([["text/plain", "1"]]);

        // The next page shows none of the checked rows, so its row drags alone.
        click(box("2"));
        render("all", ["4", "5", "6"]);
        expect(checked()).toEqual([]);
        expect(drag(document.querySelector('tr[data-tag-id="5"] [data-ttag-drag]')).moved).toEqual([["text/plain", "5"]]);
    });

    it("drags a connection's Imported row as its tag, and the checked rows as their tags, never as the links", () => {
        renderLinks([["10", "1"], ["11", "2"], ["12", "3"]]);
        initTitleTagSelection();

        expect(drag(document.querySelector('tr[data-tag-id="11"] [data-ttag-drag]')).moved).toEqual([["text/plain", "2"]]);

        click(/** @type {Element} */ (document.querySelector("input[name='mapping_ids[]'][value='10']")));
        click(/** @type {Element} */ (document.querySelector("input[name='mapping_ids[]'][value='12']")));

        expect(drag(document.querySelector('tr[data-tag-id="12"] [data-ttag-drag]')).moved).toEqual([["text/plain", "1,3"]]);
        expect(drag(document.querySelector('tr[data-tag-id="11"] [data-ttag-drag]')).moved, "an unchecked row drags alone").toEqual([["text/plain", "2"]]);
    });

    it("drags the imported rows of a connection's All list, and leaves the rows with no tag here", () => {
        document.body.innerHTML = `
            <section id="ttag-pane" data-view="app:1" hx-get="/partials/tags/view">
                <table data-ttag-selectable="0"><tbody>
                    <tr data-ttag-tag-id="5" data-mapping-id="20"><td><span class="title-tag-chip" draggable="true" data-ttag-drag="5">Anime</span></td></tr>
                    <tr class="ttag-row--dim"><td class="data-table__main">skipped-tag</td><td>Skipped in review</td></tr>
                </tbody></table>
            </section>`;
        syncTagSelection();
        initTitleTagSelection();

        expect(drag(document.querySelector("[data-ttag-drag='5']")).moved).toEqual([["text/plain", "5"]]);
        expect(drag(document.querySelector(".ttag-row--dim .data-table__main")).moved).toEqual([]);
    });

    it("assigns the dragged connection row's tag, not its link, to the group it is dropped on", () => {
        renderLinks([["10", "1"], ["11", "2"]]);
        document.body.insertAdjacentHTML("afterbegin", '<nav id="ttag-nav"><a class="section-nav-item" data-ttag-drop-group="4">Release groups</a></nav>');
        initTitleTagSelection();
        /** @type {Array<{endpoint: string, values: Record<string, unknown>}>} */
        const posts = [];
        const win = /** @type {any} */ (window);
        const htmx = win.htmx;
        win.htmx = {ajax: (/** @type {string} */ _method, /** @type {string} */ endpoint, /** @type {{values: Record<string, unknown>}} */ options) => {
            posts.push({endpoint, values: options.values});
            return Promise.resolve();
        }};
        try {
            drag(document.querySelector('tr[data-tag-id="11"] [data-ttag-drag]'));
            const group = /** @type {HTMLElement} */ (document.querySelector("[data-ttag-drop-group='4']"));
            const over = new Event("dragover", {bubbles: true, cancelable: true});
            Object.defineProperty(over, "dataTransfer", {value: {dropEffect: ""}});
            group.dispatchEvent(over);
            expect(over.defaultPrevented, "the group takes the drop").toBe(true);
            expect(group.classList.contains("is-drop-target")).toBe(true);

            const drop = new Event("drop", {bubbles: true, cancelable: true});
            group.dispatchEvent(drop);

            expect(posts).toHaveLength(1);
            expect(posts[0].endpoint).toBe("/ui/tags/groups/assign");
            expect(posts[0].values["group_id"]).toBe("4");
            expect(posts[0].values["tag_ids[]"]).toEqual(["2"]);
            expect(group.classList.contains("is-drop-target")).toBe(false);
        } finally {
            win.htmx = htmx;
        }
    });
});
