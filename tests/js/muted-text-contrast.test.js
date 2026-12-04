import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";
import {color, loadThemes, MINIMUM, ratio, srgb, substitute} from "../../tools/css-tone-contrast.mjs";

/**
 * The light theme's muted text, which the Templates list, the chip tooltips, and the preset rails
 * use, reads at 4.5 to 1 on a card and on the page, and a path crumb under the pointer is drawn in
 * the link color, which reads on a plain and on a selected row, where the accent did not.
 *
 * Mirrors: web/assets/css/themes/light.css, web/assets/css/app/table.css, web/assets/js/app/media-grid.js
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");
const loaded = loadThemes(ROOT);
const drawn = (token, theme) => srgb(color(substitute(`var(${token})`, theme)));

/** The value a selector declares for a property in a stylesheet of the app. */
function declared(file, selector, prop) {
    let found = null;
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app", file), "utf8")).walkRules((rule) => {
        if (rule.parent?.type !== "atrule" && rule.selectors.includes(selector)) {
            rule.walkDecls(prop, (decl) => {
                found = decl.value;
            });
        }
    });
    return found;
}

describe("muted text and the crumb under the pointer", () => {
    for (const ground of ["--bg-elevated", "--bg-surface", "--table-bg"]) {
        it(`reads the light theme's muted text at ${MINIMUM} to 1 on ${ground}`, () => {
            const theme = loaded.themes.light;
            expect(ratio(drawn("--text-muted", theme), drawn(ground, theme))).toBeGreaterThanOrEqual(MINIMUM);
        });
    }

    it("draws a path crumb under the pointer in the link color", () => {
        expect(declared("table.css", ".path-crumb--clickable:hover", "color")).toBe("var(--accent-text)");
    });

    it("draws the Media page's crumb under the pointer in the link color, as table.css does", () => {
        const grid = readFileSync(path.join(ROOT, "web/assets/js/app/media-grid.js"), "utf8");
        expect(grid).toContain('crumb: {background: color("var(--bg-hover)"), color: color("var(--accent-text)")}');
    });

    for (const name of ["light", "dark"]) {
        for (const ground of ["--table-bg", "--table-bg-selected"]) {
            it(`reads the link color at ${MINIMUM} to 1 on ${ground} in ${name}`, () => {
                const theme = loaded.themes[name];
                expect(ratio(drawn("--accent-text", theme), drawn(ground, theme))).toBeGreaterThanOrEqual(MINIMUM);
            });
        }
    }
});
