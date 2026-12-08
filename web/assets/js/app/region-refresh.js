/**
 * Draws one region of the page again from a fresh render of the page, in place.
 *
 * An action that changed what a region shows, such as a token that was created or revoked, asks
 * the server for the page again and patches the region from it with `app/live-morph`, so the rest
 * of the page, its scroll, and every fold and field it holds stay as the person left them. A page
 * that offers no partial for a region uses this rather than reloading itself.
 */

import {patchLiveRegion} from "app/live-morph";

/**
 * Patches the element of `id` to match the same element in a fresh render of `url`.
 *
 * @param {string} id the region's id, which the fresh render carries too
 * @param {string} [url] the page to render, by default the page in hand
 * @returns {Promise<boolean>} whether the region was patched; false leaves it as it was
 */
export async function refreshRegion(id, url = window.location.pathname + window.location.search) {
    const live = document.getElementById(id);
    if (live === null) {
        return false;
    }
    let html;
    try {
        const response = await fetch(url, {cache: "no-store", credentials: "same-origin", headers: {Accept: "text/html"}});
        if (!response.ok) {
            return false;
        }
        html = await response.text();
    } catch {
        return false;
    }
    const fresh = new DOMParser().parseFromString(html, "text/html").getElementById(id);
    if (fresh === null || !live.isConnected) {
        return false;
    }

    return patchLiveRegion(live, fresh.outerHTML);
}
