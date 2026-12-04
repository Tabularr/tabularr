/**
 * Tests the shared icon Advanced-field validation.
 *
 * Mirrors: web/assets/js/app/icon-picker-validation.js
 */

import {readFileSync} from "node:fs";
import {describe, expect, it} from "vitest";
import {
    FONT_AWESOME_CLASS_ERROR,
    FONT_AWESOME_ONLY_ERROR,
    ICON_COLOR_SUFFIX_ERROR,
    STYLE_SPEC_ERROR,
    advancedIconError,
    hasIconColorSuffix,
    isDrawableIcon,
    isOtherIconFamilySpec,
    isValidStyleIconSpec,
} from "app/icon-picker-validation";

describe("icon picker validation", () => {
    it("detects the retired -#hex color suffix and a bare trailing hex", () => {
        expect(hasIconColorSuffix("fa-star-#ff6600")).toBe(true);
        expect(hasIconColorSuffix("md-home-#2196f3")).toBe(true);
        expect(hasIconColorSuffix("fa-star#ff6600")).toBe(true);
        expect(hasIconColorSuffix("fa-star")).toBe(false);
        expect(hasIconColorSuffix("fa-hashtag")).toBe(false);
    });

    it("recognizes style-builder families the Font Awesome picker does not accept", () => {
        expect(isOtherIconFamilySpec("md-home")).toBe(true);
        expect(isOtherIconFamilySpec("solar-wi-fi-low-bold")).toBe(true);
        expect(isOtherIconFamilySpec("utf:★")).toBe(true);
        expect(isOtherIconFamilySpec("sh-folder")).toBe(true);
        expect(isOtherIconFamilySpec("fa-shield")).toBe(false);
        expect(isOtherIconFamilySpec("fa-star")).toBe(false);
    });

    it("rejects a color suffix on a style spec that would otherwise be valid", () => {
        expect(isValidStyleIconSpec("fa-star")).toBe(true);
        expect(isValidStyleIconSpec("md-home")).toBe(true);
        expect(isValidStyleIconSpec("utf:★")).toBe(true);
        expect(isValidStyleIconSpec("fa-star-#ff6600")).toBe(false);
        expect(isValidStyleIconSpec("md-home-#2196f3")).toBe(false);
    });

    it("explains a color suffix instead of treating it as a bad class name", () => {
        expect(advancedIconError("fa-star-#ff6600", "font-awesome-solid"))
            .toBe(ICON_COLOR_SUFFIX_ERROR);
        expect(advancedIconError("fa-star-#ff6600", "style"))
            .toBe(ICON_COLOR_SUFFIX_ERROR);
        expect(advancedIconError("md-home-#2196f3", "style"))
            .toBe(ICON_COLOR_SUFFIX_ERROR);
    });

    it("tells a Font Awesome-only host that other families belong in the style builder", () => {
        expect(advancedIconError("md-home", "font-awesome-solid"))
            .toBe(FONT_AWESOME_ONLY_ERROR);
        expect(advancedIconError("solar-wi-fi-low-bold", "font-awesome-solid"))
            .toBe(FONT_AWESOME_ONLY_ERROR);
        expect(advancedIconError("utf:★", "font-awesome-solid"))
            .toBe(FONT_AWESOME_ONLY_ERROR);
        expect(advancedIconError("not-an-icon", "font-awesome-solid"))
            .toBe(FONT_AWESOME_CLASS_ERROR);
        expect(advancedIconError("fa-shield", "font-awesome-solid")).toBeNull();
    });

    it("still accepts every supported style format without a color suffix", () => {
        for (const spec of ["utf:★", "sh-folder", "fa-shield", "solar-wi-fi-low-bold"]) {
            expect(advancedIconError(spec, "style")).toBeNull();
        }
        expect(advancedIconError("anything goes!", "style")).toBe(STYLE_SPEC_ERROR);
    });

    // StyleIconTest.php reads the same fixture, so a page and the builder draw the same icons.
    it("reads a stored icon as the server does", () => {
        const cases = JSON.parse(readFileSync("tests/Fixtures/style-icon-cases.json", "utf8"));
        expect(cases.icons.length).toBeGreaterThan(20);
        for (const icon of cases.icons) {
            expect(isDrawableIcon(icon), icon).toBe(true);
        }
        expect(cases.none.length).toBeGreaterThan(20);
        for (const text of cases.none.filter((entry) => entry === entry.trim())) {
            expect(isDrawableIcon(text), JSON.stringify(text)).toBe(false);
        }
    });

    it("refuses a symbol nobody can see or that stacks marks", () => {
        for (const spec of ["utf:\u202E", "utf:\u200B", "utf:\u3164", "utf:a\u0335\u0335\u0335\u0335"]) {
            expect(advancedIconError(spec, "style")).toBe(STYLE_SPEC_ERROR);
        }
    });
});
