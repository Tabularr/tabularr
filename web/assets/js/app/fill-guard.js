/**
 * Keeps a browser's password manager out of a field that takes a new secret, such as a
 * connection's API key.
 *
 * Such a field is a password field so the secret stays hidden, and some browsers fill a saved
 * password into it although it says `autocomplete="new-password"`. Chromium, Edge, and Firefox
 * fill no read-only field, so the field is drawn read-only with `data-fill-guard`, and it takes
 * typing once a person focuses it, by a click, a tap, or the Tab key.
 */

/** Whether the listener is in place, so a second call adds none. */
let installed = false;

/**
 * Makes a guarded field writable as it takes the focus. One listener on the document serves
 * every guarded field, also those a later drawing adds.
 *
 * @returns {void}
 */
export function installFillGuard() {
    if (installed) {
        return;
    }
    installed = true;
    document.addEventListener("focusin", event => {
        const field = event.target;
        if (field instanceof HTMLInputElement && field.hasAttribute("data-fill-guard")) {
            field.readOnly = false;
        }
    });
}

/**
 * Empties a field and makes it a guarded, read-only field again, as a dialog that opens anew does.
 *
 * @param {HTMLInputElement|null} field
 * @returns {void}
 */
export function guardField(field) {
    if (!field) {
        return;
    }
    field.value = "";
    field.readOnly = true;
    field.setAttribute("data-fill-guard", "");
}
