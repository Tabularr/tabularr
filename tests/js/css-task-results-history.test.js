import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * In the Media page's Task Results menu, a task's newest run is a row, and the line under it that
 * opens the task's earlier runs, such as "1 earlier run", belongs to that row. The line sits close
 * under the row, its arrow starts where the row's text starts after the row's icon, and it is
 * fainter than the row, so it reads as a part of the row rather than a row of its own.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");

/** @param {string} name @param {string} selector @returns {Record<string, string>} */
function declared(name, selector) {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app", name), "utf8")).walkRules((rule) => {
        if (rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("the earlier runs line of the Task Results menu", () => {
    const summary = declared("task-monitor.css", ".task-results-history-summary");

    it("is the summary of the list's disclosure", () => {
        const view = readFileSync(path.join(ROOT, "src/Web/Views/partials/task-results-list.php"), "utf8");

        expect(view).toMatch(/<summary class="task-results-history-summary">/);
    });

    it("is fainter than the row it belongs to", () => {
        expect(summary.color).toBe("var(--text-muted)");
    });

    it("starts where the row's text starts, after the row's padding, icon, and gap", () => {
        const item = declared("menu.css", ".menu-item");
        const icon = declared("jump-list.css", ".jump-list-icon");
        const itemStart = item.padding.split(/\s+/)[1];

        expect(summary["padding-inline-start"]).toBe(`calc(${itemStart} + ${icon.width} + ${item.gap})`);
    });

    it("sits close under the row, in the row's own bottom padding", () => {
        const item = declared("menu.css", ".menu-item");
        const itemBlock = item.padding.split(/\s+/)[0];

        expect(summary["margin-top"]).toBe(`calc(${itemBlock} * -1)`);
    });
});
