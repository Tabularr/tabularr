import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The Flags column of Edit Subtitles shows the four flags of `TrackFlag`, Forced, Default, Hearing
 * impaired (SDH), and Commentary, as one icon each on every subtitle row, lit when the flag is set.
 * The column is a fixed width of the list's grid, so it holds all four icons and the gaps between
 * them, or the last icon runs into the Format column. Chromium draws the four icons at the dialog's
 * micro text size 9.5, 12.3, 10.9, and 13.6 pixels wide, which this test rounds up to 47.
 */
const sheet = postcss.parse(readFileSync("web/assets/css/app/subtitle-manager.css", "utf8"));

const ICONS_WIDTH = 47;
const FLAG_COUNT = 4;

/**
 * The declarations of a rule, at the root of the sheet or inside the media query named.
 *
 * @param {string} selector
 * @param {string|null} media
 */
function declared(selector, media = null) {
    /** @type {Record<string, string>} */
    const values = {};
    sheet.walkRules((rule) => {
        const parent = rule.parent;
        const inPlace = media === null
            ? parent?.type === "root"
            : parent?.type === "atrule" && /** @type {import("postcss").AtRule} */ (parent).params === media;
        if (inPlace && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

/** @param {string|undefined} value */
function pixels(value) {
    expect(value).toMatch(/^\d+(\.\d+)?px$/);
    return Number.parseFloat(String(value));
}

describe("the Flags column of Edit Subtitles", () => {
    it("holds the four flags at full width", () => {
        const column = pixels(declared(".sm-modal")["--sm-col-flags"]);
        const gap = pixels(declared(".sm-ty").gap);
        expect(column).toBeGreaterThanOrEqual(ICONS_WIDTH + (FLAG_COUNT - 1) * gap);
    });

    it("holds the four flags in a window narrower than 1200 pixels", () => {
        const media = "(width < 1200px)";
        const column = pixels(declared(".sm-modal", media)["--sm-col-flags"]);
        const gap = pixels(declared(".sm-ty", media).gap ?? declared(".sm-ty").gap);
        expect(column).toBeGreaterThanOrEqual(ICONS_WIDTH + (FLAG_COUNT - 1) * gap);
    });
});
