/**
 * The Metadata Choices dialog: Use Default for All, and what the page does after a save. It exports
 * `openMetadataChoices` and `initMetadataChoices`.
 *
 * The server renders the dialog into the ctx dialog's anchor and answers What Changes as a field is
 * touched. A chosen episode order sets its provider as the first source. A save answers no HTML, and its `metadataChoicesSaved` trigger closes the dialog, refreshes
 * the detail panel, and fetches the titles' images again past the browser's cache.
 */

import {registerActions} from "app/actions";
import {getComboboxFromElement} from "app/combobox";
import {setInlineStatus} from "app/inline-status";
import {toast} from "app/toast";

/** @type {(url: string) => void} Opens a ctx dialog from a URL. */
let load = () => {};

/**
 * Opens the dialog for titles.
 *
 * @param {number[]} titleIds
 */
export function openMetadataChoices(titleIds) {
    const ids = titleIds.filter((id) => Number.isInteger(id) && id > 0);
    if (ids.length > 0) {
        load("/partials/ctx-dialog/metadata-choices?" + new URLSearchParams({title_ids: ids.join(",")}).toString());
    }
}

/** Sets every field of the open dialog to Use Default. */
function useDefaults() {
    document.querySelectorAll("#metadata-choices-form [data-metadata-choice]").forEach((field) => {
        const combo = getComboboxFromElement(/** @type {HTMLElement} */ (field));
        if (combo) {
            combo.setValue("");
            return;
        }
        const radio = /** @type {HTMLInputElement|null} */ (field.querySelector('input[type="radio"][value=""]'));
        if (radio && !radio.checked) {
            radio.checked = true;
            radio.dispatchEvent(new Event("change", {bubbles: true}));
        }
    });
}

/**
 * Puts the provider of a chosen episode order first, and the source before it back when the order is
 * taken back. A first source a person changes after the order stays.
 *
 * @param {Event} event
 */
function followOrder(event) {
    const input = event.target;
    const form = input instanceof HTMLInputElement && input.name === "episode_order" ? input.closest("#metadata-choices-form") : null;
    const first = getComboboxFromElement(/** @type {HTMLElement|null} */ (form?.querySelector('[data-metadata-choice="first_source"]')));
    if (!(input instanceof HTMLInputElement) || !(form instanceof HTMLElement) || !first) {
        return;
    }
    const provider = input.value.includes("|") ? input.value.split("|")[0] : "";
    const set = form.dataset.orderFirstSource ?? "";
    if (provider === "" && set === "") {
        return;
    }
    const before = set !== "" && first.getValue() === set ? form.dataset.firstSourceBefore ?? "" : String(first.getValue());
    form.dataset.firstSourceBefore = before;
    form.dataset.orderFirstSource = provider;
    first.setValue(provider !== "" ? provider : before);
}

/**
 * Fetches each shown image of the titles again past the browser's cache, which keeps one for a day.
 *
 * @param {number[]} titleIds
 */
async function refreshArtwork(titleIds) {
    const ids = new Set(titleIds.map(String));
    /** @type {Map<string, HTMLImageElement[]>} */
    const images = new Map();
    document.querySelectorAll('img[src*="/media/"]').forEach((image) => {
        const source = image.getAttribute("src") || "";
        const id = /\/media\/(\d+)\/artwork\?/.exec(source)?.[1];
        if (image instanceof HTMLImageElement && id !== undefined && ids.has(id)) {
            images.set(source, [...(images.get(source) ?? []), image]);
        }
    });
    await Promise.all([...images].map(async ([source, shown]) => {
        try {
            const answer = await fetch(source, {cache: "reload", credentials: "same-origin"});
            if (answer.ok) {
                await answer.blob();
                shown.forEach((image) => {
                    image.removeAttribute("src");
                    image.setAttribute("src", source);
                });
            }
        } catch {
            // The image that is shown stays.
        }
    }));
}

/**
 * Writes the dialog's footer status for an event of one of its requests.
 *
 * @param {Event} event
 * @param {string} message
 */
function say(event, message) {
    const element = /** @type {CustomEvent} */ (event).detail?.elt;
    if (element instanceof Element && element.matches("#metadata-choices-form, #metadata-choices-changes")) {
        setInlineStatus(/** @type {HTMLElement|null} */ (document.querySelector("[data-metadata-choices-status]")), message, {tone: "error"});
    }
}

/**
 * The table's rows follow the `titleTagsChanged` event that comes with the save.
 *
 * @param {{load: (url: string) => void, close: () => void, refreshDetail: () => void}} page
 */
export function initMetadataChoices(page) {
    load = page.load;
    document.body.addEventListener("change", followOrder);
    document.body.addEventListener("metadataChoicesSaved", (event) => {
        const detail = /** @type {CustomEvent} */ (event).detail || {};
        const ids = Array.isArray(detail.titleIds) ? detail.titleIds.map(Number) : [];
        if (detail.quiet === true) {
            void refreshArtwork(ids);
            return;
        }
        page.close();
        const message = String(detail.message || "Metadata choices saved.");
        if (detail.warns === true) {
            toast.warning(message);
        } else {
            toast.success(message);
        }
        if (ids.length === 0) {
            return;
        }
        page.refreshDetail();
        if (detail.artwork === true) {
            void refreshArtwork(ids);
        }
    });

    // htmx swaps no refusal, so the reason goes to the footer. A preview that a newer one replaces is
    // aborted, which is neither event.
    document.body.addEventListener("htmx:beforeRequest", (event) => say(event, ""));
    document.body.addEventListener("htmx:sendError", (event) => say(event, "Tabularr did not answer."));
    document.body.addEventListener("htmx:responseError", (event) => {
        const answer = String(/** @type {CustomEvent} */ (event).detail?.xhr?.responseText || "");
        say(event, new DOMParser().parseFromString(answer, "text/html").body.textContent?.trim() || "Tabularr did not answer.");
    });
}

registerActions({
    "metadata-choices.use-defaults": useDefaults,
    "metadata-choices.open": (element) => openMetadataChoices([Number(/** @type {HTMLElement} */ (element).dataset.titleId)]),
});
