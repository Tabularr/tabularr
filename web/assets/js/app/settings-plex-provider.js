/**
 * The Custom Metadata Provider for Plex section on Settings → Metadata: its switch, its address, and the
 * Add to Plex dialog. It starts with the Metadata page, where the section is.
 *
 * Turning the Tabularr Metadata Provider on asks first, in the section's dialog, with the content of the template
 * #plex-provider-turn-on, which says what can go wrong and what is needed. Turn On sends the switch,
 * and Cancel, Escape, or a click beside the dialog turns it off again without asking the server.
 *
 * The page holds no secret part of the address. Show and Copy ask the server for it, and Hide, a
 * swap of the rows, and Replace Address forget it again.
 *
 * Address for Plex is the setting `plex_provider.host`, a field of the page form that
 * waits for Save like every other setting on the page. The address, Show, Copy, Replace Address,
 * and Add to Plex all start with the saved value, which the field carries as `data-saved-host`
 * and which a successful Save moves on, and with the address the page was opened at while none
 * is saved. The empty field shows that address as its placeholder.
 */

import {registerActions} from "app/actions";
import {copyText} from "app/clipboard";
import {confirmDialog} from "app/confirm";
import {countNoun} from "app/count-formatter";
import {iconClasses} from "app/icons";
import {setInlineStatus} from "app/inline-status";
import {adoptNewFields} from "app/settings-defaults";
import {settingsSaveSucceeded} from "app/settings-form";
import {requestJson} from "app/json-request";
import {joinedList} from "app/list-words";
import {registerPageInit} from "app/page-init";
import {closeModal, openModal, wireModalBackdropClose} from "app/settings-editor-core";
import {toast} from "app/toast";
import {setValueTitle} from "app/value-title";

const MODAL = "plex-provider-modal";
const API = "/settings/connections/plex-provider/";
const ROWS = "plex-provider-rows";
/** The Recent Requests row, which starts closed until Show Recent Requests opens it. */
const REQUESTS = "plex-provider-requests";

/** The secret part of the address while it shows, '' while it does not. */
let shown = "";

/**
 * The switch that waits on the dialog that asks before the Tabularr Metadata Provider turns on, with what sends it.
 *
 * @type {{box: HTMLInputElement, send: () => void}|null}
 */
let waiting = null;

/** @returns {HTMLElement|null} */
function dialog() {
    return document.querySelector("#" + MODAL + " .modal-content");
}

/** @returns {HTMLInputElement|null} the Address for Plex field */
function hostField() {
    return /** @type {HTMLInputElement|null} */ (document.getElementById("plex-provider-base"));
}

/** @returns {string} the saved address Plex reaches Tabularr at, or the page's own, without a trailing slash */
function base() {
    return (hostField()?.dataset.savedHost?.trim() || globalThis.location.origin).replace(/\/+$/, "");
}

/** Writes the address as it stands, with dots for the secret part while it is hidden. */
function drawAddress() {
    const code = document.getElementById("plex-provider-address");
    const button = document.querySelector("[data-action='plex-provider.reveal']");
    if (!code) {
        return;
    }
    code.textContent = base() + (shown || String(code.dataset.secretPart));
    // The field ends in an ellipsis where the address is longer, so its whole text is the tooltip.
    setValueTitle(code, code.textContent);
    if (button instanceof HTMLElement) {
        const label = shown === "" ? "Show address" : "Hide address";
        button.setAttribute("aria-pressed", String(shown !== ""));
        button.setAttribute("aria-label", label);
        button.dataset.tooltip = label;
        const icon = button.querySelector("i");
        if (icon) {
            icon.className = iconClasses(shown === "" ? "reveal-hidden" : "hide-hidden");
        }
    }
}

/**
 * Shows the page's own address as the empty host's placeholder and hides the address, for rows
 * that were just drawn. Rows drawn after the page loaded join the page form's saved values, so a
 * change to the host lights up Save.
 */
function drawRows() {
    shown = "";
    const field = hostField();
    if (field) {
        field.placeholder = globalThis.location.origin;
        if (field.form) {
            adoptNewFields(field.form);
        }
    }
    drawAddress();
}

/**
 * Moves the saved host on after the page form's own save went through, so the address and its
 * buttons use what was just saved.
 *
 * @param {Event} event the form's htmx:afterRequest
 */
function pageSaved(event) {
    const form = event.currentTarget;
    const detail = /** @type {CustomEvent} */ (event).detail;
    const path = detail?.requestConfig?.path ?? detail?.pathInfo?.requestPath;
    const field = hostField();
    if (!(form instanceof HTMLFormElement) || path !== form.getAttribute("hx-post") || !field || !settingsSaveSucceeded(detail)) {
        return;
    }
    const sent = detail?.requestConfig?.parameters;
    const posted = sent instanceof FormData ? sent.get(field.name) : sent?.[field.name];
    if (typeof posted === "string") {
        field.dataset.savedHost = posted.trim();
        shown = "";
        drawAddress();
    }
}

/** @param {string} message */
function say(message) {
    setInlineStatus(document.querySelector("[data-plex-provider-status]"), message, {tone: "error"});
}

/**
 * Says something below the dialog's list of libraries and scrolls it into view, because a server
 * with many libraries of TV shows and movies pushes the line below the dialog's visible part.
 *
 * @param {string} message @param {import("app/inline-status").StatusContentOptions} [options]
 */
function sayInDialog(message, options = {tone: "error"}) {
    const status = /** @type {HTMLElement|null} */ (dialog()?.querySelector("[data-plex-provider-dialog-status]") ?? null);
    setInlineStatus(status, message, options);
    status?.scrollIntoView?.({block: "nearest"});
}

/** Reads the dialog's list of libraries again, so each one shows the agent it has now. */
function readLibrariesAgain() {
    const libraries = document.getElementById("plex-provider-libraries");
    const server = /** @type {HTMLInputElement|null} */ (document.querySelector("#plex-provider-server input[name=connection]"));
    if (libraries && window.htmx) {
        window.htmx.ajax("GET", "/partials/settings/plex-provider/libraries?connection=" + encodeURIComponent(server?.value ?? ""), {target: libraries, swap: "innerHTML"});
    }
}

/** @returns {Promise<string>} the path of the address, '' when it could not be read */
async function secretPath() {
    if (shown !== "") {
        return shown;
    }
    const response = await requestJson(API + "reveal", {json: {}});
    if (!response.ok) {
        say(response.message);
        return "";
    }

    return String(response.data?.data?.path ?? "");
}

async function reveal() {
    shown = shown === "" ? await secretPath() : "";
    drawAddress();
}

async function copy() {
    const path = await secretPath();
    if (path === "") {
        return;
    }
    if (await copyText(base() + path)) {
        toast.success("The address is copied.");
    } else {
        say("The address could not be copied. Show it and copy it by hand.");
    }
}

async function replace() {
    const confirmed = await confirmDialog({
        title: "Replace the address?",
        message: "The old address stops answering at once. Plex keeps what it already has.",
        list: [
            "Plex keeps asking the old address until the new one is added in its place, with Add to Plex or with the steps of Add It Manually.",
            "The new address is copied.",
        ],
        okLabel: "Replace Address",
        variant: "danger",
    });
    if (!confirmed) {
        return;
    }
    const response = await requestJson(API + "replace", {json: {}});
    if (!response.ok) {
        say(response.message);
        return;
    }
    shown = "";
    drawAddress();
    const copied = await copyText(base() + String(response.data?.data?.path ?? ""));
    toast.success(copied ? "The address is replaced, and the new one is copied." : "The address is replaced. Copy the new one here.");
    document.getElementById("plex-provider-status")?.dispatchEvent(new Event("refresh"));
}

/** @param {boolean} steps */
function open(steps) {
    const modal = document.getElementById(MODAL);
    const content = dialog();
    if (!modal || !content || !window.htmx) {
        return;
    }
    content.replaceChildren();
    openModal(modal);
    window.htmx.ajax("GET", "/partials/settings/plex-provider/dialog" + (steps ? "?steps=1" : ""), {target: content, swap: "innerHTML"});
}

function close() {
    const modal = document.getElementById(MODAL);
    if (modal && !modal.hidden) {
        closeModal(modal);
    }
    if (waiting) {
        // The dialog that asks before the Tabularr Metadata Provider turns on was left, so the switch goes back off.
        waiting.box.checked = false;
        waiting = null;
    }
}

/**
 * Holds the switch's request when it turns the Tabularr Metadata Provider on, and asks in the section's dialog first.
 *
 * @param {Event} event the htmx:confirm event of a request in the section's rows
 */
function askBeforeTurningOn(event) {
    const row = event.target;
    const modal = document.getElementById(MODAL);
    const content = dialog();
    const template = document.getElementById("plex-provider-turn-on");
    if (!(row instanceof HTMLElement) || row.dataset.settingKey !== "plex_provider.enabled"
        || !modal || !content || !(template instanceof HTMLTemplateElement)) {
        return;
    }
    const box = /** @type {HTMLInputElement|null} */ (row.querySelector("input[type=checkbox]"));
    if (!box?.checked) {
        return;
    }
    event.preventDefault();
    const detail = /** @type {CustomEvent<{issueRequest: (skip: boolean) => void}>} */ (event).detail;
    waiting = {box, send: () => detail.issueRequest(true)};
    content.replaceChildren(...template.content.cloneNode(true).childNodes);
    openModal(modal);
}

/** Sends the switch that waited on the dialog, which turns the Tabularr Metadata Provider on. */
function turnOn() {
    const send = waiting?.send;
    waiting = null;
    close();
    send?.();
}

/** Turns the dialog between adding it through Plex and the steps by hand. */
function toggleSteps() {
    const body = /** @type {HTMLElement|null} */ (dialog()?.querySelector("[data-plex-provider-steps]") ?? null);
    if (!body) {
        return;
    }
    const steps = body.dataset.plexProviderSteps !== "1";
    body.dataset.plexProviderSteps = steps ? "1" : "0";
    // Each view's parts, its buttons among them, carry its name, so Back shows with the steps and
    // Add It Manually and Add to Plex with the libraries.
    dialog()?.querySelectorAll("[data-plex-provider-view]").forEach((element) => {
        const part = /** @type {HTMLElement} */ (element);
        part.hidden = (part.dataset.plexProviderView === "steps") !== steps;
    });
}

/** @returns {HTMLInputElement[]} the boxes of the libraries that can be checked */
function libraryBoxes() {
    return /** @type {HTMLInputElement[]} */ ([...(dialog()?.querySelectorAll("[data-plex-provider-library]") ?? [])]);
}

/**
 * Turns Add to Plex on once a library is checked. It needs none where a library has the agent
 * already, because a new address then takes the old one's place in it.
 */
function sync() {
    const commit = /** @type {HTMLButtonElement|null} */ (dialog()?.querySelector("[data-action='plex-provider.add']") ?? null);
    const boxes = libraryBoxes();
    if (commit) {
        commit.disabled = dialog()?.querySelector("[data-plex-provider-refused]") !== null
            || !boxes.some((box) => box.checked || "plexProviderAdded" in box.dataset);
    }
}

/** @param {HTMLElement} button */
async function add(button) {
    const commit = /** @type {HTMLButtonElement} */ (button);
    const server = /** @type {HTMLInputElement|null} */ (document.querySelector("#plex-provider-server input[name=connection]"));
    commit.disabled = true;
    sayInDialog("Adding…", {});
    const response = await requestJson(API + "add", {json: {
        connection: server?.value ?? "",
        base: base(),
        libraries: libraryBoxes().filter((box) => box.checked).map((box) => box.value),
    }});
    sync();
    if (!response.ok) {
        sayInDialog(response.message);
        return;
    }
    document.getElementById("plex-provider-status")?.dispatchEvent(new Event("refresh"));
    const changed = /** @type {string[]} */ (response.data?.data?.changed ?? []);
    const failed = /** @type {{library: string, reason: string}[]} */ (response.data?.data?.failed ?? []);
    if (failed.length > 0) {
        // The libraries that took the agent have it already, so they are named, and the list shows their new agent.
        if (changed.length > 0) {
            toast.success(usesTheProvider(changed));
            readLibrariesAgain();
        }
        sayInDialog(failed.map((one) => one.library + ": " + one.reason).join(" "));
        return;
    }
    close();
    // An agent an earlier Add to Plex named takes the name Add to Plex gives now, which is all that
    // happens when no library was checked and the address stayed the same.
    const renamed = /** @type {string[]} */ (response.data?.data?.renamed ?? []);
    const names = renamed.length === 0 ? "" : "Plex now names the " + countNoun(renamed.length, "agent", "agents") + " " + joinedList(renamed) + ".";
    if (changed.length === 0) {
        toast.success(names === "" ? "Plex has the new address." : names);
        return;
    }
    toast.success(usesTheProvider(changed) + (names === "" ? "" : " " + names));
}

/**
 * The sentence that names the libraries that took the agent. Tabularr asks Plex for no metadata
 * refresh of a library, so it says what changed and nothing about a refresh.
 * @param {string[]} libraries
 * @returns {string}
 */
function usesTheProvider(libraries) {
    return joinedList(libraries) + (libraries.length === 1 ? " uses" : " use") + " the Tabularr Metadata Provider now.";
}

/**
 * Says on Show Recent Requests whether the Recent Requests row below is open. The Last Asked row
 * that holds the button is read again whenever the status changes, so the button follows the row
 * rather than its own last click.
 */
function drawRequestsButton() {
    const requests = document.getElementById(REQUESTS);
    const button = document.querySelector("[data-action='plex-provider.requests']");
    if (!requests || !button) {
        return;
    }
    button.setAttribute("aria-expanded", requests.hidden ? "false" : "true");
    button.textContent = requests.hidden ? "Show Recent Requests" : "Hide Recent Requests";
}

/** Opens the Recent Requests row, which starts closed, or closes it again. */
function toggleRequests() {
    const requests = document.getElementById(REQUESTS);
    if (!requests) {
        return;
    }
    requests.hidden = !requests.hidden;
    drawRequestsButton();
    if (!requests.hidden) {
        requests.scrollIntoView?.({block: "nearest"});
    }
}

registerActions({
    "plex-provider.requests": toggleRequests,
    "plex-provider.reveal": () => void reveal(),
    "plex-provider.copy": () => void copy(),
    "plex-provider.replace": () => void replace(),
    "plex-provider.open": () => open(false),
    "plex-provider.steps": () => open(true),
    "plex-provider.close": close,
    "plex-provider.turn-on": turnOn,
    "plex-provider.toggle-steps": toggleSteps,
    "plex-provider.sync": sync,
    "plex-provider.add": (button) => void add(button),
});

registerPageInit("metadata", () => {
    const modal = document.getElementById(MODAL);
    if (modal) {
        wireModalBackdropClose(modal, close);
        modal.addEventListener("htmx:afterSettle", sync);
    }
    document.getElementById(ROWS)?.addEventListener("htmx:confirm", askBeforeTurningOn);
    document.getElementById(ROWS)?.addEventListener("htmx:afterSettle", (event) => {
        if (event.target === event.currentTarget) {
            drawRows();
        } else if (event.target instanceof HTMLElement && event.target.id === "plex-provider-status") {
            drawRequestsButton();
        }
    });
    document.getElementById(ROWS)?.closest("form")?.addEventListener("htmx:afterRequest", pageSaved);

    drawRows();
});
