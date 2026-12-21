/**
 * The keyboard shortcut authority: chords, dispatch, and when a handler stands down.
 *
 * Mirrors: web/assets/js/app/shortcuts.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

import {pushLayer, resetEscapeLayersForTests} from "app/escape-layers";
import {
    chordFromEvent,
    installShortcuts,
    registerShortcut,
    registeredShortcutIds,
    resetShortcutsForTests,
    setShortcutBindings,
    shortcutChords,
} from "app/shortcuts";

/** @param {KeyboardEventInit} init */
function key(init) {
    return new KeyboardEvent("keydown", {bubbles: true, cancelable: true, ...init});
}

/**
 * Presses a key on an element, or on the body, and returns the event.
 *
 * @param {KeyboardEventInit} init
 * @param {EventTarget} [target]
 */
function press(init, target = document.body) {
    const event = key(init);
    target.dispatchEvent(event);
    return event;
}

beforeEach(() => {
    resetShortcutsForTests();
    resetEscapeLayersForTests();
    installShortcuts({"demo.run": ["Ctrl+K"], "demo.other": ["Ctrl+K"], "demo.slash": ["/"], "demo.move": ["ArrowDown"]});
    document.body.innerHTML = "";
});

afterEach(() => {
    resetEscapeLayersForTests();
    vi.restoreAllMocks();
    delete document.documentElement.dataset.commandKey;
});

describe("chordFromEvent", () => {
    it("spells modifiers in a fixed order with an upper-case letter", () => {
        expect(chordFromEvent(key({key: "a", ctrlKey: true}))).toBe("Ctrl+A");
        expect(chordFromEvent(key({key: "A", ctrlKey: true, altKey: true, shiftKey: true}))).toBe("Ctrl+Alt+Shift+A");
    });

    it("reads Cmd as Ctrl on a Mac", () => {
        document.documentElement.dataset.commandKey = "Cmd";

        expect(chordFromEvent(key({key: "c", metaKey: true}))).toBe("Ctrl+C");
    });

    it("reads the physical key where Option types another character on a Mac", () => {
        const press = {altKey: true};
        document.documentElement.dataset.commandKey = "Cmd";

        expect(chordFromEvent(key({key: "\u00ac", code: "KeyL", ...press}))).toBe("Alt+L");
        expect(chordFromEvent(key({key: "Dead", code: "KeyU", ...press}))).toBe("Alt+U");
        expect(chordFromEvent(key({key: "\u00a1", code: "Digit1", ...press}))).toBe("Alt+1");
        expect(chordFromEvent(key({key: "\u00d2", code: "KeyL", shiftKey: true, ...press}))).toBe("Alt+Shift+L");
        expect(chordFromEvent(key({key: "ArrowLeft", code: "ArrowLeft", ...press}))).toBe("Alt+ArrowLeft");
        expect(chordFromEvent(key({key: "\u00a0", code: "Space", ...press}))).toBe("Alt+Space");
    });

    it("spells no chord for the Windows or Super key with another key elsewhere", () => {
        document.documentElement.dataset.commandKey = "Ctrl";

        expect(chordFromEvent(key({key: "c", metaKey: true}))).toBe("");
        expect(chordFromEvent(key({key: "c", ctrlKey: true, metaKey: true}))).toBe("");
    });

    it("reads a letter on a non-Latin layout from its physical key when Ctrl or Alt is held", () => {
        expect(chordFromEvent(key({key: "с", code: "KeyC", ctrlKey: true}))).toBe("Ctrl+C");
        expect(chordFromEvent(key({key: "ψ", code: "KeyC", altKey: true}))).toBe("Alt+C");
        expect(chordFromEvent(key({key: "С", code: "KeyC", ctrlKey: true, shiftKey: true}))).toBe("Ctrl+Shift+C");
    });

    it("keeps a Latin layout's own letter, so Ctrl+A on a French keyboard is the A key", () => {
        expect(chordFromEvent(key({key: "a", code: "KeyQ", ctrlKey: true}))).toBe("Ctrl+A");
    });

    it("keeps a non-Latin letter typed with no Ctrl or Alt", () => {
        expect(chordFromEvent(key({key: "с", code: "KeyC"}))).toBe("С");
    });

    it("drops Shift from a punctuation key, which Shift is how it is typed", () => {
        expect(chordFromEvent(key({key: "?", shiftKey: true}))).toBe("?");
        expect(chordFromEvent(key({key: "/"}))).toBe("/");
    });

    it("keeps Shift on a named key", () => {
        expect(chordFromEvent(key({key: "ArrowDown", shiftKey: true}))).toBe("Shift+ArrowDown");
    });

    it("names the space bar", () => {
        expect(chordFromEvent(key({key: " ", ctrlKey: true}))).toBe("Ctrl+Space");
    });

    it("is empty for a modifier pressed alone", () => {
        expect(chordFromEvent(key({key: "Control", ctrlKey: true}))).toBe("");
        expect(chordFromEvent(key({key: "Shift", shiftKey: true}))).toBe("");
    });

    it("reads AltGr as neither Ctrl nor Alt, because it types a character", () => {
        const event = key({key: "@", ctrlKey: true, altKey: true});
        Object.defineProperty(event, "getModifierState", {value: (name) => name === "AltGraph"});
        expect(chordFromEvent(event)).toBe("@");
    });
});

describe("dispatch", () => {
    it("runs the bound command and prevents the browser's action when it acts", () => {
        const run = vi.fn(() => true);
        registerShortcut("demo.run", "test", {run});

        const event = press({key: "k", ctrlKey: true});

        expect(run).toHaveBeenCalledTimes(1);
        expect(event.defaultPrevented).toBe(true);
    });

    it("leaves the key to the browser when the handler declines", () => {
        registerShortcut("demo.run", "test", {run: () => false});

        expect(press({key: "k", ctrlKey: true}).defaultPrevented).toBe(false);
    });

    it("tries the next command bound to the chord when the first declines", () => {
        const other = vi.fn(() => true);
        registerShortcut("demo.run", "test", {run: () => false});
        registerShortcut("demo.other", "test", {run: other});

        press({key: "k", ctrlKey: true});

        expect(other).toHaveBeenCalledTimes(1);
    });

    it("runs the newest handler first, so a page's handler wins over an app-wide one", () => {
        const order = [];
        registerShortcut("demo.slash", "app", {run: () => order.push("app") > 0});
        registerShortcut("demo.slash", "page", {run: () => order.push("page") > 0});

        press({key: "/"});

        expect(order).toEqual(["page"]);
    });

    it("replaces a registration under the same owner rather than adding a second", () => {
        const first = vi.fn(() => true);
        const second = vi.fn(() => true);
        registerShortcut("demo.run", "test", {run: first});
        registerShortcut("demo.run", "test", {run: second});

        press({key: "k", ctrlKey: true});

        expect(first).not.toHaveBeenCalled();
        expect(second).toHaveBeenCalledTimes(1);
        expect(registeredShortcutIds()).toEqual(["demo.run"]);
    });

    it("follows new bindings once they are set", () => {
        const run = vi.fn(() => true);
        registerShortcut("demo.run", "test", {run});
        setShortcutBindings({"demo.run": ["F9"]});

        press({key: "k", ctrlKey: true});
        press({key: "F9"});

        expect(run).toHaveBeenCalledTimes(1);
    });

    it("leaves a key a control already handled", () => {
        const run = vi.fn(() => true);
        registerShortcut("demo.run", "test", {run});
        document.body.innerHTML = '<button id="control"></button>';
        const control = document.getElementById("control");
        control.addEventListener("keydown", (event) => event.preventDefault());

        press({key: "k", ctrlKey: true}, control);

        expect(run).not.toHaveBeenCalled();
    });

    it("hears a key after a document listener has had it", () => {
        const order = [];
        registerShortcut("demo.run", "test", {run: () => order.push("shortcut") > 0});
        const late = () => order.push("document");
        document.addEventListener("keydown", late);

        press({key: "k", ctrlKey: true});
        document.removeEventListener("keydown", late);

        expect(order).toEqual(["document", "shortcut"]);
    });
});

describe("shortcutChords", () => {
    it("answers the chords bound to a command, in their order", () => {
        setShortcutBindings({"demo.run": ["Ctrl+K", "F4"], "demo.none": []});

        expect(shortcutChords("demo.run")).toEqual(["Ctrl+K", "F4"]);
        expect(shortcutChords("demo.none")).toEqual([]);
        expect(shortcutChords("demo.unknown")).toEqual([]);
    });

    it("hands out a copy, so a caller cannot change the bindings", () => {
        shortcutChords("demo.run").push("F9");

        expect(shortcutChords("demo.run")).toEqual(["Ctrl+K"]);
    });

    it("answers nothing after a reset, so one test's bindings never reach the next", () => {
        resetShortcutsForTests();

        expect(shortcutChords("demo.run")).toEqual([]);
    });
});

describe("standing down", () => {
    it("stands down while the caret is in a field", () => {
        const run = vi.fn(() => true);
        registerShortcut("demo.slash", "test", {run});
        document.body.innerHTML = '<input id="field">';
        const field = document.getElementById("field");
        field.focus();

        expect(press({key: "/"}, field).defaultPrevented).toBe(false);
        expect(run).not.toHaveBeenCalled();
    });

    it("runs in a field when the handler says whileEditing", () => {
        const run = vi.fn(() => true);
        registerShortcut("demo.run", "test", {run, whileEditing: true});
        document.body.innerHTML = '<textarea id="field"></textarea>';
        const field = document.getElementById("field");
        field.focus();

        press({key: "k", ctrlKey: true}, field);

        expect(run).toHaveBeenCalledTimes(1);
    });

    it("stands down while a dialog is open", () => {
        const run = vi.fn(() => true);
        registerShortcut("demo.run", "test", {run});
        document.body.innerHTML = '<div id="dialog"></div>';
        pushLayer({element: document.getElementById("dialog"), dismiss: () => {}});

        press({key: "k", ctrlKey: true});

        expect(run).not.toHaveBeenCalled();
    });

    it("runs over a dialog when the handler says overSurfaces", () => {
        const run = vi.fn(() => true);
        registerShortcut("demo.run", "test", {run, overSurfaces: true});
        document.body.innerHTML = '<div id="dialog"></div>';
        pushLayer({element: document.getElementById("dialog"), dismiss: () => {}});

        press({key: "k", ctrlKey: true});

        expect(run).toHaveBeenCalledTimes(1);
    });

    it("runs over a background layer such as the detail panel", () => {
        const run = vi.fn(() => true);
        registerShortcut("demo.run", "test", {run});
        document.body.innerHTML = '<aside id="panel"></aside>';
        pushLayer({element: document.getElementById("panel"), dismiss: () => {}, background: true});

        press({key: "k", ctrlKey: true});

        expect(run).toHaveBeenCalledTimes(1);
    });

    it("runs once for a held key unless the handler says repeat", () => {
        const once = vi.fn(() => true);
        const held = vi.fn(() => true);
        registerShortcut("demo.run", "test", {run: once});
        registerShortcut("demo.move", "test", {run: held, repeat: true});

        press({key: "k", ctrlKey: true, repeat: true});
        press({key: "ArrowDown", repeat: true});

        expect(once).not.toHaveBeenCalled();
        expect(held).toHaveBeenCalledTimes(1);
    });

    it("keeps the repeats of a held key from the browser once its first press ran a command", () => {
        const run = vi.fn(() => true);
        registerShortcut("demo.run", "test", {run});

        press({key: "k", ctrlKey: true});
        const repeat = press({key: "k", ctrlKey: true, repeat: true});

        expect(run).toHaveBeenCalledTimes(1);
        expect(repeat.defaultPrevented).toBe(true);
    });

    it("leaves the repeats to the browser when the first press was left to it", () => {
        registerShortcut("demo.run", "test", {run: () => false});

        press({key: "k", ctrlKey: true});

        expect(press({key: "k", ctrlKey: true, repeat: true}).defaultPrevented).toBe(false);
    });

    it("leaves a key that is still composing text", () => {
        const run = vi.fn(() => true);
        registerShortcut("demo.slash", "test", {run});

        press({key: "/", isComposing: true});

        expect(run).not.toHaveBeenCalled();
    });
});
