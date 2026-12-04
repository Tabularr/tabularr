import path from "node:path";
import {describe, expect, it} from "vitest";
import {color, loadThemes, ratio, srgb, substitute} from "../../tools/css-tone-contrast.mjs";

/**
 * The NFO Files icon stands out from a card in the light theme as the other section icons do, at 3
 * to 1 or better, which an icon needs to be seen. The dark theme keeps the media table's own color
 * for an .nfo file, which NfoFilesIconColorTest holds.
 *
 * Mirrors: web/assets/css/themes/light.css
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");
const loaded = loadThemes(ROOT);
const drawn = (/** @type {string} */ token, /** @type {any} */ theme) => srgb(color(substitute(`var(${token})`, theme)));

describe("the NFO Files icon in the light theme", () => {
    for (const ground of ["--bg-elevated", "--bg-surface", "--bg-main"]) {
        it(`reads at 3 to 1 or better on ${ground}`, () => {
            const theme = loaded.themes.light;
            expect(ratio(drawn("--file-nfo", theme), drawn(ground, theme))).toBeGreaterThanOrEqual(3);
        });
    }
});

describe("the NFO Files icon in a dark theme", () => {
    for (const name of ["dark", "auto, dark system"]) {
        it(`keeps the media table's color for an .nfo file in ${name}`, () => {
            const tokens = loadThemes(ROOT);
            const base = /** @type {any} */ (tokens.themes)[name];
            expect(base["--file-nfo"]).toBe("oklch(75.28% 0.0723 229.7deg)");
        });
    }
});
