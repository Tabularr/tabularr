import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A chip that cannot be used looks like a button that is off: the flat disabled wash, the
 * disabled text, and a state dot faded with the text. The Removed, Warning, and Always Warn
 * chips of a Clean preview are disabled at a count of 0, and a bright dot on them read as a
 * chip colored by mistake rather than as one that is off.
 */
const sheet = postcss.parse(readFileSync("web/assets/css/app/chip.css", "utf8"));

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

describe("a disabled chip", () => {
    it("takes the look of a button that is off", () => {
        const values = declared(".chip:disabled");
        expect(values.background).toBe("var(--ctl-disabled-bg)");
        expect(values.color).toBe("var(--ctl-disabled-text)");
    });

    it("fades its state dot with its text", () => {
        expect(declared(".chip:disabled")["--state-dot-color"]).toContain("var(--ctl-disabled-text)");
    });
});
