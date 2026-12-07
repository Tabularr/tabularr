/**
 * The status line on the selection band of the Media table, such as "Renaming 12 files..." beside
 * Choose Task, reads in every tone it takes, in every theme. The band is dark artwork in every
 * theme, so the line takes the header's text and tones there rather than the page's, whose light
 * theme colors are dark: its text and its spinner, which takes the text's color, at 4.5 to 1, and
 * each tone's text at 4.5 to 1 and its icon at 3 to 1.
 *
 * The ground is the band's slate where the line sits, 85% over the artwork, measured over a white
 * and a black picture, with 15% of the teal glow of its top edge laid over it. The slate and the
 * glow are the ones each theme's header overlay names.
 *
 * Mirrors: web/assets/css/app/inline-status.css, web/assets/css/app/media-detail-panel.css
 */

import fs from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";
import {color, ICON_MINIMUM, loadThemes, MINIMUM, ratio, srgb, substitute} from "../../tools/css-tone-contrast.mjs";

const ROOT = path.resolve(import.meta.dirname, "..", "..");
const loaded = loadThemes(ROOT);

/**
 * The declarations of every rule of a stylesheet whose selector is `selector`, last one winning.
 *
 * @param {string} file under web/assets/css
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declared(file, selector) {
    /** @type {Record<string, string>} */
    const found = {};
    postcss.parse(fs.readFileSync(path.join(ROOT, "web/assets/css", file), "utf8")).walkRules((rule) => {
        if (rule.selector === selector) {
            rule.walkDecls((declaration) => {
                found[declaration.prop] = declaration.value;
            });
        }
    });
    return found;
}

/**
 * `var(--property, fallback)` as the browser resolves it: the property when the theme or the band
 * sets it, and the fallback otherwise. The tool's own substitution reads no fallback that holds a
 * color function.
 *
 * @param {string} value
 * @param {Record<string, string>} theme
 * @returns {string}
 */
function withProperty(value, theme) {
    const match = /^var\((--[\w-]+),\s*(.*)\)$/su.exec(value.trim());
    if (match === null) {
        return value;
    }
    return theme[match[1]] === undefined ? match[2] : `var(${match[1]})`;
}

/** The custom properties the band hands the status line. */
const band = Object.fromEntries(Object.entries(declared("app/media-detail-panel.css", ".media-detail__band")).filter(([prop]) => prop.startsWith("--")));

/** The line's text, and each tone's text and icon, as inline-status.css colors them. */
const parts = [
    ["the text and the spinner of a plain or busy line", ".inline-status", MINIMUM],
    ["the advice after a toned line's first sentence", ".inline-status__advice", MINIMUM],
    ...["error", "success", "warning"].flatMap((tone) => [
        [`the text of the ${tone} tone`, `.inline-status--${tone}`, MINIMUM],
        [`the icon of the ${tone} tone`, `.inline-status--${tone} > .inline-status__icon`, ICON_MINIMUM],
    ]),
];

describe("the status line on the selection band", () => {
    for (const [name, theme] of Object.entries(loaded.themes)) {
        const onBand = {...theme, ...band};
        // The theme's own header overlay names the slate, at 92% on the left, and its glow's color.
        const overlay = theme["--header-overlay"];
        const slate = /linear-gradient\(90deg, color-mix\(in oklab, (var\(--[\w-]+\)) 92%/u.exec(overlay)?.[1];
        const glow = /radial-gradient\([^,]*, color-mix\(in oklab, (var\(--[\w-]+\))/u.exec(overlay)?.[1];
        if (slate === undefined || glow === undefined) {
            throw new Error(`The header overlay of ${name} names no slate or glow: ${overlay}`);
        }
        for (const [picture, under] of [["a white picture", "oklch(1 0 0)"], ["a black picture", "oklch(0 0 0)"]]) {
            const ground = srgb(color(substitute(`color-mix(in oklab, color-mix(in oklab, ${slate} 85%, ${under}) 85%, ${glow})`, onBand)));
            for (const [label, selector, floor] of parts) {
                it(`draws ${label} at ${floor} to 1 or better over ${picture} in ${name}`, () => {
                    const value = declared("app/inline-status.css", selector).color;
                    expect(value, selector).toBeDefined();
                    const ink = srgb(color(substitute(withProperty(value, onBand), onBand)));

                    expect(ratio(ink, ground)).toBeGreaterThanOrEqual(floor);
                });
            }
        }
    }
});
