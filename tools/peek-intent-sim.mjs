/**
 * Replays modeled pointer paths over the library shelf through app/peek-intent and prints how
 * often a pass opens a peek, how soon a rest on a poster shows its peek, and whether a sideways
 * slide opens at its first crossing.
 *
 *     node tools/peek-intent-sim.mjs [--seed=1] [--grid] [--json=paths.json] [--fixture=file.js]
 *
 * The shelf is the one measured at 1280 by 800: posters 50 px wide and 75 px tall, 10 px apart,
 * from x 479 at y 149.5, the toolbar above it and the table from y 286. A reach follows a
 * minimum jerk profile whose time follows Fitts' law, slowed by up to four times, with a bend, a
 * tremor, a mouse that reports at 125 Hz or 60 Hz, and on three passes in ten a trackpad's
 * clutch partway. `--grid` tries the figures around the chosen ones. `--json` replays recorded
 * paths, a list of `{kind, samples: [{t, x, y, titleId?, row?}]}`, and a sample that names its poster
 * and row keeps them, so a path recorded at any window size replays as it was.
 * `--fixture` writes a few paths of each kind as the module tests/js/peek-intent.test.js reads.
 */

import {readFileSync, writeFileSync} from "node:fs";
import {firstPeek, INTENT_FIGURES} from "../web/assets/js/app/peek-intent.js";

const SHELF = {left: 479, top: 149.5, width: 50, height: 75, gap: 10, count: 13};
/** The peek's delay today: 280 ms on a poster opens it, and 60 ms switches to the next. */
const TODAY_OPEN_MS = 280;
const SWITCH_MS = 60;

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

function random(seed) {
    let state = seed >>> 0;
    return () => {
        state = (state * 1664525 + 1013904223) >>> 0;
        return state / 4294967296;
    };
}

const args = Object.fromEntries(process.argv.slice(2).map((arg) => {
    const [key, value] = arg.replace(/^--/, "").split("=");
    return [key, value ?? "1"];
}));
const rand = random(Number(args.seed || 1));
const between = (low, high) => low + (high - low) * rand();
const gauss = () => Math.sqrt(-2 * Math.log(rand() || 1e-9)) * Math.cos(2 * Math.PI * rand());

/** One reach from a point to a point, as samples, with the time it stops. */
function reach(from, to, {start = 0, pace = 1, rateMs = 8, hold = 400, target = 30} = {}) {
    const distance = Math.hypot(to.x - from.x, to.y - from.y);
    const seconds = (0.1 + 0.15 * Math.log2(distance / target + 1)) * pace;
    const bend = between(-0.08, 0.08) * distance;
    const nx = -(to.y - from.y) / (distance || 1);
    const ny = (to.x - from.x) / (distance || 1);
    const samples = [];
    let t = start;
    const end = start + seconds * 1000;
    while (t <= end + hold) {
        const tau = Math.min(1, (t - start) / (seconds * 1000));
        const s = 10 * tau ** 3 - 15 * tau ** 4 + 6 * tau ** 5;
        const arc = Math.sin(Math.PI * tau) * bend;
        samples.push({
            t,
            x: from.x + (to.x - from.x) * s + nx * arc + gauss() * 0.4,
            y: from.y + (to.y - from.y) * s + ny * arc + gauss() * 0.4,
        });
        t += rateMs * between(0.85, 1.15);
    }
    return {samples, end};
}

const label = (samples) => samples.map((sample) => ({
    ...sample,
    titleId: posterAt(sample.x, sample.y),
    row: sample.y >= SHELF.top - 2 && sample.y <= SHELF.top + SHELF.height + 2,
}));

/** Passes from the toolbar to the table. */
function passes(count) {
    const paths = [];
    for (let index = 0; index < count; index += 1) {
        const from = {x: between(700, 1250), y: between(62, 112)};
        const to = {x: between(30, 1250), y: between(290, 780)};
        const pace = between(0.8, 4);
        const rateMs = rand() < 0.5 ? 8 : 16.7;
        if (rand() < 0.3) {
            const split = between(0.25, 0.75);
            const middle = {x: from.x + (to.x - from.x) * split, y: from.y + (to.y - from.y) * split};
            const first = reach(from, middle, {pace, rateMs, hold: between(60, 250)});
            const last = first.samples[first.samples.length - 1];
            const second = reach(last, to, {start: last.t + rateMs, pace, rateMs, hold: 200});
            paths.push({samples: label([...first.samples, ...second.samples]), clutch: true});
        } else {
            paths.push({samples: label(reach(from, to, {pace, rateMs, hold: 200}).samples), clutch: false});
        }
    }
    return paths;
}

/** Reaches that end on a poster, with when the pointer entered it for good. */
function rests(count) {
    const paths = [];
    for (let index = 0; index < count; index += 1) {
        const poster = Math.floor(between(0, SHELF.count));
        const to = {
            x: SHELF.left + poster * (SHELF.width + SHELF.gap) + between(10, SHELF.width - 10),
            y: SHELF.top + between(15, SHELF.height - 15),
        };
        const from = rand() < 0.5
            ? {x: between(700, 1250), y: between(62, 112)}
            : {x: between(30, 1250), y: between(290, 600)};
        const {samples, end} = reach(from, to, {pace: between(0.8, 2.5), rateMs: rand() < 0.5 ? 8 : 16.7, hold: 700, target: 20});
        const labeled = label(samples);
        const id = String(poster + 1);
        const entered = labeled.find((sample, at) => sample.titleId === id && labeled.slice(at).every((later) => later.titleId === id))?.t ?? end;
        paths.push({samples: labeled, poster: id, entered, stopped: end});
    }
    return paths;
}

/** Sideways sweeps along the posters, after the pointer came down onto one. */
function slides(count) {
    const paths = [];
    for (let index = 0; index < count; index += 1) {
        const y = SHELF.top + between(20, SHELF.height - 20);
        const fromPoster = Math.floor(between(1, 11));
        const from = {x: SHELF.left + fromPoster * 60 + between(10, 40), y};
        const to = {x: from.x + between(120, 360) * (rand() < 0.5 ? 1 : -1), y: y + between(-10, 10)};
        to.x = Math.max(SHELF.left + 5, Math.min(SHELF.left + SHELF.count * 60 - 15, to.x));
        const lead = label(reach({x: from.x + between(-30, 30), y: SHELF.top - 60}, from, {pace: between(0.8, 1.5), hold: 0}).samples);
        const start = lead[lead.length - 1].t + between(0, 40);
        const sweep = label(reach(from, to, {start, pace: between(0.8, 3), rateMs: rand() < 0.5 ? 8 : 16.7, hold: 0}).samples);
        const home = posterAt(from.x, from.y);
        const crossing = sweep.find((sample) => sample.titleId !== "" && sample.titleId !== home);
        paths.push({samples: [...lead, ...sweep], crossing});
    }
    return paths;
}

function percentile(values, share) {
    const sorted = [...values].sort((a, b) => a - b);
    return sorted.length === 0 ? NaN : sorted[Math.min(sorted.length - 1, Math.floor(share * sorted.length))];
}

/** Today's rule on a path: the first poster the pointer stays on for 280 ms. */
function todayPeek(samples) {
    let on = "";
    let since = 0;
    for (const sample of samples) {
        if (sample.titleId !== on) {
            on = sample.titleId;
            since = sample.t;
        }
        if (on !== "" && sample.t - since >= TODAY_OPEN_MS) {
            return {titleId: on, t: since + TODAY_OPEN_MS};
        }
    }
    return null;
}

const passList = passes(Number(args.passes || 4000));
const restList = rests(2000);
const slideList = slides(2000);

function evaluate(figures) {
    const passOpen = passList.filter((path) => firstPeek(path.samples, figures) !== null).length;
    const shown = [];
    let missed = 0;
    for (const rest of restList) {
        const peekAt = firstPeek(rest.samples, figures);
        if (peekAt === null) {
            missed += 1;
            continue;
        }
        // A neighbor opened on the way switches to the poster 60 ms after the pointer reaches it.
        shown.push(peekAt.titleId === rest.poster ? peekAt.t - rest.entered : Math.max(peekAt.t, rest.entered) + SWITCH_MS - rest.entered);
    }
    let atCrossing = 0;
    for (const slide of slideList) {
        const peekAt = firstPeek(slide.samples, figures);
        if (peekAt !== null && slide.crossing && peekAt.t <= slide.crossing.t) {
            atCrossing += 1;
        }
    }
    return {passOpen, restMedian: percentile(shown, 0.5), rest90: percentile(shown, 0.9), restMissed: missed, slideAtCrossing: atCrossing};
}

const today = {
    passOpen: passList.filter((path) => todayPeek(path.samples) !== null).length,
    shown: restList.map((rest) => {
        const peekAt = todayPeek(rest.samples);
        return peekAt === null ? Infinity : (peekAt.titleId === rest.poster ? peekAt.t : Math.max(peekAt.t, rest.entered) + SWITCH_MS) - rest.entered;
    }),
};
console.log(`today (280 ms): passes opening ${today.passOpen} of ${passList.length}, clutched ${passList.filter((path) => path.clutch).length};`
    + ` rest shown after entering, median ${Math.round(percentile(today.shown, 0.5))} ms, 90th ${Math.round(percentile(today.shown, 0.9))} ms`);

const format = (figures, result) => `${JSON.stringify(figures)} -> passes opening ${result.passOpen}, rest median ${Math.round(result.restMedian)} ms,`
    + ` 90th ${Math.round(result.rest90)} ms, missed ${result.restMissed}, slides at first crossing ${result.slideAtCrossing} of ${slideList.length}`;

console.log("chosen " + format(INTENT_FIGURES, evaluate(INTENT_FIGURES)));
{
    const opened = passList.filter((path) => firstPeek(path.samples) !== null);
    // A crossing alone opens the same peek with the rest turned off.
    const byRest = opened.filter((path) => {
        const crossing = firstPeek(path.samples, {restMs: Infinity});
        return crossing === null || crossing.t !== firstPeek(path.samples).t;
    });
    console.log(`  of the passes opening: clutched ${opened.filter((path) => path.clutch).length}, smooth ${opened.filter((path) => !path.clutch).length};`
        + ` by a rest ${byRest.length}, by a crossing ${opened.length - byRest.length}`);
    const todayOpened = passList.filter((path) => todayPeek(path.samples) !== null);
    console.log(`  today's passes opening: clutched ${todayOpened.filter((path) => path.clutch).length}, smooth ${todayOpened.filter((path) => !path.clutch).length}`);
}

if (args.grid) {
    const results = [];
    for (const restMs of [100, 120, 140, 160, 180]) {
        for (const restRadiusPx of [2, 3, 4, 6]) {
            for (const slideMaxRise of [4, 6, 8, 12]) {
                for (const slideMinRatio of [2, 3, 4, 6]) {
                    const figures = {...INTENT_FIGURES, restMs, restRadiusPx, slideMaxRise, slideMinRatio};
                    results.push([figures, evaluate(figures)]);
                }
            }
        }
    }
    results
        .filter(([, result]) => result.restMedian <= TODAY_OPEN_MS && result.slideAtCrossing >= slideList.length * 0.9)
        .sort((a, b) => a[1].passOpen - b[1].passOpen || a[1].restMedian - b[1].restMedian)
        .slice(0, 15)
        .forEach(([figures, result]) => console.log(format({restMs: figures.restMs, restRadiusPx: figures.restRadiusPx, slideMaxRise: figures.slideMaxRise, slideMinRatio: figures.slideMinRatio}, result)));
}

if (args.json) {
    for (const path of JSON.parse(readFileSync(args.json, "utf8"))) {
        const samples = "titleId" in (path.samples[0] ?? {}) ? path.samples : label(path.samples);
        const peekAt = firstPeek(samples);
        const todayAt = todayPeek(samples);
        console.log(`${path.kind}: ${peekAt === null ? "no peek" : `peek on ${peekAt.titleId} at ${Math.round(peekAt.t - path.samples[0].t)} ms`}`
            + `; today ${todayAt === null ? "no peek" : `peek on ${todayAt.titleId} at ${Math.round(todayAt.t - path.samples[0].t)} ms`}`);
    }
}

if (args.fixture) {
    const pack = (samples) => samples.map((sample) => [Math.round(sample.t), Math.round(sample.x), Math.round(sample.y)]);
    const smooth = passList.filter((path) => !path.clutch && path.samples.some((sample) => sample.titleId !== ""));
    const slow = smooth.filter((path) => todayPeek(path.samples) !== null).slice(0, 4);
    const quick = smooth.filter((path) => path.samples.length < 60).slice(0, 2);
    const fixture = {
        shelf: SHELF,
        passes: [...slow, ...quick].map((path) => pack(path.samples)),
        rests: restList.slice(0, 6).map((rest) => ({poster: rest.poster, entered: Math.round(rest.entered), samples: pack(rest.samples)})),
        slides: slideList.filter((slide) => slide.crossing).slice(0, 4).map((slide) => ({crossing: Math.round(slide.crossing.t), samples: pack(slide.samples)})),
    };
    writeFileSync(args.fixture, `/**
 * Pointer paths over the library shelf for tests/js/peek-intent.test.js, written by
 * \`node tools/peek-intent-sim.mjs --seed=${args.seed || 1} --fixture=<file>\`. Each sample is [t, x, y] in
 * page pixels and milliseconds, over the shelf measured at 1280 by 800.
 */

export const PEEK_PATHS = ${JSON.stringify(fixture)};
`);
}
