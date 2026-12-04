import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {initSettingsNavigation} from "app/settings-navigation";

describe("Settings navigation groups", () => {
    function render({active = "tasks"} = {}) {
        document.body.innerHTML = ["media-and-library", "tasks", "system", "status"]
            .map((key) => `
                <details data-settings-nav-group="${key}"${key === active || key === "status" ? " open" : ""}${key === "status" ? " data-open-by-default" : ""}${key === active ? " data-active-group" : ""}>
                    <summary>${key}</summary>
                    <a class="nav-link${key === active ? " is-active" : ""}">${key}</a>
                </details>`)
            .join("");
    }

    /** @param {string} key */
    function group(key) {
        return /** @type {HTMLDetailsElement} */ (
            document.querySelector(`[data-settings-nav-group="${key}"]`)
        );
    }

    beforeEach(() => {
        localStorage.clear();
        render();
    });

    afterEach(() => {
        document.body.innerHTML = "";
        localStorage.clear();
    });

    it("restores several remembered groups without closing the active one", () => {
        localStorage.setItem("settings-navigation-open-groups-v3", JSON.stringify(["media-and-library", "system"]));

        initSettingsNavigation();

        expect(group("media-and-library").open).toBe(true);
        expect(group("tasks").open).toBe(true);
        expect(group("system").open).toBe(true);
        expect(group("status").open).toBe(false);
    });

    it("ignores stale storage that omits the active group", () => {
        localStorage.setItem("settings-navigation-open-groups-v3", JSON.stringify(["status"]));

        initSettingsNavigation();

        expect(group("tasks").open).toBe(true);
        expect(group("status").open).toBe(true);
    });

    it("remembers disclosure changes for non-active groups", () => {
        initSettingsNavigation();
        const system = group("system");

        system.open = true;
        system.dispatchEvent(new Event("toggle"));

        expect(JSON.parse(localStorage.getItem("settings-navigation-open-groups-v3"))).toEqual(["status", "system"]);
    });

    it("does not let the current page disappear inside a closed group", () => {
        initSettingsNavigation();
        const active = group("tasks");

        active.open = false;
        active.dispatchEvent(new Event("toggle"));

        expect(active.open).toBe(true);
    });

    it("does not bind duplicate listeners when initialized again", () => {
        initSettingsNavigation();
        initSettingsNavigation();
        const system = group("system");

        system.open = true;
        system.dispatchEvent(new Event("toggle"));

        expect(JSON.parse(localStorage.getItem("settings-navigation-open-groups-v3"))).toEqual(["status", "system"]);
    });

    describe("below 960px, where the menu shows only icons", () => {
        /** @type {(() => void)[]} */
        let listeners = [];
        const query = {matches: true, addEventListener: (/** @type {string} */ _type, /** @type {() => void} */ listener) => listeners.push(listener)};
        const original = window.matchMedia;

        beforeEach(() => {
            listeners = [];
            query.matches = true;
            window.matchMedia = /** @type {any} */ (() => query);
        });

        afterEach(() => {
            window.matchMedia = original;
        });

        it("opens every group and stores nothing", () => {
            initSettingsNavigation();
            for (const key of ["media-and-library", "tasks", "system", "status"]) {
                expect(group(key).open).toBe(true);
                group(key).dispatchEvent(new Event("toggle"));
            }

            expect(localStorage.getItem("settings-navigation-open-groups-v3")).toBeNull();
        });

        it("keeps a group open that something closes", () => {
            initSettingsNavigation();
            group("system").open = false;
            group("system").dispatchEvent(new Event("toggle"));

            expect(group("system").open).toBe(true);
        });

        it("goes back to the stored groups when the window widens", () => {
            localStorage.setItem("settings-navigation-open-groups-v3", JSON.stringify(["system"]));
            initSettingsNavigation();
            query.matches = false;
            listeners.forEach((listener) => listener());

            expect(group("system").open).toBe(true);
            expect(group("tasks").open).toBe(true);
            expect(group("media-and-library").open).toBe(false);
            expect(group("status").open).toBe(false);
        });

        it("goes back to the default group when nothing is stored", () => {
            initSettingsNavigation();
            query.matches = false;
            listeners.forEach((listener) => listener());

            expect(group("status").open).toBe(true);
            expect(group("system").open).toBe(false);
        });
    });

    it("keeps native disclosures usable when storage is unavailable", () => {
        const original = Storage.prototype.getItem;
        Storage.prototype.getItem = () => {
            throw new Error("blocked");
        };

        expect(() => initSettingsNavigation()).not.toThrow();
        expect(group("tasks").open).toBe(true);
        expect(group("status").open).toBe(true);

        Storage.prototype.getItem = original;
    });
});

/**
 * The topbar gear's memory of where in Settings you were.
 *
 * The server keeps redirecting /settings to /settings/general; this only re-points the
 * button already in the page, so the two never disagree about anything.
 */
describe("Settings gear last-visited page", () => {
    const KEY = "settings-last-page-v2";

    /**
     * A topbar gear plus a settings sidebar. `sidebar: false` renders the gear alone.
     * The Media Table and the task dashboard are full-bleed and have no sidebar at
     * all, which is exactly where the stored value has to be usable.
     *
     * @param {{sidebar?: boolean}} options
     */
    function render({sidebar = true} = {}) {
        const links = ["/settings/general", "/settings/logs", "/settings/trash", "/settings/desktop"]
            .map((href) => `<a href="${href}" class="nav-link">${href}</a>`)
            .join("");
        document.body.innerHTML = `<a href="/settings" class="topbar-settings-btn">Settings</a>`
            + (sidebar ? `<nav class="settings-nav">${links}</nav>` : "");
    }

    /** @param {string} path */
    function at(path) {
        history.replaceState({}, "", path);
    }

    function gearHref() {
        return document.querySelector(".topbar-settings-btn").getAttribute("href");
    }

    beforeEach(() => {
        localStorage.clear();
        at("/");
    });

    afterEach(() => {
        document.body.innerHTML = "";
        localStorage.clear();
        at("/");
    });

    it("stores the current page when it is one of the sidebar's destinations", () => {
        render();
        at("/settings/logs");

        initSettingsNavigation();

        expect(localStorage.getItem(KEY)).toBe("/settings/logs");
    });

    it("stores nothing for a path the sidebar does not lead to", () => {
        render();
        at("/settings/nowhere");

        initSettingsNavigation();

        expect(localStorage.getItem(KEY)).toBeNull();
    });

    it("re-points the gear on a page that has no sidebar of its own", () => {
        localStorage.setItem(KEY, "/settings/logs");
        render({sidebar: false});
        at("/media");

        initSettingsNavigation();

        expect(gearHref()).toBe("/settings/logs");
    });

    it("points the gear at the settings page being viewed, replacing an older one", () => {
        // Remember-then-apply: on a settings page the memory is this page, so the gear
        // is a no-op rather than a way back to where you were two clicks ago.
        localStorage.setItem(KEY, "/settings/trash");
        render();
        at("/settings/general");

        initSettingsNavigation();

        expect(gearHref()).toBe("/settings/general");
        expect(localStorage.getItem(KEY)).toBe("/settings/general");
    });

    it("forgets a stored page the sidebar no longer leads to", () => {
        // The 404 page renders the sidebar without being a settings page, so the
        // sidebar can be consulted about a stored value that nothing overwrote.
        localStorage.setItem(KEY, "/settings/retired");
        render();
        at("/gone");

        initSettingsNavigation();

        expect(gearHref()).toBe("/settings");
        expect(localStorage.getItem(KEY)).toBeNull();
    });

    /** A browser tab shows the Desktop entry too, so the gear can lead back to it. */
    it("sends the gear to the Desktop page in a browser tab", () => {
        localStorage.setItem(KEY, "/settings/desktop");
        render();
        at("/gone");

        initSettingsNavigation();

        expect(gearHref()).toBe("/settings/desktop");
    });

    it("leaves the gear alone when nothing has been stored", () => {
        render({sidebar: false});
        at("/media");

        initSettingsNavigation();

        expect(gearHref()).toBe("/settings");
    });

    it("leaves the gear alone when storage refuses to answer", () => {
        const original = Storage.prototype.getItem;
        Storage.prototype.getItem = () => {
            throw new Error("blocked");
        };
        render();
        at("/settings/logs");

        expect(() => initSettingsNavigation()).not.toThrow();
        expect(gearHref()).toBe("/settings");

        Storage.prototype.getItem = original;
    });
});
