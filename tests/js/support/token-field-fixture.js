/**
 * The catalogs and helpers the token field tests share: a language, a connection and an
 * extension catalog served by a stubbed fetch, a field mounted in a form, and readers for its
 * tokens and its menu. `stubCatalogFetch()` runs before each case and
 * `resetTokenFieldFixture()` after it.
 */
import {expect, vi} from "vitest";
import {createTokenField} from "app/token-field";
import {clearTokenFieldChoices} from "app/token-field-menu";
import {clearValueCatalogCache} from "app/value-catalogs";

export const LANGUAGES = {
    entries: [
        {value: "en", label: "English", aliases: ["eng"]},
        {value: "de", label: "German", aliases: ["ger", "Deutsch"]},
        {value: "es", label: "Spanish", aliases: ["spa"]},
        {value: "fr", label: "French", aliases: ["fre"]},
        {value: "ja", label: "Japanese", aliases: ["jpn"]},
    ],
    library: ["ja", "en"],
};

export const CONNECTIONS = {entries: [{value: "7", label: "Sonarr"}, {value: "3", label: "Radarr"}], library: null};

export const EXTENSIONS = {
    entries: [
        {value: "@audio", label: "@audio", aliases: [], members: ["mka", "flac"], detail: "2 extensions"},
        {value: "@video", label: "@video", aliases: [], members: ["mkv", "mp4", "avi"], detail: "3 extensions"},
        {value: "mkv", label: "mkv", aliases: ["video"]},
        {value: "mp4", label: "mp4", aliases: ["video"]},
        {value: "avi", label: "avi", aliases: ["video"]},
        {value: "mka", label: "mka", aliases: ["audio"]},
        {value: "flac", label: "flac", aliases: ["audio"]},
    ],
    library: ["mkv", "mka"],
};

/** @type {ReturnType<typeof vi.fn>} */
let fetchMock = vi.fn();

/**
 * Forgets every catalog and checkbox state, clears storage and serves the language and
 * connection catalogs from a stubbed fetch, which it returns.
 * @returns {ReturnType<typeof vi.fn>}
 */
export function stubCatalogFetch() {
    clearValueCatalogCache();
    clearTokenFieldChoices();
    window.localStorage.clear();
    fetchMock = vi.fn(async () => ({ok: true, json: async () => ({catalogs: {language: LANGUAGES, connection: CONNECTIONS}})}));
    vi.stubGlobal("fetch", fetchMock);
    return fetchMock;
}

export function resetTokenFieldFixture() {
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
}

/**
 * Builds a field into a host inside a form, beside an input outside the field.
 * @param {import("app/token-field").TokenFieldOptions} [options]
 * @param {string} [id]
 */
export function mount(options = {}, id = "langs") {
    document.body.innerHTML = `<form id="form"><div id="${id}"></div></form><input id="outside">`;
    const host = /** @type {HTMLElement} */ (document.getElementById(id));
    const field = createTokenField(host, options);
    return {
        field,
        host,
        text: /** @type {HTMLInputElement} */ (host.querySelector(".token-field-text")),
        hidden: /** @type {HTMLInputElement} */ (host.querySelector("input[type='hidden']")),
        menu: /** @type {HTMLElement} */ (host.querySelector(".token-field-menu")),
    };
}

/** @param {HTMLElement} target @param {string} name @param {KeyboardEventInit} [init] */
export function press(target, name, init = {}) {
    const event = new KeyboardEvent("keydown", {key: name, bubbles: true, cancelable: true, ...init});
    target.dispatchEvent(event);
    return event;
}

/** @param {HTMLInputElement} text @param {string} value */
export function type(text, value) {
    text.value = value;
    text.dispatchEvent(new Event("input", {bubbles: true}));
}

/** The text of every row the open menu shows, as "Name code". */
export const rows = (menu) => [...menu.querySelectorAll("[role='option']")].map((row) => row.textContent);

export const headings = (menu) => [...menu.querySelectorAll(".menu-heading")].map((heading) => heading.textContent);

export const chips = (host) => [...host.querySelectorAll(".token-field-token")].map((chip) => chip.textContent.replace("×", ""));

/** @param {import("app/token-field").TokenFieldOptions} [options] */
export async function openWithCatalog(options) {
    const parts = mount({catalog: "language", ...options});
    parts.text.focus();
    await vi.waitFor(() => expect(parts.menu.hidden).toBe(false));
    return parts;
}

/** @param {import("app/token-field").TokenFieldOptions} [options] */
export async function openExtensions(options = {}) {
    fetchMock.mockImplementation(async () => ({ok: true, json: async () => ({catalogs: {extension: EXTENSIONS}})}));
    const parts = mount({catalog: "extension", normalize: {lowercase: true, dropLeading: "."}, ...options}, "exts");
    parts.text.focus();
    await vi.waitFor(() => expect(parts.menu.hidden).toBe(false));
    return parts;
}
