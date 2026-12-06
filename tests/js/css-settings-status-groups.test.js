import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The status callout of a support export on the Logs page stands apart from the paragraph above
 * it and from the Download buttons under it by the gap between the groups of its row, not by a
 * margin of its own, because a margin under the callout alone left it against the paragraph
 * above. An empty status takes no room, so the gaps around it do not add up to a double space
 * while no export has run.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");

/** @param {string} name @param {string} selector @returns {Record<string, string> | undefined} */
function declared(name, selector) {
    /** @type {Record<string, string> | undefined} */
    let values;
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app", name), "utf8")).walkRules((rule) => {
        if (rule.selectors.includes(selector)) {
            values ??= {};
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("the groups of a settings row's extra lines", () => {
    it("stand apart by one gap", () => {
        expect(declared("settings-shell.css", ".settings-row-extra--groups")).toEqual({
            display: "flex",
            "flex-direction": "column",
            gap: "var(--space-4)",
        });
    });

    it("hold the support status callouts between the paragraph and the Download buttons", () => {
        const view = readFileSync(path.join(ROOT, "src/Web/Views/partials/settings/logs/section-support.php"), "utf8");
        const rows = [...view.matchAll(/<div class="settings-row-extra settings-row-extra--groups">([\s\S]*?)\n {16}<\/div>/g)].map((match) => match[1]);

        expect(rows).toHaveLength(2);
        for (const [index, id] of ["support-export-status", "support-logs-export-status"].entries()) {
            expect(rows[index]).toMatch(new RegExp(`^\\s*<div>[\\s\\S]*</div>\\s*<div id="${id}" class="database-action-status"`));
        }
    });
});

describe("a status line of a settings action", () => {
    it("carries no margin of its own outside a card", () => {
        expect(declared("settings.css", ".database-action-status:not(:empty)")).toBeUndefined();
    });

    it("takes no room while it is empty", () => {
        expect(declared("settings.css", ".database-action-status:empty")).toEqual({display: "none"});
    });
});
