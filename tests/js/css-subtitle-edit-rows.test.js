import {readFileSync} from "node:fs";
import postcss from "postcss";
import {expect, it} from "vitest";

/**
 * A row of Edit Cues reaches the right edge of the list at every width, because a click on the row
 * selects the cue and a double-click plays it, and a person clicks in the blank space beside the text
 * as well. The last column takes that space, so the other columns stay together at the left.
 */
it("gives the last column of Edit Cues the spare width, in a wide panel as in a narrow one", () => {
    const sheet = postcss.parse(readFileSync("web/assets/css/app/subtitle-step.css", "utf8"));
    /** @type {string[]} */
    const last = [];
    /** @type {string[]} */
    const table = [];
    sheet.walkRules((rule) => rule.walkDecls("width", (decl) => {
        if (rule.selector === ".sm-edit-table :is(th, td):last-child" && rule.parent?.type === "root") {
            last.push(decl.value);
        }
        if (rule.selector.endsWith(".sm-edit-table")) {
            table.push(decl.value);
        }
    }));

    expect(last).toEqual(["100%"]);
    // A table keeps the full width of the list, which `.data-table` gives it.
    expect(table).toEqual([]);
});
