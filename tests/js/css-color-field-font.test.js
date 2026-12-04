import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The color field of the color menus holds a theme color's name far more often than a hex code,
 * so it is set in the interface font, where the longest name, "amber (warning text)", fits the
 * 140-pixel field of a style's color menu without scrolling. In the code font it ran 8 pixels past
 * the field, and "gray (neutral text)" and "teal (success text)" 1 pixel each. Digits keep one
 * width, so a hex code still lines up as the person types it.
 *
 * Mirrors: web/assets/css/app/color-picker.css
 */
const sheet = postcss.parse(readFileSync(path.resolve("web/assets/css/app/color-picker.css"), "utf8"));

/** The value a selector declares for a property. */
function declared(selector, prop) {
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

describe("color field", () => {
    it("sets a color's name in the interface font", () => {
        expect(declared(".color-hex-row .color-hex-input", "font-family")).toBe("var(--font-ui)");
    });

    it("keeps the digits of a hex code one width", () => {
        expect(declared(".color-hex-row .color-hex-input", "font-variant-numeric")).toBe("tabular-nums");
    });
});
