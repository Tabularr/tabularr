/**
 * Tests for language-field.js: the shared language picker and the name beside a field's code.
 *
 * Mirrors: web/assets/js/app/language-field.js
 * They exercise the popover's window-listener hygiene, which only shows when the picker is
 * re-targeted between fields, its keyboard handling, and the name beside a field's code.
 */
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {installLanguageField, languageDisplayName, languageTagText, syncLanguageName} from "app/language-field";

// Delegated wiring is registered once for the document; installing per test
// would stack duplicate click handlers and break the popover's toggle.
installLanguageField();

function langRow(uid) {
    return `
        <div class="et-track" data-track-id="${uid}" data-track-uid="u${uid}" data-track-type="audio">
            <span class="lang-field">
                <input type="text" class="lang-field-input" data-field="language" value="en">
                <button type="button" class="lang-field-pick"><i></i></button>
            </span>
        </div>`;
}

function mount(options = '<button type="button" class="lang-field-opt" data-value="de">DE (German)</button>') {
    const root = document.createElement("div");
    root.id = "edit-tracks-root";
    root.innerHTML = `
        <div class="et-file" data-supported="1" data-media-file-id="1">
            <div class="et-tracks">${langRow(0)}${langRow(1)}</div>
        </div>`;
    document.body.appendChild(root);
    const template = document.createElement("template");
    template.id = "et-lang-options";
    template.setAttribute("data-lang-options", "");
    template.innerHTML = options;
    document.body.appendChild(template);
    return root;
}

/** The three-option catalog the keyboard/seed tests navigate. */
const LANG_OPTIONS = ["en", "es", "de"]
    .map((value) => `<button type="button" class="lang-field-opt" data-value="${value}">${value.toUpperCase()}</button>`)
    .join("");

/**
 * The popover is a body-level singleton and fills its option list only while the
 * list is still empty, so a previous test's catalog would otherwise survive into
 * this one. Empty it so the next open clones the template just mounted.
 */
function resetCachedOptionList() {
    const list = document.querySelector(".lang-field-menu .lang-field-list");
    if (list) {
        list.innerHTML = "";
    }
}

function pressInPopover(key) {
    const event = new KeyboardEvent("keydown", {key, bubbles: true, cancelable: true});
    document.querySelector(".lang-field-menu .lang-field-filter").dispatchEvent(event);
    return event;
}

function activeOptionValue() {
    return document.querySelector(".lang-field-menu .lang-field-opt.is-highlighted")?.getAttribute("data-value") ?? null;
}

function liveScrollListenerDelta(addSpy, removeSpy) {
    const added = addSpy.mock.calls.filter(([type]) => type === "scroll").length;
    const removed = removeSpy.mock.calls.filter(([type]) => type === "scroll").length;
    return added - removed;
}

let addSpy;
let removeSpy;

beforeEach(() => {
    addSpy = vi.spyOn(window, "addEventListener");
    removeSpy = vi.spyOn(window, "removeEventListener");
});

afterEach(() => {
    // Close any open popover so state does not leak into the next test. Remove
    // only the mounted fixtures. The popover element itself is module-cached
    // and appended to body once, so wiping body would detach it for good.
    document.body.click();
    addSpy.mockRestore();
    removeSpy.mockRestore();
    document.getElementById("edit-tracks-root")?.remove();
    document.getElementById("et-lang-options")?.remove();
});

describe("language popover scroll listener", () => {
    it("keeps exactly one live scroll listener when the picker is re-targeted between rows", () => {
        // Regression: switching the open popover from one row's pick button to
        // another called openLanguagePopover without closing first, stacking a
        // second capture-phase window scroll listener. The first leaked for
        // the rest of the session, one more per switch.
        const root = mount();
        const picks = root.querySelectorAll(".lang-field-pick");

        picks[0].click();
        expect(liveScrollListenerDelta(addSpy, removeSpy)).toBe(1);

        picks[1].click(); // re-target without closing
        expect(liveScrollListenerDelta(addSpy, removeSpy)).toBe(1);

        picks[0].click(); // and back again
        expect(liveScrollListenerDelta(addSpy, removeSpy)).toBe(1);
    });

    it("removes its scroll listener when the popover closes", () => {
        const root = mount();
        root.querySelector(".lang-field-pick").click();
        expect(document.querySelector(".lang-field-menu").hidden).toBe(false);

        document.body.click(); // outside click closes
        expect(document.querySelector(".lang-field-menu").hidden).toBe(true);
        expect(liveScrollListenerDelta(addSpy, removeSpy)).toBe(0);
    });

    it("re-targets the popover to the clicked row's input", () => {
        const root = mount();
        const picks = root.querySelectorAll(".lang-field-pick");
        const inputs = root.querySelectorAll(".lang-field-input");

        picks[0].click();
        picks[1].click();
        document.querySelector(".lang-field-menu .lang-field-opt").click();

        expect(inputs[1].value).toBe("de");
        expect(inputs[0].value).toBe("en");
    });
});

describe("language popover keyboard handling", () => {
    it("closes on Escape without letting the key reach the dialog-dismissing handler", () => {
        // Regression: the picker closed itself on Escape but never stopped the
        // event, so it went on to global-events.js's document listener, which
        // dismissed the whole Edit Tracks dialog. Every unsaved edit in the
        // modal discarded by the key meant to back out of a dropdown.
        const root = mount(LANG_OPTIONS);
        resetCachedOptionList();
        const onDocument = vi.fn();
        document.addEventListener("keydown", onDocument);

        root.querySelector(".lang-field-pick").click();
        expect(document.querySelector(".lang-field-menu").hidden).toBe(false);

        const event = pressInPopover("Escape");

        expect(document.querySelector(".lang-field-menu").hidden).toBe(true);
        expect(onDocument).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(true);
        document.removeEventListener("keydown", onDocument);
    });

    it("leaves Escape alone when no picker is open, so the dialog can still close", () => {
        mount(LANG_OPTIONS);
        resetCachedOptionList();
        const onDocument = vi.fn();
        document.addEventListener("keydown", onDocument);

        document.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}));

        expect(onDocument).toHaveBeenCalledTimes(1);
        document.removeEventListener("keydown", onDocument);
    });

    it("opens with the field's current language highlighted", () => {
        // .lang-field-opt.is-highlighted has always been styled and was never set, so the
        // list gave no clue which language the row already had.
        const root = mount(LANG_OPTIONS);
        resetCachedOptionList();
        root.querySelectorAll(".lang-field-input")[0].value = "es";

        root.querySelectorAll(".lang-field-pick")[0].click();

        expect(activeOptionValue()).toBe("es");
    });

    it("moves the highlight with the arrow keys and wraps at both ends", () => {
        const root = mount(LANG_OPTIONS);
        resetCachedOptionList();
        root.querySelectorAll(".lang-field-input")[0].value = "en";
        root.querySelectorAll(".lang-field-pick")[0].click();

        pressInPopover("ArrowDown");
        expect(activeOptionValue()).toBe("es");
        pressInPopover("ArrowDown");
        expect(activeOptionValue()).toBe("de");
        pressInPopover("ArrowDown"); // wraps
        expect(activeOptionValue()).toBe("en");
        pressInPopover("ArrowUp"); // wraps back
        expect(activeOptionValue()).toBe("de");
    });

    it("applies the highlighted option on Enter, not merely the first one listed", () => {
        const root = mount(LANG_OPTIONS);
        resetCachedOptionList();
        const input = root.querySelectorAll(".lang-field-input")[0];
        input.value = "en";
        root.querySelectorAll(".lang-field-pick")[0].click();

        pressInPopover("ArrowDown");
        pressInPopover("Enter");

        expect(input.value).toBe("es");
    });

    it("re-homes the highlight onto the first survivor when filtering hides it", () => {
        const root = mount(LANG_OPTIONS);
        resetCachedOptionList();
        root.querySelectorAll(".lang-field-input")[0].value = "en";
        root.querySelectorAll(".lang-field-pick")[0].click();
        expect(activeOptionValue()).toBe("en");

        const filter = document.querySelector(".lang-field-menu .lang-field-filter");
        filter.value = "de";
        filter.dispatchEvent(new Event("input", {bubbles: true}));

        expect(activeOptionValue()).toBe("de");
    });
});

describe("the language name beside a row's code", () => {
    function mountNamed(value, names = {en: "English", "zh-Hant": "Chinese (Traditional)"}, regionalNames = undefined) {
        const config = document.createElement("script");
        config.type = "application/json";
        config.id = "et-title-format-config";
        config.setAttribute("data-lang-names", "");
        config.textContent = JSON.stringify({languageNames: names, regionalNames});
        document.body.appendChild(config);
        const root = document.createElement("div");
        root.id = "edit-tracks-root";
        root.innerHTML = `
            <span class="lang-field">
                <input type="text" class="lang-field-input" data-field="language" value="${value}" placeholder="None">
                <span class="lang-field-name"></span>
                <button type="button" class="lang-field-pick"></button>
            </span>`;
        document.body.appendChild(root);
        return root.querySelector(".lang-field");
    }

    afterEach(() => {
        document.getElementById("et-title-format-config")?.remove();
    });

    it("resolves a code through the dialog's name map, ignoring case", () => {
        mountNamed("en");
        expect(languageDisplayName("en")).toBe("English");
        expect(languageDisplayName("ZH-hant")).toBe("Chinese (Traditional)");
    });

    it("names a regional tag from the dialog's regional names, which the title tokens do not read", () => {
        mountNamed("en-US", {en: "English"}, {"en-US": "English (United States)", "es-419": "Spanish (Latin America)"});
        expect(languageDisplayName("en-US")).toBe("English (United States)");
        expect(languageDisplayName("en-us")).toBe("English (United States)");
        expect(languageDisplayName("es-419")).toBe("Spanish (Latin America)");
        expect(languageDisplayName("en")).toBe("English");
    });

    it("writes a tag in the casing tags are written in, whatever casing it came in", () => {
        expect(languageTagText("en-us")).toBe("en-US");
        expect(languageTagText("ZH-HANT")).toBe("zh-Hant");
        expect(languageTagText("es-419")).toBe("es-419");
        expect(languageTagText("ENG")).toBe("eng");
        expect(languageTagText("")).toBe("");
    });

    it("gives no name for no language, und, or a code the map does not know", () => {
        mountNamed("en");
        expect(languageDisplayName("")).toBe("");
        expect(languageDisplayName("und")).toBe("");
        expect(languageDisplayName("zxx")).toBe("");
    });

    it("reads the map again for a new dialog", () => {
        mountNamed("en");
        expect(languageDisplayName("en")).toBe("English");
        document.getElementById("et-title-format-config").remove();
        document.getElementById("edit-tracks-root").remove();
        mountNamed("en", {en: "Inglés"});
        expect(languageDisplayName("en")).toBe("Inglés");
    });

    it("writes the name and the code's length, or the placeholder's while empty", () => {
        const wrap = mountNamed("zh-Hant");
        const input = wrap.querySelector(".lang-field-input");
        syncLanguageName(wrap);
        expect(wrap.querySelector(".lang-field-name").textContent).toBe("Chinese (Traditional)");
        expect(input.style.getPropertyValue("--lang-field-chars")).toBe("7");

        input.value = "";
        syncLanguageName(wrap);
        expect(wrap.querySelector(".lang-field-name").textContent).toBe("");
        expect(input.style.getPropertyValue("--lang-field-chars")).toBe("4");

        input.value = "x";
        syncLanguageName(wrap);
        expect(input.style.getPropertyValue("--lang-field-chars")).toBe("2");
    });

    it("focuses the input when the name is clicked", () => {
        const wrap = mountNamed("en");
        syncLanguageName(wrap);
        wrap.querySelector(".lang-field-name").click();
        expect(document.activeElement).toBe(wrap.querySelector(".lang-field-input"));
    });
});

