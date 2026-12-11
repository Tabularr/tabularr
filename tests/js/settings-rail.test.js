import {afterEach, describe, expect, it, vi} from "vitest";
import {initSettingsRail} from "app/settings-rail";

/**
 * The "On this page" rail of a settings page on the shell.
 *
 * jsdom lays nothing out, so every box is stubbed: the header is a 96px band and each
 * section reports the top the test gives it. What the module owns is which link is active
 * for a given set of tops and the clearance it writes for the CSS, and both are asserted
 * without a browser.
 */
describe("settings rail", () => {
    /** The markup pages/settings/media-table.php renders, reduced to the rail and three sections. */
    function render() {
        document.body.innerHTML = `
            <div class="app-layout">
                <div class="settings-page">
                    <form class="js-settings-form">
                        <header class="settings-action-bar"><h1>Media Table</h1></header>
                        <div class="settings-page-main">
                            <section class="settings-section" id="defaults"></section>
                            <section class="settings-section" id="appearance"></section>
                            <section class="settings-section" id="playback"></section>
                        </div>
                        <nav class="settings-rail" data-settings-rail>
                            <a class="settings-rail-link" href="#defaults">Defaults</a>
                            <a class="settings-rail-link" href="#appearance">Appearance</a>
                            <a class="settings-rail-link" href="#playback">Playback</a>
                        </nav>
                    </form>
                </div>
            </div>`;
    }

    /**
     * @param {Record<string, number>} tops the top of each section, by id
     * @param {{sectionHeight?: number, scrollHeight?: number, clientHeight?: number, scrollTop?: number}} [box]
     */
    function layOut(tops, box = {}) {
        const sectionHeight = box.sectionHeight ?? 400;
        const header = document.querySelector(".settings-action-bar");
        header.getBoundingClientRect = () => ({top: 0, bottom: 96, height: 96});
        const scroller = document.querySelector(".app-layout");
        const clientHeight = box.clientHeight ?? 800;
        scroller.getBoundingClientRect = () => ({top: 0, bottom: clientHeight, height: clientHeight});
        Object.defineProperty(scroller, "clientHeight", {value: clientHeight, configurable: true});
        Object.defineProperty(scroller, "scrollHeight", {
            get: () => (box.scrollHeight ?? 1000)
                + (Number.parseFloat(document.querySelector(".settings-page").style.getPropertyValue("--settings-rail-tail-space")) || 0),
            configurable: true,
        });
        Object.defineProperty(scroller, "scrollTop", {value: box.scrollTop ?? 0, configurable: true, writable: true});
        for (const [id, top] of Object.entries(tops)) {
            const section = document.getElementById(id);
            section.getBoundingClientRect = () => ({top, bottom: top + sectionHeight, height: sectionHeight});
            // offsetParent is null in jsdom, which the module reads as "hidden".
            Object.defineProperty(section, "offsetParent", {value: document.body, configurable: true});
        }
    }

    function activeLinks() {
        return [...document.querySelectorAll(".settings-rail-link.is-active")].map((a) => a.getAttribute("href"));
    }

    afterEach(() => {
        document.body.innerHTML = "";
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        history.replaceState(null, "", location.pathname);
    });

    it("does nothing on a page with no header, rail or sections", () => {
        document.body.innerHTML = `<div class="settings-page"><form></form></div>`;

        expect(() => initSettingsRail()).not.toThrow();
    });

    it("writes the header's height onto the page as the clearance the CSS reads", () => {
        render();
        layOut({defaults: 120, appearance: 900, playback: 1600});

        initSettingsRail();

        expect(document.querySelector(".settings-page").style.getPropertyValue("--settings-header-clearance")).toBe("96px");
    });

    it("measures a page without a rail before aligning its initial fragment", () => {
        render();
        document.querySelector("[data-settings-rail]").remove();
        layOut({defaults: 120, appearance: 900, playback: 1600});
        const target = document.getElementById("appearance");
        target.scrollIntoView = vi.fn(() => {
            expect(document.querySelector(".settings-page").style.getPropertyValue("--settings-header-clearance")).toBe("96px");
        });
        history.replaceState(null, "", "#appearance");

        initSettingsRail();

        expect(target.scrollIntoView).toHaveBeenCalledWith({block: "start"});
        history.replaceState(null, "", location.pathname);
    });

    it("updates clearance when the header resizes on a page without a rail", () => {
        render();
        document.querySelector("[data-settings-rail]").remove();
        layOut({defaults: 120, appearance: 900, playback: 1600});
        let notifyResize;
        const observed = [];
        vi.stubGlobal("ResizeObserver", class {
            constructor(callback) { notifyResize = callback; }
            observe(element) { observed.push(element); }
        });
        initSettingsRail();
        const header = document.querySelector(".settings-action-bar");
        expect(observed).toContain(header);
        header.getBoundingClientRect = () => ({top: 0, bottom: 148, height: 148});

        notifyResize();

        expect(document.querySelector(".settings-page").style.getPropertyValue("--settings-header-clearance")).toBe("148px");
    });

    it("marks the first section active before any section reaches the header", () => {
        render();
        layOut({defaults: 300, appearance: 900, playback: 1600});

        initSettingsRail();

        expect(activeLinks()).toEqual(["#defaults"]);
        expect(document.querySelector("a[href='#defaults']").getAttribute("aria-current")).toBe("location");
    });

    it("marks the section the reading line under the header falls in", async () => {
        render();
        layOut({defaults: -700, appearance: 100, playback: 800});
        vi.stubGlobal("requestAnimationFrame", (fn) => {
            fn();
            return 1;
        });

        initSettingsRail();
        expect(activeLinks()).toEqual(["#appearance"]);

        layOut({defaults: -1400, appearance: -600, playback: 100});
        document.querySelector(".app-layout").dispatchEvent(new Event("scroll"));

        expect(activeLinks()).toEqual(["#playback"]);
        expect(document.querySelector("a[href='#appearance']").hasAttribute("aria-current")).toBe(false);
    });

    it("skips a section Show Advanced has hidden", () => {
        render();
        layOut({defaults: -700, appearance: 100, playback: 400});
        Object.defineProperty(document.getElementById("appearance"), "offsetParent", {value: null, configurable: true});

        initSettingsRail();

        expect(activeLinks()).toEqual(["#playback"]);
    });

    // The General page with Show Advanced on: This Install has scrolled away under the header,
    // and Memory's top sits a few pixels under the reading line while its rows fill the view.
    it("marks the section under the reading line once the one above it has scrolled away", async () => {
        render();
        layOut({defaults: -700, appearance: 140, playback: 560});
        vi.stubGlobal("requestAnimationFrame", (fn) => {
            fn();
            return 1;
        });

        initSettingsRail();
        expect(activeLinks()).toEqual(["#appearance"]);

        layOut({defaults: -1400, appearance: -300, playback: 130});
        document.querySelector(".app-layout").dispatchEvent(new Event("scroll"));

        expect(activeLinks()).toEqual(["#playback"]);
    });

    it("follows the scroll into the last section once Show Advanced shows it", () => {
        render();
        const page = document.querySelector(".settings-page");
        const playback = document.getElementById("playback");
        playback.setAttribute("data-advanced", "");
        page.setAttribute("data-hide-advanced", "");
        layOut({defaults: -700, appearance: -100, playback: 1600});
        Object.defineProperty(playback, "offsetParent", {value: null, configurable: true});
        vi.stubGlobal("requestAnimationFrame", (fn) => {
            fn();
            return 1;
        });
        initSettingsRail();
        expect(activeLinks()).toEqual(["#appearance"]);

        page.removeAttribute("data-hide-advanced");
        page.querySelector("form").dispatchEvent(new Event("change", {bubbles: true}));
        layOut({defaults: -1400, appearance: -500, playback: 180});
        document.querySelector(".app-layout").dispatchEvent(new Event("scroll"));

        expect(activeLinks()).toEqual(["#playback"]);
    });

    it("adds only enough tail space for the last section to reach the reading threshold", () => {
        render();
        layOut(
            {defaults: -300, appearance: 200, playback: 500},
            {sectionHeight: 100, scrollHeight: 1000, clientHeight: 800},
        );

        initSettingsRail();

        // The last section starts at content offset 500. It needs a maximum scroll of
        // 380px to stop at 120px, while the page currently has 200px, so 180px is added.
        expect(document.querySelector(".settings-page").style.getPropertyValue("--settings-rail-tail-space")).toBe("180px");
    });

    it("adds no tail space when the existing page ending is already sufficient", () => {
        render();
        layOut(
            {defaults: -300, appearance: 200, playback: 120},
            {sectionHeight: 400, scrollHeight: 1000, clientHeight: 800},
        );

        initSettingsRail();

        expect(document.querySelector(".settings-page").style.getPropertyValue("--settings-rail-tail-space")).toBe("");
    });

    it("aligns an initial anchor after the desktop shell reveals its sections", () => {
        render();
        layOut({defaults: 160, appearance: 300, playback: 500}, {sectionHeight: 100, scrollHeight: 800});
        let notifyResize;
        vi.stubGlobal("ResizeObserver", class {
            constructor(callback) { notifyResize = callback; }
            observe() {}
        });
        const target = document.getElementById("playback");
        target.scrollIntoView = vi.fn();
        for (const id of ["defaults", "appearance", "playback"]) {
            Object.defineProperty(document.getElementById(id), "offsetParent", {value: null, configurable: true});
        }
        history.replaceState(null, "", "#playback");
        initSettingsRail();
        expect(target.scrollIntoView).not.toHaveBeenCalled();

        layOut({defaults: 160, appearance: 300, playback: 500}, {sectionHeight: 100, scrollHeight: 800});
        notifyResize();

        expect(document.querySelector(".settings-page").style.getPropertyValue("--settings-rail-tail-space")).toBe("380px");
        expect(target.scrollIntoView).toHaveBeenCalledWith({block: "start"});
        notifyResize();
        expect(target.scrollIntoView).toHaveBeenCalledTimes(1);
    });

    it("aligns the initial anchor again when content above it loads, until the reader scrolls", () => {
        render();
        layOut({defaults: 160, appearance: 300, playback: 500}, {sectionHeight: 100, scrollHeight: 800});
        let notifyResize;
        vi.stubGlobal("ResizeObserver", class {
            constructor(callback) { notifyResize = callback; }
            observe() {}
        });
        const target = document.getElementById("playback");
        target.scrollIntoView = vi.fn();
        history.replaceState(null, "", "#playback");
        initSettingsRail();
        expect(target.scrollIntoView).toHaveBeenCalledTimes(1);

        layOut({defaults: 160, appearance: 300, playback: 1000}, {sectionHeight: 100, scrollHeight: 1300});
        notifyResize();
        expect(target.scrollIntoView).toHaveBeenCalledTimes(2);

        window.dispatchEvent(new Event("wheel"));
        layOut({defaults: 160, appearance: 300, playback: 1400}, {sectionHeight: 100, scrollHeight: 1700});
        notifyResize();
        expect(target.scrollIntoView).toHaveBeenCalledTimes(2);
    });

    it("refreshes bottom spacing before a rail link navigates to a newly revealed section", () => {
        render();
        layOut({defaults: 160, appearance: 300, playback: 120}, {sectionHeight: 100, scrollHeight: 800});
        initSettingsRail();
        expect(document.querySelector(".settings-page").style.getPropertyValue("--settings-rail-tail-space")).toBe("");

        layOut({defaults: 160, appearance: 300, playback: 500}, {sectionHeight: 100, scrollHeight: 800});
        document.querySelector('a[href="#playback"]').dispatchEvent(new MouseEvent("click", {bubbles: true}));

        expect(document.querySelector(".settings-page").style.getPropertyValue("--settings-rail-tail-space")).toBe("380px");
    });

    it("fills unused viewport space before providing scroll room on a short desktop page", () => {
        render();
        layOut({defaults: 160, appearance: 300, playback: 500}, {sectionHeight: 100, scrollHeight: 800});
        const scroller = document.querySelector(".app-layout");
        Object.defineProperty(scroller, "scrollHeight", {
            get: () => Math.max(800, 600
                + (Number.parseFloat(document.querySelector(".settings-page").style.getPropertyValue("--settings-rail-tail-space")) || 0)),
            configurable: true,
        });

        initSettingsRail();

        expect(document.querySelector(".settings-page").style.getPropertyValue("--settings-rail-tail-space")).toBe("580px");
        expect(scroller.scrollHeight - scroller.clientHeight).toBe(380);
    });
    it("leaves out a section Show Advanced hides, and lists it again once the switch shows it", async () => {
        render();
        const page = document.querySelector(".settings-page");
        const playback = document.getElementById("playback");
        playback.setAttribute("data-advanced", "");
        page.setAttribute("data-hide-advanced", "");
        layOut({defaults: 120, appearance: 900, playback: 1600});
        vi.stubGlobal("requestAnimationFrame", (callback) => {
            callback(0);
            return 0;
        });
        const link = () => document.querySelector("a[href='#playback']");

        initSettingsRail();

        expect(link().hidden).toBe(true);
        expect(document.querySelector("a[href='#appearance']").hidden).toBe(false);

        page.removeAttribute("data-hide-advanced");
        page.querySelector("form").dispatchEvent(new Event("change", {bubbles: true}));

        expect(link().hidden).toBe(false);
    });

    it("hides a link whose section a search swapped out, and its group's heading with it", () => {
        render();
        const rail = document.querySelector("[data-settings-rail]");
        rail.insertAdjacentHTML("afterbegin", `<div class="settings-rail-group">Guides</div>`);
        rail.querySelector("a[href='#playback']").insertAdjacentHTML("beforebegin", `<div class="settings-rail-group">Manual</div>`);
        layOut({defaults: 120, appearance: 900, playback: 1600});
        initSettingsRail();
        const heading = (text) => [...rail.querySelectorAll(".settings-rail-group")].find((el) => el.textContent === text);

        document.getElementById("playback").remove();
        window.dispatchEvent(new Event("resize"));

        expect(rail.querySelector("a[href='#playback']").hidden).toBe(true);
        expect(heading("Manual").hidden).toBe(true);
        expect(heading("Guides").hidden).toBe(false);

        document.querySelector(".settings-page-main").insertAdjacentHTML("beforeend", `<section class="settings-section" id="playback"></section>`);
        layOut({defaults: 120, appearance: 900, playback: 1600});
        window.dispatchEvent(new Event("resize"));

        expect(rail.querySelector("a[href='#playback']").hidden).toBe(false);
        expect(heading("Manual").hidden).toBe(false);
    });
});
