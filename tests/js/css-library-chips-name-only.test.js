import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A row of chips shows each item's name and nothing under it. The library list of Settings,
 * Libraries is drawn as chips in two ways: the strip over the detail when there are few
 * libraries, and the list itself once the page is narrower than 1180 pixels. In both, every
 * chip is its name alone, selected or not and All Libraries included, however much the caption
 * of the list at the left carries, such as the paths, the files, and the size after a scan, so
 * every chip is one line and the rows of chips stand evenly apart. The list at the left keeps
 * its caption.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");
const CAPTION = ".settings-master-item-caption";
const CHIPS_QUERY = /^settings-master-frame \(width < 1180px\)$/;

/**
 * Every rule of settings-shell.css whose selector ends at the caption, with the display it sets
 * and the container query it stands in.
 *
 * @returns {Array<{selector: string, display: string | undefined, query: string}>}
 */
function captionRules() {
    /** @type {Array<{selector: string, display: string | undefined, query: string}>} */
    const rules = [];
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/settings-shell.css"), "utf8")).walkRules((rule) => {
        const parent = rule.parent?.type === "atrule" ? /** @type {import("postcss").AtRule} */ (rule.parent) : null;
        for (const selector of rule.selectors) {
            if (selector.endsWith(CAPTION)) {
                let display;
                rule.walkDecls("display", (decl) => {
                    display = decl.value;
                });
                rules.push({selector, display, query: parent?.name === "container" ? parent.params : ""});
            }
        }
    });
    return rules;
}

/** @param {string} selector @returns {number[]} the selector's specificity as ids, classes, and types */
function specificity(selector) {
    const ids = (selector.match(/#[\w-]+/g) ?? []).length;
    const classes = (selector.match(/\.[\w-]+|\[[^\]]+\]|:(?!is\b|where\b|not\b)[\w-]+/g) ?? []).length;
    return [ids, classes, 0];
}

/** @param {number[]} a @param {number[]} b @returns {boolean} whether a is at least b */
const atLeast = (a, b) => a[0] > b[0] || (a[0] === b[0] && a[1] >= b[1]);

describe("a library chip", () => {
    it("draws no caption once the list is chips, and no other caption rule outranks that", () => {
        const rules = captionRules();
        const hidden = rules.filter((rule) => CHIPS_QUERY.test(rule.query) && rule.display === "none");
        expect(hidden, "the chips form hides the caption").not.toEqual([]);

        const shown = rules.filter((rule) => rule.display !== undefined && rule.display !== "none");
        for (const rule of shown) {
            expect(
                hidden.some((hide) => atLeast(specificity(hide.selector), specificity(rule.selector))),
                `${rule.selector} draws the caption on a chip`,
            ).toBe(true);
        }
    });

    it("draws no caption in the strip over the detail", () => {
        const rules = captionRules();
        const strip = rules.filter((rule) => rule.selector.startsWith(".settings-master--strip ") && rule.display === "none");
        expect(strip, "the strip hides the caption").not.toEqual([]);
        for (const rule of rules.filter((other) => other.display !== undefined && other.display !== "none")) {
            expect(strip.some((hide) => atLeast(specificity(hide.selector), specificity(rule.selector)))).toBe(true);
        }
    });

    it("keeps the selected item's caption in the list at the left, in the body text", () => {
        const selected = captionRules().find((rule) => rule.selector.includes(".settings-master-item:is(.is-active, [aria-selected=\"true\"])"));
        expect(selected).toBeDefined();
        expect(selected?.display, "the selected rule leaves where the caption shows to the form of the list").toBeUndefined();
    });
});
