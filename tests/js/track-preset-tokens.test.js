/**
 * Mirrors: web/assets/js/app/track-preset-tokens.js
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";
import {catalogFor, initTrackPresetTokens, installTrackPresetTokens, NO_LANGUAGE, ORIGINAL} from "app/track-preset-tokens";

const DATA = {
    entries: [
        {value: "en", label: "English", aliases: ["eng"]},
        {value: "ja", label: "Japanese", aliases: ["jpn"]},
        {value: "ko", label: "Korean", aliases: ["kor"]},
        {value: "sw", label: "Swahili", aliases: ["swa"]},
        {value: "tl", label: "Tagalog", aliases: ["tgl"]},
    ],
    languages: {audio: ["en", "ja", "ko"], text: ["en"]},
    formats: {audio: [{value: "AAC", label: "AAC"}, {value: "MLP FBA", label: "TrueHD"}], text: [{value: "UTF-8", label: "SRT"}, {value: "PGS", label: "PGS"}]},
};

/**
 * Mounts one list host inside the builder's form, as _tokens.php draws it.
 * @param {Record<string, *>} options
 */
function mountList(options = {}) {
    const listOptions = {type: "language", kind: "audio", name: "audio[keep][languages]", values: [], label: "Add a language to languages to keep", placeholder: "Add a language…", allowOriginal: true, ranked: false, maxValues: 100, labels: {}, ...options};
    document.body.innerHTML = `
        <section id="track-preset-builder" data-tpb-suggestions='${JSON.stringify(DATA)}'>
            <form id="track-preset-form">
                <div class="token-field tpb-tokens" id="tpb-list" role="group" aria-label="Languages to keep" data-tpb-tokens='${JSON.stringify(listOptions)}'></div>
            </form>
        </section>`;
    initTrackPresetTokens();
    const host = /** @type {HTMLElement} */ (document.getElementById("tpb-list"));
    return {
        host,
        form: /** @type {HTMLFormElement} */ (document.getElementById("track-preset-form")),
        text: /** @type {HTMLInputElement} */ (host.querySelector(".token-field-text")),
        hidden: /** @type {HTMLInputElement} */ (host.querySelector("input[type='hidden']")),
        menu: /** @type {HTMLElement} */ (host.querySelector(".token-field-menu")),
    };
}

/** @param {HTMLInputElement} text @param {string} value */
function type(text, value) {
    text.value = value;
    text.dispatchEvent(new Event("input", {bubbles: true}));
}

/** @param {HTMLElement} target @param {string} name @param {KeyboardEventInit} [init] */
function press(target, name, init = {}) {
    const event = new KeyboardEvent("keydown", {key: name, bubbles: true, cancelable: true, ...init});
    target.dispatchEvent(event);
    return event;
}

const rows = (menu) => [...menu.querySelectorAll("[role='option']")].map((row) => /** @type {HTMLElement} */ (row).dataset.value);

const chips = (host) => [...host.querySelectorAll(".token-field-token")].map((chip) => chip.textContent.replace("×", ""));

beforeAll(() => {
    installTrackPresetTokens();
});

beforeEach(() => {
    window.localStorage.clear();
    vi.stubGlobal("fetch", vi.fn());
});

afterEach(() => {
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
});

describe("catalogFor", () => {
    it("offers a language list the base languages, with the library's languages of the type", () => {
        const catalog = catalogFor(DATA, {type: "language", kind: "text"});
        expect(catalog.entries.map((entry) => entry.value)).toEqual(["en", "ja", "ko", "sw", "tl"]);
        expect(catalog.entries[0].aliases).toEqual(["eng"]);
        expect(catalog.library).toEqual(["en"]);
    });

    it("offers a format list the library's formats and the list's own formats as one list", () => {
        const catalog = catalogFor(DATA, {type: "format", kind: "audio", labels: {"mlp fba": "TrueHD", DTS: "DTS"}});
        expect(catalog).toEqual({
            entries: [
                {value: "AAC", label: "AAC", aliases: []},
                {value: "MLP FBA", label: "TrueHD", aliases: []},
                {value: "DTS", label: "DTS", aliases: []},
            ],
            library: null,
        });
    });
});

describe("a language list", () => {
    it("shows its languages by name with their code, and Original Language by name", () => {
        const {host, hidden} = mountList({values: ["ja", ORIGINAL, "xx"]});
        expect(chips(host)).toEqual(["Japaneseja", "Original Language", "xx"]);
        expect(hidden.name).toBe("audio[keep][languages]");
        expect(hidden.value).toBe("ja,original,xx");
    });

    it("offers Original Language, then the library's languages, with the rest behind the checkbox", () => {
        const {text, menu} = mountList({values: ["ja"]});
        text.focus();
        expect(rows(menu)).toEqual([ORIGINAL, "en", "ko"]);
        expect(/** @type {HTMLInputElement} */ (menu.querySelector(".token-field-show-outside")).checked).toBe(false);

        const checkbox = /** @type {HTMLInputElement} */ (menu.querySelector(".token-field-show-outside"));
        checkbox.checked = true;
        checkbox.dispatchEvent(new Event("change", {bubbles: true}));
        expect(rows(menu)).toEqual([ORIGINAL, "en", "ko", "sw", "tl"]);
    });

    it("offers Undetermined after Original Language in an Order list, and names its token", () => {
        const {host, text, menu} = mountList({name: "audio[order][rules][0][values]", allowNoLanguage: true, ranked: true, values: [NO_LANGUAGE]});
        expect(chips(host)).toEqual(["1Undetermined"]);
        text.focus();
        expect(rows(menu)).toEqual([ORIGINAL, "en", "ja", "ko"]);
        type(text, "und");
        expect(rows(menu)).toEqual([]);
    });

    it("offers Undetermined only where the list allows it", () => {
        const {text, menu} = mountList({allowNoLanguage: true});
        text.focus();
        expect(rows(menu)).toEqual([ORIGINAL, NO_LANGUAGE, "en", "ja", "ko"]);
    });

    it("leaves out Original Language where the list does not offer it", () => {
        const {text, menu} = mountList({kind: "text", allowOriginal: false});
        text.focus();
        expect(rows(menu)).toEqual(["en"]);
    });

    it("adds a language by its alias and posts the form through the hidden input", () => {
        const {text, hidden, form} = mountList();
        const changed = vi.fn();
        form.addEventListener("change", changed);
        text.focus();
        type(text, "kor");
        press(text, "Enter");
        expect(hidden.value).toBe("ko");
        expect(changed).toHaveBeenCalledTimes(1);
        expect(changed.mock.calls[0][0].target).toBe(hidden);
    });

    it("keeps a language typed outside the menu as typed", () => {
        const {text, hidden} = mountList();
        text.focus();
        type(text, "tlh");
        press(text, "Enter");
        expect(hidden.value).toBe("tlh");
    });

    it("keeps the change events of its text input and its checkbox from the form", () => {
        const {text, menu, form} = mountList();
        const changed = vi.fn();
        form.addEventListener("change", changed);
        text.dispatchEvent(new Event("change", {bubbles: true}));
        text.focus();
        const checkbox = /** @type {HTMLInputElement} */ (menu.querySelector(".token-field-show-outside"));
        checkbox.checked = true;
        checkbox.dispatchEvent(new Event("change", {bubbles: true}));
        expect(changed).not.toHaveBeenCalled();
        expect(rows(menu)).toContain("sw");
    });

    it("keeps Escape to itself while its menu is open", () => {
        const {text, menu} = mountList();
        const outside = vi.fn();
        document.addEventListener("keydown", outside);
        text.focus();
        press(text, "Escape");
        expect(menu.hidden).toBe(true);
        expect(outside).not.toHaveBeenCalled();
        press(text, "Escape");
        expect(outside).toHaveBeenCalledTimes(1);
        document.removeEventListener("keydown", outside);
    });
});

describe("a ranked list", () => {
    it("shows each token's rank and moves a token with Alt and an arrow key", () => {
        const {host, hidden} = mountList({name: "audio[order][rules][0][values]", values: ["en", ORIGINAL, "ja"], ranked: true});
        const tokens = () => [...host.querySelectorAll(".token-field-token")];
        expect(tokens().map((chip) => chip.querySelector(".tpb-token-rank")?.textContent)).toEqual(["1", "2", "3"]);
        expect(tokens()[1].getAttribute("aria-label")).toBe("Original Language, rank 2");
        expect(/** @type {HTMLElement} */ (tokens()[0]).dataset.tooltip).toBe("Drag, or press Alt and an arrow key, to change the rank.");
        expect(tokens()[0].getAttribute("draggable")).toBe("true");

        press(/** @type {HTMLElement} */ (tokens()[2]), "ArrowLeft", {altKey: true});
        expect(hidden.value).toBe("en,ja,original");
        expect(tokens()[1].getAttribute("aria-label")).toBe("Japanese, rank 2");
    });
});

describe("a format list", () => {
    it("names a format the library lacks as the server named it, and offers the library's formats", () => {
        const {host, text, menu} = mountList({type: "format", allowOriginal: false, values: ["DTS"], labels: {DTS: "DTS"}, placeholder: "Add a format…"});
        expect(chips(host)).toEqual(["DTS"]);
        text.focus();
        expect(rows(menu)).toEqual(["AAC", "MLP FBA"]);
        expect(menu.querySelector(".token-field-menu-foot")?.hasAttribute("hidden")).toBe(true);

        type(text, "true");
        press(text, "Enter");
        expect(chips(host)).toEqual(["DTS", "TrueHDMLP FBA"]);
    });
});

describe("building", () => {
    it("builds a list once, and again after the server redraws its section", () => {
        const {host} = mountList({values: ["en"]});
        initTrackPresetTokens();
        expect(host.querySelectorAll(".token-field-text")).toHaveLength(1);

        const options = {type: "language", kind: "audio", name: "audio[keep][languages]", values: ["ja"]};
        host.outerHTML = `<div class="token-field tpb-tokens" id="tpb-list" data-tpb-tokens='${JSON.stringify(options)}'></div>`;
        document.dispatchEvent(new CustomEvent("htmx:afterSwap"));
        expect(chips(/** @type {HTMLElement} */ (document.getElementById("tpb-list")))).toEqual(["Japaneseja"]);
    });
});
