import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The header of a settings page keeps two lines for its description, and 12 pixels under them. With
 * no room there, a description of two lines ended 5 pixels above the heading of the first section,
 * and the two read as one text. Every page keeps the room, so every page starts at one height.
 */
const cssDir = path.resolve("web/assets/css/app");

function declared(name, selector) {
    const values = {};
    postcss.parse(readFileSync(path.join(cssDir, name), "utf8")).walkRules((rule) => {
        if (rule.selectors.includes(selector) && rule.parent.type === "root") {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("the header of a settings page", () => {
    it("keeps 12 pixels under the two lines of its description", () => {
        expect(declared("settings.css", ".settings-page .settings-action-bar").padding).toBe("var(--space-11) 0 var(--space-6)");
        expect(declared("tokens.css", ":root")["--space-6"]).toBe("12px");
    });

    it("is cleared by what is pinned under it before the script measures it", () => {
        // The header is 126.6 pixels high, and app/settings-rail writes that rounded up.
        expect(declared("settings-shell.css", ".settings-page")["--settings-header-clearance"]).toBe("127px");
    });
});
