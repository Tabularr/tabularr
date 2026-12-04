/**
 * The token fields of the Tracks Preset Builder: its language lists and format lists.
 *
 * Each `[data-tpb-tokens]` host holds its options as JSON, and this module builds an
 * app/token-field into it on the builders surface. A language list offers the library's
 * languages of its track type, then the other base languages under "Not in the Library", with
 * Original language above both. An Order list also offers Undetermined there, for the tracks
 * with no language. A format list offers the library's formats of its track type.
 * The field's hidden input posts the list comma-joined, and its change posts the form.
 */

import {badgeClass} from "app/badge";
import {createTokenField} from "app/token-field";

/** The list item that stands for the title's original language. */
export const ORIGINAL = "original";

const ORIGINAL_ITEM = {value: ORIGINAL, label: "Original Language", tooltip: "The title's language in Sonarr, Radarr, or Plex."};

/** The list item that stands for a track with no language. */
export const NO_LANGUAGE = "und";

const NO_LANGUAGE_ITEM = {value: NO_LANGUAGE, label: "Undetermined", tooltip: "A track whose language is blank or und."};

const RANK_TOOLTIP = "Drag, or press Alt and an arrow key, to change the rank.";

/**
 * @typedef {import("app/value-catalogs").Catalog} Catalog
 * @typedef {{value: string, label: string, aliases?: string[]}} Entry
 * @typedef {{entries?: Entry[], languages?: Record<string, string[]>, formats?: Record<string, Array<{value: string, label: string}>>}} Suggestions
 * @typedef {{type?: string, kind?: string, name?: string, values?: string[], label?: string, placeholder?: string, allowOriginal?: boolean, allowNoLanguage?: boolean, ranked?: boolean, maxValues?: number, labels?: Record<string, string>}} ListOptions
 */

/** @type {WeakMap<Element, Suggestions>} */
const parsed = new WeakMap();

/**
 * The suggestions of the builder a host sits in.
 * @param {Element} host
 * @returns {Suggestions}
 */
function suggestionsOf(host) {
    const root = host.closest("[data-tpb-suggestions]");
    if (!(root instanceof HTMLElement)) {
        return {};
    }
    const cached = parsed.get(root);
    if (cached) {
        return cached;
    }
    let data = {};
    try {
        data = JSON.parse(root.dataset.tpbSuggestions || "{}") || {};
    } catch {
        data = {};
    }
    parsed.set(root, data);
    return data;
}

/**
 * The catalog a list's menu offers. A language list's entries are the base languages and its
 * library the languages the library's tracks of the type carry. A format list has one source,
 * the library's formats, plus the list's own formats with the names the server gave them.
 *
 * @param {Suggestions} data
 * @param {ListOptions} options
 * @returns {Catalog}
 */
export function catalogFor(data, options) {
    const kind = options.kind || "";
    if (options.type === "format") {
        const entries = ((data.formats && data.formats[kind]) || []).map((format) => ({value: format.value, label: format.label, aliases: []}));
        const known = new Set(entries.map((entry) => entry.value.toLowerCase()));
        for (const [value, label] of Object.entries(options.labels || {})) {
            if (!known.has(value.toLowerCase())) {
                entries.push({value, label, aliases: []});
            }
        }
        return {entries, library: null};
    }
    return {
        entries: (data.entries || []).map((entry) => ({value: entry.value, label: entry.label, aliases: entry.aliases || []})),
        library: (data.languages && data.languages[kind]) || [],
    };
}

/**
 * Shows a ranked token's place: its rank number first, and the rank in its accessible name.
 * @param {HTMLElement} chip
 * @param {number} index
 */
function decorateRanked(chip, index) {
    const rank = document.createElement("span");
    rank.className = badgeClass({tone: "accent", small: true, extra: "tpb-token-rank"});
    rank.setAttribute("aria-hidden", "true");
    rank.textContent = String(index + 1);
    chip.prepend(rank);
    const name = chip.querySelector(".token-field-label")?.textContent || chip.dataset.value || "";
    chip.setAttribute("aria-label", `${name}, rank ${index + 1}`);
    chip.setAttribute("aria-keyshortcuts", "Alt+ArrowLeft Alt+ArrowRight");
    chip.dataset.tooltip = RANK_TOOLTIP;
}

/**
 * Builds the token field of one list host.
 * @param {HTMLElement} host
 */
function buildList(host) {
    /** @type {ListOptions} */
    let options = {};
    try {
        options = JSON.parse(host.dataset.tpbTokens || "{}") || {};
    } catch (error) {
        console.warn("[trackPresetTokens] The data-tpb-tokens options are not JSON:", host.id, error);
    }
    createTokenField(host, {
        values: options.values || [],
        surface: "builders",
        source: catalogFor(suggestionsOf(host), options),
        leadItems: [...(options.allowOriginal ? [ORIGINAL_ITEM] : []), ...(options.allowNoLanguage ? [NO_LANGUAGE_ITEM] : [])],
        orderable: options.ranked === true,
        maxValues: options.maxValues,
        name: options.name,
        label: options.label,
        placeholder: options.placeholder,
        decorate: options.ranked === true ? (chip, _value, index) => decorateRanked(chip, index) : undefined,
    });
    // The text input and the menu's checkbox stay out of the form's change trigger, because
    // only the hidden input carries a value. The field hears its own events first.
    host.addEventListener("change", (event) => {
        if (!(event.target instanceof HTMLInputElement) || event.target.type !== "hidden") {
            event.stopPropagation();
        }
    });
}

/**
 * Builds a token field into every list host under the root not built yet.
 * @param {ParentNode} [root]
 */
export function initTrackPresetTokens(root = document) {
    root.querySelectorAll("[data-tpb-tokens]").forEach((host) => {
        if (host instanceof HTMLElement && host.dataset.tokenFieldReady !== "1") {
            buildList(host);
        }
    });
}

/** Builds the lists of every section the server redraws. */
export function installTrackPresetTokens() {
    document.addEventListener("htmx:afterSwap", () => {
        if (document.querySelector("[data-tpb-tokens]:not([data-token-field-ready])")) {
            initTrackPresetTokens();
        }
    });
}
