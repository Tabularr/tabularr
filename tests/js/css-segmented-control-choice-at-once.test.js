import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A segmented control's chosen item is white on the accent and the others are dark on white. A
 * fade between the two passes through frames where the text is as light or as dark as the
 * background, and a screenshot of Set Episode Order caught Shown as Wrong as dark text on teal in
 * one of them (491-REVIEW-OWNER-BATCH m491e item 2). The choice therefore changes at once, and
 * only the hover, whose colors read at every step, fades in.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");
const sheet = postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/segmented-control.css"), "utf8"));

/**
 * The declarations of every root rule of segmented-control.css with a selector the test matches.
 *
 * @param {(selector: string) => boolean} matches
 * @returns {Record<string, string>}
 */
function declared(matches) {
    /** @type {Record<string, string>} */
    const values = {};
    sheet.walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.some(matches)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("a segmented control's choice", () => {
    it("changes its colors at once, with no fade between chosen and not chosen", () => {
        expect(declared((selector) => selector === ".segmented-control__item").transition).toBeUndefined();
    });

    it("keeps the fade for the hover alone", () => {
        expect(declared((selector) => selector.startsWith(".segmented-control__item:hover")).transition).toBe("background 0.15s, color 0.15s");
    });
});
