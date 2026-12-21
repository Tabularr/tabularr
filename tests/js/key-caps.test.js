/**
 * Tests for key-caps.js, which reads a chord as key caps or as text, as the server does.
 *
 * KeyboardChordTest holds KEY_LABELS equal to the server's list, and KeyCapsTest pins the
 * markup keyCapsElement builds here.
 *
 * Mirrors: web/assets/js/app/key-caps.js
 */

import {afterEach, describe, expect, it} from "vitest";

import {addsToSelection, ariaCommandKey, chordKeys, chordText, commandKey, keyCapsElement, namedChord, opensTheMenu} from "app/key-caps";

describe("reading a chord", () => {
    it("labels the named keys a person reads differently", () => {
        expect(chordKeys("Ctrl+Shift+PageDown")).toEqual(["Ctrl", "Shift", "Page Down"]);
        expect(chordKeys("Alt+ArrowLeft")).toEqual(["Alt", "Left"]);
        expect(chordKeys("Delete")).toEqual(["Del"]);
        expect(chordKeys("F2")).toEqual(["F2"]);
    });

    it("keeps the plus key whole", () => {
        expect(chordKeys("Ctrl++")).toEqual(["Ctrl", "+"]);
        expect(chordText("Ctrl++")).toBe("Ctrl++");
        expect(chordKeys("+")).toEqual(["+"]);
        expect(chordText("+")).toBe("+");
    });

    it("writes a chord out for a menu", () => {
        expect(chordText("Ctrl+PageUp")).toBe("Ctrl+Page Up");
        expect(chordText("ContextMenu")).toBe("Menu");
    });
});

describe("the key of the computer the browser runs on", () => {
    afterEach(() => {
        delete document.documentElement.dataset.commandKey;
    });

    it("is the one the server wrote on the page, and Ctrl when it wrote none", () => {
        expect(commandKey()).toBe("Ctrl");
        expect(ariaCommandKey()).toBe("Control");
        document.documentElement.dataset.commandKey = "Cmd";
        expect(commandKey()).toBe("Cmd");
        expect(ariaCommandKey()).toBe("Meta");
    });

    it("is named in every chord but one a Mac keeps for itself", () => {
        document.documentElement.dataset.commandKey = "Cmd";
        expect(chordText("Ctrl+Shift+A")).toBe("Cmd+Shift+A");
        expect(chordKeys("Ctrl++")).toEqual(["Cmd", "+"]);
        expect(chordText("Ctrl+Space")).toBe("Ctrl+Space");
        expect(chordText("F2")).toBe("F2");
    });

    it("names a Mac's delete keys as its keyboard does", () => {
        expect(chordText("Ctrl+Backspace")).toBe("Ctrl+Backspace");
        expect(chordText("Delete")).toBe("Del");
        document.documentElement.dataset.commandKey = "Cmd";
        expect(chordKeys("Ctrl+Backspace")).toEqual(["Cmd", "Delete"]);
        expect(chordText("Delete")).toBe("Fn+Delete");
    });

    it("names the key held with Cmd on a Mac, where a command has one, and the first key elsewhere", () => {
        expect(namedChord(["Delete", "Ctrl+Backspace"])).toBe("Delete");
        expect(namedChord(["F5", "Ctrl+R"])).toBe("F5");
        expect(namedChord([])).toBe("");
        document.documentElement.dataset.commandKey = "Cmd";
        expect(namedChord(["Delete", "Ctrl+Backspace"])).toBe("Ctrl+Backspace");
        expect(namedChord(["F5", "Ctrl+R"])).toBe("Ctrl+R");
        expect(namedChord(["Space", "Ctrl+Space"])).toBe("Space");
        expect(namedChord(["F2"])).toBe("F2");
    });
});

describe("drawing key caps", () => {
    it("builds the markup the KeyCaps presenter draws", () => {
        expect(keyCapsElement(["Ctrl", "Page Down"]).outerHTML).toBe(
            '<span class="key-caps"><span class="key-caps-chord"><kbd class="key-caps-key">Ctrl</kbd>'
            + '<span class="key-caps-plus" aria-hidden="true">+</span><kbd class="key-caps-key">Page Down</kbd></span></span>',
        );
    });

    it("shows the none text for no key", () => {
        expect(keyCapsElement([], "Waiting for a Key").outerHTML)
            .toBe('<span class="key-caps"><span class="key-caps-none">Waiting for a Key</span></span>');
    });

    it("writes a key as text, never as markup", () => {
        expect(keyCapsElement(["<"]).querySelector("kbd")?.innerHTML).toBe("&lt;");
    });
});

describe("a click on a row", () => {
    afterEach(() => {
        delete document.documentElement.dataset.commandKey;
    });

    const click = (/** @type {{ctrlKey?: boolean, metaKey?: boolean}} */ keys) => ({ctrlKey: false, metaKey: false, ...keys});

    it("adds the row with Cmd on a Mac, and leaves a Ctrl+click to the menu, as macOS sends it as a right-click", () => {
        document.documentElement.dataset.commandKey = "Cmd";
        expect(addsToSelection(click({metaKey: true}))).toBe(true);
        expect(addsToSelection(click({ctrlKey: true}))).toBe(false);
        expect(addsToSelection(click({ctrlKey: true, metaKey: true}))).toBe(false);
        expect(opensTheMenu(click({ctrlKey: true}))).toBe(true);
        expect(opensTheMenu(click({metaKey: true}))).toBe(false);
        expect(addsToSelection(click({}))).toBe(false);
    });

    it("adds the row with Ctrl or the Windows key elsewhere, and opens no menu", () => {
        expect(addsToSelection(click({ctrlKey: true}))).toBe(true);
        expect(addsToSelection(click({metaKey: true}))).toBe(true);
        expect(addsToSelection(click({}))).toBe(false);
        expect(opensTheMenu(click({ctrlKey: true}))).toBe(false);
    });
});
