/**
 * The sentence a failure adds when it came back after Try Again. The failure itself reads as it
 * did before the press, so without this sentence a person cannot tell that Try Again ran at all.
 */

/** @param {number} value @returns {string} */
const twoDigits = (value) => String(value).padStart(2, "0");

/**
 * "Tried again at 12:35, and it failed again." for a Try Again pressed at the time `at`, in
 * milliseconds since 1970, said on this computer's clock as the hour and minute of a 24-hour day.
 *
 * @param {number} at
 * @returns {string}
 */
export function failedAgainText(at) {
    const when = new Date(at);
    return `Tried again at ${twoDigits(when.getHours())}:${twoDigits(when.getMinutes())}, and it failed again.`;
}
