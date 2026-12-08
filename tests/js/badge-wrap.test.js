import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

const ROOT = path.resolve(import.meta.dirname, "../..");

/** The declarations of one rule of badge.css, by property. */
function declarations(selector) {
    const found = {};
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/badge.css"), "utf8")).walkRules((rule) => {
        if (rule.selector === selector) {
            rule.walkDecls((declaration) => {
                found[declaration.prop] = declaration.value;
            });
        }
    });

    return found;
}

describe("a badge that wraps", () => {
    // A badge is a pill, whose round ends suit one line. A long value such as a path that breaks onto
    // a second line in a pill reads as a misshapen bubble, so a wrapping badge takes a small corner.
    it("takes a corner that suits two lines instead of the pill's round end", () => {
        expect(declarations(".badge--wrap")["border-radius"]).toBe("var(--radius-md)");
    });
});
