import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The described form's label column narrows with its dialog, so a small dialog keeps room for
 * its fields and a large one keeps its descriptions on few lines. Setup's Add Library dialog is
 * small and described, and its fields were 210px beside a 220px label column, where the compact
 * Add Library dialog of Settings gives its fields 320px. A label column under 140px wraps a
 * description over five lines, so the small dialog stops there. At 1366 by 768 a medium dialog's form
 * is 596px wide, and Add Schedule's last row fits without a scroll once its label column is 205px or
 * more, because a narrower column wraps its longest descriptions one line more. 35% of the row gives
 * it 208px there, while Setup's fields keep 274px.
 *
 * Mirrors: web/assets/css/app/modals.css
 */
const cssDir = path.resolve("web/assets/css/app");
const parse = (name) => postcss.parse(readFileSync(path.join(cssDir, name), "utf8"));

/** The value a selector declares for a property. */
function declared(sheet, selector, prop) {
    let found = null;
    sheet.walkRules((rule) => {
        if (rule.parent?.type !== "atrule" && rule.selectors.includes(selector)) {
            rule.walkDecls(prop, (decl) => {
                found = decl.value;
            });
        }
    });
    return found;
}

/** A track size in px for a row of `rowWidth` px: a length, a percentage, or a clamp() of them. */
function trackPx(value, rowWidth) {
    const one = (part) => {
        const text = part.trim();
        if (text.endsWith("%")) {
            return rowWidth * Number(text.slice(0, -1)) / 100;
        }
        if (text.endsWith("px")) {
            return Number(text.slice(0, -2));
        }
        throw new Error(`cannot resolve ${text}`);
    };
    const clamp = value.match(/^clamp\(([^,]+),([^,]+),([^)]+)\)$/);
    if (clamp) {
        const [low, preferred, high] = clamp.slice(1).map(one);
        return Math.max(low, Math.min(preferred, high));
    }
    return one(value);
}

const modals = parse("modals.css");
const keyWidth = declared(modals, ".modal-form-grid--described", "--modal-form-key-width");
const gap = 16;

/** A form's width in each dialog size, the dialog less its body's padding, measured in the browser. */
const formWidth = {sm: 446, md: 606, lg: 866};

/** A medium dialog's form at 1366 by 768, where the dialog is narrower than its full size. */
const mediumFormAt1366 = 596;

/** The width a field takes beside the label column in a dialog of `size`. */
const fieldPx = (size) => formWidth[size] - gap - trackPx(keyWidth, formWidth[size]);

describe("described form label column", () => {
    it("gives a small dialog's fields most of its width", () => {
        expect(trackPx(keyWidth, formWidth.sm)).toBeGreaterThanOrEqual(140);
        expect(fieldPx("sm")).toBeGreaterThanOrEqual(270);
    });

    it("narrows the label column of a medium dialog", () => {
        expect(trackPx(keyWidth, formWidth.md)).toBeLessThan(220);
        expect(Math.round(trackPx(keyWidth, formWidth.md))).toBeGreaterThanOrEqual(208);
        expect(trackPx(keyWidth, formWidth.md)).toBeGreaterThan(trackPx(keyWidth, formWidth.sm));
    });

    it("keeps Add Schedule's label column wide enough at 1366 by 768 that the dialog does not scroll", () => {
        expect(trackPx(keyWidth, mediumFormAt1366)).toBeGreaterThanOrEqual(205);
    });

    it("keeps a large dialog's label column at 220px", () => {
        expect(trackPx(keyWidth, formWidth.lg)).toBe(220);
    });
});
