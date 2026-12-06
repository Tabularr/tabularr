import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The Media Table's Libraries control takes at most 15 percent of the toolbar, so a long library
 * name ellipsizes in it rather than squeeze Styles, Columns, and Filters until their words run
 * over their icons. At 1,280 pixels the toolbar is full with the control at its usual width, about
 * 190 pixels, which is 15 percent of it, so a long name takes no more room than the usual one.
 */
const SHEET = path.resolve(import.meta.dirname, "..", "..", "web/assets/css/app/toolbar.css");

/**
 * The declarations of a rule inside the media query that holds the toolbar to one line.
 *
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function oneLineRule(selector) {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync(SHEET, "utf8")).walkAtRules("media", (media) => {
        if (media.params !== "(width >= 960px)") {
            return;
        }
        media.walkRules((rule) => {
            if (rule.selectors.includes(selector)) {
                rule.walkDecls((decl) => {
                    values[decl.prop] = decl.value;
                });
            }
        });
    });
    return values;
}

describe("the Media Table's Libraries control", () => {
    it("takes at most 15 percent of the toolbar while the toolbar holds one line", () => {
        expect(oneLineRule(".toolbar-right > :where(#library-preset-combo)")["max-width"]).toBe("15%");
    });
});
