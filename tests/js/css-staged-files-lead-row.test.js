import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The first row under the header or a heading of Staged Files, and the first heading, carry a lead
 * class the view gives them, and its rule takes their divider away. That rule is as specific as the
 * row's and the heading's own rules, which draw the divider, so it wins only when it stands after
 * both of them.
 */
const SHEET = "web/assets/css/app/staged-files.css";

describe("the lead row of Staged Files", () => {
    it("loses its divider, because its rule stands after the row's and the heading's", () => {
        /** @type {string[]} */
        const order = [];
        postcss.parse(readFileSync(SHEET, "utf8")).walkRules((rule) => {
            if (rule.parent?.type !== "root") {
                return;
            }
            rule.walkDecls("border-top", () => {
                order.push(...rule.selectors);
            });
        });

        const lead = order.indexOf(".sf-item--lead");
        expect(lead).toBeGreaterThan(-1);
        expect(order.indexOf(".sf-group--lead")).toBe(lead + 1);
        expect(lead).toBeGreaterThan(order.indexOf(".sf-item"));
        expect(lead).toBeGreaterThan(order.indexOf(".sf-group"));
    });
});
