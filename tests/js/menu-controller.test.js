/**
 * app/menu-controller keeps one menu or popover open at a time and closes it on an outside
 * click or Escape.
 *
 * Mirrors: web/assets/js/app/menu-controller.js
 *
 * The topbar case is the one that broke: the power menu stayed open under the memory panel,
 * because each toggle stopped its click and each menu listened for outside clicks on the
 * document. It runs against the real system menu and memory widget.
 */

import {afterEach, beforeAll, describe, expect, it, vi} from "vitest";
import {closeAllMenus, hasOpenMenu, openMenu, resetMenusForTests} from "app/menu-controller";
import {resetEscapeLayersForTests} from "app/escape-layers";

/**
 * Presses and clicks an element, as a mouse does.
 *
 * @param {Element} element
 * @param {MouseEventInit} [keys] the keys held, such as `{ctrlKey: true}`
 */
function click(element, keys = {}) {
    element.dispatchEvent(new MouseEvent("pointerdown", {bubbles: true, ...keys}));
    element.dispatchEvent(new MouseEvent("click", {bubbles: true, cancelable: true, detail: 1, ...keys}));
}

/** Presses Escape where focus is, as a real keypress arrives. */
function pressEscape() {
    const target = document.activeElement instanceof HTMLElement ? document.activeElement : document.body;
    target.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}));
}

/**
 * Builds a button and the menu it toggles through the controller.
 *
 * @param {string} id
 * @param {Element} [host] where both go, the body by default
 * @returns {{button: HTMLButtonElement, menu: HTMLElement, toggle: () => void}}
 */
function menuWithButton(id, host = document.body) {
    const button = document.createElement("button");
    button.id = `${id}-button`;
    const menu = document.createElement("div");
    menu.id = id;
    menu.className = "menu";
    menu.hidden = true;
    menu.innerHTML = `<button class="menu-item" id="${id}-item">Item</button>`;
    host.append(button, menu);
    /** @type {import("app/menu-controller").MenuHandle|null} */
    let handle = null;
    const close = () => {
        handle?.release();
        handle = null;
        menu.hidden = true;
    };
    const toggle = () => {
        if (!menu.hidden) {
            close();
            return;
        }
        menu.hidden = false;
        handle = openMenu({element: menu, anchor: button, dismiss: close, returnFocus: button});
    };
    // The toggle stops its click, as the topbar toggles did, so only a capture listener hears it.
    button.addEventListener("click", (event) => {
        event.stopPropagation();
        toggle();
    });
    return {button, menu, toggle};
}

afterEach(() => {
    resetMenusForTests();
    resetEscapeLayersForTests();
    document.body.innerHTML = "";
    delete document.documentElement.dataset.commandKey;
});

describe("one menu at a time", () => {
    it("closes the open menu when another opens, even from a trigger that stops its click", () => {
        const first = menuWithButton("first");
        const second = menuWithButton("second");

        click(first.button);
        expect(first.menu.hidden).toBe(false);
        click(second.button);

        expect(second.menu.hidden).toBe(false);
        expect(first.menu.hidden).toBe(true);
    });

    it("closes the open menu when another opens without a click, as a shortcut does", () => {
        const first = menuWithButton("first");
        const second = menuWithButton("second");

        first.toggle();
        second.toggle();

        expect(first.menu.hidden).toBe(true);
        expect(second.menu.hidden).toBe(false);
    });

    it("leaves the menu a nested one opens from, and closes both on a click outside", () => {
        const outer = menuWithButton("outer");
        click(outer.button);
        const inner = menuWithButton("inner", outer.menu);

        click(inner.button);
        expect(outer.menu.hidden).toBe(false);
        expect(inner.menu.hidden).toBe(false);

        click(inner.menu);
        expect(outer.menu.hidden).toBe(false);
        expect(inner.menu.hidden).toBe(false);

        click(document.body);
        expect(outer.menu.hidden).toBe(true);
        expect(inner.menu.hidden).toBe(true);
    });

    it("counts a nested menu drawn outside its parent as inside the parent", () => {
        const outer = menuWithButton("outer");
        click(outer.button);
        const button = document.createElement("button");
        outer.menu.append(button);
        const flyout = document.createElement("div");
        document.body.append(flyout);
        const handle = openMenu({element: flyout, anchor: button, dismiss: () => handle.release()});

        click(flyout);

        expect(outer.menu.hidden).toBe(false);
        expect(handle.isOpen()).toBe(true);
    });
});

describe("closing", () => {
    it("closes on a click outside, and leaves it on a click inside or on its anchor's own toggle", () => {
        const only = menuWithButton("only");
        const elsewhere = document.createElement("p");
        document.body.append(elsewhere);

        click(only.button);
        click(/** @type {Element} */ (document.getElementById("only-item")));
        expect(only.menu.hidden).toBe(false);

        click(only.button);
        expect(only.menu.hidden).toBe(true);

        click(only.button);
        click(elsewhere);
        expect(only.menu.hidden).toBe(true);
        expect(hasOpenMenu()).toBe(false);
    });

    // On a Mac a Ctrl+click is a right-click: its context menu opens, and then WebKit sends a
    // click with Ctrl held, which closed that menu the moment it opened.
    it("leaves the menu open on a Mac for the click that follows a Ctrl+click, and closes it on a Cmd+click", () => {
        document.documentElement.dataset.commandKey = "Cmd";
        const only = menuWithButton("only");
        const elsewhere = document.createElement("p");
        document.body.append(elsewhere);

        click(only.button);
        click(elsewhere, {ctrlKey: true});
        expect(only.menu.hidden).toBe(false);

        click(elsewhere, {metaKey: true});
        expect(only.menu.hidden).toBe(true);
    });

    it("closes the menu on Windows and Linux for a Ctrl+click outside, which is an ordinary click there", () => {
        const only = menuWithButton("only");
        const elsewhere = document.createElement("p");
        document.body.append(elsewhere);

        click(only.button);
        click(elsewhere, {ctrlKey: true});
        expect(only.menu.hidden).toBe(true);
    });

    it("leaves the menu open under a dialog raised over it", () => {
        const only = menuWithButton("only");
        const dialog = document.createElement("div");
        dialog.className = "modal-backdrop";
        dialog.innerHTML = "<button>Release</button>";
        document.body.append(dialog);

        click(only.button);
        click(/** @type {Element} */ (dialog.querySelector("button")));

        expect(only.menu.hidden).toBe(false);
    });

    it("closes a menu inside a dialog on a click elsewhere in that dialog", () => {
        const dialog = document.createElement("div");
        dialog.className = "modal-backdrop";
        const body = document.createElement("p");
        dialog.append(body);
        document.body.append(dialog);
        const inside = menuWithButton("inside", dialog);

        click(inside.button);
        click(body);

        expect(inside.menu.hidden).toBe(true);
    });

    it("closes the newest menu on Escape and returns focus to its button", () => {
        const outer = menuWithButton("outer");
        click(outer.button);
        const inner = menuWithButton("inner", outer.menu);
        click(inner.button);
        inner.menu.querySelector("button")?.focus();

        pressEscape();
        expect(inner.menu.hidden).toBe(true);
        expect(outer.menu.hidden).toBe(false);
        expect(document.activeElement).toBe(inner.button);

        pressEscape();
        expect(outer.menu.hidden).toBe(true);
    });

    it("uses the outside close when one is given, and Escape's dismiss otherwise", () => {
        const element = document.createElement("div");
        const button = document.createElement("button");
        document.body.append(button, element);
        const dismiss = vi.fn();
        const close = vi.fn();
        openMenu({element, anchor: button, dismiss, close});

        click(document.body);

        expect(close).toHaveBeenCalledOnce();
        expect(dismiss).not.toHaveBeenCalled();
        expect(hasOpenMenu()).toBe(false);
    });

    it("closes every open menu at once", () => {
        const first = menuWithButton("first");
        click(first.button);

        closeAllMenus();

        expect(first.menu.hidden).toBe(true);
    });
});

describe("the topbar's power menu and memory widget", () => {
    beforeAll(() => {
        window.htmx = /** @type {any} */ ({trigger: vi.fn(), ajax: vi.fn()});
        globalThis.fetch = vi.fn(() => new Promise(() => {}));
    });

    /** Renders the two topbar controls as layout.php does and starts their modules. */
    async function topbar() {
        document.body.innerHTML = '<div id="mem-widget" class="mem-widget"><span id="mem-summary">512 MB</span>'
            + '<button type="button" id="mem-toggle"></button><div id="mem-panel" hidden></div></div>'
            + '<div class="system-menu" id="system-menu">'
            + '<button type="button" id="system-menu-toggle" aria-expanded="false">Power</button>'
            + '<div class="menu menu--end" id="system-menu-panel" role="menu" hidden>'
            + '<button type="button" class="menu-item system-menu-item" role="menuitem">Restart App</button>'
            + "</div></div>";
        vi.resetModules();
        const {initSystemMenu} = await import("app/system-menu");
        initSystemMenu();
        await import("app/widgets");
        const {resetMenusForTests: reset} = await import("app/menu-controller");
        return {
            reset,
            power: /** @type {HTMLElement} */ (document.getElementById("system-menu-toggle")),
            powerPanel: /** @type {HTMLElement} */ (document.getElementById("system-menu-panel")),
            memory: /** @type {HTMLElement} */ (document.getElementById("mem-summary")),
            memoryPanel: /** @type {HTMLElement} */ (document.getElementById("mem-panel")),
        };
    }

    it("closes the power menu when the memory panel opens, and the other way round", async () => {
        const {reset, power, powerPanel, memory, memoryPanel} = await topbar();

        click(power);
        expect(powerPanel.hidden).toBe(false);
        click(memory);
        expect(memoryPanel.hidden).toBe(false);
        expect(powerPanel.hidden).toBe(true);

        click(power);
        expect(powerPanel.hidden).toBe(false);
        expect(memoryPanel.hidden).toBe(true);
        reset();
    });

    it("closes the memory panel on Escape, which it never did", async () => {
        const {reset, memory, memoryPanel} = await topbar();

        click(memory);
        pressEscape();

        expect(memoryPanel.hidden).toBe(true);
        reset();
    });
});
