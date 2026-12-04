/** Delays CTX dialog loading feedback so short requests leave the controls still. */

import {loadingStateHtml} from "app/empty-state";
import {pushLayer} from "app/escape-layers";
import {spinnerHtml} from "app/spinner";

const BUSY_DELAY_MS = 300;

/**
 * Disables a button at once and adds its spinner if the request remains pending.
 *
 * @param {HTMLButtonElement} button
 * @returns {() => void}
 */
export function beginDelayedButtonBusy(button) {
    const wasDisabled = button.disabled;
    button.disabled = true;
    button.setAttribute("aria-busy", "true");
    const timer = window.setTimeout(() => {
        if (!button.isConnected) {
            return;
        }
        button.insertAdjacentHTML("beforeend", spinnerHtml({extra: "ctx-button-spinner"}));
    }, BUSY_DELAY_MS);

    return () => {
        window.clearTimeout(timer);
        button.querySelector(".ctx-button-spinner")?.remove();
        button.removeAttribute("aria-busy");
        button.disabled = wasDisabled;
    };
}

/**
 * Shows a dialog loader when a dialog request has not returned within the delay.
 *
 * Until the request ends, Escape belongs to the dialog on its way, so a press does nothing
 * rather than close the surface under it, such as the detail panel. The loader is a modal
 * dialog, so the dialog that takes its place keeps the control it was opened from.
 *
 * @param {HTMLElement|null} [anchor] where the dialog arrives, the context dialog anchor when omitted
 * @returns {() => void}
 */
export function beginDelayedDialogBusy(anchor = document.getElementById("ctx-dialog-anchor")) {
    if (!(anchor instanceof HTMLElement)) {
        return () => {};
    }
    const escapeLayer = pushLayer({dismiss: () => {}});
    const timer = window.setTimeout(() => {
        if (!anchor.isConnected || anchor.childElementCount > 0) {
            return;
        }
        const backdrop = document.createElement("div");
        backdrop.className = "modal-backdrop ctx-dialog-loader";
        backdrop.innerHTML = `<div class="modal-content modal-size--sm" role="dialog" aria-modal="true" aria-label="Loading" aria-busy="true">${loadingStateHtml("Loading…", {fill: true})}</div>`;
        anchor.appendChild(backdrop);
    }, BUSY_DELAY_MS);

    const endBusy = () => {
        window.clearTimeout(timer);
        escapeLayer.release();
        anchor.querySelector(".ctx-dialog-loader")?.remove();
        anchor.removeEventListener("ctx:dialogDismissed", endBusy);
    };
    anchor.addEventListener("ctx:dialogDismissed", endBusy);
    return endBusy;
}
