import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A name in a sentence stays on one line. In the text column of a settings row, which is 186 pixels
 * wide in a window 960 pixels wide, a long name such as "Set Languages of Undetermined Audio
 * Tracks" is wider than the column, and on one line it was drawn over the row's control. There a
 * name is as wide as the column at most, and wraps inside itself only when it is wider.
 */
const cssDir = path.resolve("web/assets/css/app");

function declared(name, selector) {
    const values = {};
    postcss.parse(readFileSync(path.join(cssDir, name), "utf8")).walkRules((rule) => {
        if (rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("a name in a settings row", () => {
    it("stays on one line in a sentence unless the place says otherwise", () => {
        expect(declared("base.css", ".option-name")).toMatchObject({
            "display": "var(--option-name-display, inline)",
            "max-width": "100%",
            "white-space": "var(--option-name-white-space, nowrap)",
        });
    });

    it("is never wider than the row's text column", () => {
        expect(declared("settings-shell.css", ".settings-row-key")).toMatchObject({
            "--option-name-display": "inline-block",
            "--option-name-white-space": "normal",
        });
    });
});
