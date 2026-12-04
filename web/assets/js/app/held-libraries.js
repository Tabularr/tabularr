/**
 * The refusal of a library change while the Bulk Delete Guard holds a removal, with its link.
 *
 * The server words it in `App\Library\Cleanup\HeldLibraries::REFUSAL`, and any dialog may report
 * it, so the status line and the toast recognize it and lead to Settings → Status themselves.
 */

import {escapeHtml, settingsLinkHtml, settingsPath} from "app/core";

/** The sentence that names the refusal, matching the server's. */
export const HELD_LIBRARIES_REASON = "The Bulk Delete Guard holds a removal of libraries, so no library can change";

/** The page the server's sentence names. */
const HELD_LIBRARIES_PAGE = settingsPath("Status");

/** The health list, whose row settles the hold. */
export const HELD_LIBRARIES_URL = "/settings/status#health";

/**
 * Whether a message is that refusal, alone or inside a longer one.
 *
 * @param {string} message
 * @returns {boolean}
 */
export function isHeldLibrariesRefusal(message) {
    return String(message).includes(HELD_LIBRARIES_REASON);
}

/**
 * The message as markup, with the page it names linked.
 *
 * @param {string} message
 * @returns {string}
 */
export function heldLibrariesRefusalHtml(message) {
    return escapeHtml(message).replace(HELD_LIBRARIES_PAGE, settingsLinkHtml("Status", HELD_LIBRARIES_URL));
}

/**
 * The toast button that opens the page.
 *
 * @returns {{label: string, onClick: () => void}}
 */
export function heldLibrariesToastAction() {
    return {
        label: "Open Status",
        onClick: () => window.location.assign(HELD_LIBRARIES_URL),
    };
}
