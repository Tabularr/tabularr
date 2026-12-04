/**
 * The Delete dialog's own behavior: the Files, Folders and Titles switch, and the removal
 * from Sonarr, Radarr or Lidarr held behind Confirm Removal.
 *
 * The server renders every mode, each in a fieldset, and this shows one and disables the
 * others, so a post carries the active mode's options alone. partials/ctx-dialog-trash.php
 * renders the markup, and app/context-menus opens it.
 */

import {registerActions} from "app/actions";
import {setOptionOff} from "app/option-reason";

/** @typedef {"files"|"folders"|"titles"} TrashMode */

/**
 * Shows one mode's fieldset, buttons, and file count, and turns the others off.
 *
 * @param {Element} form the `[data-trash-dialog]` form
 * @param {string} mode
 */
export function applyTrashMode(form, mode) {
    const modeInput = form.querySelector('input[name="operation_mode"]');
    if (!(modeInput instanceof HTMLInputElement) || !["files", "folders", "titles"].includes(mode)) {
        return;
    }
    modeInput.value = mode;
    form.querySelectorAll("[data-operation-mode]").forEach((button) => {
        const selected = button.getAttribute("data-operation-mode") === mode;
        button.classList.toggle("is-active", selected);
        button.setAttribute("aria-pressed", selected ? "true" : "false");
        if (selected) {
            const sourceName = form.querySelector("[data-path-operation-source-name]");
            if (sourceName instanceof HTMLElement) {
                sourceName.textContent = String(/** @type {HTMLElement} */ (button).dataset.sourceLabel || "");
            }
        }
    });
    form.querySelectorAll("fieldset[data-trash-mode]").forEach((fieldset) => {
        const active = fieldset.getAttribute("data-trash-mode") === mode;
        fieldset.toggleAttribute("hidden", !active);
        /** @type {HTMLFieldSetElement} */ (fieldset).disabled = !active;
    });
    form.querySelectorAll("button[data-trash-mode-for]").forEach((button) => {
        const active = button.getAttribute("data-trash-mode-for") === mode;
        button.toggleAttribute("hidden", !active);
        /** @type {HTMLButtonElement} */ (button).disabled = !active;
    });
    // The art header, beside the form, counts the mode's files.
    form.parentElement?.querySelectorAll("span[data-trash-mode-for]").forEach((count) => {
        count.toggleAttribute("hidden", count.getAttribute("data-trash-mode-for") !== mode);
    });
    syncTitlesSubmit(form);
}

/**
 * Sets the Titles button from the removal boxes: its label, its danger style, and whether
 * it can submit before Confirm Removal is checked.
 *
 * @param {Element} form
 */
function syncTitlesSubmit(form) {
    const submit = form.querySelector("button[data-trash-titles-submit]");
    if (!(submit instanceof HTMLButtonElement) || submit.hidden) {
        return;
    }
    const removal = form.querySelector("input[data-trash-removal]");
    const confirm = form.querySelector("input[data-trash-confirm]");
    const removing = removal instanceof HTMLInputElement && !removal.disabled && removal.checked;
    const confirmed = removing && confirm instanceof HTMLInputElement && confirm.checked;
    submit.textContent = String(removing ? submit.dataset.labelRemoval : submit.dataset.labelPlain);
    submit.classList.toggle("btn--danger", removing);
    submit.classList.toggle("btn--primary-warning", !removing);
    submit.disabled = removing && !confirmed;
}

/**
 * Follows "Remove from …": the exclusion under it and the danger callout open with it, and
 * both reset when it is unchecked, so a second removal asks for a second confirmation.
 *
 * @param {HTMLInputElement} removal
 */
function onRemovalChange(removal) {
    const form = removal.closest("[data-trash-dialog]");
    if (!form) {
        return;
    }
    const on = removal.checked;
    const exclusion = form.querySelector("input[data-trash-exclusion]");
    if (exclusion instanceof HTMLInputElement) {
        setOptionOff(exclusion, !on);
        if (!on) {
            exclusion.checked = false;
        }
    }
    const callout = form.querySelector("[data-trash-removal-callout]");
    callout?.toggleAttribute("hidden", !on);
    const confirm = form.querySelector("input[data-trash-confirm]");
    if (confirm instanceof HTMLInputElement) {
        confirm.disabled = !on;
        confirm.checked = false;
    }
    syncTitlesSubmit(form);
}

registerActions({
    "trash.removal": (element) => {
        if (element instanceof HTMLInputElement) {
            onRemovalChange(element);
        }
    },
    "trash.confirm-removal": (element) => {
        const form = element.closest("[data-trash-dialog]");
        if (form) {
            syncTitlesSubmit(form);
        }
    },
});
