import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * Every heading of the side list on Settings, Title Tags, such as Connections, Media Panel,
 * Automation, and Groups, stands the same distance under the item above it. Groups carries the
 * New Group button at its right end, and the button changes nothing but that end: the heading
 * keeps the padding of every other heading, and the button's own height adds nothing to the
 * heading's line. The rules live in the stylesheet tools/css-ownership.json gives the `ttag`
 * classes.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");
const CSS = path.join(ROOT, "web/assets/css/app");

/**
 * @param {string} file
 * @returns {Array<{selector: string, decls: Record<string, string>, query: string}>}
 */
function rules(file) {
    /** @type {Array<{selector: string, decls: Record<string, string>, query: string}>} */
    const found = [];
    postcss.parse(readFileSync(path.join(CSS, file), "utf8")).walkRules((rule) => {
        /** @type {Record<string, string>} */
        const decls = {};
        rule.walkDecls((decl) => {
            decls[decl.prop] = decl.value;
        });
        const parent = rule.parent?.type === "atrule" ? /** @type {import("postcss").AtRule} */ (rule.parent).params : "";
        for (const selector of rule.selectors) {
            found.push({selector, decls, query: parent});
        }
    });
    return found;
}

const PAGE = "settings-title-tags-page.css";

describe("the headings of the Title Tags side list", () => {
    it("are styled in the stylesheet that owns the ttag classes", () => {
        const ownership = JSON.parse(readFileSync(path.join(ROOT, "tools/css-ownership.json"), "utf8"));
        expect(ownership.files[PAGE].owns).toContain("ttag");
        const elsewhere = rules("title-tag-editor.css").filter((rule) => /\.ttag-nav-(?:heading|add)\b/.test(rule.selector));
        expect(elsewhere.map((rule) => rule.selector)).toEqual([]);
    });

    it("give the heading with the New Group button the padding of every other heading", () => {
        const action = rules(PAGE).filter((rule) => rule.selector.includes(".ttag-nav-heading--action"));
        expect(action, "the heading with a button is laid out as a row").not.toEqual([]);
        for (const rule of action) {
            const padding = Object.keys(rule.decls).filter((prop) => prop.startsWith("padding"));
            expect(padding, `${rule.selector} keeps the padding of .ttag-nav-heading`).toEqual([]);
        }
    });

    it("let the New Group button add nothing to the height of its heading", () => {
        const add = rules(PAGE).filter((rule) => rule.selector === ".ttag-nav-add" && rule.query === "");
        expect(add).toHaveLength(1);
        expect(add[0].decls["margin-block"]).toBe("calc(var(--ctl-height-xs) / -2)");
    });
});
