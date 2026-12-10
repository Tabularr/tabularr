import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The color grid of the tag editor, the group dialog, the bulk appearance dialog, and the sync
 * settings stands its swatch groups and its Custom Color row in one box, whose gap is the gap
 * between the swatch groups. The group dialog put the grid straight into its form cell, which has
 * no gap, so Custom Color sat right under the swatches of Same in Every Theme. The box is the
 * grid's own, so every dialog that shows it gets the gap.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");

/**
 * The declarations of a root rule of title-tag-editor.css.
 *
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declared(selector) {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/title-tag-editor.css"), "utf8")).walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("the title tag color grid", () => {
    it("holds its swatch groups and its Custom Color row in one box with the groups' gap", () => {
        const view = readFileSync(path.join(ROOT, "src/Web/Views/partials/settings/tags/_color-grid.php"), "utf8");
        const markup = view.slice(view.indexOf("?>") + 2).trim();

        expect(markup.startsWith('<div class="ttag-color-picker">')).toBe(true);
        expect(markup.trimEnd().endsWith("</div>")).toBe(true);
        expect(markup.indexOf("ttag-editor-color-actions")).toBeGreaterThan(markup.indexOf("ttag-color-groups"));
        const box = declared(".ttag-color-picker");
        expect(box.display).toBe("grid");
        expect(box.gap).toBe(declared(".ttag-color-groups").gap);
    });
});
