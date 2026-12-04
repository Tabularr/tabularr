/**
 * Joins names into a phrase with the serial comma, as in "A, B, and C" and "A or B".
 *
 * @param {string[]} names
 * @param {"and"|"or"} word
 * @returns {string}
 */
export function joinNames(names, word = "and") {
    if (names.length < 3) {
        return names.join(` ${word} `);
    }
    return `${names.slice(0, -1).join(", ")}, ${word} ${names[names.length - 1]}`;
}
