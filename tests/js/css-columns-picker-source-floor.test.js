import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The column box of the Filter Preset Builder shortens its source first, such as "File › ", so the
 * column's name keeps its end. Firefox draws no ellipsis in a box too narrow for one letter and the
 * ellipsis together, and clipped "File › " to "Fil" beside "File Extension" at 1024 px, where
 * Chromium drew "F…". The source therefore keeps at least 1.5 em, the width of one letter and the
 * ellipsis, so it reads as cut in every browser.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");

/**
 * The declarations of every root rule of columns-picker.css that names the selector.
 *
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declared(selector) {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/columns-picker.css"), "utf8")).walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("the column box's source", () => {
    it("keeps the width of one letter and an ellipsis while it shortens first", () => {
        const source = declared(".columns-picker-trigger-source");

        expect(source["min-width"]).toBe("1.5em");
        expect(source["text-overflow"]).toBe("ellipsis");
        expect(source.flex).toBe("0 10000 auto");
    });
});
