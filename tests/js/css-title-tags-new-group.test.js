import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The New Group button at the end of the Groups heading on the Title Tags page is a plain + with
 * no border at rest, like the list's own icons, and its glyph ends where the counts below it end.
 * The counts are right-aligned text, so the button's box is pulled past the heading's edge by the
 * room around its glyph, and the glyph's right edge lands on the counts' right edge.
 */
const nav = readFileSync(path.resolve("src/Web/Views/partials/settings/tags/nav.php"), "utf8");
const css = readFileSync(path.resolve("web/assets/css/app/settings-title-tags-page.css"), "utf8");

function declared(selector) {
    const values = {};
    postcss.parse(css).walkRules((rule) => {
        if (rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("the New Group button of the Title Tags list", () => {
    const button = /<button[^>]*hx-get="\/partials\/tags\/group-editor"[^>]*>/s.exec(nav)?.[0] ?? "";

    it("is a quiet icon button named New Group for its tooltip and for a screen reader", () => {
        expect(button).toContain('class="btn btn--icon btn--xs btn--quiet ttag-nav-add"');
        expect(button).toContain('data-tooltip="New Group"');
        expect(button).toContain('aria-label="New Group"');
    });

    it("pulls its box past the heading's edge by the room right of its glyph", () => {
        expect(declared(".ttag-nav-add")["margin-inline-end"]).toMatch(/^calc\(/);
    });
});
