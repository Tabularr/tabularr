/**
 * Reads a live region again when the first run that waits for its start time starts.
 *
 * A place that shows what runs now, such as the top bar's task count or the sidebar's Task
 * Activity, leaves out a queued run that waits for a start time set on it, because that run is
 * not supposed to run yet. The run's start sends a live update when a worker takes it, but a run
 * that a concurrency limit or another run then holds sends none, so the region says in
 * `data-next-start-ms` how long until the first such run starts, and this fires the region's
 * `run-start-time-came` trigger then. Nothing polls: one wait is kept for each region, the one
 * the region drawn last asks for, and a region that names no start keeps none. Every swap on the
 * page sets the waits, so a wait the region still asks for with the same value is kept rather than
 * set again from the start, which would move it later with every swap of another region.
 */

/** The attribute a region carries with the milliseconds until the first waiting run starts. */
export const NEXT_START_ATTRIBUTE = "data-next-start-ms";

/** The event the region's `hx-trigger` names, which reads it again. */
export const START_TIME_CAME_EVENT = "run-start-time-came";

/** @type {Map<string, {asked: string, timer: number}>} The wait of each region, by its id, with the value it was set from. */
const waits = new Map();

/**
 * Sets the wait of every region that names a start, and clears the wait of a region that names
 * none now or has gone.
 */
export function scheduleStartTimeReads() {
    /** @type {Set<string>} */
    const named = new Set();
    document.querySelectorAll(`[${NEXT_START_ATTRIBUTE}]`).forEach((element) => {
        const id = element.id;
        const asked = String(element.getAttribute(NEXT_START_ATTRIBUTE) || "");
        const ms = Number.parseInt(asked, 10);
        if (id === "" || !Number.isFinite(ms) || ms <= 0) {
            return;
        }
        named.add(id);
        const previous = waits.get(id);
        if (previous !== undefined && previous.asked === asked) {
            return;
        }
        if (previous !== undefined) {
            window.clearTimeout(previous.timer);
        }
        waits.set(id, {asked, timer: window.setTimeout(() => {
            waits.delete(id);
            const region = document.getElementById(id);
            if (region && window.htmx) {
                window.htmx.trigger(region, START_TIME_CAME_EVENT);
            }
        }, ms)});
    });
    for (const [id, wait] of waits) {
        if (!named.has(id)) {
            window.clearTimeout(wait.timer);
            waits.delete(id);
        }
    }
}

let installed = false;

/** Sets the waits now and again after every swap, which is when a region may name another start. */
export function installStartTimeReads() {
    if (installed) {
        return;
    }
    installed = true;
    document.addEventListener("htmx:afterSettle", scheduleStartTimeReads);
    scheduleStartTimeReads();
}
