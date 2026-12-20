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

/**
 * The number of a cue stands at one place in every row: the sign of a warning has a width of its own
 * before it in each row, the number ends at one edge however many digits it has, and the columns of
 * the measures have room for the minus sign of an overlap from the start, and for the longest figure
 * of the whole list, because only the rows near the screen are in the page.
 */
it("keeps the number and the columns of Edit Cues where they are when a warning comes or goes", () => {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync("web/assets/css/app/subtitle-step.css", "utf8")).walkRules(/sm-edit-(warn|play|measure)$/, (rule) => rule.walkDecls((decl) => {
        values[`${rule.selector} ${decl.prop}`] = decl.value;
    }));

    expect(values[".sm-edit-warn display"]).toBe("inline-block");
    expect(values[".sm-edit-warn width"]).toBe("1.25em");
    expect(values[".sm-edit-play text-align"]).toBe("end");
    expect(values[".sm-edit-table .sm-edit-measure min-width"]).toMatch(/^calc\(max\(7, var\(--sm-edit-letters, 7\)\) \* 1ch \+/);
});
