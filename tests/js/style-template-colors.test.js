import fs from "node:fs";
import path from "node:path";
import {describe, expect, it} from "vitest";
import {color, ICON_MINIMUM, iconSelectedToken, loadThemes, ratio, rowGrounds, srgb, substitute} from "../../tools/css-tone-contrast.mjs";
import {DEFAULT_SCALE} from "../../web/assets/js/app/style-display.js";

// Every style template a person can pick in the Style Preset Builder draws its marks so they stand
// out on a row in every theme: an icon, a meter's lit segments, and stars at 3 to 1 against the
// row, as WCAG asks of a graphic that carries meaning. On a selected row the stars and a meter take
// each color's selected shade, as app/grid-cells draws them, so they are measured there too. The colors are measured from the theme
// stylesheets, the way style-decorations.css and StyleScale paint them, so a retuned theme or a
// changed template is measured as it is written. tabularr-default-colors.test.js measures the text
// and the bars of Tabularr Default as well.

const ROOT = path.resolve(import.meta.dirname, "..", "..");
const {themes} = loadThemes(ROOT);
const DIRECTORY = path.join(ROOT, "web/assets/templates/style");
const TEMPLATES = fs.readdirSync(DIRECTORY).filter((file) => file.endsWith(".json")).sort().map((file) => ({
    name: path.basename(file, ".json"),
    rules: JSON.parse(fs.readFileSync(path.join(DIRECTORY, file), "utf8")).config.styles,
}));

/** A stored color as CSS, as StoredColor::css() writes it. */
const css = (stored) => (stored.startsWith("#") ? stored : `var(--${stored})`);

/** Whether a rule draws an icon in its icon color on the row, rather than an automatic icon or on a fill. */
const drawsIcon = (rule) => {
    const {icon, iconColor, display, fillColor} = rule.decoration;
    return Boolean(iconColor && icon && !icon.startsWith("auto:") && !display && !fillColor);
};

/** The segment steps StyleScale lights a meter at, from empty to full, which are the colors it can take. */
const METER_PERCENTS = [0, 20, 40, 60, 80, 100];

/** The color of a scale at a percent, as StyleScale::color() mixes it. */
function scaleColor(scale, percent) {
    const position = percent / 100 * (scale.length - 1);
    const span = Math.min(Math.floor(position), scale.length - 2);
    const share = Math.round((position - span) * 100);
    if (share === 0) {
        return css(scale[span]);
    }
    if (share === 100) {
        return css(scale[span + 1]);
    }
    return `color-mix(in oklch, ${css(scale[span + 1])} ${share}%, ${css(scale[span])})`;
}

describe("style templates", () => {
    for (const [themeName, theme] of Object.entries(themes)) {
        const resolve = (value) => color(substitute(value, theme));
        const row = srgb(resolve("var(--table-bg)"));
        const onRow = (value) => ratio(srgb(resolve(value)), row);
        const selectedRows = rowGrounds(resolve).filter((ground) => ground.name === "selected row" || ground.name === "hovered selected row");
        // Each color in its selected shade where the theme has one, which is what the fallback in
        // iconColorCss() leaves the browser to paint.
        const shaded = (value) => value.replace(/var\(--([a-z0-9-]+)\)/g, (whole, name) => (theme[iconSelectedToken(name)] === undefined ? whole : `var(${iconSelectedToken(name)})`));
        const onSelected = (value) => selectedRows.map(({name, ground}) => ({name, contrast: ratio(srgb(resolve(shaded(value))), ground)}));

        for (const {name, rules} of TEMPLATES) {
            for (const rule of rules.filter(drawsIcon)) {
                it(`${name} ${rule.id}: the ${rule.decoration.iconColor} icon stands out on a row in the ${themeName} theme`, () => {
                    expect(onRow(css(rule.decoration.iconColor))).toBeGreaterThanOrEqual(ICON_MINIMUM);
                });
            }
            for (const rule of rules.filter((each) => each.decoration.display?.as === "meter" && each.decoration.display.scale)) {
                it(`${name} ${rule.id}: every lit segment of the meter stands out on a row in the ${themeName} theme`, () => {
                    for (const percent of METER_PERCENTS) {
                        expect(onRow(scaleColor(rule.decoration.display.scale, percent)), `at ${percent}%`).toBeGreaterThanOrEqual(ICON_MINIMUM);
                    }
                });
                it(`${name} ${rule.id}: every lit segment of the meter stands out on a selected row in the ${themeName} theme`, () => {
                    for (const percent of METER_PERCENTS) {
                        for (const {name: where, contrast} of onSelected(scaleColor(rule.decoration.display.scale, percent))) {
                            expect(contrast, `at ${percent}% on a ${where}`).toBeGreaterThanOrEqual(ICON_MINIMUM);
                        }
                    }
                });
            }
            for (const rule of rules.filter((each) => each.decoration.display?.as === "stars")) {
                it(`${name} ${rule.id}: the stars stand out on a row in the ${themeName} theme`, () => {
                    expect(onRow(css(rule.decoration.display.color || "accent2-icon"))).toBeGreaterThanOrEqual(ICON_MINIMUM);
                });
                it(`${name} ${rule.id}: the stars stand out on a selected row in the ${themeName} theme`, () => {
                    for (const {name: where, contrast} of onSelected(css(rule.decoration.display.color || "accent2-icon"))) {
                        expect(contrast, `on a ${where}`).toBeGreaterThanOrEqual(ICON_MINIMUM);
                    }
                });
            }
        }

        // A meter or bar a person colors by a scale in the Style Preset Builder starts with
        // DEFAULT_SCALE, so a new meter stands out on a row as the templates' meters do.
        it(`the scale a new meter starts with in the builder stands out on a row and a selected row in the ${themeName} theme`, () => {
            for (const percent of METER_PERCENTS) {
                expect(onRow(scaleColor(DEFAULT_SCALE, percent)), `at ${percent}%`).toBeGreaterThanOrEqual(ICON_MINIMUM);
                for (const {name: where, contrast} of onSelected(scaleColor(DEFAULT_SCALE, percent))) {
                    expect(contrast, `at ${percent}% on a ${where}`).toBeGreaterThanOrEqual(ICON_MINIMUM);
                }
            }
        });
    }

    it("starts a new meter in the builder with the scale the templates' meters draw", () => {
        const scales = TEMPLATES.flatMap(({rules}) => rules.filter((rule) => rule.decoration.display?.as === "meter" && rule.decoration.display.scale?.length === 3))
            .map((rule) => rule.decoration.display.scale);
        expect(scales.length).toBeGreaterThan(0);
        for (const scale of scales) {
            expect(DEFAULT_SCALE).toEqual(scale);
        }
    });

    it("measures the icons, meters, and stars of every template", () => {
        expect(TEMPLATES.length).toBeGreaterThan(60);
        expect(TEMPLATES.flatMap(({rules}) => rules.filter(drawsIcon)).length).toBeGreaterThan(200);
        expect(TEMPLATES.flatMap(({name, rules}) => rules.filter((rule) => rule.decoration.display?.as === "meter").map((rule) => `${name} ${rule.id}`)))
            .toEqual(["collection-health cm", "completion-meter cm", "essentials cm", "match-score-meter msm", "tabularr-default cm", "tabularr-default msm"]);
    });

    it("mixes a scale as StyleScale does", () => {
        const scale = ["style-red", "warning-icon", "style-green"];
        expect(METER_PERCENTS.map((percent) => scaleColor(scale, percent))).toEqual([
            "var(--style-red)",
            "color-mix(in oklch, var(--warning-icon) 40%, var(--style-red))",
            "color-mix(in oklch, var(--warning-icon) 80%, var(--style-red))",
            "color-mix(in oklch, var(--style-green) 20%, var(--warning-icon))",
            "color-mix(in oklch, var(--style-green) 60%, var(--warning-icon))",
            "var(--style-green)",
        ]);
    });
});
