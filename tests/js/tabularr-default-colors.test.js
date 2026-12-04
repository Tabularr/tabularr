import fs from "node:fs";
import path from "node:path";
import {describe, expect, it} from "vitest";
import {color, ICON_MINIMUM, loadThemes, MINIMUM, ratio, srgb, substitute} from "../../tools/css-tone-contrast.mjs";
import {BAR_FORMS} from "../../web/assets/js/app/style-display.js";

// Tabularr Default is the style preset a new install opens the Media page with, so every color it
// draws on a row at rest reads in every theme: a styled value's text at 4.5 to 1, a mark's icon at
// 3 to 1, and the number on a bar at 4.5 to 1 on whatever it sits on. A person can give its bars any
// form of a bar, so each bar is measured in every form: its number on the row, on the filled part,
// and on the empty track, and its bar against what lies beside it at least as clearly as the Behind
// Number form's fill stands from its track, which is the most legible of the fills.
// The colors are measured from the theme stylesheets, the way style-decorations.css and
// style-shapes.css paint them, so a retuned theme or a changed template is measured as it is written.

const ROOT = path.resolve(import.meta.dirname, "..", "..");
const {themes} = loadThemes(ROOT);
const TEMPLATE = JSON.parse(fs.readFileSync(path.join(ROOT, "web/assets/templates/style/tabularr-default.json"), "utf8"));
const RULES = TEMPLATE.config.styles;

/** A stored color as CSS, as StoredColor::css() writes it. */
const css = (stored) => (stored.startsWith("#") ? stored : `var(--${stored})`);

/** A stored color as the text of a row, as StoredColor::textCss() writes it: a palette color takes its text shade. */
const textCss = (stored) => (stored.startsWith("style-") ? `var(--${stored}-text)` : css(stored));

/** `top` painted over the opaque sRGB channels `bottom`, as the browser composites a translucent color. */
const over = (top, bottom) => srgb(top).map((channel, index) => channel * top.alpha + bottom[index] * (1 - top.alpha));

const SHAPES_CSS = fs.readFileSync(path.join(ROOT, "web/assets/css/app/style-shapes.css"), "utf8");

/**
 * A custom property style-shapes.css sets on a shape of this kind, or on every shape.
 *
 * @param {string} kind
 * @param {string} name
 */
function shapeProperty(kind, name) {
    const block = (selector) => new RegExp(selector.replace(/[[\]".]/g, "\\$&") + " \\{([^}]*)\\}").exec(SHAPES_CSS)?.[1] || "";
    const read = (body) => new RegExp(`${name}:\\s*([^;]+);`).exec(body)?.[1].trim();
    return read(block(`.style-shape[data-style-shape="${kind}"]`)) ?? read(block(".style-shape"));
}

/**
 * What a bar of this form paints on a row, as opaque sRGB channels: the filled part, the empty
 * track, and the line a tint closes with, each over the row where it is translucent.
 */
function barGrounds(resolve, kind, stored) {
    const row = srgb(resolve("var(--table-bg)"));
    const paint = (name) => {
        const value = shapeProperty(kind, name);
        return value === undefined ? null : over(resolve(value.replaceAll("var(--style-shape-color)", css(stored))), row);
    };

    return {row, fill: paint("--style-shape-fill"), track: paint("--style-shape-track"), line: paint("--style-shape-line")};
}

/** The forms whose number sits on the bar's fill and track rather than on the row. */
const ON_THE_BAR = new Set(["behind", "tint"]);

const isBar = (rule) => rule.decoration.display?.as === "bar" && rule.decoration.display.number;

describe("Tabularr Default", () => {
    for (const [themeName, theme] of Object.entries(themes)) {
        const resolve = (value) => color(substitute(value, theme));
        const row = srgb(resolve("var(--table-bg)"));

        for (const rule of RULES.filter((each) => !each.decoration.display && !each.decoration.fillColor)) {
            const {textColor, iconColor, icon, iconOnly} = rule.decoration;
            if (textColor && !iconOnly) {
                it(`${rule.id}: the ${textColor} text reads on a row in the ${themeName} theme`, () => {
                    expect(ratio(srgb(resolve(textCss(textColor))), row)).toBeGreaterThanOrEqual(MINIMUM);
                });
            }
            if (iconColor && icon && !icon.startsWith("auto:")) {
                it(`${rule.id}: the ${iconColor} icon stands out on a row in the ${themeName} theme`, () => {
                    expect(ratio(srgb(resolve(css(iconColor))), row)).toBeGreaterThanOrEqual(ICON_MINIMUM);
                });
            }
        }

        for (const rule of RULES.filter(isBar)) {
            for (const form of BAR_FORMS) {
                it(`${rule.id}: the number and the bar read as ${form.label} in the ${themeName} theme`, () => {
                    const number = srgb(resolve(textCss(rule.decoration.textColor || "table-text")));
                    const color = rule.decoration.display.color;
                    const grounds = barGrounds(resolve, form.kind, color);
                    const behind = barGrounds(resolve, "behind", color);
                    const clearest = ratio(behind.fill, behind.track);

                    if (ON_THE_BAR.has(form.kind)) {
                        expect(ratio(number, grounds.fill), "on the filled part").toBeGreaterThanOrEqual(MINIMUM);
                        expect(ratio(number, grounds.track), "on the empty track").toBeGreaterThanOrEqual(MINIMUM);
                    } else {
                        expect(ratio(number, grounds.row), "on the row").toBeGreaterThanOrEqual(MINIMUM);
                    }
                    const [mark, beside] = grounds.line ? [grounds.line, grounds.row] : [grounds.fill, grounds.track];
                    expect(ratio(mark, beside), "the bar against what lies beside it").toBeGreaterThanOrEqual(clearest);
                });
            }
        }
    }

    // The light theme's teal is a palette color of its own, as light and vivid as the green and the
    // cyan beside it, and no longer the primary buttons' darker teal, which read dull and dark in
    // the set. The buttons keep their teal.
    it("draws the file size bar in the light theme in a teal as light and vivid as its neighbors", () => {
        const resolve = (value) => color(substitute(value, themes.light));
        const lch = (token) => resolve(`var(--${token})`);
        expect(RULES.find((rule) => rule.id === "fsb_movie").decoration.display.color).toBe("style-teal");
        expect(srgb(lch("style-teal"))).not.toEqual(srgb(lch("ctl-primary-bg")));
        for (const neighbor of ["style-green", "style-cyan"]) {
            expect(Math.abs(lch("style-teal").l - lch(neighbor).l), neighbor).toBeLessThanOrEqual(0.06);
            expect(lch("style-teal").c, neighbor).toBeGreaterThanOrEqual(lch(neighbor).c - 0.025);
        }
    });

    it("keeps the dark theme's teal as it is", () => {
        for (const theme of [themes.dark, themes["auto, dark system"]]) {
            expect(srgb(color(substitute("var(--style-teal)", theme)))).toEqual(srgb(color("oklch(0.75 0.16 185)")));
        }
    });

    it("draws its six bars under their number, which keeps the row's own text color", () => {
        for (const rule of RULES.filter(isBar)) {
            expect(rule.decoration.display.form, rule.id).toBe("under");
            expect(rule.decoration.textColor, rule.id).toBe("");
        }
    });

    it("measures every bar, every colored text, and every mark of the template", () => {
        expect(RULES.filter(isBar).map((rule) => rule.id)).toEqual(["fsb_movie", "fsb_series", "fsb_album", "bb_movie", "bb_series", "bb_album"]);
        expect(RULES.filter((rule) => rule.decoration.iconColor && !rule.decoration.fillColor).length).toBeGreaterThan(15);
    });
});
