/**
 * Tests for help-panel.js, the panel a help button and Open Help open beside a dialog, and
 * help-topics.js, which decides where a script's dialog draws a help button.
 *
 * The Escape authority, the shortcuts and the action dispatcher are real. `fetch` is a stub
 * that answers with the panel's fragment.
 *
 * Mirrors: web/assets/js/app/help-panel.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

import {installActionDelegation} from "app/actions";
import {pushLayer, resetEscapeLayersForTests} from "app/escape-layers";
import {closeHelp, helpButtonInView, installHelpPanel, openHelp, openHelpList} from "app/help-panel";
import {hasHelpTopic, helpButtonHtml, learnMoreHtml, taskHelpTopic} from "app/help-topics";
import {modalHelpHtml} from "app/modal-chrome";
import {setShortcutBindings} from "app/shortcuts";
import {installShippedShortcuts, KEYBOARD_SHORTCUTS} from "./support/keyboard-shortcuts-fixture.js";

/** The fragment `/ui/help/...` answers with, opened at an anchor. */
function fragment(title, anchor = "") {
    return `<div class="modal-header"><button data-action="help.back" hidden></button><h2 id="help-panel-title">${title}</h2>`
        + '<button type="button" class="modal-close" data-action="help.close" aria-label="Close help"></button></div>'
        + `<div class="help-panel-body" data-help-anchor="${anchor}">`
        + '<h2 id="top-heading">Top</h2><h2 id="add-its-folders">Add its folders</h2>'
        + '<a id="to-page" href="/help/guides/your-library/scan-and-update#scan-it">Scan</a>'
        + '<a id="to-heading" href="#top-heading">Top</a>'
        + '<a id="to-app" href="/settings/scanning">Scanning</a>'
        + '<a id="as-page" href="/help/guides/g/p" data-help-page-link>Open Full Page</a>'
        + "</div>";
}

/** An answer as `fetch` gives it, an HTML fragment unless another type is named. */
function answer(body, contentType = "text/html; charset=UTF-8") {
    return {headers: new Headers({"Content-Type": contentType}), text: () => Promise.resolve(body)};
}

/**
 * Gives an element the layout jsdom never computes.
 *
 * @param {Element} element
 * @param {Record<string, number>} sizes
 */
function layout(element, sizes) {
    Object.entries(sizes).forEach(([name, value]) => Object.defineProperty(element, name, {configurable: true, get: () => value}));
}

describe("help panel", () => {
    /** @type {import("vitest").Mock} */
    let fetch;

    function mountPage() {
        document.body.innerHTML = `
            <header><button id="page-help" class="topbar-help-btn" data-action="help.open" data-help-topic="page:Settings.Libraries"></button></header>
            <div id="path-modal" class="modal-backdrop" hidden>
                <div class="modal-content" role="dialog" aria-modal="true">
                    <div class="modal-header"><button id="dialog-help" class="help-button" data-action="help.open" data-help-topic="dialog:library-path"></button></div>
                    <input id="path-input">
                </div>
            </div>
            <div id="plain-modal" class="modal-backdrop" hidden>
                <div class="modal-content" role="dialog" aria-modal="true"><input id="plain-input"></div>
            </div>
            <aside id="help-panel" class="help-panel" role="dialog" aria-modal="false" tabindex="-1" hidden>
                <div data-help-panel-grip></div><div data-help-panel-content></div>
            </aside>`;
    }

    /** @param {string} key @param {EventTarget} [target] */
    function press(key, target = document.body) {
        const event = new KeyboardEvent("keydown", {key, bubbles: true, cancelable: true});
        target.dispatchEvent(event);
        return event;
    }

    const panel = () => /** @type {HTMLElement} */ (document.getElementById("help-panel"));
    const byId = (id) => /** @type {HTMLElement} */ (document.getElementById(id));
    const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

    beforeAll(() => {
        installActionDelegation();
        installShippedShortcuts();
    });

    beforeEach(() => {
        mountPage();
        installHelpPanel(["dialog:library-path", "page:Settings.Libraries"]);
        fetch = vi.fn((url) => Promise.resolve(answer(fragment(String(url), url.includes("library-path") ? "add-its-folders" : ""))));
        vi.stubGlobal("fetch", fetch);
        Element.prototype.scrollIntoView = vi.fn();
    });

    afterEach(() => {
        // A test that follows a link and stays leaves a once listener, which the next would hear.
        window.dispatchEvent(new Event("pagehide"));
        closeHelp();
        resetEscapeLayersForTests();
        vi.unstubAllGlobals();
        window.localStorage.clear();
    });

    it("opens the topic its button names at the anchor the answer gives", async () => {
        byId("path-modal").hidden = false;
        byId("dialog-help").click();

        expect(panel().hidden).toBe(false);
        expect(fetch).toHaveBeenCalledWith("/ui/help/topic/dialog:library-path", expect.objectContaining({credentials: "same-origin"}));
        await settle();
        expect(byId("help-panel-title").textContent).toBe("/ui/help/topic/dialog:library-path");
        expect(Element.prototype.scrollIntoView).toHaveBeenCalledTimes(1);
        expect(vi.mocked(Element.prototype.scrollIntoView).mock.contexts[0]).toBe(byId("help-panel--add-its-folders"));
    });

    it("opens the topmost dialog's topic on F1, even with the caret in its field", () => {
        byId("path-modal").hidden = false;
        byId("path-input").focus();

        expect(press("F1", byId("path-input")).defaultPrevented).toBe(true);
        expect(fetch).toHaveBeenCalledWith("/ui/help/topic/dialog:library-path", expect.anything());
    });

    it("skips a dialog with no topic for the page's topic, and the page's for the list", () => {
        byId("plain-modal").hidden = false;
        expect(helpButtonInView()).toBe(byId("page-help"));

        byId("page-help").remove();
        expect(helpButtonInView()).toBeNull();
        press("F1");
        expect(fetch).toHaveBeenCalledWith("/ui/help", expect.anything());
    });

    it("closes on Escape before the dialog under it, and gives the focus back", async () => {
        byId("path-modal").hidden = false;
        const button = byId("dialog-help");
        button.focus();
        button.click();
        await settle();

        press("Escape");
        expect(panel().hidden).toBe(true);
        expect(byId("path-modal").hidden).toBe(false);
        expect(document.activeElement).toBe(button);
    });

    it("keeps a link to another help page and to a heading in the panel", async () => {
        openHelp("/ui/help/topic/page:Settings.Libraries");
        await settle();

        byId("help-panel--to-heading").click();
        expect(vi.mocked(Element.prototype.scrollIntoView).mock.contexts.at(-1)).toBe(byId("help-panel--top-heading"));

        byId("help-panel--to-page").click();
        expect(fetch).toHaveBeenLastCalledWith("/ui/help/guides/your-library/scan-and-update", expect.anything());
        expect(panel().hidden).toBe(false);
    });

    /**
     * Lets one click through as the browser would follow it, and says whether it left. jsdom
     * cannot leave, so the last listener records and stops it.
     *
     * @param {HTMLElement} link
     * @returns {boolean}
     */
    function follow(link) {
        let left = false;
        const leave = (/** @type {Event} */ event) => {
            left = !event.defaultPrevented;
            event.preventDefault();
        };
        window.addEventListener("click", leave);
        link.dispatchEvent(new MouseEvent("click", {bubbles: true, cancelable: true}));
        window.removeEventListener("click", leave);

        return left;
    }

    it("goes to the full page in the same tab at the heading it opened at, and closes as the page leaves", async () => {
        openHelp("/ui/help/topic/dialog:library-path");
        await settle();
        const calls = fetch.mock.calls.length;

        const fullPage = byId("help-panel--as-page");
        expect(follow(fullPage)).toBe(true);
        expect(fullPage.getAttribute("href")).toBe("/help/guides/g/p#add-its-folders");
        expect(panel().hidden).toBe(false);
        window.dispatchEvent(new Event("pagehide"));
        expect(panel().hidden).toBe(true);
        expect(fetch.mock.calls.length).toBe(calls);
    });

    it("stays open while a page that asks before it leaves is answered, so staying keeps it", async () => {
        openHelp("/ui/help/topic/dialog:library-path");
        await settle();

        expect(follow(byId("help-panel--as-page"))).toBe(true);
        expect(follow(byId("help-panel--to-app"))).toBe(true);
        expect(panel().hidden).toBe(false);
        expect(byId("help-panel--as-page")).not.toBeNull();
    });

    it("opens the full page in a new tab while a dialog is open under it, so the dialog keeps what was typed", async () => {
        byId("path-modal").hidden = false;
        byId("dialog-help").click();
        await settle();

        const fullPage = byId("help-panel--as-page");
        expect(follow(fullPage)).toBe(true);
        expect(fullPage.getAttribute("target")).toBe("_blank");
        expect(fullPage.getAttribute("rel")).toBe("noopener");
        expect(fullPage.getAttribute("href")).toBe("/help/guides/g/p#add-its-folders");
        window.dispatchEvent(new Event("pagehide"));
        expect(panel().hidden).toBe(false);
        expect(byId("path-modal").hidden).toBe(false);
    });

    it("opens a link into the app in a new tab while a dialog is open under it", async () => {
        byId("path-modal").hidden = false;
        byId("dialog-help").click();
        await settle();

        const toApp = byId("help-panel--to-app");
        expect(follow(toApp)).toBe(true);
        expect(toApp.getAttribute("target")).toBe("_blank");
        window.dispatchEvent(new Event("pagehide"));
        expect(panel().hidden).toBe(false);
    });

    it("goes back to the same tab once the dialog under it closed", async () => {
        byId("path-modal").hidden = false;
        byId("dialog-help").click();
        await settle();
        const fullPage = byId("help-panel--as-page");
        follow(fullPage);

        byId("path-modal").hidden = true;
        expect(follow(fullPage)).toBe(true);
        expect(fullPage.hasAttribute("target")).toBe(false);
        window.dispatchEvent(new Event("pagehide"));
        expect(panel().hidden).toBe(true);
    });

    it("names the heading in Open Full Page's own address, so a middle click or a copied link opens there too", async () => {
        openHelp("/ui/help/topic/dialog:library-path");
        await settle();

        expect(byId("help-panel--as-page").getAttribute("href")).toBe("/help/guides/g/p#add-its-folders");
    });

    it("goes to the full page at the heading a link in the panel led to", async () => {
        openHelp("/ui/help/topic/page:Settings.Libraries");
        await settle();
        byId("help-panel--to-page").click();
        await settle();

        const fullPage = byId("help-panel--as-page");
        expect(follow(fullPage)).toBe(true);
        expect(fullPage.getAttribute("href")).toBe("/help/guides/g/p#scan-it");
    });

    it("goes to the full page at its top when the panel opened at the top", async () => {
        openHelp("/ui/help/topic/page:Settings.Libraries");
        await settle();

        const fullPage = byId("help-panel--as-page");
        expect(follow(fullPage)).toBe(true);
        expect(fullPage.getAttribute("href")).toBe("/help/guides/g/p");
    });

    it("closes for a link into the app as the page leaves for it", async () => {
        openHelp("/ui/help/topic/page:Settings.Libraries");
        await settle();

        expect(follow(byId("help-panel--to-app"))).toBe(true);
        window.dispatchEvent(new Event("pagehide"));
        expect(panel().hidden).toBe(true);
    });

    it("closes at once for a link to a heading of the page under it, which never leaves", async () => {
        openHelp("/ui/help/topic/page:Settings.Libraries");
        await settle();
        const here = document.createElement("a");
        here.href = `${window.location.pathname}${window.location.search}#safety`;
        byId("help-panel--to-app").after(here);

        expect(follow(here)).toBe(true);
        expect(panel().hidden).toBe(true);
    });

    it("keeps its headings apart from the same page under it", async () => {
        document.body.insertAdjacentHTML("afterbegin", '<h2 id="top-heading">The page under the panel</h2>');
        openHelp("/ui/help/guides/g/p");
        await settle();

        expect(document.querySelectorAll("#top-heading")).toHaveLength(1);
        expect(panel().querySelector("#help-panel--top-heading")).not.toBeNull();
    });

    it("goes back through the pages it showed, to where each was left, and starts over once closed", async () => {
        const back = () => panel().querySelector("[data-action='help.back']");
        openHelp("/ui/help/guides/g/one");
        await settle();
        expect(back().hidden).toBe(true);

        panel().querySelector(".help-panel-body").scrollTop = 340;
        byId("help-panel--to-page").click();
        await settle();
        expect(back().hidden).toBe(false);

        back().click();
        await settle();
        expect(fetch).toHaveBeenLastCalledWith("/ui/help/guides/g/one", expect.anything());
        expect(panel().querySelector(".help-panel-body").scrollTop).toBe(340);
        expect(back().hidden).toBe(true);

        openHelp("/ui/help/guides/g/two");
        closeHelp();
        openHelp("/ui/help/guides/g/three");
        await settle();
        expect(back().hidden).toBe(true);
    });

    it("searches the list as the reader types, and goes back to the results", async () => {
        vi.useFakeTimers();
        const list = (text) => `<div class="modal-header"><button data-action="help.back" hidden></button></div><div class="help-panel-body"><input data-help-panel-search><div data-help-panel-results>${text}</div></div>`;
        fetch.mockImplementation((url) => Promise.resolve({ok: true, ...answer(list(String(url)))}));
        openHelp("/ui/help");
        await vi.runAllTimersAsync();

        const input = panel().querySelector("[data-help-panel-search]");
        input.value = " nano ";
        input.dispatchEvent(new Event("input", {bubbles: true}));
        expect(fetch).toHaveBeenCalledTimes(1);
        await vi.runAllTimersAsync();
        expect(panel().querySelector("[data-help-panel-results]").textContent).toBe("/ui/help?q=nano");
        expect(panel().querySelector("[data-help-panel-search]")).toBe(input);

        openHelp("/ui/help/guides/g/one");
        await vi.runAllTimersAsync();
        panel().querySelector("[data-action='help.back']").click();
        await vi.runAllTimersAsync();
        expect(fetch).toHaveBeenLastCalledWith("/ui/help?q=nano", expect.anything());
        vi.useRealTimers();
    });

    it("keeps the width the reader gives it, within the window, until a double click", () => {
        const grip = panel().querySelector("[data-help-panel-grip]");
        const width = () => panel().style.getPropertyValue("--help-panel-width");
        layout(document.documentElement, {clientWidth: 1600});
        layout(panel(), {offsetWidth: 720});
        openHelp("/ui/help/guides/g/one");
        expect(width()).toBe("");

        grip.dispatchEvent(new KeyboardEvent("keydown", {key: "ArrowLeft", bubbles: true, cancelable: true}));
        expect(width()).toBe("752px");
        expect(window.localStorage.getItem("tabularr.help-panel-width")).toBe("720");

        window.localStorage.setItem("tabularr.help-panel-width", "5000");
        closeHelp();
        openHelp("/ui/help/guides/g/one");
        expect(width()).toBe("1440px");

        grip.dispatchEvent(new MouseEvent("dblclick", {bubbles: true}));
        expect(width()).toBe("");
        expect(window.localStorage.getItem("tabularr.help-panel-width")).toBeNull();
    });

    it("drops a slow answer once a later page was asked for", async () => {
        /** @type {(value: unknown) => void} */
        let first = () => {};
        fetch.mockImplementationOnce(() => new Promise((resolve) => {
            first = resolve;
        }));
        openHelp("/ui/help/topic/page:Settings.Libraries");
        openHelp("/ui/help/guides/g/later");
        await settle();
        first(answer(fragment("stale")));
        await settle();

        expect(byId("help-panel-title").textContent).toBe("/ui/help/guides/g/later");
    });

    it("shows a refusal that is not a fragment in its own frame, with the close button", async () => {
        fetch.mockImplementationOnce(() => Promise.resolve(answer(JSON.stringify({ok: false, error: "The database is being upgraded."}), "application/json")));
        openHelp("/ui/help");
        await settle();
        await settle();

        expect(panel().textContent).toContain("The database is being upgraded.");
        expect(panel().textContent).not.toContain('"ok"');
        expect(panel().querySelector('[data-action="help.close"]')).not.toBeNull();
    });

    it("follows the key Open Help is rebound to, and leaves F1 to the browser", () => {
        byId("path-modal").hidden = false;
        setShortcutBindings({...KEYBOARD_SHORTCUTS, "help.open": ["F9"]});

        expect(press("F1").defaultPrevented).toBe(false);
        expect(fetch).not.toHaveBeenCalled();
        expect(press("F9").defaultPrevented).toBe(true);
        expect(fetch).toHaveBeenCalledWith("/ui/help/topic/dialog:library-path", expect.anything());

        setShortcutBindings(KEYBOARD_SHORTCUTS);
    });

    it("opens nothing on F1 over a confirm prompt, and keeps the key from the browser", () => {
        byId("path-modal").hidden = false;
        const prompt = document.createElement("div");
        prompt.className = "modal-backdrop confirm-backdrop";
        prompt.setAttribute("aria-modal", "true");
        document.body.appendChild(prompt);

        expect(press("F1").defaultPrevented).toBe(true);
        expect(panel().hidden).toBe(true);
        expect(fetch).not.toHaveBeenCalled();

        prompt.remove();
        press("F1");
        expect(panel().hidden).toBe(false);
    });

    it("opens a confirm's own help on F1, above the confirm, and drops the lift on close", () => {
        byId("path-modal").hidden = false;
        const prompt = document.createElement("div");
        prompt.className = "modal-backdrop confirm-backdrop";
        prompt.style.zIndex = "9950";
        prompt.innerHTML = `<div class="modal-content confirm-dialog"><div class="confirm-dialog__help">`
            + `<button id="confirm-help" class="help-button" data-action="help.open" data-help-topic="dialog:delete-tag"></button></div></div>`;
        document.body.appendChild(prompt);

        expect(helpButtonInView()).toBe(byId("confirm-help"));
        expect(press("F1").defaultPrevented).toBe(true);
        expect(fetch).toHaveBeenCalledWith("/ui/help/topic/dialog:delete-tag", expect.anything());
        expect(panel().classList.contains("help-panel--over-confirm")).toBe(true);

        closeHelp();
        expect(panel().classList.contains("help-panel--over-confirm")).toBe(false);
        prompt.remove();
    });

    it("opens a page's help without the lift when no confirm is open", () => {
        byId("page-help").click();

        expect(panel().hidden).toBe(false);
        expect(panel().classList.contains("help-panel--over-confirm")).toBe(false);
    });

    describe("the topmost open dialog", () => {
        /**
         * Adds a dialog to the page, open unless the attributes close it.
         *
         * @param {string} id
         * @param {{topic?: string, attributes?: string, content?: string, rootAttributes?: string}} [options]
         */
        function mountDialog(id, {topic = "", attributes = 'role="dialog"', content = "", rootAttributes = ""} = {}) {
            const button = topic === "" ? "" : `<button id="${id}-help" class="help-button" data-action="help.open" data-help-topic="${topic}"></button>`;
            const root = document.createElement("div");
            root.innerHTML = `<div id="${id}" class="modal-backdrop" ${rootAttributes}>
                <div class="modal-content" ${attributes}><div class="modal-header">${button}</div>${content}</div></div>`;
            document.body.appendChild(/** @type {Node} */ (root.firstElementChild));
        }

        it("takes the dialog's own button, not a task tile's further down it", () => {
            mountDialog("run-task", {
                topic: "dialog:run-task",
                content: '<div class="task-picker-tile"><button class="help-button" data-help-topic="task:aaaa0001"></button></div>'
                    + '<div class="task-picker-tile"><button id="last-tile" class="help-button" data-help-topic="task:aaaa0002"></button></div>',
            });

            expect(helpButtonInView()).toBe(byId("run-task-help"));
        });

        it("finds a dialog with no role at all, and an alert dialog", () => {
            mountDialog("task-log", {topic: "dialog:task-log", attributes: ""});
            expect(helpButtonInView()).toBe(byId("task-log-help"));

            mountDialog("sync-error", {topic: "dialog:tag-sync-error", attributes: 'role="alertdialog"'});
            expect(helpButtonInView()).toBe(byId("sync-error-help"));
        });

        it("skips a closed dialog that still sits in the page, however it is hidden", () => {
            mountDialog("by-style", {topic: "dialog:a", rootAttributes: 'style="display: none"'});
            mountDialog("by-visibility", {topic: "dialog:b", rootAttributes: 'style="visibility: hidden"'});
            mountDialog("by-class", {topic: "dialog:c"});
            byId("by-class").classList.add("is-closed");
            const style = document.createElement("style");
            style.textContent = ".is-closed { display: none; }";
            document.head.appendChild(style);
            const native = document.createElement("dialog");
            native.innerHTML = '<div class="modal-header"><button class="help-button" data-help-topic="dialog:d"></button></div>';
            document.body.appendChild(native);

            expect(helpButtonInView()).toBe(byId("page-help"));
            style.remove();
        });

        it("finds a native dialog while it is open", () => {
            const native = document.createElement("dialog");
            native.setAttribute("open", "");
            native.innerHTML = '<div class="modal-header"><button id="native-help" class="help-button" data-help-topic="dialog:native"></button></div>';
            document.body.appendChild(native);

            expect(helpButtonInView()).toBe(byId("native-help"));
        });

        it("skips a hidden button in an open dialog for the page's", () => {
            mountDialog("hidden-button", {topic: "dialog:a"});
            byId("hidden-button-help").style.display = "none";

            expect(helpButtonInView()).toBe(byId("page-help"));
        });

        it("skips a page button that is not on screen", () => {
            byId("page-help").style.display = "none";

            expect(helpButtonInView()).toBeNull();
        });

        it("takes the last dialog in the page when two share a layer", () => {
            byId("path-modal").hidden = false;
            mountDialog("opened-later", {topic: "dialog:later"});

            expect(helpButtonInView()).toBe(byId("opened-later-help"));
        });

        it("takes the higher layer whatever the page's order, the way the dialogs paint", () => {
            mountDialog("viewer", {topic: "dialog:viewer", rootAttributes: 'style="z-index: 9200"'});
            mountDialog("under", {topic: "dialog:under", rootAttributes: 'style="z-index: 9000"'});

            expect(helpButtonInView()).toBe(byId("viewer-help"));
        });

        it("reads a layer from the dialog's ancestor, as the monitor's stack anchor sets it", () => {
            const stack = document.createElement("div");
            stack.style.zIndex = "9100";
            document.body.prepend(stack);
            mountDialog("stacked", {topic: "dialog:stacked"});
            stack.appendChild(byId("stacked"));
            mountDialog("monitor", {topic: "dialog:monitor", rootAttributes: 'style="z-index: 9000"'});

            expect(helpButtonInView()).toBe(byId("stacked-help"));
        });

        it("walks down to the dialog under one with no topic, then to the page", () => {
            byId("path-modal").hidden = false;
            mountDialog("no-topic");
            expect(helpButtonInView()).toBe(byId("dialog-help"));

            byId("path-modal").hidden = true;
            expect(helpButtonInView()).toBe(byId("page-help"));
        });

        it("lets a popover that is a dialog with no button fall through to the dialog under it", () => {
            byId("path-modal").hidden = false;
            const popover = document.createElement("div");
            popover.className = "popover";
            popover.setAttribute("role", "dialog");
            document.body.appendChild(popover);

            expect(helpButtonInView()).toBe(byId("dialog-help"));
        });

        it("takes a popover's own button above the dialog that opened it, as the directory picker has", () => {
            byId("path-modal").hidden = false;
            const layer = document.createElement("div");
            layer.innerHTML = '<section role="dialog"><header class="modal-header"><button id="picker-help" class="help-button" data-help-topic="dialog:directory-picker"></button></header></section>';
            document.body.appendChild(layer);

            expect(helpButtonInView()).toBe(byId("picker-help"));
        });

        it("never takes a button inside the panel itself", () => {
            panel().hidden = false;
            panel().innerHTML = '<div class="modal-header"><button class="help-button" data-help-topic="dialog:in-panel"></button></div>';

            expect(helpButtonInView()).toBe(byId("page-help"));
            panel().hidden = true;
            panel().innerHTML = "";
        });

        it("opens a dialog HTMX added after the page loaded, with the caret in its text box", () => {
            mountDialog("loaded", {topic: "task:ee3206ea", content: '<input id="loaded-input"><textarea id="loaded-area"></textarea>'});
            byId("loaded-input").focus();
            expect(press("F1", byId("loaded-input")).defaultPrevented).toBe(true);
            expect(fetch).toHaveBeenLastCalledWith("/ui/help/topic/task:ee3206ea", expect.anything());

            closeHelp();
            byId("loaded-area").focus();
            expect(press("F1", byId("loaded-area")).defaultPrevented).toBe(true);
            expect(fetch).toHaveBeenCalledTimes(2);
        });

        it("moves the dialog the same search finds, past a closed one", () => {
            layout(document.documentElement, {clientWidth: 1400});
            layout(panel(), {offsetWidth: 480});
            mountDialog("shown", {topic: "dialog:shown"});
            mountDialog("gone", {rootAttributes: 'style="display: none"'});
            const shown = /** @type {HTMLElement} */ (byId("shown").querySelector(".modal-content"));
            const gone = /** @type {HTMLElement} */ (byId("gone").querySelector(".modal-content"));
            layout(shown, {offsetWidth: 627, offsetLeft: 386});
            layout(gone, {offsetWidth: 627, offsetLeft: 386});

            openHelp("/ui/help");

            expect(shown.style.marginInlineEnd).not.toBe("");
            expect(gone.style.marginInlineEnd).toBe("");
            delete document.documentElement.clientWidth;
        });
    });

    describe("the dialog beside the panel", () => {
        const dialogOf = (id) => /** @type {HTMLElement} */ (byId(id).querySelector(".modal-content"));

        beforeEach(() => {
            // A 1400 px window, the 480 px panel at rest, and a 627 px dialog its backdrop centers at 386 px.
            layout(document.documentElement, {clientWidth: 1400});
            layout(panel(), {offsetWidth: 480});
            layout(dialogOf("path-modal"), {offsetWidth: 627, offsetLeft: 386});
            layout(dialogOf("plain-modal"), {offsetWidth: 627, offsetLeft: 386});
        });

        afterEach(() => {
            delete document.documentElement.clientWidth;
        });

        it("moves the open dialog beside where the panel rests, and back when it closes", () => {
            byId("path-modal").hidden = false;
            byId("dialog-help").click();

            // The room left of the panel is 1400 - 480 - 16, so the dialog's left edge goes to (904 - 627) / 2.
            expect(dialogOf("path-modal").style.marginInlineEnd).toBe(`${Math.round(2 * (386 - (904 - 627) / 2))}px`);

            closeHelp();
            expect(dialogOf("path-modal").style.marginInlineEnd).toBe("");
        });

        it("publishes its width while open and has the pinned popovers pin again", () => {
            const moves = [];
            const onMove = () => moves.push(document.documentElement.dataset.sidePanelWidth);
            window.addEventListener("modaloffsetchange", onMove);
            try {
                byId("path-modal").hidden = false;
                byId("dialog-help").click();
                expect(document.documentElement.dataset.sidePanelWidth).toBe("480");

                closeHelp();
                expect(document.documentElement.dataset.sidePanelWidth).toBeUndefined();
                expect(moves).toEqual(["480", undefined]);
            } finally {
                window.removeEventListener("modaloffsetchange", onMove);
            }
        });

        it("leaves a dialog the person dragged where it is", () => {
            byId("path-modal").hidden = false;
            dialogOf("path-modal").classList.add("is-modal-moved");
            byId("dialog-help").click();

            expect(dialogOf("path-modal").style.marginInlineEnd).toBe("");
        });

        it("moves a dialog that opens while the panel is open, and Escape still closes the panel first", async () => {
            byId("page-help").click();
            expect(dialogOf("plain-modal").style.marginInlineEnd).toBe("");

            // The dialog's own module pushes its layer as it opens, as every dialog does.
            byId("plain-modal").hidden = false;
            pushLayer({element: byId("plain-modal"), dismiss: () => { byId("plain-modal").hidden = true; }});
            byId("plain-input").focus();
            await settle();

            expect(dialogOf("plain-modal").style.marginInlineEnd).not.toBe("");
            press("Escape");
            expect(panel().hidden).toBe(true);
            expect(byId("plain-modal").hidden).toBe(false);
            expect(document.activeElement).toBe(byId("plain-input"), "The dialog keeps the focus it took.");
            expect(dialogOf("plain-modal").style.marginInlineEnd).toBe("");
        });
    });

    describe("a press outside the panel", () => {
        /** @param {Element} target */
        function pressOn(target) {
            target.dispatchEvent(new Event("pointerdown", {bubbles: true, cancelable: true}));
        }

        afterEach(() => {
            delete panel().dataset.helpPinned;
        });

        it("closes the panel while it is not pinned, which is the default", async () => {
            byId("page-help").click();
            await settle();

            pressOn(document.body);

            expect(panel().hidden).toBe(true);
        });

        it("leaves the panel open while it is pinned", async () => {
            panel().dataset.helpPinned = "1";
            byId("page-help").click();
            await settle();

            pressOn(document.body);

            expect(panel().hidden).toBe(false);
        });

        it("leaves the panel open for a press inside it, and for a help button that changes its page", async () => {
            byId("path-modal").hidden = false;
            byId("page-help").click();
            await settle();

            pressOn(byId("help-panel-title"));
            pressOn(byId("dialog-help"));

            expect(panel().hidden).toBe(false);
        });
    });

    describe("the pin button", () => {
        /** The header with its pin, as `partials/help/panel.php` draws it. */
        const pinned = (title) => fragment(title).replace(
            'aria-label="Close help"></button>',
            'aria-label="Close help"></button><button type="button" id="help-pin" data-action="help.pin" aria-pressed="false"></button>',
        );

        afterEach(() => {
            delete panel().dataset.helpPinned;
        });

        it("shows the saved choice and saves a change as a preference", async () => {
            const saves = [];
            vi.stubGlobal("fetch", vi.fn((url, init) => {
                if (url === "/settings/save") {
                    saves.push(Object.fromEntries(new URLSearchParams(/** @type {FormData} */ (init.body))));
                    return Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true})});
                }
                return Promise.resolve(answer(pinned(String(url))));
            }));
            byId("page-help").click();
            await settle();
            expect(byId("help-pin").getAttribute("aria-pressed")).toBe("false");

            byId("help-pin").click();
            await settle();

            expect(panel().dataset.helpPinned).toBe("1");
            expect(byId("help-pin").getAttribute("aria-pressed")).toBe("true");
            expect(saves).toEqual([expect.objectContaining({key: "ui.help_panel_pinned", value: "1"})]);

            document.body.dispatchEvent(new Event("pointerdown", {bubbles: true}));
            expect(panel().hidden).toBe(false);
        });

        it("takes the choice back when the save fails", async () => {
            vi.stubGlobal("fetch", vi.fn((url) => url === "/settings/save"
                ? Promise.resolve({ok: false, status: 500, json: () => Promise.resolve({ok: false, error: "No"})})
                : Promise.resolve(answer(pinned(String(url))))));
            byId("page-help").click();
            await settle();

            byId("help-pin").click();
            await settle();
            await settle();

            expect(panel().dataset.helpPinned).not.toBe("1");
            expect(byId("help-pin").getAttribute("aria-pressed")).toBe("false");
        });
    });

    it("lowers aria-modal on the dialog while the panel holds the focus, and restores it", async () => {
        byId("path-modal").hidden = false;
        const dialog = /** @type {HTMLElement} */ (byId("path-modal").querySelector('[role="dialog"]'));
        byId("dialog-help").click();

        expect(document.activeElement).toBe(panel());
        expect(dialog.getAttribute("aria-modal")).toBe("false");

        byId("path-input").focus();
        expect(dialog.getAttribute("aria-modal")).toBe("true");

        panel().focus();
        expect(dialog.getAttribute("aria-modal")).toBe("false");

        press("Escape");
        expect(panel().hidden).toBe(true);
        expect(dialog.getAttribute("aria-modal")).toBe("true");
    });
});

describe("help topics", () => {
    it("draws a script's help button only for a claimed dialog", () => {
        installHelpPanel(["dialog:directory-picker"]);

        expect(hasHelpTopic("dialog:directory-picker")).toBe(true);
        expect(modalHelpHtml("task-preset")).toBe("");
        expect(modalHelpHtml("directory-picker")).toBe(helpButtonHtml("dialog:directory-picker"));
        expect(modalHelpHtml("directory-picker")).toContain('class="help-button" data-action="help.open" data-help-topic="dialog:directory-picker" aria-label="Help" data-tooltip="Help"');
    });

    it("draws Learn More for a claimed task, as the server's LearnMore does", () => {
        installHelpPanel(["task:5b39c7e4"]);

        expect(taskHelpTopic("5b39c7e4")).toBe("task:5b39c7e4");
        expect(learnMoreHtml(taskHelpTopic("dca621c0"))).toBe("");
        expect(learnMoreHtml(taskHelpTopic("5b39c7e4"))).toBe('<button type="button" class="btn btn--link" data-action="help.open" data-help-topic="task:5b39c7e4">Learn More</button>');
        expect(learnMoreHtml(taskHelpTopic("5b39c7e4"), "Why do I need <this>?")).toBe('<button type="button" class="btn btn--link" data-action="help.open" data-help-topic="task:5b39c7e4">Why do I need &lt;this&gt;?</button>');
    });
});

describe("help page list", () => {
    it("shows a group's folded pages, removes its More button, and focuses the first it showed", () => {
        document.body.innerHTML = `
            <div class="card" data-help-list>
                <ul>
                    <li><a href="/help/a">A</a></li>
                    <li hidden><a href="/help/b">B</a></li>
                    <li hidden><a href="/help/c">C</a></li>
                </ul>
                <div data-help-list-more><button type="button" data-action="help.more">2 More</button></div>
            </div>`;

        openHelpList(document.querySelector("[data-action='help.more']"));

        expect(document.querySelectorAll("li[hidden]")).toHaveLength(0);
        expect(document.querySelector("[data-help-list-more]")).toBeNull();
        expect(document.activeElement?.getAttribute("href")).toBe("/help/b");
        document.body.innerHTML = "";
    });
});
