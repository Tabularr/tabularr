/**
 * The Authentication block's conditional fields on the Security settings page. It exports
 * `initSecurityPage`.
 *
 * The save is a plain `hx-post` on the form and the server owns the validation. This module
 * does what HTMX cannot: it shows and hides a field as the method changes, it moves Network
 * access to Local Network Only when authentication is turned off, it puts a confirm in front
 * of the one choice that removes protection and of Anywhere over plain HTTP, and it fills
 * Trusted Proxies and Allowed networks from the block lists the server published on the buttons.
 */

import {confirmDialog} from "app/confirm";
import {getCombobox} from "app/combobox";
import {iconGlyph} from "app/icons";
import {settingsSaveSucceeded} from "app/settings-form";

/**
 * The current value of one of this page's comboboxes.
 *
 * The three dropdowns are comboboxes rather than `<select>`s, so the value lives on the
 * combobox instance, which owns a hidden input of the same `name`. A missing instance
 * returns "" rather than throwing, so a half-initialized page degrades to showing everything
 * rather than to a blank form.
 *
 * @param {string} id
 * @returns {string}
 */
function comboValue(id) {
    const value = getCombobox(id)?.getValue();
    return typeof value === "string" ? value : "";
}

/**
 * Shows or hides one labeled row by the id of the control inside it.
 *
 * `.settings-row` is `display: grid`, which beats a bare `hidden` attribute, so the
 * `[hidden]` guard in settings-security.css is what hides the row.
 *
 * @param {string} controlId
 * @param {boolean} hidden
 */
function setRowHidden(controlId, hidden) {
    const row = document.getElementById(controlId)?.closest(".settings-row");
    if (row instanceof HTMLElement) {
        row.hidden = hidden;
    }
}

/**
 * Writes a value into a text field the way typing would, so the form's dirty tracking sees it.
 *
 * @param {HTMLInputElement} input
 * @param {string} value
 */
function writeField(input, value) {
    input.value = value;
    // The form's dirty tracking, and so the Save button, hangs off these events, and a
    // value written from code fires neither on its own.
    input.dispatchEvent(new Event("input", {bubbles: true}));
    input.dispatchEvent(new Event("change", {bubbles: true}));
    input.focus();
}

/**
 * The blocks of a comma-separated or whitespace-separated list, with `additions` appended
 * where they are not already present.
 *
 * @param {string} current
 * @param {string} additions
 * @returns {string}
 */
export function mergeBlockList(current, additions) {
    const split = (text) => text.split(/[\s,]+/).filter((block) => block !== "");
    const blocks = split(current);
    split(additions).forEach((block) => {
        if (!blocks.includes(block)) {
            blocks.push(block);
        }
    });

    return blocks.join(", ");
}

/**
 * Settles a refused host name in place once Add or Dismiss answered, so the page keeps its
 * scroll and every unsaved edit.
 *
 * The name's line leaves the notice, the notice leaves with its last name, and the focus moves
 * to the same button of the next name, else the name before, else the Allowed Host Names field.
 * After Add, `allowed` is the list as the server stored it. The field shows it and the form's
 * saved baseline takes it, so the Save button stays as it was, and a field the person had edited
 * keeps the edit with the new name added to it.
 *
 * @param {HTMLElement} button the Add or Dismiss button that was pressed
 * @param {string|null} allowed the stored list after an Add, or null after a Dismiss
 */
function settleRefusedHostName(button, allowed) {
    const field = document.getElementById("allowed_host_names");
    if (typeof allowed === "string" && field instanceof HTMLInputElement) {
        const baseline = /** @type {{_savedBaseline?: Object<string, string>}|null} */ (/** @type {*} */ (field.form))?._savedBaseline;
        const stored = baseline?.allowed_host_names ?? field.defaultValue;
        const split = (/** @type {string} */ text) => text.split(/[\s,]+/).filter((name) => name !== "");
        const added = split(allowed).filter((name) => !split(stored).includes(name));
        const edited = field.value !== stored;
        if (baseline) {
            baseline.allowed_host_names = allowed;
        }
        field.defaultValue = allowed;
        writeField(field, edited ? mergeBlockList(field.value, added.join(", ")) : allowed);
    }

    const line = button.closest(".settings-row-actions");
    const notice = document.getElementById("security-refused-host-names");
    if (!line || !notice) {
        return;
    }
    const lines = Array.from(notice.querySelectorAll(".settings-row-actions")).filter((each) => each.querySelector("button") !== null);
    const at = lines.indexOf(line);
    const slot = Array.from(line.querySelectorAll("button")).indexOf(/** @type {HTMLButtonElement} */ (button));
    const neighbor = (lines[at + 1] ?? lines[at - 1])?.querySelectorAll("button")[slot] ?? null;
    line.remove();
    if (lines.length === 1) {
        (notice.closest(".settings-row-extra") ?? notice).remove();
    }
    const focus = neighbor ?? field;
    if (focus instanceof HTMLElement) {
        focus.focus();
    }
}

/**
 * Toggles the credential fields to match the selected method.
 *
 * With authentication off, a username and a password are noise, because nothing reads them.
 * Access Policy stays visible, because it is a section of its own and the disabled-state
 * warning points at that control.
 */
function syncFieldVisibility() {
    const enabled = comboValue("authentication_method") !== "none";

    ["security_username", "security_password", "security_password_confirmation"]
        .forEach((id) => setRowHidden(id, !enabled));

    // The warning about there being no authentication is shown only while it holds.
    const disabledNote = document.getElementById("security-disabled-note");
    if (disabledNote instanceof HTMLElement) {
        disabledNote.hidden = enabled;
    }

    const localAddressWarning = document.getElementById("security-local-address-warning");
    const trustedProxies = document.getElementById("trusted_proxies");
    if (localAddressWarning instanceof HTMLElement) {
        const exemptsLocalAddresses = comboValue("authentication_required") === "disabled_for_local_addresses";
        const hasTrustedProxies = trustedProxies instanceof HTMLInputElement
            && trustedProxies.value.trim() !== "";
        localAddressWarning.hidden = !enabled || !exemptsLocalAddresses || hasTrustedProxies
            || comboValue("network_access") === "anywhere";
    }

    // Disabled for Local Addresses takes effect only under Local Network Only.
    const localExemptionOff = document.getElementById("security-local-exemption-off");
    if (localExemptionOff instanceof HTMLElement) {
        localExemptionOff.hidden = !enabled
            || comboValue("authentication_required") !== "disabled_for_local_addresses"
            || comboValue("network_access") !== "anywhere";
    }

    const remoteAccessHint = document.getElementById("network-access-hint");
    if (remoteAccessHint instanceof HTMLElement) {
        remoteAccessHint.hidden = enabled || comboValue("network_access") !== "anywhere";
    }

    const plainHttpNote = document.getElementById("security-plain-http-note");
    if (plainHttpNote instanceof HTMLElement) {
        plainHttpNote.hidden = !savingOpensOverPlainHttp();
    }
}

/**
 * Whether this save turns Anywhere on from a page served over plain HTTP, which the server
 * takes only with a confirmation. The note under Network Access is rendered on a plain HTTP
 * page alone, and it carries the stored value.
 *
 * @returns {boolean}
 */
function savingOpensOverPlainHttp() {
    const note = document.getElementById("security-plain-http-note");
    return note instanceof HTMLElement
        && comboValue("network_access") === "anywhere"
        && note.dataset.storedAccess !== "anywhere";
}

/**
 * Asks before a save turns Anywhere on over plain HTTP. The Setup wizard's Security step asks
 * the same question.
 *
 * @returns {Promise<boolean>} Whether to save.
 */
export function confirmPlainHttpAnywhere() {
    return confirmDialog({
        title: "Allow Anywhere over plain HTTP?",
        variant: "warning",
        icon: iconGlyph("security"),
        detail:
            "Tabularr is served over plain HTTP, so a password typed on another network travels unencrypted, and anyone on the way can read it."
            + " A reverse proxy with HTTPS, or a VPN such as Tailscale, keeps it encrypted.",
        okLabel: "Allow Anywhere",
        okVariant: "warning",
    });
}

/**
 * Asks before a save turns authentication off, which opens the app to every device on the
 * local network.
 *
 * @param {string} initialNetworkAccess the Network Access the page was rendered with
 * @returns {Promise<boolean>} Whether to save.
 */
function confirmDisableAuthentication(initialNetworkAccess) {
    return confirmDialog({
        title: "Disable authentication?",
        variant: "warning",
        icon: iconGlyph("security"),
        detail:
            "Every device on the local network that can reach Tabularr gets your library, your files, and every setting with no sign-in."
            + (initialNetworkAccess === "anywhere" ? " Remote access closes until a password is set again." : "")
            + " To skip the sign-in on your own network alone, keep a password and choose Disabled for Local Addresses.",
        okLabel: "Disable Authentication",
        okVariant: "warning",
    });
}

/**
 * Wires the "Use Private Networks" button under Trusted Proxies.
 *
 * The blocks are not written here. They arrive on the button as
 * `data-trusted-proxies-preset`, rendered from `App\Core\Net\IpRange::localBlocks()`. A copy
 * in this file is a second subnet table, free to disagree with the one the server matches
 * against.
 */
function wireTrustedProxiesPreset() {
    const button = document.getElementById("trusted-proxies-preset");
    const input = document.getElementById("trusted_proxies");
    if (!(button instanceof HTMLElement) || !(input instanceof HTMLInputElement)) {
        return;
    }

    button.addEventListener("click", () => {
        writeField(input, String(button.dataset.trustedProxiesPreset || ""));
    });
}

/**
 * Wires the two buttons under Allowed Networks, which add their blocks to the field.
 *
 * The blocks arrive on each button as `data-allowed-networks-preset`: this server's own
 * subnets outside the local ranges, and Tailscale's block from `App\Core\Net\IpRange`. They
 * are added rather than written over, so Tailscale and a home IPv6 prefix can both be listed,
 * and nothing is applied until the form is saved.
 */
function wireAllowedNetworksPresets() {
    const input = document.getElementById("allowed_networks");
    if (!(input instanceof HTMLInputElement)) {
        return;
    }

    ["allowed-networks-server", "allowed-networks-tailscale"].forEach((id) => {
        const button = document.getElementById(id);
        if (!(button instanceof HTMLElement)) {
            return;
        }
        button.addEventListener("click", () => {
            writeField(input, mergeBlockList(input.value, String(button.dataset.allowedNetworksPreset || "")));
        });
    });
}

/**
 * Moves Network Access to Local Network Only while the form turns authentication off.
 *
 * The server writes the same value for a save that turns authentication off under Anywhere,
 * because remote access needs a password. Doing it here keeps the dropdown showing what the
 * save writes. Choosing a method again restores Anywhere when this function moved it.
 *
 * @returns {() => void} The handler to run on every change of the form.
 */
function networkAccessFollowsMethod() {
    let previousMethod = comboValue("authentication_method");
    let movedFromAnywhere = false;

    return () => {
        const method = comboValue("authentication_method");
        if (method === previousMethod) {
            return;
        }
        previousMethod = method;

        const networkAccess = getCombobox("network_access");
        if (!networkAccess) {
            return;
        }
        if (method === "none" && networkAccess.getValue() === "anywhere") {
            movedFromAnywhere = true;
            networkAccess.setValue("local_only");
        } else if (method !== "none" && movedFromAnywhere && networkAccess.getValue() === "local_only") {
            movedFromAnywhere = false;
            networkAccess.setValue("anywhere");
        }
    };
}

/**
 * Initializes the Security page. main.js registers it for `data-page="security"`.
 */
export function initSecurityPage() {
    wireTrustedProxiesPreset();
    wireAllowedNetworksPresets();

    const form = document.getElementById("security-auth-form");
    if (!(form instanceof HTMLFormElement)) {
        return;
    }

    // The value the page was rendered with. It is the baseline for whether this save turns
    // protection off, which is a different question from whether it is off now.
    const initialMethod = comboValue("authentication_method");
    const initialNetworkAccess = comboValue("network_access");
    const followMethod = networkAccessFollowsMethod();

    syncFieldVisibility();
    // Add and Dismiss on a refused host name answer with this event on the pressed button.
    form.addEventListener("host-name-settled", (event) => {
        const allowed = /** @type {CustomEvent} */ (event).detail?.allowed;
        if (event.target instanceof HTMLElement) {
            settleRefusedHostName(event.target, typeof allowed === "string" ? allowed : null);
        }
    });
    // Each combobox commits through a hidden input that fires a bubbling `change`, so one
    // delegated listener covers all of them and covers one added to the form later.
    form.addEventListener("change", () => {
        followMethod();
        syncFieldVisibility();
    });
    form.addEventListener("input", syncFieldVisibility);

    // Disabling authentication opens the app to every device on the local network, so it gets
    // the escalated confirm a destructive library action gets. Anywhere over plain HTTP sends
    // passwords from other networks unencrypted, so the save that turns it on asks too, and
    // carries `accept_plain_http` once confirmed. Each asks only where this save is the change,
    // so re-saving an install that is already open does not ask on every unrelated edit. A
    // declined dialog sends nothing and leaves the form as it was, still changed.
    const savePath = form.getAttribute("hx-post");
    let acceptPlainHttp = false;
    form.addEventListener("htmx:confirm", (event) => {
        const detail = /** @type {CustomEvent} */ (event).detail;
        if (detail?.path !== savePath) {
            return;
        }
        const disablesAuthentication = comboValue("authentication_method") === "none" && initialMethod !== "none";
        const opensOverPlainHttp = savingOpensOverPlainHttp();
        if (!disablesAuthentication && !opensOverPlainHttp) {
            return;
        }

        event.preventDefault();
        // The dialogs' promises are the whole control flow here. The request is issued again
        // once they are answered, so a caller has nothing to await.
        void (async () => {
            if (disablesAuthentication && !await confirmDisableAuthentication(initialNetworkAccess)) {
                return;
            }
            if (opensOverPlainHttp && !await confirmPlainHttpAnywhere()) {
                return;
            }
            acceptPlainHttp = opensOverPlainHttp;
            detail.issueRequest(true);
        })();
    });
    form.addEventListener("htmx:configRequest", (event) => {
        const detail = /** @type {CustomEvent} */ (event).detail;
        if (acceptPlainHttp && detail?.path === savePath) {
            detail.parameters.accept_plain_http = "1";
        }
        acceptPlainHttp = false;
    });
    // A save that went through stores what the form sent, so a later save of the same Anywhere
    // asks nothing.
    form.addEventListener("htmx:afterRequest", (event) => {
        const detail = /** @type {CustomEvent} */ (event).detail;
        const note = document.getElementById("security-plain-http-note");
        if (note instanceof HTMLElement && detail?.requestConfig?.path === savePath && settingsSaveSucceeded(detail)) {
            note.dataset.storedAccess = comboValue("network_access");
            syncFieldVisibility();
        }
    });
}
