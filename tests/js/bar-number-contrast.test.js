import fs from "node:fs";
import path from "node:path";
import {describe, expect, it} from "vitest";
import {color, loadThemes, MINIMUM, ratio, srgb, styleColors, substitute} from "../../tools/css-tone-contrast.mjs";

/**
 * A number a style draws on its bar, in the Behind Number and Tint forms, reads at 4.5 to 1 on the
 * filled part and on the empty track of every palette color, on a row at rest, under the pointer,
 * selected, and selected under the pointer, in every theme. The number keeps the row's own text
 * color, and the bar's fill is the style's color mixed over the row as style-shapes.css writes it.
 *
 * Mirrors: web/assets/css/app/style-shapes.css, web/assets/css/themes/dark.css, web/assets/css/themes/auto.css
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");
const {themes} = loadThemes(ROOT);
const SHAPES_CSS = fs.readFileSync(path.join(ROOT, "web/assets/css/app/style-shapes.css"), "utf8");

/** `top` painted over the opaque sRGB channels `bottom`, as the browser composites a translucent color. */
const over = (top, bottom) => srgb(top).map((channel, index) => channel * top.alpha + bottom[index] * (1 - top.alpha));

/** The custom property a form's rule declares in style-shapes.css. */
function formProperty(kind, name) {
    const opening = `.style-shape[data-style-shape="${kind}"] {`;
    const from = SHAPES_CSS.indexOf(opening) + opening.length;
    const body = SHAPES_CSS.slice(from, SHAPES_CSS.indexOf("}", from));
    const at = body.indexOf(`${name}:`);

    return at === -1 ? undefined : body.slice(at + name.length + 1, body.indexOf(";", at)).trim();
}

const ROWS = {"a row": "--table-bg", "a hovered row": "--table-bg-hover", "a selected row": "--table-bg-selected", "a hovered selected row": "--table-bg-selected-hover"};

describe("the number on a bar", () => {
    for (const [themeName, theme] of Object.entries(themes)) {
        const resolve = (value) => color(substitute(value, theme));
        const number = srgb(resolve("var(--table-text)"));
        for (const kind of ["behind", "tint"]) {
            for (const name of styleColors(theme)) {
                for (const [row, token] of Object.entries(ROWS)) {
                    it(`reads on ${name} ${kind === "behind" ? "Behind Number" : "Tint"} on ${row} in the ${themeName} theme`, () => {
                        const ground = srgb(resolve(`var(${token})`));
                        const paint = (property) => over(resolve(substitute(formProperty(kind, property), {...theme, "--style-shape-color": `var(--style-${name})`})), ground);
                        expect(ratio(number, paint("--style-shape-fill")), "on the filled part").toBeGreaterThanOrEqual(MINIMUM);
                        expect(ratio(number, paint("--style-shape-track")), "on the empty track").toBeGreaterThanOrEqual(MINIMUM);
                    });
                }
            }
        }
    }
});
