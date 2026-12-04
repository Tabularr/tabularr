/**
 * Tests for help-body.js, the tabs, the shots, and the wide boxes of a help page's body.
 *
 * The Escape authority and the action dispatcher are real. jsdom computes no layout, so a box's
 * widths are given.
 *
 * Mirrors: web/assets/js/app/help-body.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

import {installActionDelegation} from "app/actions";
import {resetEscapeLayersForTests} from "app/escape-layers";
import {chooseHelpTab, closeHelpShot, initHelpBody, installHelpBody, loadHelpShots} from "app/help-body";

/** A tab set as HelpPageMarkup::tabs() draws it. */
function tabSet(slugs) {
    const chips = slugs.map((slug, index) => `<button type="button" class="chip" role="tab" aria-selected="${index === 0}"`
        + ` data-action="help.tab" data-help-tab="${slug}">${slug}</button>`).join("");
    const panels = slugs.map((slug, index) => `<div role="tabpanel" data-help-tab-panel="${slug}"${index === 0 ? "" : " hidden"}>${slug}</div>`).join("");

    return `<div class="help-tabs" data-help-tabs><div role="tablist">${chips}</div>${panels}</div>`;
}

/** Whether a set shows a version, by its selector. */
function shows(selector, slug) {
    return !document.querySelector(`${selector} [data-help-tab-panel='${slug}']`).hidden;
}

/** The browser's own name, which tells the reader's system. */
function browser(agent) {
    vi.spyOn(window.navigator, "userAgent", "get").mockReturnValue(agent);
}

beforeAll(() => {
    installActionDelegation();
    installHelpBody();
});

beforeEach(() => {
    window.localStorage.clear();
});

afterEach(() => {
    closeHelpShot();
    resetEscapeLayersForTests();
    vi.restoreAllMocks();
    document.body.innerHTML = "";
});

describe("help tabs", () => {
    it("shows the chosen version in every set with the same tabs, and leaves other sets alone", () => {
        document.body.innerHTML = `<div id="first">${tabSet(["linux", "windows"])}</div>`
            + `<div id="second">${tabSet(["linux", "windows"])}</div>`
            + `<div id="other">${tabSet(["linux", "windows", "docker"])}</div>`;

        document.querySelector("#first [data-help-tab='windows']").click();

        for (const id of ["#first", "#second"]) {
            expect(document.querySelector(`${id} [data-help-tab='windows']`).getAttribute("aria-selected")).toBe("true");
            expect(document.querySelector(`${id} [data-help-tab='linux']`).getAttribute("aria-selected")).toBe("false");
            expect(document.querySelector(`${id} [data-help-tab='linux']`).tabIndex).toBe(-1);
            expect(shows(id, "windows")).toBe(true);
            expect(shows(id, "linux")).toBe(false);
        }
        expect(shows("#other", "linux")).toBe(true);
        expect(shows("#other", "windows")).toBe(false);
    });

    it("keeps a choice in the panel to the panel", () => {
        document.body.innerHTML = `<div id="page">${tabSet(["linux", "windows"])}</div>`
            + `<aside id="help-panel">${tabSet(["linux", "windows"])}</aside>`;

        chooseHelpTab(document.querySelector("#help-panel [data-help-tab='windows']"));

        expect(shows("#help-panel", "windows")).toBe(true);
        expect(shows("#page", "windows")).toBe(false);
    });

    it("opens on the reader's system, and on their own choice from then on", () => {
        browser("Mozilla/5.0 (Windows NT 10.0; Win64; x64)");
        document.body.innerHTML = tabSet(["linux", "windows", "docker"]);
        initHelpBody();
        expect(shows(".help-tabs", "windows")).toBe(true);

        chooseHelpTab(document.querySelector("[data-help-tab='docker']"));
        document.body.innerHTML = tabSet(["linux", "windows", "docker"]) + `<div id="other">${tabSet(["linux", "macos"])}</div>`;
        initHelpBody();

        expect(shows(".help-tabs", "docker")).toBe(true);
        expect(shows("#other", "linux")).toBe(true);
    });

    it("opens the Mac version on a Mac, and the first version on an iPad, which names itself a Mac", () => {
        browser("Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15");
        document.body.innerHTML = tabSet(["windows", "mac", "linux"]);
        initHelpBody();
        expect(shows(".help-tabs", "mac")).toBe(true);

        // The test page's browser names no touch points, so the test gives it an iPad's and takes them away again.
        Object.defineProperty(window.navigator, "maxTouchPoints", {value: 5, configurable: true});
        try {
            document.body.innerHTML = tabSet(["windows", "mac", "linux"]);
            initHelpBody();
            expect(shows(".help-tabs", "windows")).toBe(true);
        } finally {
            delete window.navigator.maxTouchPoints;
        }
    });

    it("stays on the first version for a system no tab names", () => {
        browser("Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)");
        document.body.innerHTML = tabSet(["linux", "windows"]);
        initHelpBody();

        expect(shows(".help-tabs", "linux")).toBe(true);
    });

    it("moves with the arrow keys, Home and End, and wraps", () => {
        document.body.innerHTML = tabSet(["linux", "windows", "docker"]);
        initHelpBody();
        const tab = (slug) => document.querySelector(`[data-help-tab='${slug}']`);
        const press = (key) => document.activeElement.dispatchEvent(new KeyboardEvent("keydown", {key, bubbles: true, cancelable: true}));

        tab("linux").focus();
        press("ArrowLeft");
        expect(document.activeElement).toBe(tab("docker"));
        expect(shows(".help-tabs", "docker")).toBe(true);
        press("ArrowRight");
        expect(document.activeElement).toBe(tab("linux"));
        press("End");
        expect(document.activeElement).toBe(tab("docker"));
        press("Home");
        expect(document.activeElement).toBe(tab("linux"));
    });
});

describe("help shots", () => {
    function mountShot() {
        document.body.innerHTML = '<div class="help-page"><button type="button" class="help-shot" data-action="help.shot">'
            + '<img class="help-shot-dark" src="http://localhost/help/shots/dark/a.jpg" alt="The dialog" loading="lazy">'
            + '<img class="help-shot-light" src="http://localhost/help/shots/light/a.jpg" alt="The dialog" loading="lazy" style="display: none">'
            + "</button></div>";

        return document.querySelector(".help-shot");
    }

    it("opens the shot of the theme on screen with its name, and gives the focus back on Escape", () => {
        const shot = mountShot();
        shot.focus();
        shot.click();

        const box = document.querySelector("[role='dialog']");
        expect(box.querySelector(".help-lightbox-image").getAttribute("src")).toBe("http://localhost/help/shots/dark/a.jpg");
        expect(box.querySelector("#help-lightbox-title").textContent).toBe("The dialog");
        expect(box.contains(document.activeElement)).toBe(true);

        window.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}));
        expect(document.querySelector("[role='dialog']")).toBeNull();
        expect(document.activeElement).toBe(shot);
    });

    it("closes on a click anywhere, and holds one shot at a time", () => {
        const shot = mountShot();
        shot.click();
        shot.click();
        expect(document.querySelectorAll("[role='dialog']")).toHaveLength(1);

        document.querySelector(".help-lightbox-image").click();
        expect(document.querySelector("[role='dialog']")).toBeNull();
    });

    it("loads the shots of the theme on screen, which a printed page holds", () => {
        mountShot();
        loadHelpShots();

        expect(document.querySelector(".help-shot-dark").loading).toBe("eager");
        expect(document.querySelector(".help-shot-light").getAttribute("loading")).toBe("lazy");
    });
});

describe("help boxes that scroll sideways", () => {
    it("takes a tab stop while it is too wide, and drops it when it fits", () => {
        document.body.innerHTML = '<div class="help-code"><pre>a</pre></div><div class="help-table-box"></div>';
        const pre = document.querySelector("pre");
        const box = document.querySelector(".help-table-box");
        Object.defineProperty(pre, "scrollWidth", {configurable: true, get: () => 900});
        Object.defineProperty(pre, "clientWidth", {configurable: true, get: () => 700});

        initHelpBody();
        expect(pre.getAttribute("tabindex")).toBe("0");
        expect(box.hasAttribute("tabindex")).toBe(false);

        Object.defineProperty(pre, "clientWidth", {configurable: true, get: () => 900});
        window.dispatchEvent(new Event("resize"));
        expect(pre.hasAttribute("tabindex")).toBe(false);
    });

    it("lets a table too wide for its column break between its words, and undoes it when it fits", () => {
        document.body.innerHTML = '<div class="help-table-box" id="wraps"></div><div class="help-table-box" id="cannot"></div>';
        const wraps = document.getElementById("wraps");
        const cannot = document.getElementById("cannot");
        let room = 500;
        for (const box of [wraps, cannot]) {
            Object.defineProperty(box, "clientWidth", {configurable: true, get: () => room});
        }
        Object.defineProperty(wraps, "scrollWidth", {configurable: true, get: () => wraps.classList.contains("help-table-box--tight") ? 500 : 620});
        Object.defineProperty(cannot, "scrollWidth", {configurable: true, get: () => cannot.classList.contains("help-table-box--tight") ? 560 : 620});

        initHelpBody();
        expect(wraps.classList.contains("help-table-box--tight")).toBe(true);
        expect(wraps.hasAttribute("tabindex")).toBe(false);
        expect(cannot.getAttribute("tabindex")).toBe("0");

        room = 900;
        window.dispatchEvent(new Event("resize"));
        expect(wraps.className).toBe("help-table-box");
        expect(cannot.className).toBe("help-table-box");
        expect(cannot.hasAttribute("tabindex")).toBe(false);
    });
});
