import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The heading row of Run Task's folder step, with Folder and Library over the rows, reads as a
 * heading. It was as tall as a folder row, because its select-all box took a row's 44 pixel
 * height, so it read as one more folder. It is 28 pixels tall now, the height a list's heading
 * row has in a dialog (`list-head--sm`). Its select-all box sat empty on the heading's gray band
 * and looked turned off, though it works, so it takes the fill of a control a person can use.
 *
 * Only Run Task's picker shows the Libraries level, which puts `data-library-level="1"` on the
 * picker, so the rules name that attribute and every other folder picker keeps its heading row.
 */
const SHEET = path.resolve(import.meta.dirname, "..", "..", "web/assets/css/app/folder-picker.css");

const RUN_TASK = '[data-library-level="1"]';

/**
 * The declarations of every rule at the root of the sheet that lists `selector`.
 *
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declared(selector) {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync(SHEET, "utf8")).walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("the heading row of Run Task's folder step", () => {
    it("is as tall as a list's heading row in a dialog, not as a folder row", () => {
        const box = declared(`${RUN_TASK} .folder-picker__head .folder-picker__row-select`);
        const cells = declared(`${RUN_TASK} .folder-picker__head-cells`);

        expect(box["min-height"]).toBe("28px");
        expect(cells["min-height"]).toBe("28px");
    });

    it("draws its select-all box as a box a person can check", () => {
        const box = declared(`${RUN_TASK} .folder-picker__head:not(.is-selected, .is-partial) .folder-picker__row-select > i`);

        expect(box.background).toBe("var(--ctl-bg)");
    });

    it("leaves the heading row of every other folder picker as it was", () => {
        expect(declared(".folder-picker__head-cells")["min-height"]).toBe("var(--ctl-height)");
        expect(declared(".folder-picker__row-select")["min-height"]).toBe("var(--ctl-height-lg)");
        expect(declared(".folder-picker__row-select > i").background).toBe("transparent");
    });
});
