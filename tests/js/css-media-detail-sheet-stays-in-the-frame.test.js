import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The sheet under the detail band stays inside the media panel's frame at every height the frame
 * passes through, so no row of any of its tabs draws over the path bar and the table under the panel.
 *
 * The frame's height moves from the band's to the band's and the sheet's while the sheet opens,
 * and it keeps the shorter height for as long as a browser does not draw, as in a tab in the
 * background. The detail view does not clip what it holds, because its band's menus hang below it,
 * so its sheet must take only the height the frame gives it under the band, never more than the
 * sheet's own height, and each tab's pane scrolls inside the sheet. The library band's drawer and
 * the selection band's sheet sit in views that clip.
 *
 * The test reads the declarations of the rules each element matches from the stylesheets and lays
 * the detail view out as a flex column does: the band keeps its height, and a sheet whose flex lets
 * it shrink and whose minimum height is zero takes what is left, up to its basis.
 */
const read = (/** @type {string} */ file) => {
    /** @type {Record<string, Record<string, string>>} */
    const rules = {};
    postcss.parse(readFileSync(file, "utf8")).walkRules((rule) => {
        if (rule.parent?.type !== "root") {
            return;
        }
        rule.selectors.forEach((selector) => {
            rule.walkDecls((decl) => {
                rules[selector] = {...rules[selector], [decl.prop]: decl.value};
            });
        });
    });
    return rules;
};
const detail = read("web/assets/css/app/media-detail-panel.css");
const panel = read("web/assets/css/app/media-panel.css");

const BAND = 122;
const SHEET = 220;

/** A value with the band's and the sheet's custom properties put in. */
function resolved(/** @type {string} */ value) {
    return value
        .replace(/var\(--media-panel-band(?:,\s*\d+px)?\)/g, `${BAND}px`)
        .replace(/var\(--media-panel-sheet(?:,\s*\d+px)?\)/g, `${SHEET}px`);
}

/** A length in pixels, a bare 0 included, or undefined for anything else. */
function px(/** @type {string|undefined} */ value) {
    const match = value === undefined ? null : resolved(value).match(/^(\d+(?:\.\d+)?)(?:px)?$/);
    return match ? Number.parseFloat(match[1]) : undefined;
}

/** The sheet's height in a detail view `frame` pixels high, as a flex column lays it out. */
function sheetHeight(/** @type {number} */ frame) {
    const sheet = detail[".media-detail__sheet"];
    const [grow = "0", shrink = "1", basis = "auto"] = (sheet.flex === "none" ? "0 0 auto" : resolved(sheet.flex ?? "0 1 auto")).split(/\s+/);
    const size = px(basis === "auto" ? sheet.height : basis) ?? 0;
    const minimum = px(sheet["min-height"]) ?? size;
    const room = frame - BAND;
    if (Number(grow) > 0 && room > size) {
        return room;
    }
    if (Number(shrink) > 0 && room < size) {
        return Math.max(minimum, room);
    }
    return size;
}

describe("the detail view's sheet in the media panel's frame", () => {
    it("lays the detail view out as a column the frame's height, with a band that keeps its height", () => {
        expect(detail[".media-detail"].display).toBe("flex");
        expect(detail[".media-detail"]["flex-direction"]).toBe("column");
        expect(detail[".media-detail"].height).toBe("100%");
        expect(detail[".media-detail__band"].flex).toBe("none");
        expect(px(detail[".media-detail__band"].height)).toBe(BAND);
        expect(panel[".media-panel-view--details"].overflow).toBe("visible");
        expect(panel[".media-panel-view"].overflow).toBe("hidden");
    });

    it("keeps the sheet inside the frame at every height the frame passes through while it opens", () => {
        for (let frame = BAND; frame <= BAND + SHEET; frame += 2) {
            expect(BAND + sheetHeight(frame), `a frame ${frame}px high`).toBeLessThanOrEqual(frame);
        }
        expect(sheetHeight(BAND + SHEET), "the open sheet keeps its whole height").toBe(SHEET);
    });

    it("scrolls each tab's pane inside the sheet, which clips the padding a pane keeps however short it is", () => {
        expect(detail[".media-detail__pane"].height).toBe("100%");
        expect(detail[".media-detail__pane"].overflow).toBe("auto");
        expect(detail[".media-detail__sheet"].overflow).toBe("hidden");
    });
});
