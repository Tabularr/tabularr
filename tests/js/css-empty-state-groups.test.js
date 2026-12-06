import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * An empty state sets its vertical spacing only through the gap between its groups: the picture
 * or the icon, the heading with the line under it, the filter chips, and the buttons. No piece
 * carries a margin of its own, because a margin added to a gap spaced the pieces apart by hand,
 * and equal gaps between the heading and its line floated the line away from the heading it
 * explains. Inside the heading's group the line keeps its own small space under the heading.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");

/**
 * Every declaration of the rules whose selector list holds `selector`, in source order.
 *
 * @param {string} name
 * @param {string} selector
 * @returns {Record<string, string>}
 */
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

/** @param {Record<string, string>} values @returns {string[]} */
const margins = (values) => Object.keys(values).filter((prop) => prop.startsWith("margin") && values[prop] !== "0");

describe("the groups of an empty state", () => {
    it("are spaced apart by one gap of the box", () => {
        expect(declared("empty-state.css", ".empty-state").gap).toBe("var(--space-8)");
        expect(declared("empty-state.css", ".empty-state--lg").gap).toBeUndefined();
    });

    it("keep the heading and the line under it together, with the line's own small space", () => {
        const text = declared("empty-state.css", ".empty-state__text");
        expect(text.display).toBe("flex");
        expect(text["flex-direction"]).toBe("column");
        expect(text.gap).toBeUndefined();
        expect(declared("empty-state.css", ".empty-state__hint").margin).toBe("var(--space-2) 0 0");
    });

    it("carry no margin of their own", () => {
        for (const [sheet, selector] of [
            ["empty-state.css", ".empty-state__icon"],
            ["empty-state.css", ".empty-state__actions"],
            ["empty-state.css", ".empty-state__art"],
            ["empty-state.css", ".empty-state--lg .empty-state__art"],
            ["table.css", ".media-table-overlay-start"],
            ["table.css", ".media-table-overlay-filters"],
            ["new-subtitles.css", ".ns-empty-action"],
        ]) {
            expect(margins(declared(sheet, selector)), `${sheet} ${selector}`).toEqual([]);
        }
    });

    it("let the filter chips wrap with no gap between their rows", () => {
        expect(declared("table.css", ".media-table-overlay-filters").gap).toBe("0 var(--space-2)");
    });
});
