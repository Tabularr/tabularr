/**
 * The muted words of the footer of Edit Subtitles read at 4.5 to 1 on the dialog in every theme:
 * the count of the New Subtitles strip, such as "2 of 5 still wait", and the note beside it.
 *
 * Mirrors: web/assets/css/app/new-subtitles.css, web/assets/css/app/subtitle-manager.css
 */

import fs from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";
import {color, loadThemes, MINIMUM, ratio, srgb, substitute} from "../../tools/css-tone-contrast.mjs";

const ROOT = path.resolve(import.meta.dirname, "..", "..");
const loaded = loadThemes(ROOT);

/**
 * The text color one rule of a stylesheet declares.
 *
 * @param {string} file under web/assets/css
 * @param {string} selector
 * @returns {string}
 */
function colorOf(file, selector) {
    let found = "";
    postcss.parse(fs.readFileSync(path.join(ROOT, "web/assets/css", file), "utf8")).walkRules((rule) => {
        if (rule.selector === selector) {
            rule.walkDecls("color", (declaration) => {
                found = declaration.value;
            });
        }
    });
    return found;
}

describe("the footer of Edit Subtitles", () => {
    const words = [
        ["the strip's count of what still waits", "app/new-subtitles.css", ".ns-strip-left"],
        ["the note of the footer", "app/subtitle-manager.css", ".sm-foot-note"],
    ];
    for (const [label, file, selector] of words) {
        for (const [name, theme] of Object.entries(loaded.themes)) {
            it(`draws ${label} at ${MINIMUM} to 1 or better on the dialog in ${name}`, () => {
                const declared = colorOf(file, selector);
                expect(declared, selector).not.toBe("");
                const text = srgb(color(substitute(declared, theme)));
                const ground = srgb(color(substitute("var(--bg-surface)", theme)));

                expect(ratio(text, ground)).toBeGreaterThanOrEqual(MINIMUM);
            });
        }
    }
});
