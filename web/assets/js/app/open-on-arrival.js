/**
 * Opens a settings page's Add dialog when the page is reached with `?add=1`, which is how the
 * guided setup's steps open the existing dialog. The query is dropped once it is read, so a
 * reload or Back opens nothing.
 */

/** The query that asks for the page's Add dialog. */
const ADD_QUERY = "add";

/**
 * Clicks the page's Add button once, when the address asks for it.
 *
 * @param {string} buttonId The id of the button that opens the page's Add dialog.
 * @returns {void}
 */
export function openDialogOnArrival(buttonId) {
    const url = new URL(window.location.href);
    if (url.searchParams.get(ADD_QUERY) !== "1") {
        return;
    }
    url.searchParams.delete(ADD_QUERY);
    window.history.replaceState(window.history.state, "", url.toString());
    const button = document.getElementById(buttonId);
    if (button instanceof HTMLElement) {
        button.click();
    }
}
