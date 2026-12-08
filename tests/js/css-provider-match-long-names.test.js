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

/** The button component's own sheet, which holds the link button that wraps inside a sentence. */
const BUTTONS = path.resolve(import.meta.dirname, "..", "..", "web/assets/css/app/buttons.css");

/**
 * The declarations of a rule at the root of the sheet.
 *
 * @param {string} selector
 * @param {string} [sheet] The stylesheet, provider-match.css unless another is named.
 * @returns {Record<string, string>}
 */
function declared(selector, sheet = SHEET) {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync(sheet, "utf8")).walkRules((rule) => {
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

/**
 * EPISODE-MATCHING-WRONG-FILE-DIALOG item 4: the name column of a season table with columns, on a
 * card and on a series' Order tab, is as wide as an order's name of about 30 characters with its
 * Closest tag, rather than a fixed 22rem that left a wide gap before Used By. A longer name ends in
 * an ellipsis on its one line, and the Closest tag and the comparison picker's tag stay whole
 * beside it.
 */
describe("the name column of an Episode Matching season table", () => {
    it("is as wide as a name of about 30 characters with its Closest tag", () => {
        const name = declared(".pm-seasons--orders .pm-seasons__name");

        expect(name.width).toBe("calc(30ch + 4.5rem)");
        expect(name["min-width"]).toBe(name.width);
        expect(name["max-width"]).toBe(name.width);
        expect(name["white-space"]).toBe("nowrap");
    });

    it("cuts a longer name with an ellipsis on its one line and keeps the tags whole", () => {
        const line = declared(".pm-seasons__name-line");
        const label = declared(".pm-seasons__name-line > .pm-seasons__label");
        const tag = declared(".pm-seasons__name-line > small");

        expect(line.display).toBe("flex");
        expect(line["min-width"]).toBe("0");
        expect(label["min-width"]).toBe("0");
        expect(label["text-overflow"]).toBe("ellipsis");
        expect(tag.flex).toBe("none");
    });
});

/**
 * EPISODE-MATCHING-WRONG-FILE-DIALOG: a media server's line that it shows files as the wrong
 * episode, such as "Lab Plex shows 20 files as the wrong episode and 1 file as no episode.", is a
 * link button, and a button keeps its words on one line. In a panel a quarter of the card wide, the
 * line ran over the next panel (guest 1089, 2 Broke Girls), so the line wraps like the sentence it
 * stands in, in the panel and in the card's note alike.
 */
describe("a media server's line that it shows files as the wrong episode", () => {
    it("wraps like the sentence it stands in", () => {
        const line = declared(".btn--inline", BUTTONS);

        expect(line.display).toBe("inline");
        expect(line["white-space"]).toBe("normal");
        expect(line["text-align"]).toBe("start");
    });
});
