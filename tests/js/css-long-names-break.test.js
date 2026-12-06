import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A name with no space in it, such as a library named with 300 letters, breaks inside the box
 * that shows it, as the Media Table's toolbar does, rather than running off the box and the page.
 * Each box here shows a library or folder name a person chose: every empty state, among them the
 * empty Media Table's message, the library chips at the top of the Libraries page, and a
 * library's group row in the list of paths under All Libraries.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");

/** @param {string} name @param {string} selector @returns {Record<string, string>} */
function declared(name, selector) {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app", name), "utf8")).walkRules((rule) => {
        if (rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("a long name with no space", () => {
    it.each([
        ["empty-state.css", ".empty-state"],
        ["settings-shell.css", ".settings-master-item-name"],
        ["settings-libraries.css", ".library-detail-open"],
    ])("breaks anywhere inside %s %s", (sheet, selector) => {
        expect(declared(sheet, selector)["overflow-wrap"]).toBe("anywhere");
    });
});
