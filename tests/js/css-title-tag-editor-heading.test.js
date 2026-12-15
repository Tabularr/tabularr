import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The spaces of Edit Title Tags around its headings. title-tag-modal.js puts a status line
 * between the search row and the tags, so the rule that spaces the two has to reach past it, and
 * the heading's icon column holds the widest icon, so the words after an icon and after an app's
 * mark line up.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");

/** @type {Array<{selectors: string[], values: Record<string, string>}>} */
const rules = [];
postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/settings-title-tags.css"), "utf8")).walkRules((rule) => {
    /** @type {Record<string, string>} */
    const values = {};
    rule.walkDecls((decl) => {
        values[decl.prop] = decl.value;
    });
    rules.push({selectors: rule.selectors, values});
});

/** @param {Element} element @param {string} property */
function declared(element, property) {
    return rules.filter(({selectors, values}) => property in values && selectors.some((selector) => element.matches(selector)))
        .map(({values}) => values[property]).pop();
}

describe("the headings of Edit Title Tags", () => {
    it("stand clear of the search row with the status line between them", () => {
        document.body.innerHTML = `<div><div class="title-tag-editor-add"></div><div role="status"></div>
            <div class="empty-state" data-title-tag-empty></div><div class="title-tag-editor-sources"><section></section></div></div>`;

        expect(declared(document.querySelector(".title-tag-editor-sources"), "margin-top")).toBe("var(--space-6)");
        expect(declared(document.querySelector("[data-title-tag-empty]"), "margin-top")).toBe("var(--space-6)");
    });

    it("start their words at one place after an icon and after an app's mark", () => {
        document.body.innerHTML = `<div class="title-tag-editor-source-head"><i class="title-tag-editor-source-icon"></i></div>
            <div class="title-tag-editor-source-head"><span class="settings-mark settings-mark--sm"></span></div>`;
        const icon = document.querySelector("i");
        const mark = document.querySelector(".settings-mark");

        // Font Awesome draws the person and pen 1.25em wide, which is 20px in this heading.
        expect(declared(icon, "width")).toBe("20px");
        expect(parseInt(declared(mark, "width"), 10) + 2 * parseInt(declared(mark, "margin-inline"), 10)).toBe(20);
    });
});
