/**
 * The faces an ASS preview draws with. A script's style names a font, and each player finds it
 * among its own fonts, so the preview loads the bundled face of every family the script names.
 *
 * Liberation Sans is the fallback and always loads. Arial draws with it, because its letters
 * have Arial's widths. `CoverFonts` lists the same families as the cover's font suggestions,
 * and `CoverFontsTest` holds the two equal.
 */

const DIR = "/assets/fonts/subtitles/";

/** The faces of each bundled family, by lowercase family name. */
export const SUBTITLE_FONT_FACES = Object.freeze({
    "liberation sans": ["/assets/js/jassub-default.woff2", DIR + "LiberationSans-Bold.ttf"],
    "noto sans": [DIR + "NotoSans-Regular.ttf", DIR + "NotoSans-Bold.ttf"],
    "dejavu sans": [DIR + "DejaVuSans.ttf"],
    "roboto": ["/assets/shaka/roboto-400.ttf"],
});

/** Names a preview draws with a bundled family of another name. */
const ALIASES = Object.freeze({arial: "liberation sans"});

/** The family that always loads, which draws any font the page lacks. */
export const FALLBACK_FAMILY = "liberation sans";

/**
 * Every lowercase font name the script's styles and `\fn` overrides name.
 *
 * @param {string} script
 * @returns {Set<string>}
 */
export function fontNamesIn(script) {
    const names = new Set();
    for (const match of script.matchAll(/^Style:\s*[^,\n]*,([^,\n]+),/gm)) {
        names.add(match[1].trim().replace(/^@/, "").toLowerCase());
    }
    for (const match of script.matchAll(/\\fn([^\\}]+)/g)) {
        names.add(match[1].trim().replace(/^@/, "").toLowerCase());
    }
    names.delete("");

    return names;
}

/**
 * The bundled family a font name draws with, or an empty string for a font the page lacks.
 *
 * @param {string} name
 * @returns {string}
 */
export function bundledFamily(name) {
    const lower = name.trim().toLowerCase();
    const family = ALIASES[/** @type {keyof typeof ALIASES} */ (lower)] ?? lower;

    return family in SUBTITLE_FONT_FACES ? family : "";
}

/**
 * The face files to load for a script: the fallback first, then each family it names. A
 * script read from a URL is unknown, so only the fallback loads.
 *
 * @param {string | null} script
 * @returns {string[]}
 */
export function facesFor(script) {
    const families = [FALLBACK_FAMILY];
    for (const name of script === null ? [] : fontNamesIn(script)) {
        const family = bundledFamily(name);
        if (family !== "" && !families.includes(family)) {
            families.push(family);
        }
    }

    return families.flatMap((family) => SUBTITLE_FONT_FACES[/** @type {keyof typeof SUBTITLE_FONT_FACES} */ (family)]);
}
