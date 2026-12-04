/**
 * Tests for shortcut-help.js, the dialog Show Shortcuts opens, pressed through app/shortcuts
 * with the shipped bindings.
 *
 * The Escape authority is real. HTMX is a stub, and only the list it is asked to load is checked.
 *
 * Mirrors: web/assets/js/app/shortcut-help.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

import {resetEscapeLayersForTests} from "app/escape-layers";
import {closeShortcutHelp, installShortcutHelp} from "app/shortcut-help";
import {installShippedShortcuts} from "./support/keyboard-shortcuts-fixture.js";

describe("shortcuts dialog", () => {
    const ajax = vi.fn(() => Promise.resolve());

    function mountPage() {
        document.body.innerHTML = `
            <button id="opener">Open</button>
            <input id="field">
            <div id="shortcut-help-modal" class="modal-backdrop" hidden aria-hidden="true">
                <div class="modal-content" tabindex="-1">
                    <button data-action="shortcut-help.close">Close</button>
                    <div id="shortcut-help-body"></div>
                </div>
            </div>`;
    }

    /** @param {string} key @param {EventTarget} [target] */
    function press(key, target = document.body) {
        const event = new KeyboardEvent("keydown", {key, bubbles: true, cancelable: true});
        target.dispatchEvent(event);
        return event;
    }

    /** @returns {HTMLElement} */
    const modal = () => /** @type {HTMLElement} */ (document.getElementById("shortcut-help-modal"));

    beforeAll(() => {
        mountPage();
        installShippedShortcuts();
        installShortcutHelp();
    });

    beforeEach(() => {
        /** @type {any} */ (window).htmx = {ajax};
    });

    afterEach(() => {
        closeShortcutHelp();
        resetEscapeLayersForTests();
        delete (/** @type {any} */ (window).htmx);
        vi.clearAllMocks();
    });

    it("opens on ? and loads the list", () => {
        expect(press("?").defaultPrevented).toBe(true);

        expect(modal().hidden).toBe(false);
        expect(modal().getAttribute("aria-hidden")).toBe("false");
        expect(ajax).toHaveBeenCalledWith("GET", "/partials/shortcut-help", {target: "#shortcut-help-body", swap: "innerHTML"});
        expect(document.activeElement).toBe(modal().querySelector(".modal-content"));
    });

    it("leaves ? to a field the caret is in", () => {
        const field = /** @type {HTMLInputElement} */ (document.getElementById("field"));
        field.focus();

        expect(press("?", field).defaultPrevented).toBe(false);
        expect(modal().hidden).toBe(true);
        field.blur();
    });

    it("closes on Escape and gives the focus back", () => {
        const opener = /** @type {HTMLElement} */ (document.getElementById("opener"));
        opener.focus();
        press("?", opener);

        press("Escape", document.activeElement ?? document.body);

        expect(modal().hidden).toBe(true);
        expect(document.getElementById("shortcut-help-body")?.innerHTML).toBe("");
        expect(document.activeElement).toBe(opener);
    });

    it("closes on a click on the backdrop, and not on a click inside", () => {
        press("?");

        modal().querySelector(".modal-content")?.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        expect(modal().hidden).toBe(false);

        modal().dispatchEvent(new MouseEvent("click", {bubbles: true}));
        expect(modal().hidden).toBe(true);
    });

    it("loads the list again each time it opens, so a rebound key shows", () => {
        press("?");
        closeShortcutHelp();
        press("?");

        expect(ajax).toHaveBeenCalledTimes(2);
    });
});
