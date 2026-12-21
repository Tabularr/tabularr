/**
 * Tests for builder-keys.js, the Save and Save & Close keys of the preset builders.
 *
 * Mirrors: web/assets/js/app/builder-keys.js
 *
 * A key clicks the button of the builder in front, even with the caret in a field, and a
 * button the gate holds holds its key. A surface over the builder takes it out of front. A
 * key that reaches a builder is spent, so the browser's own Save Page never opens over one.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

import {frontBuilder} from "app/builder-keys";
import {pushLayer, resetEscapeLayersForTests} from "app/escape-layers";
import {installShortcuts, setShortcutBindings} from "app/shortcuts";

installShortcuts({"builder.save": ["Ctrl+S"], "builder.save-close": ["Ctrl+Enter"]});

/**
 * Presses a key on `target`, as a person does.
 * @param {KeyboardEventInit} init
 * @param {Element} [target]
 * @returns {KeyboardEvent}
 */
function press(init, target = document.body) {
    const event = new KeyboardEvent("keydown", {bubbles: true, cancelable: true, ...init});
    target.dispatchEvent(event);
    return event;
}

/** A builder modal with its two buttons, each counting its clicks. */
function renderBuilder() {
    document.body.innerHTML = `
        <div id="column-builder-modal" data-builder="column" data-builder-keys>
            <input id="column-builder-name" value="Night shift">
            <button type="button" data-builder-command="save" data-tooltip="Saves the preset and keeps the builder open.">Save</button>
            <button type="button" data-builder-command="save-close" data-tooltip="Saves the preset and closes the builder.">Save &amp; Close</button>
        </div>`;
    const modal = /** @type {HTMLElement} */ (document.getElementById("column-builder-modal"));
    const save = /** @type {HTMLButtonElement} */ (modal.querySelector('[data-builder-command="save"]'));
    const saveClose = /** @type {HTMLButtonElement} */ (modal.querySelector('[data-builder-command="save-close"]'));
    const clicks = {save: vi.fn(), saveClose: vi.fn()};
    save.addEventListener("click", clicks.save);
    saveClose.addEventListener("click", clicks.saveClose);
    pushLayer({element: modal, dismiss: () => {}});

    return {modal, save, saveClose, clicks};
}

beforeEach(() => {
    resetEscapeLayersForTests();
    setShortcutBindings({"builder.save": ["Ctrl+S"], "builder.save-close": ["Ctrl+Enter"]});
});

afterEach(() => {
    resetEscapeLayersForTests();
    document.body.innerHTML = "";
});

describe("builder keys", () => {
    it("clicks Save on Ctrl+S and Save & Close on Ctrl+Enter, from the name field", () => {
        const {clicks} = renderBuilder();
        const name = /** @type {HTMLElement} */ (document.getElementById("column-builder-name"));

        const save = press({key: "s", ctrlKey: true}, name);
        const saveClose = press({key: "Enter", ctrlKey: true}, name);

        expect(clicks.save).toHaveBeenCalledTimes(1);
        expect(clicks.saveClose).toHaveBeenCalledTimes(1);
        expect(save.defaultPrevented).toBe(true);
        expect(saveClose.defaultPrevented).toBe(true);
    });

    it("clicks nothing while the gate holds the button, and still keeps the browser's Save Page shut", () => {
        const {save, clicks} = renderBuilder();
        save.disabled = true;

        const event = press({key: "s", ctrlKey: true});

        expect(clicks.save).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(true);
    });

    it("leaves the key alone when a surface stands over the builder", () => {
        const {clicks} = renderBuilder();
        const confirm = document.createElement("div");
        document.body.append(confirm);
        pushLayer({element: confirm, dismiss: () => {}});

        const event = press({key: "s", ctrlKey: true});

        expect(clicks.save).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    it("keeps the builder in front while a menu inside it is open", () => {
        const {modal, clicks} = renderBuilder();
        const menu = document.createElement("div");
        modal.append(menu);
        pushLayer({element: menu, dismiss: () => {}});

        press({key: "s", ctrlKey: true});

        expect(frontBuilder()).toBe(modal);
        expect(clicks.save).toHaveBeenCalledTimes(1);
    });

    it("finds the builder inside the surface that holds it, as Edit Tracks holds the tracks preset builder", () => {
        document.body.innerHTML = `
            <div id="et-builder-view"><section id="track-preset-builder" data-builder-keys>
                <button type="button" data-builder-command="save-close">Save &amp; Close</button>
            </section></div>`;
        const saveClose = vi.fn();
        document.querySelector('[data-builder-command="save-close"]')?.addEventListener("click", saveClose);
        pushLayer({element: document.getElementById("et-builder-view"), dismiss: () => {}});

        press({key: "Enter", ctrlKey: true});

        expect(saveClose).toHaveBeenCalledTimes(1);
    });

    it("leaves the key to the browser when no builder is shown", () => {
        const {modal, clicks} = renderBuilder();
        modal.hidden = true;

        const event = press({key: "s", ctrlKey: true});

        expect(frontBuilder()).toBeNull();
        expect(clicks.save).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    it("ends each button's tooltip with its key as it stands now", () => {
        const {save, saveClose} = renderBuilder();

        save.dispatchEvent(new MouseEvent("mouseover", {bubbles: true}));
        saveClose.dispatchEvent(new FocusEvent("focusin", {bubbles: true}));

        expect(save.dataset.tooltip).toBe("Saves the preset and keeps the builder open. Ctrl+S");
        expect(saveClose.dataset.tooltip).toBe("Saves the preset and closes the builder. Ctrl+Enter");

        setShortcutBindings({"builder.save": ["Alt+S"], "builder.save-close": []});
        save.dispatchEvent(new MouseEvent("mouseover", {bubbles: true}));
        saveClose.dispatchEvent(new FocusEvent("focusin", {bubbles: true}));

        expect(save.dataset.tooltip).toBe("Saves the preset and keeps the builder open. Alt+S");
        expect(saveClose.dataset.tooltip).toBe("Saves the preset and closes the builder.");
    });

    it("names the key held with Cmd on a Mac, where the command has one", () => {
        const {save} = renderBuilder();
        setShortcutBindings({"builder.save": ["F9", "Ctrl+S"]});
        document.documentElement.dataset.commandKey = "Cmd";

        save.dispatchEvent(new MouseEvent("mouseover", {bubbles: true}));
        delete document.documentElement.dataset.commandKey;

        expect(save.dataset.tooltip).toBe("Saves the preset and keeps the builder open. Cmd+S");
    });
});
