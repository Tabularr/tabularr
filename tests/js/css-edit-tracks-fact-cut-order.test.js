import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * An Edit Tracks row lists its facts, such as 7.1, 48 kHz, 24-bit, and TrueHD Atmos, as fitting
 * badges, and a narrow dialog cuts them from the end. Flex takes from every badge at once, in
 * proportion to its flex-shrink times its width, so each of the last badges has a share at least
 * 100,000 times the share of the one before it. With less, the facts before the long last one
 * each lose a sliver of a pixel and show an ellipsis, as "7…" for 7.1 did at 780 pixels.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");
const SHEET = path.join(ROOT, "web/assets/css/app/edit-tracks.css");

/**
 * The flex-shrink a rule at the root of edit-tracks.css gives the selector, or 1, the default.
 *
 * @param {string} selector
 * @returns {number}
 */
function shrink(selector) {
    let value = 1;
    postcss.parse(readFileSync(SHEET, "utf8")).walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls("flex-shrink", (decl) => {
                value = Number(decl.value);
            });
        }
    });
    return value;
}

describe("an Edit Tracks row's facts", () => {
    it("are cut from the end, each of the last ones only once the one after it is at its narrowest", () => {
        const shares = [
            shrink(".et-spec > .badge:nth-last-child(4)"),
            shrink(".et-spec > .badge:nth-last-child(3)"),
            shrink(".et-spec > .badge:nth-last-child(2)"),
            shrink(".et-spec > .badge:last-child"),
        ];
        for (let i = 1; i < shares.length; i++) {
            expect(shares[i] / shares[i - 1], `the share of the badge ${shares.length - i} from the end`).toBeGreaterThanOrEqual(1e5);
        }
    });
});
