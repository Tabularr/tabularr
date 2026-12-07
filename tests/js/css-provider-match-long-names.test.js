import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A provider's record name of any length stays inside its card on Metadata Matches. The name
 * stands in a flex row beside Edit on TMDB or Edit on TVDB, both in the list of candidates and in
 * the card Confirm draws, and a flex item never shrinks below its longest word unless it is
 * allowed to, so a name with no spaces would run past the card and give the page a sideways
 * scrollbar. STYLE_GUIDELINES "Hard invariants (all supported widths)" holds the rule that nothing
 * bleeds outside its container.
 */
const SHEET = path.resolve(import.meta.dirname, "..", "..", "web/assets/css/app/provider-match.css");

/**
 * The declarations of a rule at the root of the sheet.
 *
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declared(selector) {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync(SHEET, "utf8")).walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("a provider's record name on Metadata Matches", () => {
    it("shrinks with its card and breaks a word with no spaces, so it never runs past the card", () => {
        const title = declared(".pm-candidate-title");

        expect(title["min-width"]).toBe("0");
        expect(title["overflow-wrap"]).toBe("anywhere");
    });
});

describe("an episode order's name in a way out on Episode Matching", () => {
    it("breaks a word with no spaces in the way's heading, so the heading never runs under its buttons or past the card", () => {
        const name = declared(".pm-way__name");

        expect(name["overflow-wrap"]).toBe("anywhere");
    });
});
