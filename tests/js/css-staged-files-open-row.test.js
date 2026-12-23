import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The open row of Staged Files and its panel are drawn as one block: the accent line runs down the
 * whole item, and an edge and a gap below the panel say where it ends. Nothing in the rule moves what
 * the row holds, and a checked row keeps its own background while it is open.
 */
const root = postcss.parse(readFileSync("web/assets/css/app/staged-files.css", "utf8"));

/** @param {string} selector @returns {Record<string, string>} the declarations of its rule outside any media query */
function declared(selector) {
    /** @type {Record<string, string>} */
    const found = {};
    root.walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((declaration) => {
                found[declaration.prop] = declaration.value;
            });
        }
    });
    return found;
}

describe("the open row of Staged Files", () => {
    it("has the accent line down its left side, from the top of the row to the foot of the panel", () => {
        expect(declared(".sf-item.is-open").position).toBe("relative");
        expect(declared(".sf-item.is-open::before")).toMatchObject({
            content: '""', position: "absolute", top: "0", bottom: "0", left: "0", width: "3px", background: "var(--accent)", "pointer-events": "none",
        });
    });

    it("ends with an edge and a gap, and moves nothing in the row", () => {
        const open = declared(".sf-item.is-open");
        expect(Object.keys(open).sort()).toEqual(["border-bottom", "margin-bottom", "position"]);
        expect(open["border-bottom"]).toBe("1px solid var(--border)");
        expect(open["margin-bottom"]).toMatch(/^var\(--space-\d+\)$/);
    });

    it("leaves a checked row its own background", () => {
        expect(declared(".sf-item.is-open:not(.is-selected) > .sf-row").background).toBe("var(--bg-hover)");
        expect(declared(".sf-item.is-open > .sf-row")).toEqual({});
    });
});
