/**
 * The Font Awesome Free solid choices a person picks an icon from.
 *
 * The full catalog is generated from the bundled webfont CSS. This module owns the curated
 * quick and recommended sets and the search over the catalog.
 */

import {FONT_AWESOME_SOLID_CATALOG} from "app/font-awesome-solid-catalog";

export const FONT_AWESOME_SOLID_ICON_COUNT = FONT_AWESOME_SOLID_CATALOG.length;

/** @typedef {{name: string, label: string, keywords: string, category: string}} FontAwesomeChoice */

const LABEL_OVERRIDES = Object.freeze({
    "fa-tv": "TV",
    "fa-id-card": "ID card",
    "fa-file-pdf": "PDF file",
    "fa-circle-info": "Information",
    "fa-magnifying-glass": "Search",
    "fa-gear": "Settings",
    "fa-house": "Home",
    "fa-hard-drive": "Drive",
    "fa-gamepad": "Game",
});

const KEYWORD_OVERRIDES = Object.freeze({
    "fa-box-archive": "archive storage zip",
    "fa-bolt": "lightning fast power",
    "fa-briefcase": "work business job",
    "fa-camera": "photo picture",
    "fa-check": "done yes complete",
    "fa-circle-info": "about details help",
    "fa-compact-disc": "cd dvd disc media",
    "fa-database": "data storage server",
    "fa-desktop": "computer monitor screen",
    "fa-envelope": "mail email message",
    "fa-face-smile": "happy emoji",
    "fa-file-lines": "document text notes",
    "fa-filter": "funnel narrow search",
    "fa-floppy-disk": "save storage",
    "fa-gear": "settings preferences options cog",
    "fa-globe": "world internet web",
    "fa-hard-drive": "disk storage hdd",
    "fa-house": "home start",
    "fa-image": "photo picture",
    "fa-lightbulb": "idea hint",
    "fa-list-check": "tasks todo checklist",
    "fa-location-dot": "pin place gps",
    "fa-magnifying-glass": "search find lookup",
    "fa-map-location-dot": "map place pin gps",
    "fa-mobile-screen": "phone device",
    "fa-music": "audio song",
    "fa-palette": "color art design",
    "fa-screwdriver-wrench": "tools repair maintenance",
    "fa-star": "favorite featured rating",
    "fa-tag": "label category",
    "fa-triangle-exclamation": "warning alert danger",
    "fa-tv": "television show series",
    "fa-user-group": "people team users",
    "fa-video": "movie camera recording",
});

/**
 * Converts a Font Awesome class into a readable label.
 *
 * @param {string} name
 * @returns {string}
 */
export function fontAwesomeIconLabel(name) {
    if (LABEL_OVERRIDES[name]) {
        return LABEL_OVERRIDES[name];
    }
    const words = name.replace(/^fa-/, "").replace(/-/g, " ");
    return words.charAt(0).toUpperCase() + words.slice(1);
}

const RECOMMENDED_GROUPS = Object.freeze({
    General: [
        "fa-folder", "fa-star", "fa-house", "fa-bookmark", "fa-heart", "fa-tag",
        "fa-gear", "fa-magnifying-glass", "fa-bolt", "fa-globe", "fa-check", "fa-plus",
    ],
    Media: [
        "fa-film", "fa-tv", "fa-music", "fa-camera", "fa-play", "fa-pause",
        "fa-compact-disc", "fa-headphones", "fa-microphone", "fa-image", "fa-video", "fa-radio",
    ],
    Files: [
        "fa-book", "fa-hard-drive", "fa-download", "fa-upload", "fa-file", "fa-file-lines",
        "fa-copy", "fa-clipboard", "fa-box-archive", "fa-floppy-disk", "fa-database", "fa-folder-open",
    ],
    People: [
        "fa-user", "fa-users", "fa-user-group", "fa-address-card", "fa-id-card", "fa-face-smile",
        "fa-hand", "fa-thumbs-up", "fa-comment", "fa-comments", "fa-envelope", "fa-bell",
    ],
    Places: [
        "fa-map", "fa-map-location-dot", "fa-location-dot", "fa-compass", "fa-route", "fa-plane",
        "fa-car", "fa-bus", "fa-train", "fa-ship", "fa-building", "fa-store",
    ],
    Work: [
        "fa-calendar", "fa-clock", "fa-briefcase", "fa-list-check", "fa-filter", "fa-wrench",
        "fa-screwdriver-wrench", "fa-hammer", "fa-calculator", "fa-chart-line", "fa-chart-pie", "fa-table",
    ],
    Objects: [
        "fa-gamepad", "fa-gift", "fa-lightbulb", "fa-trophy", "fa-crown", "fa-gem",
        "fa-palette", "fa-brush", "fa-eye", "fa-phone", "fa-laptop", "fa-desktop",
    ],
    Nature: [
        "fa-sun", "fa-moon", "fa-cloud", "fa-cloud-sun", "fa-snowflake", "fa-leaf",
        "fa-tree", "fa-paw", "fa-fire", "fa-flag", "fa-shield", "fa-triangle-exclamation",
    ],
});

/** @type {ReadonlyArray<FontAwesomeChoice>} */
export const FONT_AWESOME_RECOMMENDED = Object.freeze(
    Object.entries(RECOMMENDED_GROUPS).flatMap(function ([category, names]) {
        return names.map(function (name) {
            const label = fontAwesomeIconLabel(name);
            return Object.freeze({
                name,
                label,
                keywords: KEYWORD_OVERRIDES[name] || label.toLowerCase(),
                category,
            });
        });
    }),
);

const QUICK_NAMES = Object.freeze([
    "fa-folder", "fa-star", "fa-film", "fa-tv", "fa-music", "fa-book",
    "fa-gamepad", "fa-camera", "fa-hard-drive", "fa-download", "fa-user", "fa-heart",
    "fa-magnifying-glass", "fa-gear", "fa-bolt", "fa-globe", "fa-house", "fa-bookmark",
]);

/** @type {ReadonlyArray<FontAwesomeChoice>} */
export const FONT_AWESOME_QUICK_ICONS = Object.freeze(
    QUICK_NAMES.map(function (name) {
        const recommended = FONT_AWESOME_RECOMMENDED.find((choice) => choice.name === name);
        if (!recommended) {
            throw new Error("Quick icon is missing from Recommended: " + name);
        }
        return recommended;
    }),
);

/** @type {ReadonlySet<string>} */
const ALL_NAMES = new Set(
    FONT_AWESOME_SOLID_CATALOG.flatMap((entry) => [entry.name, ...entry.aliases]),
);

/**
 * Resolves either solid prefix to the local font class.
 * @param {string} spec
 * @returns {string}
 */
export function fontAwesomeClass(spec) {
    return spec.startsWith("fa-solid-") ? "fa-" + spec.slice(9) : spec;
}

/** @param {string} name @returns {boolean} */
export function isFontAwesomeSolidIcon(name) {
    name = fontAwesomeClass(name);
    return /^fa-[a-z0-9]+(?:-[a-z0-9]+)*$/.test(name) && ALL_NAMES.has(name);
}

/**
 * Searches the full bundled solid catalog.
 *
 * A match on the canonical name ranks ahead of a match on an alias and of a substring match.
 * An alias match returns the canonical class, and an alias stays valid for a choice already
 * stored.
 *
 * @param {string} query
 * @param {number} [limit]
 * @returns {Array<{name: string, label: string, aliases: readonly string[]}>}
 */
export function searchFontAwesomeIcons(query, limit = 256) {
    const normalized = query.toLowerCase().trim().replace(/^fa-/, "");
    const terms = normalized.split(/\s+/).filter(Boolean);
    const matches = [];

    for (const entry of FONT_AWESOME_SOLID_CATALOG) {
        const names = [entry.name, ...entry.aliases];
        const candidates = names.map(function (name) {
            return {
                name,
                shortName: name.slice(3),
                phrase: name.slice(3).replace(/-/g, " "),
                label: fontAwesomeIconLabel(name),
            };
        });
        const searchable = candidates.flatMap((candidate) => [candidate.shortName, candidate.phrase, candidate.label.toLowerCase()]).join(" ");
        if (!terms.every((term) => searchable.includes(term))) {
            continue;
        }

        let rank = 3;
        const exact = candidates.find((candidate) => normalized === candidate.shortName
            || normalized === candidate.phrase
            || normalized === candidate.label.toLowerCase());
        const prefix = candidates.find((candidate) => candidate.shortName.startsWith(normalized)
            || candidate.phrase.startsWith(normalized)
            || candidate.label.toLowerCase().startsWith(normalized));
        if (exact) {
            rank = 0;
        } else if (prefix) {
            rank = 1;
        }
        matches.push({
            name: entry.name,
            label: fontAwesomeIconLabel(entry.name),
            aliases: entry.aliases,
            rank,
        });
    }

    matches.sort((left, right) => left.rank - right.rank || left.label.localeCompare(right.label));
    return matches.slice(0, limit).map(({name, label, aliases}) => ({name, label, aliases}));
}
