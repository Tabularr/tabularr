/**
 * The library shelf's first peek opens on a sideways crossing from one poster into the next or
 * a rest on a poster, and a pass over the shelf opens nothing.
 *
 * Mirrors: web/assets/js/app/peek-intent.js
 *
 * The paths are tools/peek-intent-sim.mjs's, over the shelf measured at 1280 by 800.
 */

import {describe, expect, it} from "vitest";
import {firstPeek, INTENT_FIGURES, PeekIntent} from "app/peek-intent";
import {PEEK_PATHS} from "./peek-paths-fixture.js";

const SHELF = PEEK_PATHS.shelf;

/** @param {number} x @param {number} y @returns {string} */
function posterAt(x, y) {
    if (y < SHELF.top || y > SHELF.top + SHELF.height) {
        return "";
    }
    const offset = x - SHELF.left;
    const index = Math.floor(offset / (SHELF.width + SHELF.gap));
    if (offset < 0 || index >= SHELF.count || offset - index * (SHELF.width + SHELF.gap) > SHELF.width) {
        return "";
    }
    return String(index + 1);
}

/** @param {number[][]} samples @returns {import("app/peek-intent").PointerSample[]} */
function label(samples) {
    return samples.map(([t, x, y]) => ({
        t, x, y,
        titleId: posterAt(x, y),
        row: y >= SHELF.top - 2 && y <= SHELF.top + SHELF.height + 2,
    }));
}

/** Today's rule, the first poster the pointer stays on for 280 ms. */
function todayPeek(path) {
    let on = "";
    let since = 0;
    for (const sample of path) {
        if (sample.titleId !== on) {
            on = sample.titleId;
            since = sample.t;
        }
        if (on !== "" && sample.t - since >= 280) {
            return sample.t;
        }
    }
    return null;
}

/** A straight line of samples every 8 ms, from one point to another at a steady speed. */
function line(from, to, ms, start = 0) {
    const samples = [];
    for (let t = 0; t <= ms; t += 8) {
        samples.push([start + t, from[0] + (to[0] - from[0]) * t / ms, from[1] + (to[1] - from[1]) * t / ms]);
    }
    return samples;
}

describe("a pass over the shelf", () => {
    it("opens nothing, on the slow passes that today's 280 ms opens as well", () => {
        const paths = PEEK_PATHS.passes.map(label);
        expect(paths.some((path) => todayPeek(path) !== null)).toBe(true);

        paths.forEach((path) => expect(firstPeek(path)).toBeNull());
    });

    it("opens nothing on a steady crawl straight down through a poster", () => {
        // 75 px of poster in 600 ms, 125 px/s, over twice the time today's peek waits.
        expect(firstPeek(label(line([700, 100], [700, 300], 1600)))).toBeNull();
    });

    it("opens nothing on a diagonal pass that crosses posters at a shallow angle", () => {
        // 540 px/s down and to the left, 20 px down for every 50 px across.
        expect(firstPeek(label(line([1000, 110], [700, 230], 600)))).toBeNull();
    });
});

describe("a rest on a poster", () => {
    it("shows that poster's peek about as soon as today's 280 ms, or sooner", () => {
        for (const rest of PEEK_PATHS.rests) {
            const peekAt = firstPeek(label(rest.samples));
            expect(peekAt).not.toBeNull();
            const shownAfter = peekAt.titleId === rest.poster ? peekAt.t - rest.entered : Math.max(peekAt.t, rest.entered) + 60 - rest.entered;
            expect(shownAfter).toBeLessThanOrEqual(320);
        }
    });

    it("opens once the pointer has stayed within the radius for the rest time", () => {
        const still = [[8, 701, 191], [40, 699, 189], [70, 701, 190], [90, 700, 190]];
        const path = label([...line([700, 100], [700, 190], 200), ...still.map(([t, x, y]) => [t + 200, x, y])]);
        const peekAt = firstPeek(path);

        expect(peekAt?.titleId).toBe("4");
        expect(peekAt?.t).toBeGreaterThan(200);
        expect(peekAt?.t).toBeLessThanOrEqual(208 + INTENT_FIGURES.restMs + INTENT_FIGURES.restSlackMs);
    });

    it("waits while the pointer keeps drifting past the radius, and opens once it stops", () => {
        // 150 px/s, so it leaves the radius well inside the rest time.
        const drift = label(line([700, 160], [700, 215], 55 * 1000 / 150));
        const stopped = drift[drift.length - 1].t;

        expect(firstPeek(drift)?.t).toBeGreaterThan(stopped);
    });
});

describe("a slide along the posters", () => {
    it("opens at its first crossing into the next poster", () => {
        for (const slide of PEEK_PATHS.slides) {
            const peekAt = firstPeek(label(slide.samples));
            expect(peekAt).not.toBeNull();
            expect(peekAt.t).toBeLessThanOrEqual(slide.crossing);
        }
    });

    it("opens the next poster on a level crossing without any rest", () => {
        const path = label(line([560, 190], [760, 192], 300));
        const peekAt = firstPeek(path);

        expect(peekAt?.titleId).toBe("4");
        expect(peekAt?.t).toBe(path.find((sample) => sample.titleId === "4").t);
    });

    it("counts no crossing from a poster left too long ago", () => {
        const intent = new PeekIntent();
        [0, 20, 40, 60, 80, 100].forEach((t) => intent.sample({t, x: 670 + t / 3, y: 190, titleId: "4", row: true}));
        intent.sample({t: 110, x: 712, y: 190, titleId: "", row: true});
        const entered = 100 + INTENT_FIGURES.crossGapMs + 1;

        expect(intent.sample({t: entered, x: 720, y: 190, titleId: "5", row: true})).toEqual({restAt: entered + INTENT_FIGURES.restMs});
    });
});

describe("the intent's timer", () => {
    it("reports a rest a late sample finds still in place, as a busy page delivers it", () => {
        const intent = new PeekIntent();
        intent.sample({t: 0, x: 700, y: 190, titleId: "4", row: true});

        expect(intent.sample({t: INTENT_FIGURES.restMs + 50, x: 702, y: 191, titleId: "4", row: true})).toEqual({open: "4"});
    });

    it("counts no rest from a sample that has already moved on at the rest time", () => {
        const intent = new PeekIntent();
        intent.sample({t: 0, x: 700, y: 170, titleId: "4", row: true});

        expect(intent.sample({t: INTENT_FIGURES.restMs, x: 700, y: 170 + INTENT_FIGURES.restRadiusPx + 2, titleId: "4", row: true}))
            .toEqual({restAt: 2 * INTENT_FIGURES.restMs});
    });

    it("forgets the rest once the pointer leaves the poster", () => {
        const intent = new PeekIntent();
        intent.sample({t: 0, x: 700, y: 190, titleId: "4", row: true});
        intent.sample({t: 10, x: 700, y: 140, titleId: "", row: false});

        expect(intent.due(INTENT_FIGURES.restMs + 10)).toBeNull();
    });
});
