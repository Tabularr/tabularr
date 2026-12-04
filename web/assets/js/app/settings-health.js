/**
 * The dismiss dialog of a task failure item in the Health section of Settings → Status.
 *
 * The server renders the dialog beside the item, hidden, and its form posts the dismissal.
 * This module only opens and closes it. The dialog closes before its form's request, because
 * the response replaces the section that holds it.
 */

import {registerActions} from "app/actions";
import {closeModal, openModal, wireModalBackdropClose} from "app/settings-editor-core";

/** @type {WeakSet<HTMLElement>} */
const wired = new WeakSet();

/**
 * Opens the dialog the dismiss button names, focusing its commit.
 *
 * @param {HTMLElement} button
 */
function openDismissDialog(button) {
    const dialog = document.getElementById(String(button.dataset.dialogId || ""));
    if (!(dialog instanceof HTMLElement)) {
        return;
    }
    if (!wired.has(dialog)) {
        wired.add(dialog);
        wireModalBackdropClose(dialog, () => closeModal(dialog));
    }
    const remember = dialog.querySelector('input[name="remember"]');
    if (remember instanceof HTMLInputElement) {
        remember.checked = false;
    }
    openModal(dialog);
    const commit = dialog.querySelector(".modal-footer .btn--primary");
    if (commit instanceof HTMLElement) {
        commit.focus();
    }
}

/**
 * Closes the dialog that holds `element`.
 *
 * @param {HTMLElement} element
 */
function closeDismissDialog(element) {
    const dialog = element.closest(".modal-backdrop");
    if (dialog instanceof HTMLElement) {
        closeModal(dialog);
    }
}

registerActions({
    "status.open-health-dismiss": (element) => openDismissDialog(element),
    "status.close-health-dismiss": (element) => closeDismissDialog(element),
    "status.health-dismiss-sent": (element) => closeDismissDialog(element),
});
