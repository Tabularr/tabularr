import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * Where the library band puts the shelf's head line, with Recently Added and Explore Library, as
 * library-stats-panel.css lays out the band's row.
 *
 * The band's row is a grid of two columns, the library's name and figures, then the shelf. A shelf
 * with a strip of posters is taller than the band leaves, so its row is centered and the strip
 * spills evenly into both paddings. Without a strip the shelf is its head line alone, and a centered
 * row would carry it down to the middle of the band whenever the name column is short, as it is
 * while the figures wait for a library's first file. So the view marks that band, and its row fills
 * the band with the shelf head at the top, and its name column is only as wide as the name, so the
 * recent line starts right after it.
 *
 * jsdom draws no layout, so the test resolves the row's rules the way the cascade does, from the
 * rules outside a media query whose selector matches the row in a shell of that band, and places the
 * shelf head from the resolved alignment and column with the heights below.
 */
const sheet = "web/assets/css/app/library-stats-panel.css";
const view = "src/Web/Views/partials/library-stats-panel.php";
const WITHOUT_STRIP = "library-stats-rest--without-strip";
const PROPERTIES = ["display", "align-content", "grid-template-columns"];

/** The band's height less its two 10px paddings, the room the row has. */
const ROOM = 122 - 2 * 10;
/** The head column with the scope, the name, and the figures, and with the scope and the name only. */
const HEAD_WITH_FIGURES = 78;
const HEAD_WITHOUT_FIGURES = 40;
/** The shelf with its strip, taller than the room, and its head line alone. */
const SHELF_WITH_STRIP = 108;
const SHELF_HEAD = 22;
/** A short name, such as "Videos", and the row's gap between the columns. */
const NAME = 100;
const GAP = 24;

/** The declarations of the row's layout outside any media query, in source order. */
const declarations = [];
postcss.parse(readFileSync(sheet, "utf8")).walkDecls((decl) => {
    if (PROPERTIES.includes(decl.prop) && decl.parent?.type === "rule" && decl.parent.parent?.type === "root") {
        decl.parent.selectors.forEach((selector) => declarations.push({selector, prop: decl.prop, value: decl.value}));
    }
});

/**
 * A selector's specificity as one number, ids then classes, attributes, and pseudo-classes then types.
 *
 * @param {string} selector
 * @returns {number}
 */
function specificity(selector) {
    let total = (selector.match(/#[\w-]+/g) ?? []).length * 10000;
    total += (selector.match(/\.[\w-]+|\[[^\]]+\]|:(?!:)[\w-]+/g) ?? []).length * 100;
    total += (selector.replace(/\[[^\]]+\]/g, "").match(/(^|[\s>+~])[a-z][\w-]*/gi) ?? []).length;
    return total;
}

/**
 * The row's layout properties as the cascade resolves them.
 *
 * @param {{band: string, strip: boolean}} state
 * @returns {Record<string, string>}
 */
function rowStyle({band, strip}) {
    document.body.innerHTML = `<section class="media-panel-shell" data-band="${band}">
        <div class="library-stats-rest${strip ? "" : " " + WITHOUT_STRIP}"></div></section>`;
    const row = /** @type {HTMLElement} */ (document.querySelector(".library-stats-rest"));
    /** @type {Record<string, {value: string, weight: number, order: number}>} */
    const won = {};
    declarations.forEach((declaration, order) => {
        if (!row.matches(declaration.selector)) {
            return;
        }
        const weight = specificity(declaration.selector);
        const held = won[declaration.prop];
        if (!held || weight > held.weight || (weight === held.weight && order > held.order)) {
            won[declaration.prop] = {value: declaration.value, weight, order};
        }
    });
    return Object.fromEntries(Object.entries(won).map(([prop, {value}]) => [prop, value]));
}

/**
 * Where the shelf head starts in the band's Normal row: its top from the top of the room, and its
 * left from the start of the name.
 *
 * @param {{strip: boolean, figures: boolean}} state
 * @returns {{top: number, left: number}}
 */
function shelfHead({strip, figures}) {
    const style = rowStyle({band: "full", strip});
    expect(style.display).toBe("grid");
    const tallest = Math.max(figures ? HEAD_WITH_FIGURES : HEAD_WITHOUT_FIGURES, strip ? SHELF_WITH_STRIP : SHELF_HEAD);
    const align = style["align-content"] ?? "normal";
    // A row that fills the room starts at its top. A centered row is as tall as its tallest item.
    const top = align === "center" ? (ROOM - tallest) / 2 : 0;
    expect(["center", "stretch", "normal", "start"]).toContain(align);
    const first = (style["grid-template-columns"] ?? "").match(/^(minmax\(\s*\d+px\s*,\s*(\d+)px\s*\)|fit-content\(\s*(\d+)px\s*\))/);
    expect(first, `the name column of ${style["grid-template-columns"]}`).not.toBeNull();
    // A minmax column fills to its largest size in the band's width, and fit-content stops at the name.
    const column = first[2] !== undefined ? Number(first[2]) : Math.min(NAME, Number(first[3]));
    return {top, left: column + GAP};
}

describe("the library band's shelf head", () => {
    it("is marked by the class the view writes", () => {
        expect(readFileSync(view, "utf8")).toContain(WITHOUT_STRIP);
    });

    it("stays at the top of the band without a strip of posters, with the figures or without them", () => {
        expect(shelfHead({strip: false, figures: true}).top).toBe(0);
        expect(shelfHead({strip: false, figures: false}).top).toBe(0);
    });

    it("starts right after the name without a strip of posters", () => {
        expect(shelfHead({strip: false, figures: false}).left).toBe(NAME + GAP);
    });

    it("keeps its column with a strip, whose row is centered to spill evenly into both paddings", () => {
        expect(shelfHead({strip: true, figures: true})).toEqual({top: (ROOM - SHELF_WITH_STRIP) / 2, left: 420 + GAP});
        expect(shelfHead({strip: true, figures: false})).toEqual({top: (ROOM - SHELF_WITH_STRIP) / 2, left: 420 + GAP});
    });

    it("leaves the slim band its one line, whatever the shelf holds", () => {
        expect(rowStyle({band: "slim", strip: false}).display).toBe("flex");
        expect(rowStyle({band: "slim", strip: true}).display).toBe("flex");
    });
});
