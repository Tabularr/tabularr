/**
 * The lines a confirm lists of what its action takes, as the page that opens it declares them.
 *
 * The server owns the lines, in `App\Web\Confirm`, beside the writes that make each one true,
 * and prints them in the page's `confirm-lines` script element.
 */

import {parsePayload} from "app/json-payload";

/**
 * @param {string} name which of the page's confirms
 * @returns {string[]} the lines, or none on a page that declares none under the name
 */
export function confirmLines(name) {
    const declared = parsePayload(document.getElementById("confirm-lines")?.textContent || "");
    const lines = declared && typeof declared === "object" ? /** @type {Record<string, unknown>} */ (declared)[name] : null;

    return Array.isArray(lines) ? lines.map(String) : [];
}
