import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The media panel's height for each band, view, and sheet, as media-panel.css sizes its frame.
 *
 * The frame's height is the band's height, and the sheet's under it while the shell's
 * `data-sheet` is open. Slim is one 44px line for the library band as for the detail and the
 * selection bands, so clearing the selection or clicking a row never moves the table, and the
 * drawer still opens under the slim library band. Full stays 122px for every view.
 *
 * The test resolves the frame's custom properties the way the cascade does, from the rules
 * whose selector matches a frame in a shell with those attributes, the more specific and then
 * the later one winning, and adds up the pixel lengths their `calc()` names.
 */
const sheet = "web/assets/css/app/media-panel.css";
const PROPERTIES = ["--media-panel-band", "--media-panel-sheet", "--media-panel-height"];

/** The declarations of the panel's three heights, in source order. */
const declarations = [];
postcss.parse(readFileSync(sheet, "utf8")).walkDecls((decl) => {
    if (PROPERTIES.includes(decl.prop) && decl.parent?.type === "rule" && decl.parent.parent?.type === "root") {
        decl.parent.selectors.forEach((selector) => declarations.push({selector, prop: decl.prop, value: decl.value}));
    }
});

/**
 * A selector's specificity as one number, ids then classes, attributes, and pseudo-classes then
 * types. An `:is()` counts as its most specific argument.
 *
 * @param {string} selector
 * @returns {number}
 */
function specificity(selector) {
    let rest = selector;
    let total = 0;
    rest = rest.replace(/:is\(((?:[^()]|\([^()]*\))*)\)/g, (_match, list) => {
        total += Math.max(...list.split(",").map((part) => specificity(part.trim())));
        return "";
    });
    total += (rest.match(/#[\w-]+/g) ?? []).length * 10000;
    total += (rest.match(/\.[\w-]+|\[[^\]]+\]|:(?!:)[\w-]+/g) ?? []).length * 100;
    total += (rest.replace(/\[[^\]]+\]/g, "").match(/(^|[\s>+~])[a-z][\w-]*/gi) ?? []).length;
    return total;
}

/**
 * The frame's height in pixels.
 *
 * @param {{band: string, view: string, sheet: string}} state
 * @returns {number}
 */
function frameHeight({band, view, sheet: sheetState}) {
    document.body.innerHTML = `<section class="media-panel-shell" data-band="${band}" data-sheet="${sheetState}">
        <div class="card card--flush media-panel-frame" data-view="${view}"></div></section>`;
    const frame = /** @type {HTMLElement} */ (document.querySelector(".media-panel-frame"));
    /** @type {Record<string, {value: string, weight: number, order: number}>} */
    const won = {};
    declarations.forEach((declaration, order) => {
        if (!frame.matches(declaration.selector)) {
            return;
        }
        const weight = specificity(declaration.selector);
        const held = won[declaration.prop];
        if (!held || weight > held.weight || (weight === held.weight && order > held.order)) {
            won[declaration.prop] = {value: declaration.value, weight, order};
        }
    });
    const resolve = (/** @type {string} */ value, depth = 0) => {
        expect(depth).toBeLessThan(5);
        return value.replace(/var\((--[\w-]+)\)/g, (_match, name) => {
            expect(won[name], `${name} is declared for ${band} ${view} ${sheetState}`).toBeDefined();
            return resolve(won[name].value, depth + 1);
        });
    };
    const lengths = resolve("var(--media-panel-height)").match(/\d+(?:\.\d+)?px/g) ?? [];
    return lengths.reduce((sum, length) => sum + Number.parseFloat(length), 0);
}

const VIEWS = ["idle", "details", "selection"];

describe("the media panel's height", () => {
    it("reads a selector's specificity as the cascade does", () => {
        expect(specificity(".media-panel-frame")).toBe(100);
        expect(specificity(".media-panel-shell[data-sheet=\"open\"] .media-panel-frame")).toBe(300);
        expect(specificity(".a .b:is([data-view=\"x\"], [data-view=\"y\"])")).toBe(300);
    });

    it("is one 44px line in every view with Slim on, so the table never moves when the selection changes", () => {
        expect(VIEWS.map((view) => frameHeight({band: "slim", view, sheet: "closed"}))).toEqual([44, 44, 44]);
    });

    it("stays 122px in every view with Full on", () => {
        expect(VIEWS.map((view) => frameHeight({band: "full", view, sheet: "closed"}))).toEqual([122, 122, 122]);
    });

    it("keeps the full band 122px below the Narrow breakpoint too, where the Metadata line moves under the tabs", () => {
        /** @type {string[]} */
        const narrow = [];
        postcss.parse(readFileSync(sheet, "utf8")).walkAtRules("media", (query) => {
            query.walkDecls("--media-panel-band", (decl) => {
                narrow.push(`${query.params}: ${decl.value}`);
            });
        });

        expect(narrow).toEqual([]);
    });

    it("opens the drawer under the slim library band as under the Full one, at the sheet's 220px", () => {
        expect(frameHeight({band: "slim", view: "idle", sheet: "open"})).toBe(44 + 220);
        expect(VIEWS.map((view) => frameHeight({band: "full", view, sheet: "open"}))).toEqual([342, 342, 342]);
    });
});
