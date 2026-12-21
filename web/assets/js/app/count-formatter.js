/**
 * The figures a person reads, written as the server writes them: a count, with the same grouping as
 * CountFormatter, and a span of time, as DurationFormatter writes it. The spans read the cases in
 * tests/Fixtures/duration-formats.json, as the server's do, so a figure a live update draws matches
 * the one the page arrived with. They share one module because the Media page counts every file it
 * fetches before it runs.
 */
const formatter = new Intl.NumberFormat("en-US", {maximumFractionDigits: 0});

/** @param {number} count @returns {string} */
export function formatCount(count) {
    return formatter.format(count);
}

/** @param {number} count @param {string} singular @param {string} plural @returns {string} */
export function countNoun(count, singular, plural) {
    return count === 1 ? singular : plural;
}

/** @param {number} count @param {string} singular @param {string} plural @returns {string} */
export function countText(count, singular, plural) {
    return formatCount(count) + " " + countNoun(count, singular, plural);
}

/** @param {number} value @returns {string} */
function twoDigits(value) {
    return String(value).padStart(2, "0");
}

/**
 * How long something took, from seconds: "0s", "45s", "3m 7s", "1h 05m".
 *
 * @param {number} seconds
 * @returns {string}
 */
export function elapsed(seconds) {
    const whole = Math.max(0, Math.floor(seconds));
    if (whole < 60) {
        return `${whole}s`;
    }
    if (whole < 3600) {
        return `${Math.floor(whole / 60)}m ${whole % 60}s`;
    }
    return `${Math.floor(whole / 3600)}h ${twoDigits(Math.floor(whole / 60) % 60)}m`;
}

/**
 * {@link elapsed} from milliseconds, where a span under a second reads "<1s".
 *
 * @param {number} ms
 * @returns {string}
 */
export function elapsedMs(ms) {
    return ms < 1000 ? "<1s" : elapsed(Math.floor(ms / 1000));
}

/**
 * The rough time left, in its largest unit: "~45s left", "~3m left", "~2h left".
 *
 * @param {number} seconds
 * @returns {string}
 */
export function remaining(seconds) {
    const whole = Math.max(0, Math.floor(seconds));
    if (whole < 60) {
        return `~${whole}s left`;
    }
    return whole < 3600 ? `~${Math.floor(whole / 60)}m left` : `~${Math.floor(whole / 3600)}h left`;
}

/**
 * A position in a media file as a player shows it: "0:00", "22:31", "1:02:03". The time is rounded
 * to the hundredth before its seconds are floored, as the Adjust Cuts dialog shows it, so a cut set
 * to 5:10.00 that arrives as 309.999 s reads 5:10, as `DurationFormatter::position()` reads it.
 *
 * @param {number} seconds
 * @returns {string}
 */
export function position(seconds) {
    const total = Math.max(0, Math.floor(Math.round(seconds * 100) / 100));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    return hours > 0
        ? `${hours}:${twoDigits(minutes)}:${twoDigits(total % 60)}`
        : `${minutes}:${twoDigits(total % 60)}`;
}
