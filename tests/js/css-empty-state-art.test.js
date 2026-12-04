import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The robot of a whole empty panel, `.empty-state--lg`, is at most 150 pixels tall, near the
 * 138 pixels of a confirm dialog's robot, which is 230 pixels wide on its 5 by 3 artboard, so the
 * robot of the Task Monitor's file list is no larger than the other robots inside a dialog. The
 * Media page's empty table fills a whole page, so its robot, `.empty-state--page`, may grow to 180
 * pixels.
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

describe("the robot of a whole empty panel", () => {
    it("is at most 150 pixels tall and at least 100", () => {
        expect(declared("empty-state.css", ".empty-state--lg .empty-state__art").height).toBe("clamp(100px, 35vh, 150px)");
    });

    it("stays within a few pixels of a confirm dialog's robot", () => {
        const confirmWidth = Number.parseFloat(declared("modals.css", ".confirm-dialog__art").width);
        const largest = Number.parseFloat(/clamp\([^,]+,[^,]+,\s*(\d+)px\)/.exec(declared("empty-state.css", ".empty-state--lg .empty-state__art").height)?.[1] ?? "0");

        expect(Math.abs(largest - confirmWidth * 3 / 5)).toBeLessThanOrEqual(12);
    });
});

describe("the robot of a whole empty page", () => {
    it("is at most 180 pixels tall and at least 100", () => {
        expect(declared("empty-state.css", ".empty-state--page .empty-state__art").height).toBe("clamp(100px, 35vh, 180px)");
    });

    it("is the robot of the Media page's empty table", () => {
        const view = readFileSync(path.join(ROOT, "src/Web/Views/pages/media-table.php"), "utf8");

        expect(view).toMatch(/EmptyState::open\([^)]*extra: '[^']*empty-state--page[^']*'[^)]*\)/);
    });
});
