import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * Below 960 pixels a row of New Subtitles writes a subtitle's language and its file name on one
 * line. A file named differently from its video writes the whole file name there, so the language
 * keeps its width and the file name is what gets cut, which its tooltip and its copy button still
 * give whole.
 */
const sheet = postcss.parse(readFileSync("web/assets/css/app/new-subtitles.css", "utf8"));

/**
 * The declarations of a rule inside the media query given.
 *
 * @param {string} selector
 * @param {string} media
 */
function declared(selector, media) {
    /** @type {Record<string, string>} */
    const values = {};
    sheet.walkRules((rule) => {
        const parent = rule.parent;
        if (parent?.type === "atrule" && /** @type {import("postcss").AtRule} */ (parent).params === media && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("the language and the file name of a row of New Subtitles below 960 pixels", () => {
    const narrow = "(width < 960px)";

    it("keeps the language whole", () => {
        expect(declared(".ns-lang", narrow).flex).toBe("none");
    });

    it("cuts the file name, which takes the rest of the line", () => {
        expect(declared(".ns-subtitle-detail", narrow)["min-width"]).toBe("0");
    });

    // The language starts with its flag, and a box of flex items takes its baseline from its first
    // item, so lined up by baseline the file name stood level with the flag's bottom edge, a few
    // pixels below the language. Centered, the two lines of text, of one size, share one line.
    it("puts the language and the file name on one line", () => {
        expect(declared(".ns-subtitle", narrow)["align-items"]).toBe("center");
    });
});
