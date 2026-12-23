import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The history dialog's title shares one row with a line that can be a folder's whole path. A flex
 * item may shrink below its own words, so beside a long path "Title History" broke into two lines.
 * The title keeps the width its words need, and the line beside it ends in an ellipsis.
 *
 * Mirrors: web/assets/css/app/history-modal.css
 */
const sheet = postcss.parse(readFileSync(path.resolve("web/assets/css/app/history-modal.css"), "utf8"));

/** The value the last rule of exactly this selector declares for a property, or null. */
function declared(selector, prop) {
    let value = null;
    sheet.walkRules((rule) => {
        if (rule.selectors.includes(selector)) {
            rule.walkDecls(prop, (decl) => {
                value = decl.value;
            });
        }
    });
    return value;
}

describe("the header of the history dialog", () => {
    it("keeps the title whole on one line", () => {
        expect(declared(".history-modal-header .modal-title", "flex-shrink")).toBe("0");
    });

    it("shortens the line beside the title with an ellipsis", () => {
        expect(declared(".history-modal-subtitle", "min-width")).toBe("0");
        expect(declared(".history-modal-subtitle", "overflow")).toBe("hidden");
        expect(declared(".history-modal-subtitle", "text-overflow")).toBe("ellipsis");
        expect(declared(".history-modal-subtitle", "white-space")).toBe("nowrap");
    });
});
