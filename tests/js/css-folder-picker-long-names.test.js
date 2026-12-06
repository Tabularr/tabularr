import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A library or folder name of any length stays inside the folder picker. The note after a path
 * that names its library takes at most half the row and ends in an ellipsis, so the folder's own
 * name keeps its room; a crumb and the line under the list break a name with no spaces; the
 * line under the list stops at two lines, whose title holds the whole sentence; and Select All
 * keeps its width beside that line, so Clear and Select All stay in view.
 */
const SHEET = path.resolve(import.meta.dirname, "..", "..", "web/assets/css/app/folder-picker.css");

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

describe("the folder picker with a long name", () => {
    it("cuts the note after a path at half the row, with an ellipsis", () => {
        const meta = declared(".folder-picker__row-meta");

        expect(meta["flex-shrink"] ?? "1").not.toBe("0");
        expect(meta["max-width"]).toBe("50%");
        expect(meta["min-width"]).toBe("0");
        expect(meta.overflow).toBe("hidden");
        expect(meta["text-overflow"]).toBe("ellipsis");
    });

    it("breaks a crumb's name with no spaces", () => {
        const crumb = declared(".folder-picker__crumb");

        expect(crumb["overflow-wrap"]).toBe("anywhere");
        expect(crumb["min-width"]).toBe("0");
    });

    it("breaks the line under the list and keeps Select All beside it", () => {
        expect(declared(".folder-picker__selected-count")["overflow-wrap"]).toBe("anywhere");
        expect(declared(".folder-picker__select-all").flex).toBe("none");
    });

    it("holds the line under the list to two lines, so the list keeps its rows in a small window", () => {
        const count = declared(".folder-picker__selected-count");

        expect(count["-webkit-line-clamp"]).toBe("2");
        expect(count["line-clamp"]).toBe("2");
        expect(count.overflow).toBe("hidden");
    });
});
