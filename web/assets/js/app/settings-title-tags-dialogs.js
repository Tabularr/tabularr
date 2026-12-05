/**
 * The plumbing the Title Tags page's static dialogs and row menus share.
 *
 * The workspace, rule, policy, export and import dialogs are the static modals of
 * `modals.php`. A form marked `data-ttag-modal-form` posts with the open pane's state and
 * answers with the pane, so a success closes its dialog and a failure shows the reason in
 * its footer. A row menu is the shared combobox collapsed to an icon, and each kind of row
 * registers the handler its menu calls. The tags and presets a dialog picks from are read
 * from `/ui/tags/options` when it opens.
 */

import {requestJson} from "app/json-request";
import {extractErrorMessage} from "app/core";
import {closeModal, openModal, setModalMessageEl} from "app/settings-editor-core";
import {createComboBox, getCombobox} from "app/combobox";
import {csrfToken} from "app/csrf";
import {setSortState} from "app/data-table";
import {htmxRequestOrigin} from "app/htmx-origin";
import {iconClasses} from "app/icons";
import {createTagTokenPicker} from "app/tag-token-picker";

/**
 * @typedef {{id: number, label: string, color: string, icon: string, archived: boolean}} TagOption
 * @typedef {{id: string, label: string}} PresetOption
 * @typedef {{tags: TagOption[], columns: PresetOption[], styles: PresetOption[]}} DialogOptions
 */

/** @type {Record<string, (row: HTMLElement, action: string) => void>} */
const menuHandlers = {};

/**
 * The token pickers the dialogs own, by host id, so a reopened dialog replaces its picker
 * rather than stacking a second one on the same host.
 *
 * @type {Record<string, import("app/tag-token-picker").TagTokenPicker>}
 */
const pickers = {};

/**
 * Sets an input or textarea value by id, tolerating a missing element.
 * @param {string} id
 * @param {string} value
 */
export function setValue(id, value) {
    const node = /** @type {HTMLInputElement|HTMLTextAreaElement|null} */ (document.getElementById(id));
    if (node) {
        node.value = value;
    }
}

/**
 * Sets a combobox by id without a change event, because it fills the dialog as it opens.
 * @param {string} id
 * @param {string} value
 */
export function setComboValue(id, value) {
    getCombobox(id)?.setValue(String(value), true);
}

/**
 * Replaces a combobox's options by id, then selects a value.
 * @param {string} id
 * @param {Array<{value: string, label: string}>} options
 * @param {string} selected
 */
export function setComboOptions(id, options, selected) {
    getCombobox(id)?.setOptions(options, selected);
}

/**
 * Sets a settings toggle and its paired hidden input, which carries the "0" an unchecked box
 * does not post.
 * @param {string} checkboxId
 * @param {string} hiddenId
 * @param {boolean} checked
 */
export function setToggle(checkboxId, hiddenId, checked) {
    const box = /** @type {HTMLInputElement|null} */ (document.getElementById(checkboxId));
    const hidden = /** @type {HTMLInputElement|null} */ (document.getElementById(hiddenId));
    if (box) {
        box.checked = checked;
    }
    if (hidden) {
        hidden.value = checked ? "1" : "0";
    }
}

/**
 * Splits a comma-separated data attribute, dropping the empty entries.
 * @param {string|undefined} value
 * @returns {string[]}
 */
export function splitIds(value) {
    return String(value || "").split(",").filter((part) => part !== "");
}

/**
 * Reads the tags and presets the dialogs pick from.
 * @returns {Promise<DialogOptions>}
 */
export async function loadDialogOptions() {
    const response = await requestJson("/ui/tags/options", {headers: {Accept: "application/json"}});
    const payload = response.data;
    if (!response.ok) {
        throw new Error(extractErrorMessage(payload, "Could not load the tags."));
    }

    return {
        tags: Array.isArray(payload?.tags) ? payload.tags : [],
        columns: Array.isArray(payload?.columns) ? payload.columns : [],
        styles: Array.isArray(payload?.styles) ? payload.styles : [],
    };
}

/**
 * Builds the tag token picker on one host, replacing any picker already there.
 *
 * @param {string} hostId
 * @param {string} name the hidden input's name, which the form posts under
 * @param {TagOption[]} tags every tag, archived ones included
 * @param {{selected?: number[], includeArchived?: boolean, onChange?: () => void}} [options]
 * @returns {import("app/tag-token-picker").TagTokenPicker|null}
 */
export function buildTagPicker(hostId, name, tags, options) {
    const host = document.getElementById(hostId);
    if (!host) {
        return null;
    }
    const config = options || {};
    pickers[hostId]?.destroy();
    const selected = config.selected || [];
    pickers[hostId] = createTagTokenPicker({
        host: host,
        name: name,
        // A chosen tag archived since keeps its option, so it shows by its name, and the picker
        // still offers no archived tag to pick.
        options: config.includeArchived ? tags : tags.filter((tag) => !tag.archived || selected.includes(Number(tag.id))),
        selected: selected,
        includeArchived: config.includeArchived === true,
        onChange: config.onChange,
    });

    return pickers[hostId];
}

/**
 * @param {string} hostId
 * @returns {import("app/tag-token-picker").TagTokenPicker|null}
 */
export function pickerOn(hostId) {
    return pickers[hostId] || null;
}

/**
 * Shows a message in a dialog's footer, or clears it with an empty one.
 * @param {HTMLElement|null} modal
 * @param {string} message
 * @param {string} [state=""]
 */
export function setDialogMessage(modal, message, state) {
    setModalMessageEl(modal?.querySelector("[data-ttag-message]") || null, message, state || "");
}

/** @type {WeakMap<HTMLElement, HTMLElement>} the control each open dialog was opened from */
const openers = new WeakMap();

/**
 * Moves focus to a dialog's first field, or to its close button when it has none, unless
 * focus is in the dialog already.
 * @param {HTMLElement} modal the backdrop of a static dialog, or a dialog's content
 */
function focusFirstField(modal) {
    if (modal.hidden || modal.contains(document.activeElement)) {
        return;
    }
    const fields = Array.from(modal.querySelectorAll('.modal-body :is(input:not([type="hidden"]), textarea, select, button):not([disabled])'));
    const field = fields.find((node) => node instanceof HTMLElement && node.getClientRects().length > 0)
        || modal.querySelector(".modal-close");
    if (field instanceof HTMLElement) {
        field.focus({preventScroll: true});
    }
}

/**
 * Clears a dialog's footer and opens it with focus on its first field. Closing it through
 * `closeDialog()` gives focus back to the control it was opened from.
 * @param {string} modalId
 * @returns {HTMLElement|null}
 */
export function openDialog(modalId) {
    const modal = document.getElementById(modalId);
    if (!modal) {
        return null;
    }
    const opener = document.activeElement;
    if (opener instanceof HTMLElement && opener !== document.body && !modal.contains(opener)) {
        openers.set(modal, opener);
    }
    setDialogMessage(modal, "");
    openModal(modal);
    // The caller fills the fields once this returns, so focus waits for them.
    window.setTimeout(() => focusFirstField(modal), 0);

    return modal;
}

/**
 * Closes a dialog and gives focus back to the control it was opened from, when that
 * control is still on the page.
 * @param {HTMLElement} modal
 */
export function closeDialog(modal) {
    closeModal(modal);
    const opener = openers.get(modal);
    openers.delete(modal);
    if (opener && opener.isConnected) {
        opener.focus({preventScroll: true});
    }
}

/**
 * The values of the open pane's state and search, which an action posts so its answer is
 * the same pane.
 * @returns {Record<string, string>}
 */
export function paneState() {
    /** @type {Record<string, string>} */
    const values = {};
    document.querySelectorAll("#ttag-pane-state input[name], input#ttag-pane-search[name]").forEach((node) => {
        const input = /** @type {HTMLInputElement} */ (node);
        values[input.name] = input.value;
    });

    return values;
}

/**
 * Posts a row action with the pane's state and swaps the pane with the answer, which also
 * carries the nav and the cards out of band.
 * @param {string} endpoint
 * @param {Record<string, string|string[]>} values
 * @param {{target?: string, swap?: string}} [into] a target other than the pane, such as a rule's preview slot
 * @returns {Promise<void>} settled once the answer is swapped in
 */
export function postToPane(endpoint, values, into) {
    const htmx = /** @type {any} */ (window).htmx;
    if (!htmx || typeof htmx.ajax !== "function") {
        return Promise.resolve();
    }
    return htmx.ajax("POST", endpoint, {
        target: into?.target || "#ttag-pane",
        swap: into?.swap || "outerHTML",
        values: Object.assign({_csrf: csrfToken()}, paneState(), values),
    });
}

/**
 * Pulls a readable reason out of a refused request's body, which is JSON with `error` or a
 * pane carrying an error callout or an error status line.
 * @param {string} body
 * @returns {string}
 */
export function extractError(body) {
    if (body === "") {
        return "Save failed.";
    }
    try {
        const payload = JSON.parse(body);
        const message = extractErrorMessage(payload, "");
        if (message !== "") {
            return message;
        }
    } catch {
        // It is not JSON, so it falls through to the HTML case.
    }
    try {
        const doc = new DOMParser().parseFromString(body, "text/html");
        const text = doc.querySelector(".callout--danger > span, .inline-status--error")?.textContent?.trim() || "";
        if (text !== "") {
            return text;
        }
    } catch {
        // It is unparseable, so it falls through.
    }

    return "Save failed.";
}

/**
 * Registers what one kind of row menu does. The kind is the menu's `data-ttag-menu`.
 * @param {string} kind
 * @param {(row: HTMLElement, action: string) => void} handler
 */
export function registerRowMenu(kind, handler) {
    menuHandlers[kind] = handler;
}

/**
 * Builds the combobox of every row menu under `root` that has none yet.
 * @param {ParentNode} root
 */
export function initRowMenus(root) {
    root.querySelectorAll(".ttag-actions-combo:not(.combo-initialized)").forEach((node) => {
        const container = /** @type {HTMLElement} */ (node);
        container.classList.add("combo-initialized");
        /** @type {{options?: Array<{value: string, label: string}>, icon?: string}} */
        let config;
        try {
            config = JSON.parse(container.getAttribute("data-ttag-combo") || "{}");
        } catch {
            return;
        }
        const row = /** @type {HTMLElement|null} */ (container.closest("tr"));
        if (!config.options || !row) {
            return;
        }
        const kind = container.dataset.ttagMenu || "";
        // The menu is an icon, so its field is named after the row it acts on.
        const name = row.querySelector(".ttag-name, .ttag-tag-open")?.textContent?.trim() || row.dataset.ttagLabel || "";
        createComboBox({
            container: container,
            options: config.options,
            selectedValue: "",
            icon: config.icon || iconClasses("more-actions"),
            placeholder: "",
            ariaLabel: name === "" ? "Actions" : "Actions for " + name,
            closeOnSelect: true,
            checkmark: false,
            className: "combobox--icon-menu combobox--icon-menu-quiet combobox--sm",
            registryId: container.id || undefined,
            onChange: (value) => {
                const action = String(value || "");
                if (action === "") {
                    return;
                }
                // The trigger goes back to its icon before the action runs, so it shows no
                // choice once the menu closes.
                getCombobox(container.id || "")?.setValue("", true);
                menuHandlers[kind]?.(row, action);
            },
        });
    });
}

/**
 * The outcome of a dialog form's own request: a success closes the dialog, and a refusal,
 * which htmx does not swap, shows its reason in the footer and leaves the input to correct.
 * @param {Event} event
 */
function settleDialogForm(event) {
    const detail = /** @type {{xhr?: XMLHttpRequest}} */ (/** @type {CustomEvent} */ (event).detail || {});
    const origin = htmxRequestOrigin(event);
    const form = origin instanceof HTMLFormElement && origin.matches("[data-ttag-modal-form]") ? origin : null;
    const modal = /** @type {HTMLElement|null} */ (form?.closest(".modal-backdrop") || null);
    if (!modal) {
        return;
    }
    const status = detail.xhr ? detail.xhr.status : 0;
    if (status >= 200 && status < 300) {
        closeDialog(modal);
        return;
    }
    setDialogMessage(modal, extractError(detail.xhr?.responseText || ""), "error");
}

/** @type {EventTarget|null} */
let pressedOn = null;

/** @type {HTMLElement|null} the control that opened the dialog in the dialog anchor */
let anchorOpener = null;

/**
 * Sorts the title list in place while preserving its direct links to the Media Table.
 * @param {HTMLButtonElement} button
 */
export function sortTagTitleRows(button) {
    const table = button.closest(".ttag-titles");
    const body = table?.tBodies[0];
    const heading = button.closest("th");
    const key = button.dataset.ttagTitleSort;
    if (!(body instanceof HTMLTableSectionElement) || !(heading instanceof HTMLTableCellElement)
        || !["title", "year", "files"].includes(key)) {
        return;
    }
    const ascending = heading.getAttribute("aria-sort") !== "ascending";
    const direction = ascending ? 1 : -1;
    const rows = Array.from(body.rows);
    rows.sort((a, b) => {
        const left = key === "title" ? a.dataset.title || "" : Number(a.dataset[key] || 0);
        const right = key === "title" ? b.dataset.title || "" : Number(b.dataset[key] || 0);
        const compared = key === "title"
            ? String(left).localeCompare(String(right), undefined, {sensitivity: "base"})
            : Number(left) - Number(right);

        return direction * (compared || Number(a.dataset.id || 0) - Number(b.dataset.id || 0));
    });
    body.replaceChildren(...rows);
    setSortState(heading, ascending ? "asc" : "desc");
}

/**
 * Wires the dialogs' close buttons, backdrops and form outcomes, and the row menus of every
 * pane swap. The handlers are delegated and bound once.
 */
export function initTitleTagDialogs() {
    initRowMenus(document);
    if (document.body.dataset.ttagDialogsBound === "1") {
        return;
    }
    document.body.dataset.ttagDialogsBound = "1";

    ["htmx:afterSettle", "htmx:load"].forEach((name) => {
        document.body.addEventListener(name, () => initRowMenus(document));
    });
    document.body.addEventListener("htmx:afterRequest", settleDialogForm);
    // A dialog the page's cards, nav or pane open in the dialog anchor gives focus back to
    // the control that opened it when it is dismissed.
    document.body.addEventListener("htmx:beforeRequest", (event) => {
        const origin = htmxRequestOrigin(event);
        const target = /** @type {{target?: Element}} */ (/** @type {CustomEvent} */ (event).detail || {}).target;
        if (target instanceof HTMLElement && target.id === "ctx-dialog-anchor"
            && origin instanceof HTMLElement && origin.closest("#ttag-apps, #ttag-nav, #ttag-pane")) {
            anchorOpener = origin;
        }
    });
    document.getElementById("ctx-dialog-anchor")?.addEventListener("ctx:dialogDismissed", () => {
        const opener = anchorOpener;
        anchorOpener = null;
        if (opener && opener.isConnected) {
            opener.focus({preventScroll: true});
        }
    });
    // A dialog the server sends into the dialog anchor or over the sync settings takes focus,
    // so Tab walks its controls rather than the page behind it.
    document.body.addEventListener("htmx:afterSettle", (event) => {
        const target = event.target;
        if (!(target instanceof HTMLElement) || !["ctx-dialog-anchor", "ttag-sync-preview-layer"].includes(target.id)) {
            return;
        }
        const dialog = target.querySelector('.modal-content[aria-labelledby^="ttag-"]');
        if (dialog instanceof HTMLElement) {
            focusFirstField(dialog);
        }
    });
    document.body.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const sort = target?.closest("[data-ttag-title-sort]");
        if (sort instanceof HTMLButtonElement) {
            sortTagTitleRows(sort);
        }
        const close = target?.closest(".modal-backdrop[id^='ttag-'] [data-ttag-close]");
        const modal = /** @type {HTMLElement|null} */ (close?.closest(".modal-backdrop") || null);
        if (modal) {
            closeDialog(modal);
        }
    });
    // A press and release both on the backdrop close the dialog, so a text selection dragged
    // out of the dialog does not.
    document.body.addEventListener("mousedown", (event) => {
        pressedOn = event.target;
    });
    document.body.addEventListener("mouseup", (event) => {
        const target = event.target;
        if (target instanceof HTMLElement && target === pressedOn && target.matches(".modal-backdrop[id^='ttag-']")) {
            closeDialog(target);
        }
        pressedOn = null;
    });
}
