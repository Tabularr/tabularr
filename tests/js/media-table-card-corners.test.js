import {readFileSync} from "node:fs";
import {describe, expect, it} from "vitest";

const css = readFileSync("web/assets/css/app/table.css", "utf8").replace(/\/\*[\s\S]*?\*\//g, "");

/**
 * @param {string} selector
 * @returns {string} the declarations of the rule whose whole selector this is
 */
function rule(selector) {
    const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
    const match = css.match(new RegExp(`(?:^|\\})\\s*${escaped}\\s*\\{([^}]*)\\}`));
    expect(match, selector).not.toBeNull();
    return match?.[1] ?? "";
}

describe("the rows of the media table's card", () => {
    it("meet without corners of their own, because the card clips its outer corners", () => {
        expect(rule(".media-table-frame .path-nav-bar")).toMatch(/(?:^|\s)border-radius: 0;/);
        expect(rule(".virtual-table-shell")).not.toMatch(/border/);
        expect(rule(".task-result-context")).not.toMatch(/radius|max-width|margin/);
    });

    it("draw a notice inside the table as a tinted strip with no border and square corners", () => {
        const notice = rule(".media-table-frame > :where(#media-table-wrapper) > .callout");
        expect(notice).toMatch(/(?:^|\s)border: none;/);
        expect(notice).toMatch(/(?:^|\s)border-radius: 0;/);
        expect(notice).not.toMatch(/background/);
    });
});
