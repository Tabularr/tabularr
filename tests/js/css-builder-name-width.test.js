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
 * header has room, and its Description field takes a row of its own. Bulk Rename's pattern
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

    /**
     * The Preset list and the Name field fill the first row of the Tracks Preset Builder's header,
     * so the Description field takes a row of its own and the whole width of it, whatever the
     * preset's name, so the room the header has goes to the description.
     */
    it("leaves the Tracks Preset Builder's Description field a whole row of its own", () => {
        const field = declared("track-preset-builder.css", ".tpb-header-field--description");
        const description = declared("track-preset-builder.css", ".tpb-description");

        expect(field.flex, "a basis of the whole row puts the label and the field on a row of their own").toBe("1 1 100%");
        expect(description.flex, "the field takes what the label leaves").toBe("1 1 auto");
        expect(description["max-width"], "no cap stops it short of the end of its row").toBeUndefined();
        expect(declared("tokens.css", ":root")["--name-field-width"], "the token only the old width used").toBeUndefined();
    });

    it("is the one field the three builders name in their header", () => {
        for (const kind of ["column", "filter", "style"]) {
            const view = readFileSync(path.join(ROOT, `src/Web/Views/partials/media-table/${kind}-builder-modal.php`), "utf8");
            expect(view, kind).toMatch(new RegExp(`<input type="text" id="${kind}-builder-name" class="control control--sm"`));
        }
    });

    /**
     * The least width of the line counts each box at its own width, and a browser gives an empty field
     * more than 120 pixels, so the description left the panel in a window 960 pixels wide.
     */
    it("counts the boxes of the line at their smallest below 1200 pixels", () => {
        /** @type {Record<string, string>} */
        const widths = {};
        postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/shared-builder.css"), "utf8")).walkAtRules("media", (media) => {
            if (media.params === "(width < 1200px)") {
                media.walkDecls("width", (decl) => {
                    for (const selector of /** @type {import("postcss").Rule} */ (decl.parent).selectors) {
                        widths[selector] = decl.value;
                    }
                });
            }
        });

        for (const box of [".shared-builder-header-main > [data-combo]", ".shared-builder-header-main > input.control", ".shared-builder-header-description > input.shared-builder-description"]) {
            expect(widths[box], box).toBe(declared("shared-builder.css", box)["min-width"]);
        }
    });

    /**
     * The line holds the preset, its menu, the name, and the description, which together need more
     * than a narrow window has, so the description takes a row of its own there, with its label.
     */
    it("leaves the description a row of its own in a narrow window, with its label", () => {
        /** @type {Record<string, Record<string, string>>} */
        const narrow = {};
        postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/shared-builder.css"), "utf8")).walkAtRules("media", (media) => {
            if (media.params === "(width < 960px)") {
                media.walkRules((rule) => rule.walkDecls((decl) => {
                    (narrow[rule.selector] ??= {})[decl.prop] = decl.value;
                }));
            }
        });

        expect(narrow[".shared-builder-header-main"]?.["flex-wrap"]).toBe("wrap");
        expect(narrow[".shared-builder-header-description"]?.flex, "a basis of the whole row puts the label and the field on a row of their own").toBe("1 1 100%");
        const view = readFileSync(path.join(ROOT, "src/Web/Views/partials/media-table/builder-description.php"), "utf8");
        expect(view).toMatch(/<div class="shared-builder-header-description">\s*<label [^\n]*<\/label>\s*<input [^\n]*shared-builder-description/);
    });
});
