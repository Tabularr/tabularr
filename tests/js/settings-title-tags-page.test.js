import {afterEach, describe, expect, it} from "vitest";
import {initTitleTagNav, markActiveTagView} from "app/settings-title-tags-page";

/**
 * The Title Tags nav mark. The server renders the nav and the panes, so what the module owns
 * is which item wears the mark after either island is swapped in.
 */
describe("title tag nav", () => {
    /** The nav partial reduced to three items, and a pane for `view`. */
    function render(view) {
        document.body.innerHTML = `
            <nav id="ttag-nav">
                <a class="ttag-nav-item is-active" data-view="all" aria-current="page">All tags</a>
                <a class="ttag-nav-item" data-view="app:2">Sonarr B</a>
                <a class="ttag-nav-item" data-view="review">To review</a>
            </nav>
            <div class="ttag-main"><section id="ttag-pane" data-view="${view}"></section></div>`;
    }

    /** @returns {string[]} */
    function marked() {
        return [...document.querySelectorAll(".ttag-nav-item.is-active")].map((item) => item.getAttribute("data-view"));
    }

    afterEach(() => {
        document.body.innerHTML = "";
    });

    it("marks the item of the open pane and clears the rest", () => {
        render("app:2");

        markActiveTagView();

        expect(marked()).toEqual(["app:2"]);
        expect(document.querySelector("[data-view='app:2']")?.getAttribute("aria-current")).toBe("page");
        expect(document.querySelector("[data-view='all']")?.hasAttribute("aria-current")).toBe(false);
    });

    it("marks nothing for a pane no item names, such as an error pane", () => {
        render("bogus");

        markActiveTagView();

        expect(marked()).toEqual([]);
    });

    it("moves the mark when a new pane settles in", () => {
        render("all");
        initTitleTagNav();

        document.getElementById("ttag-pane")?.setAttribute("data-view", "review");
        document.body.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));

        expect(marked()).toEqual(["review"]);
    });

    it("keeps the mark on the open pane when the nav island is swapped for a fresh one", () => {
        render("app:2");
        initTitleTagNav();

        const nav = document.getElementById("ttag-nav");
        if (nav) {
            nav.outerHTML = `<nav id="ttag-nav">
                <a class="ttag-nav-item" data-view="all">All tags</a>
                <a class="ttag-nav-item" data-view="app:2">Sonarr B</a>
            </nav>`;
        }
        document.body.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));

        expect(marked()).toEqual(["app:2"]);
    });

    /** A browser with two views, and a pane with its views button and one tag of many links. */
    function renderViews() {
        document.body.innerHTML = `
            <div class="ttag-browser">
                <nav id="ttag-nav">
                    <a class="ttag-nav-item" data-view="all" href="#all"><i class="fa-tag"></i><span class="ttag-nav-label">All tags</span><span class="ttag-nav-count">1,207</span></a>
                    <a class="ttag-nav-item" data-view="group:2" href="#two"><span class="ttag-group-dot"></span><span class="ttag-nav-label">Two</span><span class="ttag-nav-count">4</span></a>
                </nav>
                <section id="ttag-pane" data-view="group:2">
                    <button type="button" data-ttag-views aria-expanded="false"><span data-ttag-views-icon></span><span data-ttag-views-count></span></button>
                    <span class="ttag-cell-links-list is-long"><button type="button" data-ttag-more-links aria-expanded="false">7 More</button></span>
                </section>
            </div>`;
    }

    /** @param {string} selector */
    function find(selector) {
        return /** @type {HTMLElement} */ (document.querySelector(selector));
    }

    it("fills the views button from the view on show", () => {
        renderViews();
        markActiveTagView();

        expect(find("[data-ttag-views-count]").textContent).toBe("4");
        expect(find("[data-ttag-views-icon] .ttag-group-dot")).not.toBeNull();

        find("#ttag-pane").setAttribute("data-view", "bogus");
        markActiveTagView();
        expect(find("[data-ttag-views-count]").textContent).toBe("");
    });

    it("opens the views on the one on show, walks them, and gives the focus back on Escape", () => {
        renderViews();
        initTitleTagNav();
        const button = find("[data-ttag-views]");

        button.click();
        expect(find(".ttag-browser").classList.contains("is-views-open")).toBe(true);
        expect(button.getAttribute("aria-expanded")).toBe("true");
        expect(document.activeElement).toBe(find("[data-view='group:2'].ttag-nav-item"));

        document.activeElement?.dispatchEvent(new KeyboardEvent("keydown", {key: "ArrowDown", bubbles: true}));
        expect(document.activeElement).toBe(find("[data-view='all']"));

        document.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        expect(find(".ttag-browser").classList.contains("is-views-open")).toBe(false);
        expect(button.getAttribute("aria-expanded")).toBe("false");
        expect(document.activeElement).toBe(button);
    });

    it("opens the rest of a tag's links and closes them again", () => {
        renderViews();
        initTitleTagNav();
        const more = find("[data-ttag-more-links]");

        more.click();
        expect(find(".is-long").classList.contains("is-open")).toBe(true);
        expect([more.textContent, more.getAttribute("aria-expanded")]).toEqual(["Fewer", "true"]);

        more.click();
        expect(find(".is-long").classList.contains("is-open")).toBe(false);
        expect([more.textContent, more.getAttribute("aria-expanded")]).toEqual(["7 More", "false"]);
    });

    it("does nothing on a page without the nav", () => {
        document.body.innerHTML = `<section id="ttag-pane" data-view="all"></section>`;

        expect(() => initTitleTagNav()).not.toThrow();
        expect(() => markActiveTagView()).not.toThrow();
    });
});
