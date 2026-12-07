import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The status beside Choose Task on the slim selection band of the Media table, such as the line a
 * task launch writes, as media-detail-panel.css lays it out.
 *
 * setActionsLine() in app/task-picker writes the line whenever no `[hidden]` hides it, and sends no
 * toast then, so a rule that hid the line on the slim band alone left a task launch's message
 * nowhere. The line shows on the slim band as on the full one, on the band's one line, and a long
 * message gives way with an ellipsis rather than push Clear Selection past the band's edge. Its
 * colors are the band's, which header-status-contrast.test.js measures in every tone.
 *
 * Mirrors: web/assets/css/app/media-detail-panel.css
 */
const sheet = "web/assets/css/app/media-detail-panel.css";
const root = postcss.parse(readFileSync(sheet, "utf8"));

/**
 * The declarations of the top-level rules one of whose selectors is exactly `selector`, later
 * ones last.
 *
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declarationsOf(selector) {
    /** @type {Record<string, string>} */
    const found = {};
    root.walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                found[decl.prop] = decl.value;
            });
        }
    });
    return found;
}

describe("the status beside Choose Task on the slim selection band", () => {
    it("is never hidden by a rule of the slim band", () => {
        /** @type {string[]} */
        const hiding = [];
        root.walkRules((rule) => {
            const hides = rule.nodes.some((node) => node.type === "decl" && node.prop === "display" && node.value === "none");
            if (hides && rule.selectors.some((selector) => selector.includes('[data-band="slim"]') && selector.includes("inline-status"))) {
                hiding.push(rule.selector);
            }
        });

        expect(hiding, "a slim band rule that hides the status leaves a task launch's message unseen").toEqual([]);
    });

    it("keeps to the band's one line and ends a long message in an ellipsis", () => {
        const status = declarationsOf('.media-panel-shell[data-band="slim"] .media-selection__tasks > .inline-status');

        expect(status["min-width"], "the line may shrink below its message").toBe("0");
        expect(status["--inline-status-text-wrap"]).toBe("nowrap");
        expect(status["--inline-status-text-clip"]).toBe("hidden");
        expect(status["--inline-status-text-overflow"]).toBe("ellipsis");
    });

    it("keeps the count of selected files whole, so the message is what gives way", () => {
        const count = declarationsOf('.media-panel-shell[data-band="slim"] .media-selection__count');

        expect(count.flex, "a long message must not wrap the count onto two lines").toBe("none");
    });
});
