import {existsSync, readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";
import {color, loadThemes, MINIMUM, ratio, srgb, substitute} from "../../tools/css-tone-contrast.mjs";

/**
 * The alert chip, which `badge.css` holds beside the badge, draws every chip and every button of
 * the Alerts column of New Subtitles and of the strip of Edit Subtitles. A chip and a button share
 * one height, one inline padding, one font size, and one line height, so a line of them is as tall
 * as each of them and a cell that wraps lines its second line up with its first. Only a chip that
 * opens something takes a hover, which is a button's own, and a focus ring shows only for the
 * keyboard's focus.
 */
const ALERT_CHIP = "web/assets/css/app/badge.css";
const NEW_SUBTITLES = "web/assets/css/app/new-subtitles.css";
const TONED = ".btn.alert-chip-action--opens";
const TONED_HOVER = '.btn.alert-chip-action--opens:hover:not(:disabled, [aria-disabled="true"])';
const WASH = "linear-gradient(var(--alert-chip-wash, transparent), var(--alert-chip-wash, transparent))";

/** @param {string} file */
function sheetOf(file) {
    return postcss.parse(existsSync(file) ? readFileSync(file, "utf8") : "");
}

/**
 * The declarations of every rule whose selector list holds the selector, the later ones winning.
 *
 * @param {import("postcss").Root} sheet
 * @param {string} selector
 */
function declared(sheet, selector) {
    /** @type {Record<string, string>} */
    const values = {};
    sheet.walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

/** @param {import("postcss").Root} sheet */
function selectors(sheet) {
    /** @type {string[]} */
    const found = [];
    sheet.walkRules((rule) => {
        found.push(...rule.selectors);
    });
    return found;
}

describe("the alert chip", () => {
    const sheet = sheetOf(ALERT_CHIP);

    it("gives a chip and a button one height, one padding, one font size, and one line height", () => {
        const chip = declared(sheet, ".badge.alert-chip");
        const action = declared(sheet, ".btn.alert-chip-action");
        for (const property of ["height", "min-height", "padding", "font-size", "line-height", "gap"]) {
            expect(chip[property], property).toBeDefined();
            expect(action[property], property).toBe(chip[property]);
        }
        expect(chip["min-height"]).toBe("var(--ctl-height-xs)");
        expect(chip.height).toBe("auto");
    });

    it("draws a button with a button's corner and a chip with a pill's, so each reads as what it is", () => {
        expect(declared(sheet, ".btn.alert-chip-action")["border-radius"]).toBe("var(--radius-md)");
        expect(declared(sheet, ".badge.alert-chip")["border-radius"]).toBeUndefined();
    });

    it("lets a chip's label wrap inside the chip in a column narrower than the label", () => {
        const chip = declared(sheet, ".badge.alert-chip");
        expect(chip["white-space"]).toBe("normal");
        expect(chip["max-width"]).toBe("100%");
    });

    it("gives a chip no hover, because a chip only reports, and only an alert that is a button its hover", () => {
        const hovers = selectors(sheet).filter((selector) => selector.includes("alert-chip") && selector.includes(":hover"));
        expect(hovers).toEqual([TONED_HOVER]);
    });

    it("draws an alert that does something when clicked as a button in its tone", () => {
        // The button keeps the corner of `.btn.alert-chip-action` and the base button's hover,
        // focus, and keyboard states, and lays its tone's wash over the fill at rest and under the pointer.
        expect(declared(sheet, TONED)["border-radius"]).toBeUndefined();
        expect(declared(sheet, TONED)["background-image"]).toBe(WASH);
        expect(declared(sheet, TONED_HOVER)["background-image"]).toBe(WASH);
        expect(declared(sheet, TONED)["white-space"]).toBe("normal");
        expect(declared(sheet, TONED)["max-width"]).toBe("100%");
        for (const tone of ["accent", "info", "success", "warning", "danger"]) {
            const toned = declared(sheet, `.alert-chip-action--${tone}`);
            expect(toned["--ctl-text"], tone).toBe(`var(--${tone}-text)`);
            expect(toned["--ctl-text-hover"], tone).toBe(`var(--${tone}-text)`);
            expect(toned["--ctl-border"], tone).toBe(`var(--${tone}-border)`);
            expect(toned["--alert-chip-wash"], tone).toBe(`var(--${tone}-bg)`);
        }
        expect(declared(sheet, ".alert-chip-action--muted")["--ctl-text"]).toBe("var(--text-muted)");
    });

    it("draws a focus ring only for the keyboard's focus, as a button does", () => {
        const focused = selectors(sheet).filter((selector) => selector.includes("alert-chip") && selector.includes(":focus"));
        expect(focused).toEqual([".alert-chip:focus-visible"]);
        expect(declared(sheet, ".alert-chip:focus-visible")["box-shadow"]).toBe("var(--ctl-focus-shadow)");
    });
});

/**
 * A check against the speech that found nothing to change, such as No sync found, is drawn faded
 * on a row of New Subtitles: its text and its edge are lighter than a plain button's, so it does
 * not read as Sync to Audio beside it. It stays a button a person clicks, with a button's fill,
 * pointer, and hover, so it never looks like an off button, and its text reads at the 4.5 to 1 the
 * style guide asks of text, at rest and under the pointer, in every theme.
 */
describe("the faded alert", () => {
    const sheet = sheetOf(ALERT_CHIP);
    const faded = declared(sheet, ".alert-chip-action--faded");
    const loaded = loadThemes(path.resolve(import.meta.dirname, "..", ".."));
    const drawn = (value, theme) => srgb(color(substitute(value, theme)));

    it("draws its text and its edge lighter, and keeps a button's fill, pointer, and hover", () => {
        expect(faded["--ctl-text"]).toBe("var(--ctl-faded-text)");
        expect(faded["--ctl-border"]).toBe("var(--ctl-faded-border)");
        for (const property of ["--ctl-bg", "--ctl-text-hover", "--ctl-border-hover", "background", "background-color", "cursor", "opacity", "pointer-events"]) {
            expect(faded[property], property).toBeUndefined();
        }
    });

    for (const [name, theme] of Object.entries(loaded.themes)) {
        it(`reads at ${MINIMUM} to 1, with its text and its edge lighter than a button's, in the ${name} theme`, () => {
            const fill = drawn("var(--ctl-bg)", theme);
            const text = drawn(substitute(faded["--ctl-text"] ?? "var(--text)", theme), theme);
            expect(ratio(text, fill)).toBeGreaterThanOrEqual(MINIMUM);
            expect(ratio(text, fill)).toBeLessThan(ratio(drawn("var(--ctl-text)", theme), fill));
            // The edge is lighter than a button's, and still drawn apart from the button's fill.
            const edge = ratio(drawn(substitute(faded["--ctl-border"] ?? "var(--ctl-border)", theme), theme), fill);
            expect(edge).toBeLessThan(ratio(drawn("var(--ctl-border)", theme), fill));
            expect(edge).toBeGreaterThan(1.15);
            expect(ratio(drawn("var(--ctl-text-hover)", theme), drawn("var(--ctl-bg-hover)", theme))).toBeGreaterThanOrEqual(MINIMUM);
        });
    }
});

describe("the New Subtitles alerts", () => {
    const sheet = sheetOf(NEW_SUBTITLES);

    it("leave the chips and their hover to the alert chip", () => {
        const own = selectors(sheet).filter((selector) => /\.ns-alert\b(?!s)|\.ns-opens-step/u.test(selector));
        expect(own).toEqual([]);
    });

    it("center every line of the row's cell and of the strip, so a wrapped line lines up with the first", () => {
        for (const selector of [".ns-alerts", ".ns-strip-alerts"]) {
            expect(declared(sheet, selector)["flex-wrap"], selector).toBe("wrap");
            expect(declared(sheet, selector)["align-items"], selector).toBe("center");
        }
    });
});
