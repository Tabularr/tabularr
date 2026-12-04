/** Words a list for a sentence as the server's ListWords does, with the serial comma. */

/**
 * Every item, as in "A", "A and B", or "A, B, and C".
 * @param {readonly (string|number)[]} items
 * @returns {string}
 */
export function joinedList(items) {
    if (items.length < 2) {
        return items.join("");
    }
    return items.slice(0, -1).join(", ") + (items.length > 2 ? "," : "") + " and " + items[items.length - 1];
}
