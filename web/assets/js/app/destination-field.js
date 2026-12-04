/** Destination input, saved path lists and Browse in the Move and Copy dialogs. */

import {emptyLineHtml} from "app/empty-state";
import {loadFolderPicker} from "app/folder-picker";
import {setInlineStatus} from "app/inline-status";
import {loadPathList, registerPathListHost, releasePathListPanel, syncFavoriteTriggers, syncPathListSelection} from "app/path-lists";

/**
 * @typedef {object} DestinationField
 * @property {HTMLInputElement} input
 * @property {HTMLElement} panel
 * @property {HTMLElement} browseRegion
 * @property {HTMLElement | null} browseTrigger
 * @property {HTMLElement | null} status
 * @property {"favorites" | "recent" | null} list
 * @property {import("app/folder-picker").FolderPickerApi | null} picker
 * @property {boolean} loading
 * @property {boolean} destroyed
 * @property {() => void} onPicked
 */

/** @type {WeakMap<HTMLElement, DestinationField>} */
const fields = new WeakMap();
let initialized = false;

/**
 * Collapses the lists and releases any open favorite form.
 * @param {HTMLElement} root
 * @param {DestinationField} field
 */
function closeList(root, field) {
    field.list = null;
    field.panel.hidden = true;
    releasePathListPanel(field.panel);
    field.panel.replaceChildren();
    root.querySelectorAll("[data-path-list-trigger]").forEach((trigger) => {
        trigger.classList.remove("btn--active");
        trigger.setAttribute("aria-expanded", "false");
    });
}

/**
 * Collapses Browse and removes the folder-chosen listener.
 * @param {DestinationField} field
 */
function closeBrowse(field) {
    field.browseRegion.hidden = true;
    field.browseTrigger?.classList.remove("btn--active");
    field.browseTrigger?.setAttribute("aria-expanded", "false");
    field.input.removeEventListener("change", field.onPicked);
    setInlineStatus(field.status, "");
}

/**
 * Opens a list region without loading it, so a Recent star issues one form request.
 * @param {HTMLElement} root
 * @param {DestinationField} field
 * @param {"favorites" | "recent"} list
 * @returns {HTMLElement}
 */
function showList(root, field, list) {
    closeBrowse(field);
    closeList(root, field);
    field.list = list;
    field.panel.hidden = false;
    root.querySelectorAll("[data-path-list-trigger]").forEach((trigger) => {
        const selected = trigger.getAttribute("data-path-list-trigger") === list;
        trigger.classList.toggle("btn--active", selected);
        trigger.setAttribute("aria-expanded", String(selected));
    });
    return field.panel;
}

/**
 * Registers one dialog field as a pick host.
 * @param {HTMLElement} root
 * @returns {DestinationField | null}
 */
function mountField(root) {
    const mounted = fields.get(root);
    if (mounted) {
        return mounted;
    }
    const dialog = root.closest(".modal-content");
    const input = document.getElementById(root.dataset.destInput || "");
    const panel = root.querySelector("[data-destination-list-panel]");
    const browseRegion = dialog?.querySelector("[data-ctx-browse-region]");
    if (!(input instanceof HTMLInputElement) || !(panel instanceof HTMLElement) || !(browseRegion instanceof HTMLElement)) {
        return null;
    }
    /** @type {DestinationField} */
    const field = {
        input, panel, browseRegion,
        browseTrigger: root.querySelector("[data-ctx-browse-trigger]"),
        status: document.getElementById(root.dataset.destStatus || ""),
        list: null, picker: null, loading: false, destroyed: false,
        onPicked: () => closeBrowse(field),
    };
    fields.set(root, field);
    registerPathListHost(root, {
        mode: "pick", currentPath: () => input.value,
        choose: (path) => {
            input.value = path;
            input.dispatchEvent(new Event("input", {bubbles: true}));
            closeList(root, field);
            input.focus();
        },
        showList: (list) => showList(root, field, list),
    });
    return field;
}

/**
 * Toggles the library folder browser for the context-menu bridge.
 * @param {HTMLInputElement} input
 * @param {HTMLElement | null} status
 */
export function toggleDestinationBrowse(input, status) {
    const root = /** @type {HTMLElement | null} */ (input.closest(".modal-content")?.querySelector(".ctx-dialog-dest-tools"));
    const field = root ? mountField(root) : null;
    if (!root || !field) {
        return;
    }
    field.status = status;
    if (!field.browseRegion.hidden) {
        closeBrowse(field);
        return;
    }
    closeList(root, field);
    field.browseRegion.hidden = false;
    field.browseTrigger?.classList.add("btn--active");
    field.browseTrigger?.setAttribute("aria-expanded", "true");
    input.addEventListener("change", field.onPicked);
    if (field.picker || field.loading) {
        return;
    }
    field.loading = true;
    void loadFolderPicker({container: field.browseRegion, targetInput: input, scope: "libraries", selectCurrent: true})
        .then((picker) => {
            if (field.destroyed) {
                picker.destroy();
                return;
            }
            field.picker = picker;
        })
        .catch(() => {
            if (!field.destroyed) {
                field.browseRegion.innerHTML = emptyLineHtml("Failed to load the folder browser.", {icon: "error-alert", error: true});
            }
        })
        .finally(() => { field.loading = false; });
}

/**
 * Visits destination hosts within a swapped or closing subtree.
 * @param {HTMLElement} root
 * @param {(element: HTMLElement) => void} visit
 */
function visitFields(root, visit) {
    if (root.matches(".ctx-dialog-dest-tools")) {
        visit(root);
    }
    root.querySelectorAll(".ctx-dialog-dest-tools").forEach((element) => visit(/** @type {HTMLElement} */ (element)));
}

/**
 * Releases fields before a dialog is removed or replaced.
 * @param {HTMLElement} root
 */
export function destroyDestinationFields(root) {
    visitFields(root, (element) => {
        const field = fields.get(element);
        if (!field) {
            return;
        }
        field.destroyed = true;
        closeList(element, field);
        closeBrowse(field);
        field.picker?.destroy();
        fields.delete(element);
    });
}

/** Mounts destination hosts and installs their delegated toggle and input listeners. */
export function initDestinationFields() {
    if (initialized) {
        return;
    }
    initialized = true;
    visitFields(document.documentElement, mountField);
    document.addEventListener("htmx:afterSwap", (event) => {
        const root = /** @type {CustomEvent} */ (event).detail?.target || event.target;
        if (root instanceof HTMLElement) {
            visitFields(root, mountField);
        }
    });
    document.addEventListener("htmx:beforeCleanupElement", (event) => {
        const root = /** @type {CustomEvent} */ (event).detail?.elt || event.target;
        if (root instanceof HTMLElement) {
            destroyDestinationFields(root);
        }
    });
    document.addEventListener("click", (event) => {
        const trigger = event.target instanceof Element ? event.target.closest("[data-path-list-trigger]") : null;
        const root = trigger?.closest(".ctx-dialog-dest-tools");
        const list = trigger?.getAttribute("data-path-list-trigger");
        if (!(root instanceof HTMLElement) || (list !== "favorites" && list !== "recent")) {
            return;
        }
        const field = mountField(root);
        if (!field) {
            return;
        }
        event.preventDefault();
        if (field.list === list) {
            closeList(root, field);
            return;
        }
        loadPathList(showList(root, field, list), list);
    });
    document.addEventListener("input", (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || input.name !== "destination_path") {
            return;
        }
        const root = input.closest(".modal-content")?.querySelector(".ctx-dialog-dest-tools");
        if (root instanceof HTMLElement) {
            syncFavoriteTriggers();
            syncPathListSelection(root);
        }
    });
}
