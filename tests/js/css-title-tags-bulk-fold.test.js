import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The selection bar of the Title Tags panes keeps its buttons on one line: where the bar is too
 * narrow for their words, they keep only their icons, whose tooltips name them. The bar sits in a
 * pane beside the settings rail and the tag lists, so its width is not the window's, and it is a
 * container its own rules query. A connection's Imported list adds Direction and Unlink, so that
 * bar needs more width than the bar of a list of tags.
 */
const SHEET = path.resolve(import.meta.dirname, "..", "..", "web/assets/css/app/settings-title-tags-page.css");
const root = postcss.parse(readFileSync(SHEET, "utf8"));

/**
 * The declarations of the rules for a selector, at the root of the sheet.
 *
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declared(selector) {
    /** @type {Record<string, string>} */
    const values = {};
    root.each((node) => {
        if (node.type === "rule" && node.selectors.includes(selector)) {
            node.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

/**
 * The width below which a container rule hides the words selected by `selector`.
 *
 * @param {string} selector
 * @returns {number | null}
 */
function foldWidth(selector) {
    /** @type {number | null} */
    let width = null;
    root.walkAtRules("container", (rule) => {
        const match = /^ttag-bulk \(width < (\d+)px\)$/.exec(rule.params);
        rule.walkRules((inner) => {
            if (match && inner.selectors.includes(selector) && inner.nodes.some((decl) => decl.type === "decl" && decl.prop === "display" && decl.value === "none")) {
                width = Number(match[1]);
            }
        });
    });
    return width;
}

describe("the Title Tags selection bar", () => {
    it("is a container its buttons' words answer to", () => {
        const bar = declared(".ttag-bulk");
        expect(bar.container).toBe("ttag-bulk / inline-size");
    });

    it("hides its buttons' words where they would not fit on one line", () => {
        const tags = foldWidth(".ttag-bulk-label");
        const links = foldWidth(".ttag-bulk--links .ttag-bulk-label");
        expect(tags).not.toBeNull();
        expect(links).not.toBeNull();
        expect(Number(links), "a connection's bar holds two more buttons").toBeGreaterThan(Number(tags));
    });
});
