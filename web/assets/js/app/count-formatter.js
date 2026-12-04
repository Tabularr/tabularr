/** Formats integer counts with the same grouping as the server's CountFormatter. */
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
