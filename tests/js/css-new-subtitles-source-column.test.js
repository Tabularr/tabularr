import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The Source column of New Subtitles says where a subtitle came from and when, each on one line,
 * so a row never grows a third line for a label such as Already in the library. Its width is the
 * longest label with its icon, Checked in Edit Subtitles, which measured 181 pixels at the
 * page's size and 156 pixels at the caption size the layouts below 1440 pixels use.
 */
const sheet = postcss.parse(readFileSync("web/assets/css/app/new-subtitles.css", "utf8"));

/**
 * The declarations of a rule, at the top level or inside the media query given.
 *
 * @param {string} selector
 * @param {string} [media]
 */
function declared(selector, media) {
    /** @type {Record<string, string>} */
    const values = {};
    sheet.walkRules((rule) => {
        const parent = rule.parent;
        const inMedia = parent?.type === "atrule" && /** @type {import("postcss").AtRule} */ (parent).params === media;
        if ((media === undefined ? parent?.type === "root" : inMedia) && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

/** @param {string} columns the --ns-cols value, whose fifth track is the Source column */
function sourceWidth(columns) {
    return Number.parseFloat(columns.split(/\s+(?![^(]*\))/)[4] ?? "0");
}

describe("the Source column of New Subtitles", () => {
    it("keeps where a subtitle came from and when on one line each", () => {
        expect(declared(".ns-source-what")["white-space"]).toBe("nowrap");
        expect(declared(".ns-when")["white-space"]).toBe("nowrap");
    });

    it("is as wide as its longest label at the page's size", () => {
        expect(sourceWidth(declared(".ns-list")["--ns-cols"] ?? "")).toBeGreaterThanOrEqual(184);
    });

    it("is as wide as its longest label at the caption size below 1440 pixels", () => {
        const compact = "(width < 1440px)";
        expect(declared(".ns-source-what", compact)["font-size"]).toBe("var(--text-caption)");
        expect(sourceWidth(declared(".ns-list", compact)["--ns-cols"] ?? "")).toBeGreaterThanOrEqual(160);
    });
});

/** The pixels of a spacing token the page's columns use. */
const SPACE = {"var(--space-6)": 12, "var(--space-8)": 16, "var(--space-10)": 24};

/** The page keeps 32 pixels free on each side of the list. */
const PAGE_MARGINS = 64;

/**
 * The narrowest list that holds every column of a layout: each track at its least width, the
 * gaps between the tracks, and the inset on both sides of a row.
 *
 * @param {Record<string, string>} list the declarations of .ns-list in one layout
 */
function leastWidth(list) {
    const tracks = (list["--ns-cols"] ?? "").split(/\s+(?![^(]*\))/);
    const least = tracks.map((track) => Number.parseFloat(track.replace(/^minmax\(/, "")));
    return least.reduce((sum, width) => sum + width, 0) + (tracks.length - 1) * (SPACE[list["--ns-gap"] ?? ""] ?? Number.NaN) + 2 * (SPACE[list["--ns-inset"] ?? ""] ?? Number.NaN);
}

/**
 * A row is a grid of fixed tracks inside a card that clips what overflows, so a layout whose
 * tracks need more than the window gives cuts the Checked button off at the right edge. Each
 * layout therefore fits the narrowest window that draws it: the full one at 1440 pixels, the
 * one with narrower columns at 1280, and the one whose buttons show their icons alone at 960.
 */
describe("the columns of New Subtitles", () => {
    it("fit the narrowest window that draws the full layout", () => {
        expect(leastWidth(declared(".ns-list")) + PAGE_MARGINS).toBeLessThanOrEqual(1440);
    });

    it("fit a window of 1280 pixels with the names on the buttons", () => {
        expect(leastWidth(declared(".ns-list", "(width < 1440px)")) + PAGE_MARGINS).toBeLessThanOrEqual(1280);
    });

    it("keep a movie's longest release whole in the Video column down to 1280 pixels", () => {
        // Bluray-1080p Remux measured 135 pixels at the page's size.
        for (const media of [undefined, "(width < 1440px)"]) {
            const tracks = (declared(".ns-list", media)["--ns-cols"] ?? "").split(/\s+(?![^(]*\))/);
            expect(Number.parseFloat((tracks[1] ?? "").replace(/^minmax\(/, ""))).toBeGreaterThanOrEqual(135);
        }
    });

    it("give the buttons' column the width of four icon buttons below 1280 pixels", () => {
        // Review, Delete and Blacklist, Move to Trash, and Checked measured 38, 40, 40, and 34
        // pixels with three gaps of 6, and a narrower column lets the first one cover the alerts.
        const tracks = (declared(".ns-list", "(width < 1280px)")["--ns-cols"] ?? "").split(/\s+(?![^(]*\))/);
        expect(Number.parseFloat(tracks[6] ?? "0")).toBeGreaterThanOrEqual(170);
    });

    it("fit a window of 960 pixels with the icons alone", () => {
        const narrower = declared(".ns-list", "(width < 1440px)");
        const compact = {...narrower, ...declared(".ns-list", "(width < 1280px)")};
        expect(declared(".ns-btn-label", "(width < 1280px)").display).toBe("none");
        expect(leastWidth(compact) + PAGE_MARGINS).toBeLessThanOrEqual(960);
    });
});

/**
 * The copy button beside a file's name is drawn only while the pointer is over the name's line or
 * the button's place, or while the button has the keyboard's focus, so its icon never stands
 * crooked beside the flags' icons in every row. It is hidden by its opacity alone, so its place
 * keeps its width and stays the button a pointer finds.
 */
describe("the copy button of New Subtitles", () => {
    it("is hidden until its line is hovered or it has the focus, and keeps its place", () => {
        const copy = declared(".ns-copy");
        expect(copy.opacity).toBe("0");
        expect(copy.visibility).toBeUndefined();
        expect(copy.display).toBeUndefined();
        expect(declared(".ns-subtitle-detail:hover .ns-copy").opacity).toBe("1");
        expect(declared(".ns-copy:focus-visible").opacity).toBe("1");
    });

    it("is drawn always on a screen with no pointer that hovers", () => {
        expect(declared(".ns-copy", "(hover: none)").opacity).toBe("1");
    });
});
