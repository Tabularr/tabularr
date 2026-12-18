import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * What the library band's slim line keeps in a narrow window, as library-stats-panel.css lays it
 * out. The line holds the library's name, its figures, the Analyzing Libraries badge while a run
 * is under way, the recent count with Show in Table, the band options button, and Explore Library.
 * At the narrowest supported window, 720px, those need about 255px more than the line has, so
 * below the Narrow breakpoint, 960px, the line leaves out the recent part, and below the Compact
 * breakpoint, 1200px, the recent count drops its days, which at 960px with the badge are about
 * 90px too many, which the full band
 * and the drawer still show, and the name keeps its first letters before its ellipsis, so neither
 * it nor anything else is pushed out of the line. The line's head holds the name, the figures, and
 * the badge in one row, so it takes none of the 270px cap the full band's name column has there.
 *
 * jsdom draws no layout, so the test reads the rules from the stylesheet, and the widths the
 * figures above come from were measured in the browser at 720px.
 */
const sheet = postcss.parse(readFileSync("web/assets/css/app/library-stats-panel.css", "utf8"));
const SLIM = '.media-panel-shell[data-band="slim"]';

/** The declarations of every rule whose selector names the class in a slim shell, by media query. */
function declarationsFor(className, media) {
    const found = {};
    sheet.walkRules((rule) => {
        const parent = rule.parent?.type === "atrule" ? rule.parent.params : "";
        if (parent !== media || !rule.selector.includes(SLIM) || !rule.selector.includes(className)) {
            return;
        }
        rule.walkDecls((decl) => {
            found[decl.prop] = decl.value;
        });
    });
    return found;
}

describe("the library band's slim line", () => {
    it("leaves out the recent part below the Narrow breakpoint", () => {
        expect(declarationsFor(".library-stats-shelf__eyebrow", "(width < 960px)").display).toBe("none");
        expect(declarationsFor(".library-stats-shelf__count", "(width < 960px)").display).toBe("none");
    });

    it("drops the days of the recent count below the Compact breakpoint, so the badge fits beside it at 960px", () => {
        expect(declarationsFor(".library-stats-shelf__since", "(width < 1200px)").display).toBe("none");
    });

    it("keeps the recent part at a wider window", () => {
        expect(declarationsFor(".library-stats-shelf__eyebrow", "").display).toBeUndefined();
        expect(declarationsFor(".library-stats-shelf__count", "").display).toBeUndefined();
    });

    it("is not held to the full band's narrow name column, whose 270px cap would squeeze the name to nothing", () => {
        expect(declarationsFor(".library-stats-head", "")["max-width"]).toBe("none");
    });

    it("keeps the first letters of the library's name", () => {
        expect(declarationsFor(".library-stats-name", "")["min-width"]).toBe("4em");
    });
});
