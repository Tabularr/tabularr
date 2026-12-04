import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The small option rows of Edit Subtitles' options panels. A number box beside its option's
 * name took most of a narrow row and left the name a column one letter wide, so every control
 * but a switch sits under the name. A switch stays beside the name and lines up with the name's
 * first line rather than with the middle of the name and the description together.
 */
const sheet = postcss.parse(readFileSync("web/assets/css/app/option-row.css", "utf8"));

/** @param {string} selector */
function declared(selector) {
    /** @type {Record<string, string>} */
    const values = {};
    sheet.walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("a small option row", () => {
    it("puts every control but a switch under its option's name", () => {
        expect(declared(".option-rows--sm > .option-row:not(.option-row--toggle)")["grid-template-columns"]).toBe("minmax(0, 1fr)");
        expect(declared(".option-rows--sm > .option-row:not(.option-row--toggle) > .option-row-value")["justify-content"]).toBe("flex-start");
    });

    it("lines a switch up with the first line of its option's name", () => {
        expect(declared(".option-rows--sm > .option-row--toggle")["align-items"]).toBe("start");
        expect(declared(".option-rows--sm > .option-row--toggle > .option-row-value").height).toBe("1lh");
    });

    it("hides a heading whose options are folded away", () => {
        expect(declared(".option-group-label[hidden]").display).toBe("none");
    });
});

describe("the options panel of Edit Subtitles", () => {
    it("leaves the browser's scroll anchoring off, because the panel keeps a changed row in place itself", () => {
        const step = postcss.parse(readFileSync("web/assets/css/app/subtitle-step.css", "utf8"));
        /** @type {string | undefined} */
        let anchor;
        step.walkRules(".sm-step-options", (rule) => {
            rule.walkDecls("overflow-anchor", (decl) => {
                anchor = decl.value;
            });
        });
        expect(anchor).toBe("none");
    });
});
