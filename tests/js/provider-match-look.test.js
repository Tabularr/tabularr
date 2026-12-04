// @vitest-environment jsdom
import {readFileSync} from "node:fs";
import path from "node:path";
import {describe, expect, it} from "vitest";

/**
 * How Metadata Matches draws its rows, read from provider-match.css.
 *
 * The Details table draws a value that matches in the ordinary text color, which holds 4.5 to 1
 * in every theme, and a value that differs in the emphasis color, so the two still read apart
 * while a matching value stays easy to read. The muted color measured 3.68 to 1 at the table's
 * 12 pixels, which is too faint for a value a person compares.
 *
 * A row's buttons move to a line of their own under the title in a window narrower than 960
 * pixels, because four buttons beside the title left it a column so narrow at 720 pixels that
 * an Episode Orders title wrapped word by word.
 */

const CSS = readFileSync(path.join(process.cwd(), "web/assets/css/app/provider-match.css"), "utf8");

/** The color the stylesheet gives a row's sides and score in each state, keyed by state. */
function sideColors() {
    const style = document.createElement("style");
    style.textContent = CSS;
    document.head.append(style);
    document.body.innerHTML = `
        <table class="pm-details"><tbody>
            <tr class="is-same"><th scope="row">Title</th><td class="pm-details-side">Heat</td><td class="pm-details-side">Heat</td><td class="pm-details-match">100%</td></tr>
            <tr class="is-differs"><th scope="row">Year</th><td class="pm-details-side">1995</td><td class="pm-details-side">1994</td><td class="pm-details-match">50%</td></tr>
            <tr><th scope="row">Rank</th><td class="pm-details-side"></td><td class="pm-details-side">Place 1</td><td class="pm-details-match">100%</td></tr>
        </tbody></table>`;
    const colors = {};
    for (const [state, row] of [["same", ".is-same"], ["differs", ".is-differs"], ["plain", "tr:not([class])"]]) {
        const cells = Array.from(document.querySelectorAll(`${row} > .pm-details-side, ${row} > .pm-details-match`));
        colors[state] = [...new Set(cells.map((cell) => getComputedStyle(cell).getPropertyValue("color")))];
    }
    style.remove();

    return colors;
}

describe("Metadata Matches Details colors", () => {
    it("draws a value that matches in the ordinary text color, as a plain row", () => {
        const colors = sideColors();

        expect(colors.same).toEqual(["var(--text)"]);
        expect(colors.plain).toEqual(["var(--text)"]);
    });

    it("keeps a value that differs standing out in the emphasis color", () => {
        expect(sideColors().differs).toEqual(["var(--text-emphasis)"]);
    });
});

/** Each `@media` rule of the stylesheet with the selectors and declarations inside it. */
function mediaRules() {
    const style = document.createElement("style");
    style.textContent = CSS;
    document.head.append(style);
    const rules = Array.from(style.sheet.cssRules)
        .filter((rule) => rule.type === CSSRule.MEDIA_RULE)
        .map((rule) => ({
            media: rule.media.mediaText,
            rules: Array.from(rule.cssRules).map((inner) => ({selector: inner.selectorText, style: inner.style})),
        }));
    style.remove();

    return rules;
}

describe("Metadata Matches rows in a narrow window", () => {
    it("moves a row's buttons under its title below the Narrow tier's 960 pixels", () => {
        const narrow = mediaRules().filter((rule) => rule.media.replace(/\s+/g, "") === "(width<960px)");
        const placed = narrow.flatMap((rule) => rule.rules).filter((rule) => rule.selector === ".pm-row-actions");

        expect(placed).toHaveLength(1);
        expect(placed[0].style.getPropertyValue("grid-column").replace(/\s+/g, "")).toBe("1/-1");
        expect(placed[0].style.getPropertyValue("flex-wrap")).toBe("wrap");
    });

    it("uses no breakpoint other than the two the style guide allows", () => {
        const widths = mediaRules().map((rule) => rule.media.replace(/\s+/g, ""));

        expect(widths.filter((media) => !["(width<1200px)", "(width<960px)"].includes(media))).toEqual([]);
    });
});

/**
 * The width in rem of each rule of the stylesheet whose selector is one class, keyed by class,
 * for `width` and `min-width`. A `calc()` of rem lengths is added up.
 */
function remWidths(property) {
    const style = document.createElement("style");
    style.textContent = CSS;
    document.head.append(style);
    const widths = {};
    for (const rule of Array.from(style.sheet.cssRules)) {
        const value = rule.style?.getPropertyValue(property) ?? "";
        if (/^\.[\w-]+$/.test(rule.selectorText ?? "") && value !== "") {
            widths[rule.selectorText.slice(1)] = (value.match(/[\d.]+rem/g) ?? []).reduce((sum, length) => sum + parseFloat(length), 0);
        }
    }
    style.remove();

    return widths;
}

describe("The table of Media Server Episodes", () => {
    // The table's card measured 1,008 pixels wide in a window of 1280 pixels, with the sidebar,
    // in Chrome on Windows, whose scrollbars take room where a browser with overlay scrollbars
    // leaves the card wider.
    const cardAt1280 = 1008 / 16;

    // File Holds and It Shows each take this share of the table.
    const share = 10;

    it("fits its card at 1280 pixels, so the table does not scroll sideways and each row's Hide button is in view", () => {
        expect(remWidths("min-width")["pm-wrong-table"]).toBeLessThanOrEqual(cardAt1280);
    });

    // A usual series name with its year, a name of about sixteen letters and a year in brackets,
    // measured up to 168 pixels, and the cell's padding takes 24 more, so the name stays on one line.
    // A wider window gives Series a share of the table, so a longer name such as
    // "The Great British Bake Off (2010)" stays on one line there too.
    it("gives Series room for a usual name and year on one line, and a share of a wider table", () => {
        expect(remWidths("width")["pm-wrong-col--series"]).toBeGreaterThanOrEqual((168 + 24) / 16);
        expect(CSS).toMatch(/\.pm-wrong-frame \{[^}]*container-type: inline-size;/);
        expect(CSS).toMatch(/@container \(width >= 1150px\) \{\s*\.pm-wrong-col--series \{\s*width: 18%;/);
    });

    // An episode number such as S12E104 measured 46 pixels in the table's monospaced font, and the cell's padding takes 24 more.
    it("gives Episode room for its number and no more", () => {
        expect(remWidths("width")["pm-wrong-col--episode"]).toBeGreaterThanOrEqual((46 + 24) / 16);
        expect(remWidths("width")["pm-wrong-col--episode"]).toBeLessThan(5);
    });

    it("gives File the room the set widths of the other columns leave, and at least 8rem", () => {
        const widths = remWidths("width");
        const shared = (remWidths("min-width")["pm-wrong-table"] * share) / 100;
        const set = ["series", "episode", "server", "status", "act"].map((column) => widths[`pm-wrong-col--${column}`]).concat([shared, shared]);
        const view = readFileSync(path.join(process.cwd(), "src/Web/Views/partials/review-matches-wrong.php"), "utf8");

        expect(set.every((width) => width > 0)).toBe(true);
        expect(widths["pm-wrong-col--file"]).toBeUndefined();
        expect(view).toContain("<th>File</th>");
        expect(CSS).toMatch(new RegExp(String.raw`\.pm-wrong-col--holds \{\s*width: ${share}%;`));
        expect(CSS).toMatch(new RegExp(String.raw`\.pm-wrong-col--shows \{\s*width: ${share}%;`));
        expect(remWidths("min-width")["pm-wrong-table"] - set.reduce((sum, width) => sum + width, 0)).toBeGreaterThanOrEqual(8);
    });

    // The small badge of the longer kind, Shows Another Episode, measured 133 pixels in Chrome on
    // Windows, and the cell's padding takes 24 more, so a narrower column lets the badge run over
    // the row's Open button.
    it("gives Status room for the badge of the longer kind", () => {
        expect(remWidths("width")["pm-wrong-col--status"]).toBeGreaterThanOrEqual((133 + 24) / 16);
    });
});

describe("The head of Unlinked Records", () => {
    it("draws the gap between the two pairs of links in the head's own color", () => {
        const style = document.createElement("style");
        style.textContent = CSS;
        document.head.append(style);
        const rule = Array.from(style.sheet.cssRules).find((each) => each.selectorText === ".data-table thead .pm-links-gap");
        style.remove();

        expect(rule?.style.getPropertyValue("background")).toBe("var(--bg-surface)");
    });

    it("keeps the hidden name of each arrow column inside the card that scrolls", () => {
        const style = document.createElement("style");
        style.textContent = CSS;
        document.head.append(style);
        const rule = Array.from(style.sheet.cssRules).find((each) => each.selectorText === ".data-table .pm-links-arrow");
        style.remove();

        expect(rule?.style.getPropertyValue("position")).toBe("relative");
    });
});

describe("The table of episodes in each season", () => {
    it("draws a line beside its names only while it is scrolled sideways", () => {
        const style = document.createElement("style");
        style.textContent = CSS;
        document.head.append(style);
        const rules = Array.from(style.sheet.cssRules);
        const scrolled = rules.find((each) => each.selectorText === ".pm-seasons-box.is-scrolled .pm-seasons__name");
        const plain = rules.find((each) => each.selectorText === ".pm-seasons .pm-seasons__name");
        style.remove();

        expect(scrolled?.style.getPropertyValue("box-shadow")).toBe("inset -1px 0 0 var(--border-emphasis)");
        expect(plain?.style.getPropertyValue("box-shadow")).toBe("");
    });
});

describe("the Edit button of the differences table after Confirm", () => {
    it("stands on the first line of its row, as the row's name does, rather than in the middle of a tall row", () => {
        const style = document.createElement("style");
        style.textContent = CSS;
        document.head.append(style);
        document.body.innerHTML = '<table class="pm-details pm-differences"><tbody><tr><th scope="row">Other Name</th><td class="pm-details-side">A long name</td><td class="pm-details-fix"><a class="btn btn--xs">Edit on TMDB</a></td></tr></tbody></table>';
        const fix = getComputedStyle(/** @type {Element} */ (document.querySelector(".pm-details-fix")));
        style.remove();

        expect(fix.getPropertyValue("vertical-align")).toBe("top");
    });
});
