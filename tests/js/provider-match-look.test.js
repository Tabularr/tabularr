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

describe("The table of Media Server Matching", () => {
    // The table's card measured 1,008 pixels wide in a window of 1280 pixels, with the sidebar,
    // in Chrome on Windows, whose scrollbars take room where a browser with overlay scrollbars
    // leaves the card wider.
    const cardAt1280 = 1008 / 16;

    // The share of the table that The Media Server Shows takes.
    const shows = 19;

    const rule = (selector) => {
        const style = document.createElement("style");
        style.textContent = CSS;
        document.head.append(style);
        const found = Array.from(style.sheet.cssRules).find((each) => each.selectorText === selector);
        const values = found === undefined ? null : Object.fromEntries(Array.from(found.style).map((name) => [name, found.style.getPropertyValue(name)]));
        style.remove();

        return values;
    };

    it("fits its card at 1280 pixels, so the table does not scroll sideways and each row's buttons are in view", () => {
        expect(remWidths("min-width")["pm-wrong-table"]).toBeLessThanOrEqual(cardAt1280);
    });

    // At 1280 pixels the old table gave File 138 pixels, so a long name lost the end of the tail
    // MiddleCut keeps whole, 24 characters that measured about 190 pixels in the file's caption type.
    it("gives On Disk, which holds the file's name, the room the set widths leave, at least 30rem at 1280 pixels and 16rem at the table's narrowest", () => {
        const widths = remWidths("width");
        const set = widths["pm-wrong-col--episode"] + widths["pm-wrong-col--act"] + (cardAt1280 * shows) / 100;

        expect(CSS).toMatch(new RegExp(String.raw`\.pm-wrong-col--shows \{\s*width: ${shows}%;`));
        expect(cardAt1280 - set).toBeGreaterThanOrEqual(30);
        expect((remWidths("min-width")["pm-wrong-table"] * (100 - shows)) / 100 - widths["pm-wrong-col--episode"] - widths["pm-wrong-col--act"]).toBeGreaterThanOrEqual(16);
    });

    // An episode number such as S12E104 measured 58 pixels in its code token, and the cell's padding takes 24 more.
    it("gives Episode room for its number in its code token and no more", () => {
        expect(remWidths("width")["pm-wrong-col--episode"]).toBeGreaterThanOrEqual((58 + 24) / 16);
        expect(remWidths("width")["pm-wrong-col--episode"]).toBeLessThan(6.5);
    });

    // Open and Hide are two small icon buttons of 28 pixels with 4 between them, and the cell's
    // padding takes 12 on the left and the table's inset 24 on the right, so a narrower column lets
    // the buttons run past the cell and out of line with Hide All above them.
    it("gives the buttons room for Open and Hide, so the row's Hide ends where the series' Hide All does", () => {
        expect(remWidths("width")["pm-wrong-col--act"]).toBeGreaterThanOrEqual((28 + 4 + 28 + 12 + 24) / 16);
        expect(rule(".pm-wrong-head__hide")?.["margin-left"]).toBe("auto");
    });

    // A table cell keeps 4px above and below its content, so the least height of the two lines makes
    // each file's row 52px, the height of a series' heading row.
    it("keeps every row two lines tall, each value on one line", () => {
        expect(rule(".pm-wrong-disk")?.["min-height"]).toBe("44px");
        expect(rule(".data-table .pm-wrong-head > th")?.height).toBe("52px");
        for (const selector of [".pm-wrong-holds", ".pm-wrong-file", ".pm-wrong-shows__text", ".pm-wrong-head__name"]) {
            expect(rule(selector)?.["white-space"], selector).toBe("nowrap");
        }
    });

    // A series' name has the size of a title on Title: No Match, so the two areas read alike.
    it("names each series at the size of a title on Title: No Match", () => {
        expect(rule(".pm-wrong-head__name")?.["font-size"]).toBe(rule(".pm-row-title")?.["font-size"]);
    });

    it("draws another episode in the warning color and no episode muted", () => {
        expect(rule(".pm-wrong-shows")?.color).toBe("var(--warning-text)");
        expect(rule(".pm-wrong-shows--none")?.color).toBe("var(--text-muted)");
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

describe("the season table of an episode order card", () => {
    /** The weight the stylesheet gives each cell of a row, and each tag in its name, keyed by what it is. */
    function weights(rowClass) {
        const style = document.createElement("style");
        style.textContent = CSS;
        document.head.append(style);
        document.body.innerHTML = `
            <table class="pm-seasons pm-seasons--orders"><tbody>
                <tr class="${rowClass}"><th scope="row" class="pm-seasons__name"><span class="pm-seasons__label">TMDB Aired</span> <small>Closest</small></th>
                <td class="pm-seasons__fit is-all">12 of 12</td><td class="pm-seasons__plex">Offered</td><td data-season="1">10</td><td data-season="2">12</td></tr>
            </tbody></table>`;
        const row = document.querySelector("tr");
        const weight = (element) => getComputedStyle(element).getPropertyValue("font-weight");
        const found = {
            name: weight(row.querySelector(".pm-seasons__label")),
            cells: [...new Set(Array.from(row.querySelectorAll("td")).map(weight))],
            tags: [...new Set(Array.from(row.querySelectorAll("small")).map(weight))],
        };
        style.remove();

        return found;
    }

    it("draws On Disk, the row every order is compared to, in bold, its name and every count", () => {
        const disk = weights("pm-seasons__disk");

        expect(disk.name).toBe("600");
        expect(disk.cells).toEqual(["600"]);
    });

    it("keeps every order's row plain, the card's washed order and an order with every file included", () => {
        expect(weights("is-card-order").cells).toEqual(["400"]);
        expect(weights("").cells).toEqual(["400"]);
        expect(weights("is-card-order").tags).toEqual(["400"]);
    });
});

/** The declarations of the stylesheet's own `.pm-details-mark` rule, by property. */
function detailsMarkRule() {
    const block = /(?:^|\n)\.pm-details-mark\s*\{([^}]*)\}/u.exec(CSS)?.[1] ?? "";
    return Object.fromEntries(block.split(";").map((part) => part.split(":").map((side) => side.trim())).filter(([name, value]) => name && value).map(([name, ...rest]) => [name, rest.join(":")]));
}

describe("the provider's mark in a Details table's heading", () => {
    /**
     * COMPARE-EPISODES-EVERY-SERVER-AND-ROWS extra 1: the 24 pixel square stood 16 pixels tall in
     * the line with margins of 4 pixels, which made every Title Matching Details heading 27.4
     * pixels tall where its text gives 25.5. Margins of half what the square exceeds the font size
     * leave it one em tall in the line, so the heading keeps its text's height and the mark stays
     * centered in the cell.
     */
    it("stands one em tall in the line, so a heading with a mark is as tall as one without", () => {
        const rule = detailsMarkRule();

        expect([rule.width, rule.height]).toEqual(["24px", "24px"]);
        expect(rule["margin-block"]).toBe("calc((1em - 24px) / 2)");
        expect(rule["vertical-align"]).toBe("middle");
    });
});
