import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The strip at the bottom of Edit Subtitles, for a dialog opened from a New Subtitles row, holds
 * a callout with what asks for a look and a row of buttons below it. The buttons never sit
 * beside the callout, because a strip that kept them there left its text a column a few words
 * wide, and Back to New Subtitles stays at the far left while the rest end at the far right.
 */
const sheet = postcss.parse(readFileSync("web/assets/css/app/new-subtitles.css", "utf8"));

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

describe("the New Subtitles strip", () => {
    it("puts its buttons in a row of their own below the callout", () => {
        expect(declared(".ns-strip")["flex-direction"]).toBe("column");
        expect(declared(".ns-strip-actions").display).toBe("flex");
    });

    it("keeps Back to New Subtitles at the far left and the other buttons at the far right", () => {
        expect(declared(".ns-strip-actions")["justify-content"]).toBe("space-between");
        expect(declared(".ns-strip-end")["margin-left"]).toBe("auto");
        expect(declared(".ns-strip-end")["justify-content"]).toBe("flex-end");
    });

    it("wraps the buttons and the alerts in a narrow dialog rather than run past its edge", () => {
        expect(declared(".ns-strip-actions")["flex-wrap"]).toBe("wrap");
        expect(declared(".ns-strip-end")["flex-wrap"]).toBe("wrap");
        expect(declared(".ns-strip-alerts")["flex-wrap"]).toBe("wrap");
    });
});
