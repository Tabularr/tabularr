import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The bar of Reorder Files, which holds the sentence and Auto Match by Title, keeps a gap from the
 * list under it. The gap once came from a rule for a list right after the bar, and it was gone once
 * the page put a hidden element between the two, so the button looked cut off over a scrolled list.
 * The gap is the bar's own, whatever comes after it.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");
const css = postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/episode-orders.css"), "utf8"));

describe("the bar of Reorder Files", () => {
    it("gives the gap to the list itself", () => {
        /** @type {Record<string, string>} */
        const bar = {};
        css.walkRules((rule) => {
            if (rule.parent?.type === "root" && rule.selectors.includes(".eo-reorder__intro")) {
                rule.walkDecls((decl) => {
                    bar[decl.prop] = decl.value;
                });
            }
        });

        expect(bar["margin-bottom"]).toBe("var(--space-6)");
    });

    it("takes no gap from the element after the bar", () => {
        /** @type {string[]} */
        const following = [];
        css.walkRules((rule) => {
            following.push(...rule.selectors.filter((selector) => /\.eo-reorder__intro\s*[+~]/.test(selector)));
        });

        expect(following).toEqual([]);
    });
});
