import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The Name field of the Column, Filter, and Style Preset Builders stops at
 * `--builder-name-width`, which is narrower than the preset list beside it, because the header
 * also holds the description, and in the Filter Preset Builder the Also Show field, and a wider
 * name squeezed the preset list down to its smallest width. The list and the name give way
 * alike when the header is short of room. The three builders share the rule in
 * shared-builder.css. The Tracks Preset Builder lays out its own header, where its Name field takes
 * the same width at least and grows to the name it holds, so a long name shows whole where the
 * header has room, and its Description field takes what the name leaves. Bulk Rename's pattern
 * field is not a name, so it keeps its own width.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");

/**
 * The declarations of a rule at the root of a sheet.
 *
 * @param {string} name
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declared(name, selector) {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app", name), "utf8")).walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("a builder's Name field", () => {
    it("takes the builders' name width and does not grow past it", () => {
        expect(declared("shared-builder.css", ".shared-builder-header-main > input.control").flex).toBe("0 1 var(--builder-name-width)");
    });

    it("is narrower than the preset list beside it, and gives way as the list does", () => {
        const tokens = declared("tokens.css", ":root");
        const list = declared("shared-builder.css", ".shared-builder-header-main > [data-combo]").flex.split(" ");
        const name = declared("shared-builder.css", ".shared-builder-header-main > input.control").flex.split(" ");

        expect(tokens["--builder-name-width"]).toMatch(/^\d+rem$/);
        expect(Number.parseFloat(tokens["--builder-name-width"]) * 16).toBeLessThan(Number.parseFloat(list[2]));
        expect(list[1], "the list's shrink factor").toBe(name[1]);
    });

    it("is at least as wide in the Tracks Preset Builder, and grows there to the name it holds", () => {
        const name = declared("track-preset-builder.css", ".tpb-name");
        const view = readFileSync(path.join(ROOT, "src/Web/Views/partials/track-preset-builder/builder.php"), "utf8");

        expect(name["min-width"]).toBe("var(--builder-name-width)");
        expect(name["max-width"], "it stops at the width of its row").toBe("100%");
        expect(name.width, "a fixed width would stop it growing").toBeUndefined();
        expect(view, "control--fit sizes the field to its value").toMatch(/class="control control--sm control--fit tpb-name"/);
    });

    it("gives the room it left in the Tracks Preset Builder to the Description field", () => {
        const description = declared("track-preset-builder.css", ".tpb-description");

        expect(description.flex, "a basis small enough that the header's fields move to a second row only when they do not fit").toBe("1 1 12rem");
        expect(description["max-width"], "the 30rem cap and the 12rem the name gave up").toBe("42rem");
        expect(declared("tokens.css", ":root")["--name-field-width"], "the token only the old width used").toBeUndefined();
    });

    it("is the one field the three builders name in their header", () => {
        for (const kind of ["column", "filter", "style"]) {
            const view = readFileSync(path.join(ROOT, `src/Web/Views/partials/media-table/${kind}-builder-modal.php`), "utf8");
            expect(view, kind).toMatch(new RegExp(`<input type="text" id="${kind}-builder-name" class="control control--sm"`));
        }
    });
});
