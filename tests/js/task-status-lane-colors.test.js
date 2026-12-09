/**
 * Every drawing of a file's task state is calm and reads in every theme, and draws a state in one
 * fill and one ink wherever it appears.
 *
 * A task state is drawn in three places: the chip in a media row's select column and the label
 * that grows out of it, which the canvas grid reads from row-status.css, and the chip on a card of
 * the Posters view. Each stylesheet rule that names a state is found by its selector, in every
 * stylesheet under web/assets/css/app, so a new drawing is held to the same rule.
 *
 * A solid state draws a white glyph on a fill of middle lightness, as the failed chip's red is,
 * and never on the light neon highlight, whose dark ink was hard on the eyes. A tinted state,
 * blocked or unchanged, draws its hue's text on an opaque tint. In both, the glyph and the label's
 * text read at 4.5 to 1 against the fill, because the label is text at the smallest size.
 *
 * Mirrors: web/assets/css/app/row-status.css, web/assets/css/app/posters-view.css,
 * web/assets/css/app/tokens.css
 */

import fs from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";
import {color, inGamut, loadThemes, MINIMUM, ratio, srgb, substitute} from "../../tools/css-tone-contrast.mjs";

const ROOT = path.resolve(import.meta.dirname, "..", "..");
const CSS = path.join(ROOT, "web/assets/css/app");
const {themes} = loadThemes(ROOT);

/** The lane state each task status draws, as app/row-status maps them. */
const STATE_OF_STATUS = {
    failed: "failed", scanning: "running", queued: "queued", deferred: "deferred", blocked: "blocked",
    completed: "updated", updated: "updated", unchanged: "unchanged", skipped: "unchanged", "no-op": "unchanged",
};

/** The states, with the updated state first, because it is the one that drew a black glyph on the neon highlight. */
const STATES = ["updated", "unchanged", "blocked", "deferred", "queued", "running", "failed"];

/** The states drawn as a tint rather than as a solid fill. */
const TINTED = new Set(["blocked", "unchanged"]);

/** The lightness band of a solid fill, around the failed chip's red in either theme. */
const SOLID_LIGHTNESS = [0.45, 0.62];

/**
 * Every drawing of a task state: its stylesheet, its part, its state, and the background and
 * color its rule declares.
 *
 * @returns {{file: string, part: string, state: string, selector: string, background?: string, color?: string}[]}
 */
function drawings() {
    const found = [];
    for (const file of fs.readdirSync(CSS).filter((name) => name.endsWith(".css")).sort()) {
        postcss.parse(fs.readFileSync(path.join(CSS, file), "utf8")).walkRules((rule) => {
            const statuses = [...rule.selector.matchAll(/data-row-status="([\w-]+)"/gu)].map((match) => match[1]);
            const posterState = /data-lane-state="([\w-]+)"\]$/u.exec(rule.selector)?.[1];
            const states = new Set([...statuses.map((status) => STATE_OF_STATUS[status]), ...(posterState ? [posterState] : [])]);
            if (states.size === 0) {
                return;
            }
            const part = rule.selector.includes("::before") ? "label" : posterState ? "poster chip" : "chip";
            const declared = {};
            rule.walkDecls(/^(background|color)$/u, (declaration) => {
                declared[declaration.prop] = declaration.value;
            });
            for (const state of states) {
                found.push({file, part, state, selector: rule.selector, ...declared});
            }
        });
    }
    return found;
}

const all = drawings();

describe("the drawings of a file's task state", () => {
    it("are found in each place a state is drawn", () => {
        for (const state of STATES) {
            for (const part of ["chip", "label", "poster chip"]) {
                expect(all.some((drawing) => drawing.state === state && drawing.part === part), `${state} ${part}`).toBe(true);
            }
        }
    });

    for (const state of STATES) {
        it(`draw the ${state} state with its one fill and its one ink everywhere`, () => {
            for (const drawing of all.filter((found) => found.state === state)) {
                const where = `${drawing.file} ${drawing.selector}`;
                expect(drawing.background, where).toBe(`var(--lane-${state}-fill)`);
                expect(drawing.color, where).toBe(`var(--lane-${state}-ink)`);
            }
        });
    }
});

for (const [name, theme] of Object.entries(themes)) {
    describe(`the task state colors in ${name}`, () => {
        for (const state of STATES) {
            for (const drawing of all.filter((found) => found.state === state && found.background && found.color)) {
                const where = `the ${state} ${drawing.part} of ${drawing.file}`;
                it(`draw ${where} readably and calmly`, () => {
                    const fill = color(substitute(drawing.background, theme));
                    const ink = color(substitute(drawing.color, theme));
                    expect(fill?.alpha, `${where} has an opaque fill`).toBe(1);
                    expect(inGamut(fill), `${where} has a fill inside sRGB`).toBe(true);
                    if (!TINTED.has(state)) {
                        expect(srgb(ink), `${where} draws a white glyph`).toEqual(srgb(color(substitute("var(--white)", theme))));
                        expect(fill.l, `${where} has a fill of middle lightness`).toBeGreaterThanOrEqual(SOLID_LIGHTNESS[0]);
                        expect(fill.l, `${where} has a fill of middle lightness`).toBeLessThanOrEqual(SOLID_LIGHTNESS[1]);
                    }
                    expect(ratio(srgb(ink), srgb(fill)), `${where} reads at ${MINIMUM} to 1`).toBeGreaterThanOrEqual(MINIMUM);
                });
            }
        }
    });
}
