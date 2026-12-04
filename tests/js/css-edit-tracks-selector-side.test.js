import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The tally and the Clear button at the end of Edit Tracks' selector strip keep one size, so a
 * check that turns "No tracks selected" into a count and shows Clear takes no width from the
 * facet chips beside them. The chips fold into their facet's menu to stay on two lines, so a
 * slot that grew would fold them again and move the chip under the pointer that clicked.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");
const SHEET = postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/edit-tracks-bulk.css"), "utf8"));
const VIEW = readFileSync(path.join(ROOT, "src/Web/Views/partials/ctx-dialog-edit-tracks.php"), "utf8");

/**
 * The declarations of a rule at the root of the sheet.
 *
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declared(selector) {
    /** @type {Record<string, string>} */
    const values = {};
    SHEET.walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("Edit Tracks' selector tally", () => {
    it("stands in a slot of one width, the tally above Clear", () => {
        const side = declared(".et-selector-side");

        expect(side.display).toBe("grid");
        expect(side.width).toMatch(/^\d+(\.\d+)?rem$/);
        expect(side["white-space"], "the slot never wraps its text to a third line").toBe("nowrap");
    });

    it("keeps Clear's room while Clear is hidden, so showing it moves nothing", () => {
        expect(declared(".et-selector-side")["grid-template-rows"]).toBe("auto var(--ctl-height-sm)");
        expect(VIEW).toMatch(/class="btn btn--sm btn--ghost" id="et-selector-clear" hidden>Clear</);
    });

    it("cuts a tally longer than the slot with an ellipsis rather than widening it", () => {
        const tally = declared(".et-selector-tally");

        expect(tally.overflow).toBe("hidden");
        expect(tally["text-overflow"]).toBe("ellipsis");
        expect(tally["max-width"]).toBe("100%");
    });
});
