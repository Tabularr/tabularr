/**
 * Metadata Matches' search field after Back or Forward, and the other names that Search Match
 * offers under its own field.
 *
 * The field carries hx-preserve, so the text a person types while a search is fetched is never
 * replaced by a swap. htmx keeps the field through a history restore as well, so after Back the
 * rows would be the earlier address's while the field still showed the text typed last. This
 * puts the restored address's text back in the field, which the address holds as `q`.
 *
 * Under each Search Match field, "Try searching for:" lists the other names Tabularr has for the
 * title. Choosing one fills that field with the name and submits its form, which htmx sends.
 */

import {registerActions} from "app/actions";

/** The id of Metadata Matches' search field. */
export const SEARCH_FIELD_ID = "review-matches-search";

/**
 * Sets the search field to the text an address holds, which is empty without a `q`.
 *
 * @param {Document} doc
 * @param {string} search The address's query string, such as `?view=hidden&q=alien`.
 */
export function syncSearchField(doc, search) {
    const field = doc.getElementById(SEARCH_FIELD_ID);
    if (!(field instanceof HTMLInputElement)) {
        return;
    }
    const text = new URLSearchParams(search).get("q") ?? "";
    if (field.value !== text) {
        field.value = text;
    }
}

document.addEventListener("htmx:historyRestore", () => syncSearchField(document, location.search));

registerActions({
    "provider-match.try-name": (button) => {
        const field = document.getElementById(button.dataset.tryField ?? "");
        if (field instanceof HTMLInputElement && field.form) {
            field.value = (button.textContent ?? "").trim();
            field.form.requestSubmit();
        }
    },
});
