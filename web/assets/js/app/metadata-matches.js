/**
 * The Metadata Matches dialog of one title. It exports `openMetadataMatches` and
 * `initMetadataMatches`.
 *
 * The server renders the dialog into the ctx dialog's anchor, and the match block inside it swaps
 * itself after each action, as it does on Metadata Matches. An action raises
 * `provider-matches-changed`, and while the dialog is open the detail panel is drawn again so its
 * Overview shows the title's new match in the provider toggles.
 */

import {registerActions} from "app/actions";

/** @type {(url: string) => void} Opens a ctx dialog from a URL. */
let load = () => {};

/**
 * Opens the dialog for one title.
 *
 * @param {number} titleId
 */
export function openMetadataMatches(titleId) {
    if (Number.isInteger(titleId) && titleId > 0) {
        load("/partials/ctx-dialog/metadata-matches?" + new URLSearchParams({title_id: String(titleId)}).toString());
    }
}

/**
 * Sets the loader the dialog opens with, and redraws the detail panel after a change made in it.
 *
 * @param {{load: (url: string) => void, refreshDetail: () => void}} page
 */
export function initMetadataMatches(page) {
    load = page.load;
    const refresh = () => {
        if (document.getElementById("metadata-matches-heading")) {
            page.refreshDetail();
        }
    };
    document.body.addEventListener("provider-matches-changed", refresh);
    // A decision made in another tab while live updates were down reached nobody.
    document.body.addEventListener("live-updates-opened", refresh);
}

registerActions({
    "metadata-matches.open": (element) => openMetadataMatches(Number(/** @type {HTMLElement} */ (element).dataset.titleId)),
});
