/**
 * Setup's Automation step at /setup/automation.
 *
 * A trigger card and the address check need an address the app can call, so both stay disabled
 * while it is blank. Use a Different Address for Each App shows one address per app, and each
 * card's URL follows the address that app will call. Library Scan's time is disabled while the
 * choice takes none, as Off does. Nothing here saves: the step's Save posts the form, as every setup step does.
 *
 * Bazarr keeps one webhook address. When it calls an address that is not Tabularr's, checking its
 * card asks whether to replace that address, and only a Replace answer enables the card's
 * `trigger_replace[]` field, without which Save refuses to write the webhook.
 */

import {isolate} from "app/core";
import {registerActions} from "app/actions";
import {confirmDialog} from "app/confirm";
import {registerPageInit} from "app/page-init";

/** The placeholder a card's URL shows while its address is blank. */
const BLANK_ADDRESS = "http://…";

/** @returns {HTMLFormElement | null} */
function automationForm() {
    const form = document.querySelector("form[data-setup-automation]");
    return form instanceof HTMLFormElement ? form : null;
}

/**
 * Whether a value is an address Tabularr Address accepts: http or https with a host.
 *
 * @param {string} value
 * @returns {boolean}
 */
export function isAppAddress(value) {
    try {
        const url = new URL(value.trim());
        return (url.protocol === "http:" || url.protocol === "https:") && url.hostname !== "";
    } catch {
        return false;
    }
}

/**
 * @param {HTMLFormElement} form
 * @returns {boolean}
 */
function isSplit(form) {
    const split = form.querySelector("[data-setup-split]");
    return split instanceof HTMLInputElement && split.value === "1";
}

/**
 * The address an app calls: its own field when the step shows one per app, else Tabularr Address.
 *
 * @param {HTMLFormElement} form
 * @param {string} id The connection id.
 * @returns {string}
 */
function addressFor(form, id) {
    const shared = form.querySelector("[data-setup-app-address]");
    const sharedValue = shared instanceof HTMLInputElement ? shared.value.trim() : "";
    if (!isSplit(form)) {
        return sharedValue;
    }
    const own = form.querySelector(`[data-setup-app-address-for="${CSS.escape(id)}"]`);
    return own instanceof HTMLInputElement && own.value.trim() !== "" ? own.value.trim() : sharedValue;
}

/**
 * Brings the step's controls in line with its fields.
 *
 * @param {HTMLFormElement} form
 */
export function syncAutomation(form) {
    const split = isSplit(form);
    form.querySelector("[data-setup-address]")?.classList.toggle("is-split", split);

    for (const box of form.querySelectorAll("[data-setup-trigger]")) {
        if (box instanceof HTMLInputElement) {
            box.disabled = !isAppAddress(addressFor(form, box.value));
        }
    }
    for (const base of form.querySelectorAll("[data-setup-url-base]")) {
        if (base instanceof HTMLElement) {
            const address = addressFor(form, base.dataset.setupUrlBase ?? "").replace(/\/+$/, "");
            base.textContent = address === "" ? BLANK_ADDRESS : address;
        }
    }
    const shared = form.querySelector("[data-setup-app-address]");
    const check = form.querySelector("[data-setup-check]");
    if (check instanceof HTMLButtonElement && shared instanceof HTMLInputElement) {
        check.disabled = !isAppAddress(shared.value);
    }

    const time = form.querySelector("[data-setup-scan-time]");
    if (time instanceof HTMLInputElement) {
        time.disabled = form.querySelector('input[name="library_scan"]:checked')?.hasAttribute("data-setup-untimed") ?? false;
    }
}

/**
 * Switches between one address for every app and one per app. Splitting fills each blank
 * address of an app from Tabularr Address, so nothing changes until the user edits one.
 *
 * @param {HTMLElement} element The switch button, which carries both labels.
 */
function toggleSplit(element) {
    const form = automationForm();
    const split = form?.querySelector("[data-setup-split]");
    if (!form || !(split instanceof HTMLInputElement)) {
        return;
    }
    const splitting = split.value !== "1";
    split.value = splitting ? "1" : "0";
    if (splitting) {
        const shared = form.querySelector("[data-setup-app-address]");
        for (const own of form.querySelectorAll("[data-setup-app-address-for]")) {
            if (own instanceof HTMLInputElement && own.value.trim() === "" && shared instanceof HTMLInputElement) {
                own.value = shared.value;
            }
        }
    }
    element.textContent = (splitting ? element.dataset.joinLabel : element.dataset.splitLabel) ?? "";
    syncAutomation(form);
    form.dispatchEvent(new Event("change", {bubbles: true}));
}

/**
 * Asks before a checked card replaces a webhook address that is not Tabularr's, and unchecks the
 * card when the answer is no. Unchecking it takes the answer back.
 *
 * @param {Event} event
 * @returns {Promise<void>}
 */
async function confirmReplace(event) {
    const box = event.target;
    if (!(box instanceof HTMLInputElement) || !box.hasAttribute("data-setup-replaces")) {
        return;
    }
    const field = box.form?.querySelector(`[data-setup-replace="${CSS.escape(box.value)}"]`);
    if (!(field instanceof HTMLInputElement)) {
        return;
    }
    if (!box.checked) {
        field.disabled = true;
        return;
    }
    const name = box.dataset.setupAppName ?? "";
    const replace = await confirmDialog({
        title: `Replace the webhook address in ${isolate(name)}?`,
        message: `The webhook of ${isolate(name)} calls ${box.dataset.setupReplaces ?? ""} now. Saving this step makes it call Tabularr instead, so that address stops hearing from ${isolate(name)}.`,
        variant: "warning",
        okLabel: "Replace",
    });
    field.disabled = !replace;
    if (!replace) {
        box.checked = false;
        box.dispatchEvent(new Event("change", {bubbles: true}));
    }
}

/**
 * Starts the Automation step, when the setup page shows it.
 *
 * @returns {void}
 */
export function initSetupAutomation() {
    const form = automationForm();
    if (!form) {
        return;
    }
    form.addEventListener("input", () => syncAutomation(form));
    form.addEventListener("change", () => syncAutomation(form));
    form.addEventListener("change", (event) => {
        void confirmReplace(event);
    });
    syncAutomation(form);
}

registerActions({
    "setup.split-address": (element) => {
        toggleSplit(element);
    },
});

registerPageInit("setup", initSetupAutomation);
