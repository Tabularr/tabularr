import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The Run Task dialog's heading holds the task's name and, beside it, the sentence that says what
 * to choose. A long name such as Trim Embedded Subtitles to Video Duration keeps its own line,
 * and the sentence moves below it as a whole when the two do not fit on one line, so the two
 * never wrap into each other.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");

/** @param {string} selector @returns {Record<string, string>} */
function declared(selector) {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/modals.css"), "utf8")).walkRules((rule) => {
        if (rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("the Run Task dialog's heading", () => {
    it("moves the sentence below the task's name when the two do not fit on one line", () => {
        expect(declared(".modal-header__main--wrap")["flex-wrap"]).toBe("wrap");
        const view = readFileSync(path.join(ROOT, "src/Web/Views/partials/task-picker-modal.php"), "utf8");
        expect(view).toContain('class="modal-header__main modal-header__main--wrap task-picker-header-left"');
    });
});
