// @vitest-environment jsdom
import {readFileSync} from "node:fs";
import path from "node:path";
import {afterEach, describe, expect, it} from "vitest";

/**
 * How a media server's cell of an Episode Matching card's season table lines up its text, read from
 * buttons.css and provider-match.css together, as the page loads them.
 *
 * Every cell of a server column, In Plex, In Jellyfin, and In Emby, lines up its text as the
 * column does, at the end. A cell with files the server shows as the wrong episode is a link button
 * that opens the dialog of the files it shows wrong, and a link button that stands in a sentence lines up at the start,
 * so a cell of two lines in that button stood at the left of its column. The rule that lines the
 * button up with its cell holds inside the season table alone, so every rule that names the cell's
 * button starts at the table.
 */

const sheets = ["buttons.css", "provider-match.css"].map((name) => readFileSync(path.join(process.cwd(), "web/assets/css/app", name), "utf8"));

afterEach(() => {
    document.head.innerHTML = "";
    document.body.innerHTML = "";
});

/**
 * The computed text-align of a server cell and of its button.
 *
 * @returns {{cell: string, inCell: string}}
 */
function alignments() {
    for (const css of sheets) {
        const style = document.createElement("style");
        style.textContent = css;
        document.head.append(style);
    }
    document.body.innerHTML = `
        <table class="pm-seasons"><tbody><tr>
            <td class="pm-seasons__plex"><button type="button" class="btn btn--link btn--inline" data-server-shows><span class="pm-reach__wrong">2 missing<br>32 not known</span></button></td>
        </tr></tbody></table>
`;
    const button = document.querySelector("[data-server-shows]");
    const cell = button?.closest("td");
    if (!(button instanceof HTMLElement) || !(cell instanceof HTMLElement)) {
        throw new Error("The fixture did not render.");
    }

    return {
        cell: getComputedStyle(cell).textAlign,
        inCell: getComputedStyle(button).textAlign,
    };
}

describe("Episode Matching server cells", () => {
    it("line up the text of a cell that opens the dialog of the files a server shows wrong as the column does", () => {
        const {cell, inCell} = alignments();

        expect(cell).toBe("end");
        expect(inCell).toBe(cell);
    });

    it("name the cell's button only inside the season table", () => {
        const selectors = sheets.join("\n").replace(/\/\*[\s\S]*?\*\//g, "").match(/[^{}]*\[data-server-shows\][^{}]*\{/g) ?? [];

        expect(selectors.length).toBeGreaterThan(0);
        for (const selector of selectors) {
            expect(selector.trim().startsWith(".pm-seasons ")).toBe(true);
        }
    });
});
