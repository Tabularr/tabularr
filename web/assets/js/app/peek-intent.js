/**
 * Whether a mouse on the library shelf asks for a poster's first peek.
 *
 * The first peek opens when the pointer slides sideways from one poster into the next, or when
 * it comes to rest on a poster. A pointer that only passes over the shelf, as on the way from
 * the toolbar to the table, opens nothing, however slowly it crosses a poster. Once a peek is
 * open, app/library-band switches posters on its own short delay, and a touch keeps its delay.
 *
 * A sample is where the pointer is, which poster it is over, `titleId` "" between posters and
 * off the shelf, whether it is within the height of the shelf's row, and `t`, the event's
 * timestamp in milliseconds. tools/peek-intent-sim.mjs replays pointer paths to choose the
 * figures below.
 */

/**
 * @typedef {object} IntentFigures
 * @property {number} restRadiusPx the pointer rests once it stays this close to one point for restMs
 * @property {number} restMs how long the pointer stays within restRadiusPx before its poster opens
 * @property {number} restSlackMs how long past restMs the timer waits, a 60 Hz mouse's frame, so a
 *     sample due at that moment comes first
 * @property {number} slideWindowMs the stretch of path a crossing is read over, all of it within the row
 * @property {number} slideMaxRise how far the pointer may climb or drop over that stretch, in px
 * @property {number} slideMinRatio how many times as far across as up or down the pointer moves over it
 * @property {number} crossGapMs the longest time between leaving a poster and entering the next
 */

/** @type {Readonly<IntentFigures>} */
export const INTENT_FIGURES = Object.freeze({
    restRadiusPx: 8,
    restMs: 70,
    restSlackMs: 16,
    slideWindowMs: 100,
    slideMaxRise: 6,
    slideMinRatio: 4,
    crossGapMs: 250,
});

/**
 * @typedef {{t: number, x: number, y: number, titleId: string, row: boolean}} PointerSample
 * @typedef {{open: string}|{restAt: number}|null} IntentVerdict
 *     `open` names the poster to open now, `restAt` is when the poster opens if no sample comes
 *     first, and null asks for nothing.
 */

export class PeekIntent {
    /** @param {Partial<IntentFigures>} [figures] */
    constructor(figures = {}) {
        /** @type {IntentFigures} */
        this.figures = {...INTENT_FIGURES, ...figures};
        /** @type {string} The poster under the pointer, or "". */
        this.on = "";
        /** @type {PointerSample|null} Where the pointer has stayed near since. */
        this.anchor = null;
        /** @type {PointerSample|null} The last sample on the poster the pointer left. */
        this.left = null;
        /** @type {PointerSample[]} The samples of the last slideWindowMs. */
        this.recent = [];
        /** @type {number|null} Since when the pointer has stayed within the row's height. */
        this.rowSince = null;
    }

    /**
     * Takes one sample and says what it asks for.
     *
     * @param {PointerSample} sample
     * @returns {IntentVerdict}
     */
    sample(sample) {
        const due = this.stillNear(sample) ? this.due(sample.t) : null;
        this.rowSince = sample.row || sample.titleId !== "" ? this.rowSince ?? sample.t : null;
        this.recent.push(sample);
        while (this.recent.length > 2 && sample.t - this.recent[1].t >= this.figures.slideWindowMs) {
            this.recent.shift();
        }
        if (due !== null) {
            // The pointer rested and is still there, which a sample a busy page delivers late
            // reports before the timer does.
            return {open: due};
        }

        if (sample.titleId !== this.on) {
            if (this.on !== "") {
                this.left = this.recent.length > 1 ? this.recent[this.recent.length - 2] : sample;
            }
            this.on = sample.titleId;
            this.anchor = sample.titleId === "" ? null : sample;
            if (sample.titleId === "") {
                return null;
            }
            if (this.slidesIn(sample)) {
                return {open: sample.titleId};
            }

            return {restAt: sample.t + this.figures.restMs};
        }

        if (this.on === "" || this.anchor === null) {
            return null;
        }
        if (!this.stillNear(sample)) {
            this.anchor = sample;
        }

        return {restAt: this.anchor.t + this.figures.restMs};
    }

    /**
     * Whether this sample is on the poster the pointer rests on, within the rest radius.
     *
     * @param {PointerSample} sample
     * @returns {boolean}
     */
    stillNear(sample) {
        return this.anchor !== null && sample.titleId === this.on
            && Math.hypot(sample.x - this.anchor.x, sample.y - this.anchor.y) <= this.figures.restRadiusPx;
    }

    /**
     * The poster the pointer has rested on by `t`, or null.
     *
     * @param {number} t
     * @returns {string|null}
     */
    due(t) {
        if (this.on === "" || this.anchor === null || t - this.anchor.t < this.figures.restMs) {
            return null;
        }
        const on = this.on;
        this.anchor = null;

        return on;
    }

    /**
     * Whether the pointer came into this poster from the one beside it, sliding sideways
     * within the row.
     *
     * @param {PointerSample} sample
     * @returns {boolean}
     */
    slidesIn(sample) {
        const {crossGapMs, slideWindowMs, slideMaxRise, slideMinRatio} = this.figures;
        const left = this.left;
        if (left === null || left.titleId === sample.titleId || sample.t - left.t > crossGapMs
            || this.rowSince === null || sample.t - this.rowSince < slideWindowMs) {
            return false;
        }
        const first = this.recent[0];
        const across = Math.abs(sample.x - first.x);
        const rise = Math.abs(sample.y - first.y);

        return rise <= slideMaxRise && across >= slideMinRatio * rise;
    }
}

/**
 * Replays a recorded path and says when, and on which poster, the first peek opens, as the
 * shelf's timer would.
 *
 * @param {PointerSample[]} path
 * @param {Partial<IntentFigures>} [figures]
 * @returns {{titleId: string, t: number}|null}
 */
export function firstPeek(path, figures = {}) {
    const intent = new PeekIntent(figures);
    const slack = intent.figures.restSlackMs;
    /** @type {number|null} */
    let restAt = null;
    for (const sample of path) {
        if (restAt !== null && sample.t > restAt + slack) {
            const due = intent.due(restAt);
            if (due !== null) {
                return {titleId: due, t: restAt + slack};
            }
        }
        const verdict = intent.sample(sample);
        if (verdict !== null && "open" in verdict) {
            return {titleId: verdict.open, t: sample.t};
        }
        restAt = verdict !== null && "restAt" in verdict ? verdict.restAt : null;
    }
    if (restAt !== null) {
        const due = intent.due(restAt);
        if (due !== null) {
            return {titleId: due, t: restAt + slack};
        }
    }

    return null;
}
