/**
 * The toast that tells a person with a Tabularr page open that Bazarr downloaded a subtitle, with
 * an Open New Subtitles button, whose name says that it leaves the page.
 *
 * Nothing opens by itself, because Bazarr's scheduled search can download dozens of subtitles in
 * a minute, and a dialog that opened over a half-filled form would lose what the person typed.
 * Arrivals that come close together are held for {@link BURST_MS} and raise one toast: one
 * subtitle names its title and its button opens that subtitle on the New Subtitles page, and a
 * burst counts the subtitles and its button opens the New Subtitles page. Each arrival carries an id, so an event
 * a reconnecting Mercure subscriber hears again raises no second toast.
 *
 * app/mercure turns the server's event into the `subtitle-arrived` DOM event this module hears.
 */

import {toast} from "app/toast";
import {formatCount} from "app/count-formatter";

/** How long arrivals are gathered into one toast, in ms. Bazarr writes a season's subtitles a second or two apart. */
export const BURST_MS = 2500;

/** Above this many remembered ids the set is cleared, so a window left open for weeks stays small. */
const SEEN_CAP = 500;

/**
 * @typedef {{
 *   id: string,
 *   message: string,
 *   review_url: string,
 *   list_url: string,
 * }} SubtitleArrival
 */

/** @type {SubtitleArrival[]} */
let gathered = [];

/** @type {ReturnType<typeof setTimeout> | null} */
let timer = null;

/** @type {Set<string>} */
const seen = new Set();

/** @type {(url: string) => void} */
let navigate = (url) => window.location.assign(url);

/**
 * Reads one arrival from an event's detail, or null when it lacks what the toast needs.
 *
 * @param {unknown} detail
 * @returns {SubtitleArrival | null}
 */
export function readArrival(detail) {
    if (!detail || typeof detail !== "object") {
        return null;
    }
    const d = /** @type {Record<string, unknown>} */ (detail);
    const text = (/** @type {string} */ key) => (typeof d[key] === "string" ? String(d[key]).trim() : "");
    const arrival = {id: text("id"), message: text("message"), review_url: text("review_url"), list_url: text("list_url")};

    return arrival.id !== "" && arrival.message !== "" && isOwnPath(arrival.list_url) && (arrival.review_url === "" || isOwnPath(arrival.review_url))
        ? arrival
        : null;
}

/**
 * Whether an address is a path on this Tabularr, which starts with one slash. Two slashes start
 * an address on another host.
 *
 * @param {string} url
 * @returns {boolean}
 */
function isOwnPath(url) {
    return url.startsWith("/") && !url.startsWith("//") && !url.startsWith("/\\");
}

/**
 * The toast's text and the address its Review opens, for the arrivals of one burst.
 *
 * @param {SubtitleArrival[]} arrivals
 * @returns {{message: string, url: string}}
 */
export function burstToast(arrivals) {
    if (arrivals.length === 1) {
        const [only] = arrivals;
        return {message: only.message, url: only.review_url !== "" ? only.review_url : only.list_url};
    }

    return {
        message: `Bazarr downloaded ${formatCount(arrivals.length)} subtitles, which wait on the New Subtitles page.`,
        url: arrivals[arrivals.length - 1].list_url,
    };
}

/** Raises the toast for what the burst gathered. */
function flush() {
    timer = null;
    const arrivals = gathered;
    gathered = [];
    if (arrivals.length === 0) {
        return;
    }
    const {message, url} = burstToast(arrivals);
    toast.info(message, {placement: "stack", action: {label: "Open New Subtitles", onClick: () => navigate(url)}});
}

/**
 * Takes one arrival into the current burst.
 *
 * @param {unknown} detail The event's data.
 * @returns {boolean} Whether the arrival was taken, which a repeat or a malformed event is not.
 */
export function noteSubtitleArrival(detail) {
    const arrival = readArrival(detail);
    if (!arrival || seen.has(arrival.id)) {
        return false;
    }
    if (seen.size >= SEEN_CAP) {
        seen.clear();
    }
    seen.add(arrival.id);
    gathered.push(arrival);
    if (timer === null) {
        timer = setTimeout(flush, BURST_MS);
    }

    return true;
}

/**
 * Listens for arrivals on the document.
 *
 * @param {{doc?: Document, go?: (url: string) => void}} [options] `go` replaces the page navigation, for a test.
 * @returns {() => void} The function that stops listening and drops a burst not yet shown.
 */
export function installSubtitleArrivalToast({doc = document, go} = {}) {
    if (go) {
        navigate = go;
    }
    /** @param {Event} event */
    const onArrival = (event) => {
        noteSubtitleArrival(/** @type {CustomEvent} */ (event).detail);
    };
    doc.body.addEventListener("subtitle-arrived", onArrival);

    return () => {
        doc.body.removeEventListener("subtitle-arrived", onArrival);
        if (timer !== null) {
            clearTimeout(timer);
        }
        timer = null;
        gathered = [];
        seen.clear();
    };
}
