/**
 * The Settings side list keeps its place from one Settings page to the next, and brings the page
 * it shows into view when that page's entry is out of view.
 *
 * Mirrors: src/Web/Views/layout.php (the side list's pre-paint snippet), web/assets/js/app/settings-navigation.js
 *
 * Each Settings page is a whole page load, so the list was drawn at its top every time and a
 * person who had scrolled down it lost their place with each page they chose.
 */

import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {readFileSync} from "node:fs";
import path from "node:path";
import {initSettingsNavigation} from "app/settings-navigation";

const PLACE_KEY = "settings-navigation-place-v1";
const ROW = 30;
const HEIGHT = 300;
const PAGES = ["general", "keyboard", "desktop", "security", "notifications", "media-tools", "database", "backups",
    "system-schedules", "status", "events", "logs", "developer", "about", "libraries", "trash", "tasks", "triggers",
    "schedules", "scanning", "connections", "metadata", "file-naming", "tags", "script-tasks", "task-presets",
    "media-table", "updates", "api", "help"];

/** The pre-paint snippet layout.php writes after the side list, as the browser runs it. */
function snippet() {
    const layout = readFileSync(path.resolve(__dirname, "../../src/Web/Views/layout.php"), "utf8");
    const found = layout.match(/<script nonce="[^"]*">\s*(\(function \(\) \{\s*var nav = document\.querySelector\("\.settings-nav\[data-nav-storage-key\]"\);[\s\S]*?\}\)\(\);)\s*<\/script>/);
    expect(found, "layout.php writes the side list's pre-paint snippet").not.toBeNull();

    return new Function(String(found?.[1]));
}

/**
 * Draws the side list in a scrolling sidebar of 300 pixels, each entry 30 pixels tall, with the
 * page on view marked, and gives the sidebar and its entries the boxes a browser would.
 *
 * @param {string} page
 * @returns {{sidebar: HTMLElement, link: (page: string) => HTMLAnchorElement}}
 */
function draw(page) {
    history.replaceState(null, "", `/settings/${page}`);
    document.body.innerHTML = `<aside class="sidebar"><nav class="settings-nav" data-nav-storage-key="settings-navigation-open-groups-v3" data-nav-place-key="${PLACE_KEY}">
        ${PAGES.map((name) => `<a class="nav-link${name === page ? " is-active" : ""}" href="/settings/${name}">${name}</a>`).join("")}
    </nav></aside>`;
    const sidebar = /** @type {HTMLElement} */ (document.querySelector(".sidebar"));
    let scrollTop = 0;
    const most = PAGES.length * ROW - HEIGHT;
    Object.defineProperty(sidebar, "scrollTop", {
        get: () => scrollTop,
        set: (value) => {
            scrollTop = Math.max(0, Math.min(most, Number(value)));
        },
    });
    sidebar.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 0, bottom: HEIGHT, height: HEIGHT});
    document.querySelectorAll(".nav-link").forEach((element, index) => {
        element.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: index * ROW - scrollTop, bottom: (index + 1) * ROW - scrollTop, height: ROW});
    });

    return {sidebar, link: (name) => /** @type {HTMLAnchorElement} */ (document.querySelector(`.nav-link[href="/settings/${name}"]`))};
}

describe("the Settings side list's place", () => {
    beforeEach(() => {
        sessionStorage.clear();
        // A window wider than 960 pixels, where the list shows its names and groups.
        window.matchMedia = /** @type {any} */ (() => ({matches: false, addEventListener() {}}));
    });

    afterEach(() => {
        document.body.innerHTML = "";
        sessionStorage.clear();
    });

    it("draws the page chosen from the list where its entry was when it was chosen", () => {
        const first = draw("general");
        initSettingsNavigation();
        first.sidebar.scrollTop = 200;
        const logs = first.link("logs");
        logs.addEventListener("click", (event) => event.preventDefault());
        logs.click();
        window.dispatchEvent(new Event("pagehide"));

        const second = draw("logs");
        snippet()();

        expect(second.link("logs").getBoundingClientRect().top).toBe(11 * ROW - 200);
        expect(second.sidebar.scrollTop).toBe(200);
    });

    it("keeps its place when a page is opened from elsewhere, with that page's entry in view", () => {
        const first = draw("general");
        initSettingsNavigation();
        first.sidebar.scrollTop = 120;
        window.dispatchEvent(new Event("pagehide"));

        const second = draw("backups");
        snippet()();
        expect(second.sidebar.scrollTop, "Backups' entry was in view, so the list stays").toBe(120);

        window.dispatchEvent(new Event("pagehide"));
        const third = draw("general");
        snippet()();
        const top = third.link("general").getBoundingClientRect().top;
        expect(top, "General's entry above the view is brought into it").toBeGreaterThanOrEqual(0);
        expect(third.link("general").getBoundingClientRect().bottom).toBeLessThanOrEqual(HEIGHT);
    });

    it("brings an entry below the view into it", () => {
        draw("general");
        const page = draw("api");
        snippet()();
        expect(page.link("api").getBoundingClientRect().bottom).toBeLessThanOrEqual(HEIGHT);
    });
});
