/**
 * Asks again for a picture the server was too busy to send, for as long as it stays busy, and
 * hides the picture while it waits. It also asks again when the request got no answer at all, as
 * while Tabularr starts again.
 *
 * The server fetches one picture at a time from its source, across every worker, and answers
 * 503 to a page's `/media/{id}/artwork` or `/people/{id}/photo` while another is under way (see
 * ImageCache/PosterFetchLane). An `<img>` cannot tell that answer from a missing picture, so a
 * picture whose load failed is asked for once more with `fetch()`, which reads the status. A busy
 * answer is never a failure: the picture is asked for again, later each time, until the server
 * sends it or the picture leaves the page. A 404 or any other answer makes the page fall back at
 * once, and so does a picture the server sent that the browser cannot show. The server answers 404
 * when no source holds the picture, and also when a source that may hold it did not answer, which it
 * remembers for an hour and does not ask about again meanwhile.
 *
 * A request without an answer, or one a proxy in front of the server says it got none for, says
 * nothing about the picture, only that the server cannot be reached. So the page then asks for no
 * picture until a wait is over, which grows as a busy picture's does, and goes on with all of them
 * once the server answers.
 *
 * The page asks for one such picture at a time, because the server fetches only one at a time
 * anyway, so a shelf of forty posters takes one worker and leaves the other for the pages. A 404
 * the browser kept is read from its cache first, which asks the server nothing, so a picture no
 * source holds falls back without waiting for its turn.
 *
 * Until a try loads, the browser would draw its broken picture icon and the alt text in the
 * picture's frame, so the image carries `is-picture-waiting`, which hides it and leaves the frame
 * as it looks while a picture loads. The cards of the Posters view ask through app/poster-queue
 * instead, which reads the 503 itself.
 */

/** How many pictures the page asks the server for at once. */
export const ASKED_AT_ONCE = 1;

/**
 * How long a picture the server was too busy for waits before it is asked for again, doubled at
 * each busy answer in a row up to the most, and spread a quarter either way, so many tabs that wait
 * for the one picture the server fetches at a time ask less and less often, and not all at once.
 * app/poster-queue waits as long.
 */
export const BUSY_RETRY_MS = 1500;
export const BUSY_RETRY_MAX_MS = 12000;

/** The state class that hides a picture while it waits for a try to load. */
export const PICTURE_WAITING = "is-picture-waiting";

/** The addresses whose 503 means the server was busy, which are the only ones asked for again. */
const ASKED_AGAIN = /^\/(media\/\d+\/artwork|people\/\d+\/photo)/;

/**
 * @typedef {object} PictureAgainOptions
 * @property {HTMLImageElement[]} [alongside] other images that show the same picture, such as an
 *     enlarged copy, which are hidden with it and take the address that loaded
 * @property {(url: string) => void} [loaded] what else shows the picture, such as a backdrop,
 *     told the address once it has loaded, so it never asks the server for it a second time
 */

/**
 * @typedef {object} Asked
 * @property {HTMLImageElement} image
 * @property {string} source the address that failed, which the image keeps while it waits
 * @property {boolean} queued whether the probe of the browser's cache is over, so the server is asked
 * @property {number} tries how many times the server was asked
 * @property {number} busy how many busy answers in a row the server gave
 * @property {number} notBefore when the server may be asked again
 * @property {AbortController | null} request
 */

/** @type {Map<HTMLImageElement, Asked>} the pictures the page asks for, in the order they failed */
const asking = new Map();

/**
 * The address each image was answered for, either the one that failed when the server said it
 * holds no picture, or the one the server sent a picture at. When that address fails at the
 * image, the page falls back.
 *
 * @type {WeakMap<HTMLImageElement, string>}
 */
const answered = new WeakMap();

let timer = 0;

/** How many requests in a row got no answer, and until when the page asks for no picture because of it. */
let silences = 0;
let silentUntil = 0;

/**
 * Asks again for a picture that did not load, unless its address is not the server's artwork or
 * photo, or the server has answered for that address already. The picture stays hidden until an
 * image at that `<img>` loads, which is a later try or the fallback the caller puts in its place,
 * so a fallback never flashes the broken picture icon either.
 *
 * When the server says it holds no picture, the image is told its `error` again, and this answers
 * false for it, so the caller's own fallback runs as it would have.
 *
 * @param {HTMLImageElement} image
 * @param {PictureAgainOptions} [options]
 * @returns {boolean} whether it will ask again; on false the caller falls back
 */
export function askPictureAgain(image, {alongside = [], loaded} = {}) {
    const source = image.getAttribute("src") || "";
    if (!ASKED_AGAIN.test(source)) {
        return false;
    }
    if (answered.get(image) === source) {
        // The fallback that takes the picture's place is asked for afresh.
        answered.delete(image);
        return false;
    }
    holdUntilLoaded(image, alongside, loaded);
    const known = asking.get(image);
    if (known !== undefined && known.source === source) {
        return true;
    }
    known?.request?.abort();
    const entry = {image, source, queued: false, tries: 0, busy: 0, notBefore: 0, request: null};
    asking.set(image, entry);
    void readKeptAnswer(entry);
    return true;
}

/**
 * Reads the answer the browser kept for the address, which asks the server nothing. A 404 the
 * browser kept falls back at once, and anything else waits for its turn to ask the server.
 *
 * @param {Asked} entry
 */
async function readKeptAnswer(entry) {
    /** @type {number | null} */
    let status = null;
    try {
        const kept = await fetch(entry.source, {cache: "only-if-cached", mode: "same-origin", credentials: "same-origin"});
        status = kept.status;
    } catch {
        // Nothing kept, or a browser that keeps nothing for a page to read.
    }
    if (asking.get(entry.image) !== entry) {
        return;
    }
    if (status !== null && !isBusy(status) && !isWithoutAnswer(status) && (status < 200 || status >= 300)) {
        fallBack(entry);
        return;
    }
    entry.queued = true;
    run();
}

/** Asks for the next pictures whose turn has come, in the order they failed. */
function run() {
    window.clearTimeout(timer);
    timer = 0;
    const now = performance.now();
    const silent = silentUntil > now;
    let going = 0;
    for (const entry of asking.values()) {
        going += entry.request === null ? 0 : 1;
    }
    let soonest = Infinity;
    for (const entry of [...asking.values()]) {
        if (!stillShown(entry)) {
            entry.request?.abort();
            asking.delete(entry.image);
            continue;
        }
        if (entry.request !== null || !entry.queued) {
            continue;
        }
        if (silent || entry.notBefore > now) {
            soonest = Math.min(soonest, Math.max(silentUntil, entry.notBefore));
            continue;
        }
        if (going >= ASKED_AT_ONCE) {
            continue;
        }
        going++;
        void ask(entry);
    }
    if (Number.isFinite(soonest)) {
        timer = window.setTimeout(run, Math.max(1, soonest - now));
    }
}

/**
 * Whether the picture is still on the page at the address that failed. One that left the page, or
 * that another part of the page pointed elsewhere, is asked for no longer.
 *
 * @param {Asked} entry
 */
function stillShown(entry) {
    return entry.image.isConnected && entry.image.getAttribute("src") === entry.source;
}

/** @param {Asked} entry */
async function ask(entry) {
    const request = new AbortController();
    entry.request = request;
    entry.tries++;
    const url = new URL(entry.source, window.location.origin);
    url.searchParams.set("retry", String(entry.tries));
    const next = url.pathname + url.search;
    /** @type {"busy" | "sent" | "none" | "unanswered" | "canceled"} */
    let outcome = "none";
    try {
        const response = await fetch(next, {signal: request.signal, credentials: "same-origin", headers: {"Accept": "image/*"}});
        if (isBusy(response.status)) {
            outcome = "busy";
        } else if (isWithoutAnswer(response.status)) {
            outcome = "unanswered";
        } else if (response.ok) {
            // The whole body is read, so the browser keeps it and the image is drawn from its copy.
            await response.arrayBuffer();
            outcome = "sent";
        }
    } catch {
        outcome = request.signal.aborted ? "canceled" : "unanswered";
    }
    entry.request = null;
    if (outcome === "unanswered") {
        silences++;
        silentUntil = performance.now() + busyWaitMs(silences);
    } else if (outcome !== "canceled") {
        silences = 0;
    }
    if (asking.get(entry.image) === entry && outcome !== "canceled" && stillShown(entry)) {
        if (outcome === "busy") {
            entry.busy++;
            entry.notBefore = performance.now() + busyWaitMs(entry.busy);
            asking.delete(entry.image);
            asking.set(entry.image, entry);
        } else if (outcome === "sent") {
            asking.delete(entry.image);
            answered.set(entry.image, next);
            entry.image.src = next;
        } else if (outcome === "none") {
            fallBack(entry);
        }
    }
    run();
}

/**
 * How long to wait after this many busy answers, or requests without an answer, in a row.
 *
 * @param {number} times
 */
export function busyWaitMs(times) {
    return Math.min(BUSY_RETRY_MAX_MS, BUSY_RETRY_MS * 2 ** (times - 1)) * (0.75 + Math.random() / 2);
}

/**
 * Says the server holds no picture at the address, and tells the image its `error` again, so the
 * caller's own fallback runs.
 *
 * @param {Asked} entry
 */
function fallBack(entry) {
    asking.delete(entry.image);
    answered.set(entry.image, entry.source);
    entry.image.dispatchEvent(new Event("error"));
}

/** @param {number} status */
function isBusy(status) {
    return status === 503;
}

/**
 * Whether a proxy in front of the server says that the server gave it no answer, 502 for a refused
 * connection and 504 for one that took too long.
 *
 * @param {number} status
 */
export function isWithoutAnswer(status) {
    return status === 502 || status === 504;
}

/**
 * Hides the image and the ones beside it until the image loads, and then hands them and
 * `loaded` the address that loaded. A picture already held keeps the listener it has.
 *
 * @param {HTMLImageElement} image
 * @param {HTMLImageElement[]} alongside
 * @param {((url: string) => void) | undefined} loaded
 */
function holdUntilLoaded(image, alongside, loaded) {
    if (image.classList.contains(PICTURE_WAITING)) {
        return;
    }
    image.classList.add(PICTURE_WAITING);
    for (const other of alongside) {
        other.classList.add(PICTURE_WAITING);
    }
    image.addEventListener("load", () => {
        const shown = image.getAttribute("src") || "";
        answered.delete(image);
        image.classList.remove(PICTURE_WAITING);
        for (const other of alongside) {
            if (other.getAttribute("src") !== shown) {
                other.src = shown;
            }
            other.classList.remove(PICTURE_WAITING);
        }
        loaded?.(shown);
    }, {once: true});
}

/** Forgets every picture the page asks for, for a test. */
export function forgetAskedPictures() {
    window.clearTimeout(timer);
    timer = 0;
    silences = 0;
    silentUntil = 0;
    for (const entry of asking.values()) {
        entry.request?.abort();
    }
    asking.clear();
}
