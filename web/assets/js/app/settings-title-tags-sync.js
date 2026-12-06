/**
 * The client state of the tag sync settings and preview dialogs on the Title Tags page.
 *
 * The server renders both dialogs, plans every change and saves. This module owns what a
 * partial cannot: the segmented controls writing their hidden inputs, the rows that show
 * only for one choice, the event that asks the server for a new summary, the guard against
 * closing with unsaved settings, the preview stacked over the dialog with its own Escape
 * layer and Back, and the inline rename of a preview row, which Escape abandons. The filter
 * rows are the shared ones `title-tag-editor.js` adds and removes.
 */

import {registerActions} from "app/actions";
import {confirmDialog} from "app/confirm";
import {pushLayer} from "app/escape-layers";
import {setCtxDialogDismissGuard} from "app/context-menus";
import {htmxRequestOrigin} from "app/htmx-origin";
import {clearEditorAppearance, mountEditor} from "app/title-tag-editor";

/** The event the settings form fires after a change, which the summary asks the server about. */
export const SYNC_INPUT_EVENT = "ttag-sync-input";

/** The preview body's scroll position, carried across the redraw a row action causes. */
let previewScroll = null;

/**
 * The settings form, the preview form, or null.
 *
 * @param {string} id
 * @returns {HTMLFormElement | null}
 */
function form(id) {
    const element = document.getElementById(id);

    return element instanceof HTMLFormElement ? element : null;
}

/**
 * The form's values without the CSRF token, which is what "unsaved" compares.
 *
 * @param {HTMLFormElement} settingsForm
 * @returns {string}
 */
export function formState(settingsForm) {
    const data = new FormData(settingsForm);
    data.delete("_csrf");

    return new URLSearchParams(/** @type {*} */ (data)).toString();
}

/**
 * Tells the summary that the settings changed.
 *
 * @param {HTMLFormElement} settingsForm
 */
function announce(settingsForm) {
    settingsForm.dispatchEvent(new CustomEvent(SYNC_INPUT_EVENT, {bubbles: true}));
}

/** The states a task run ends in. */
const ENDED = new Set(["completed", "completed_with_errors", "failed", "canceled"]);

/**
 * Follows the run Read Tags Now started: when the live update says it ended, the dialog asks
 * for its summary, its name preview, and its example again, which now hold the tags it read.
 * A run that failed says so in place of the name preview's waiting line.
 *
 * @param {unknown} data The task event's payload, as the live connection hands it on.
 */
export function followRead(data) {
    let parsed = null;
    try {
        parsed = typeof data === "string" ? JSON.parse(data) : data;
    } catch {
        return;
    }
    const waiting = document.querySelector("[data-ttag-read-job]");
    const settingsForm = form("ttag-sync-form");
    if (!(waiting instanceof HTMLElement) || settingsForm === null || parsed === null || typeof parsed !== "object") {
        return;
    }
    const run = /** @type {{task_job_id?: unknown, status?: unknown}} */ (parsed);
    if (String(run.task_job_id ?? "") !== waiting.dataset.ttagReadJob || !ENDED.has(String(run.status ?? "").toLowerCase())) {
        return;
    }
    if (["failed", "completed_with_errors"].includes(String(run.status).toLowerCase())) {
        waiting.removeAttribute("aria-busy");
        waiting.removeAttribute("data-ttag-read-job");
        waiting.textContent = waiting.dataset.ttagReadFailed ?? "";
        return;
    }
    announce(settingsForm);
}

/**
 * Asks for the dialog's live parts again when live updates open while Read Tags Now waits, because
 * the update that says its run ended may have been published while the connection was down. The
 * answer shows the tags the run read, or Read Tags Now again when it has not read them yet.
 */
function rereadWaitingNames() {
    const settingsForm = form("ttag-sync-form");
    if (settingsForm !== null && document.querySelector("[data-ttag-read-job]") !== null) {
        announce(settingsForm);
    }
}

/**
 * Shows each `data-ttag-sync-when` element whose condition holds, such as `schedule=own`,
 * enables Preview Changes Only while the mode is on, and dims Uppercase Abbreviations while Smart
 * Case is off.
 *
 * @param {HTMLFormElement} settingsForm
 */
export function applyConditions(settingsForm) {
    settingsForm.querySelectorAll("[data-ttag-sync-when]").forEach((element) => {
        const [name, values] = String(element.getAttribute("data-ttag-sync-when")).split("=");
        const input = settingsForm.querySelector(`input[type="hidden"][name="${name}"]`);
        const value = input instanceof HTMLInputElement ? input.value : "";
        /** @type {HTMLElement} */ (element).hidden = !values.split(",").includes(value);
    });
    const mode = settingsForm.querySelector('input[type="hidden"][name="mode"]');
    const preview = settingsForm.querySelector("[data-ttag-sync-preview]");
    if (preview instanceof HTMLButtonElement) {
        preview.disabled = !(mode instanceof HTMLInputElement) || mode.value === "off";
    }
    const smartCase = settingsForm.querySelector('input[type="checkbox"][name="smart_case"]');
    settingsForm.querySelector(".ttag-sync-case > .ttag-sync-check")
        ?.classList.toggle("is-inactive", !(smartCase instanceof HTMLInputElement && smartCase.checked));
    const reapply = settingsForm.querySelector('input[name="reapply_existing"]');
    const warning = settingsForm.querySelector("[data-ttag-sync-reapply-warning]");
    if (reapply instanceof HTMLInputElement) {
        reapply.disabled = !(mode instanceof HTMLInputElement) || mode.value === "off";
    }
    if (warning instanceof HTMLElement) {
        warning.hidden = !(reapply instanceof HTMLInputElement && reapply.checked && !reapply.disabled);
    }
}

/** The segmented controls that choose where a new tag's color and icon come from, and the kind each sets. */
const APPEARANCE_SOURCES = {color_source: "color", icon_source: "icon"};

/**
 * Presses one item of a segmented control and writes its value to the hidden input. New Tag Color
 * and New Tag Icon leaving Color or Icon clear the grid's choice, so the grid never shows a
 * selection the save would not store.
 *
 * @param {HTMLElement} button
 * @param {boolean} notify whether to request a new summary
 */
function pressSegment(button, notify = true) {
    const settingsForm = button.closest("form");
    const name = button.dataset.name || "";
    if (!(settingsForm instanceof HTMLFormElement) || name === "") {
        return;
    }
    const input = settingsForm.querySelector(`input[type="hidden"][name="${name}"]`);
    if (!(input instanceof HTMLInputElement) || input.value === button.dataset.value) {
        return;
    }
    input.value = button.dataset.value || "";
    button.parentElement?.querySelectorAll(".segmented-control__item").forEach((item) => {
        item.setAttribute("aria-pressed", item === button ? "true" : "false");
    });
    const kind = APPEARANCE_SOURCES[/** @type {keyof typeof APPEARANCE_SOURCES} */ (name)];
    if (kind !== undefined && input.value !== "custom") {
        clearEditorAppearance(settingsForm, /** @type {"color" | "icon"} */ (kind));
    }
    applyConditions(settingsForm);
    if (notify) {
        announce(settingsForm);
    }
}

/**
 * Starts the settings dialog: its conditional rows, focus on the chosen mode, and the
 * guard that asks before closing over unsaved settings.
 *
 * @param {HTMLElement} element the settings form
 */
function mountDialog(element) {
    if (!(element instanceof HTMLFormElement)) {
        return;
    }
    mountEditor(element);
    applyConditions(element);
    // The dialog opens with focus on the chosen mode. A mount runs after the settle that
    // gave focus to the dialog's first control, so this moves it along.
    const mode = element.querySelector('.segmented-control__item[aria-pressed="true"]');
    if (mode instanceof HTMLElement) {
        mode.focus({preventScroll: true});
    }
    const saved = formState(element);
    const backdrop = element.closest(".modal-backdrop");
    if (backdrop instanceof HTMLElement) {
        setCtxDialogDismissGuard(backdrop, () => {
            if (!element.isConnected || formState(element) === saved) {
                return Promise.resolve(true);
            }

            return confirmDialog({
                title: "Unsaved Sync Settings",
                message: "Closing discards the changes you made to these settings.",
                variant: "warning",
                okLabel: "Discard",
            });
        });
    }
}

/**
 * Closes the preview stacked over the settings dialog and returns focus to Preview.
 *
 * @returns {boolean} whether a preview was open
 */
export function closeStackedPreview() {
    const layer = document.getElementById("ttag-sync-preview-layer");
    if (!(layer instanceof HTMLElement) || layer.childElementCount === 0) {
        return false;
    }
    layer.replaceChildren();
    const preview = document.querySelector("#ttag-sync-form [data-ttag-sync-preview]");
    if (preview instanceof HTMLElement) {
        preview.focus();
    }

    return true;
}

/**
 * Starts a preview: puts its body back where the user was reading before a row action
 * redrew it.
 *
 * @param {HTMLElement} element the preview form
 */
function mountPreview(element) {
    // A preview stacked over the settings dialog is a layer of its own, so Escape closes it
    // and leaves the settings open. A preview alone in the dialog anchor is that dialog.
    if (element.closest("#ttag-sync-preview-layer")) {
        pushLayer({element, dismiss: closeStackedPreview});
    }
    const body = element.querySelector(".modal-body");
    if (body instanceof HTMLElement && previewScroll !== null) {
        body.scrollTop = previewScroll;
    }
    previewScroll = null;
}

/**
 * Opens the inline name field of one preview row, which posts the new name when it changes.
 *
 * @param {HTMLElement} button
 */
function startRename(button) {
    const row = button.closest("[data-ttag-preview-row]");
    const field = row?.querySelector("[data-ttag-preview-rename]");
    if (!(row instanceof HTMLElement) || !(field instanceof HTMLInputElement)) {
        return;
    }
    row.querySelectorAll("[data-ttag-preview-rename-key]").forEach((input) => {
        /** @type {HTMLInputElement} */ (input).disabled = false;
    });
    const chip = row.querySelector("[data-ttag-preview-chip]");
    if (chip instanceof HTMLElement) {
        chip.hidden = true;
    }
    field.disabled = false;
    field.hidden = false;
    renameLayers.set(field, pushLayer({element: field, dismiss: () => cancelRename(field), returnFocus: button}));
    field.focus();
    field.select();
}

/** @type {WeakMap<HTMLInputElement, import("app/escape-layers").EscapeLayer>} */
const renameLayers = new WeakMap();

/**
 * Closes a row's inline name field without posting it.
 *
 * @param {HTMLInputElement} field
 */
export function cancelRename(field) {
    const row = field.closest("[data-ttag-preview-row]");
    renameLayers.get(field)?.release();
    renameLayers.delete(field);
    field.value = field.defaultValue;
    field.hidden = true;
    field.disabled = true;
    row?.querySelectorAll("[data-ttag-preview-rename-key]").forEach((input) => {
        /** @type {HTMLInputElement} */ (input).disabled = true;
    });
    const chip = row?.querySelector("[data-ttag-preview-chip]");
    if (chip instanceof HTMLElement) {
        chip.hidden = false;
    }
}

/**
 * Enter in a text field of the dialogs never submits the confirm, and in a preview row's
 * name field it posts the new name.
 *
 * @param {KeyboardEvent} event
 */
export function handleKeydown(event) {
    const target = event.target instanceof HTMLElement ? event.target : null;
    if (event.key === "Enter" && target instanceof HTMLInputElement && target.closest("#ttag-preview-form, #ttag-sync-form")
        && (target.type === "text" || target.type === "search")) {
        event.preventDefault();
        if (target.hasAttribute("data-ttag-preview-rename")) {
            target.dispatchEvent(new Event("change", {bubbles: true}));
        }
    }
}

/**
 * Wires the page-wide listeners once: a change inside the settings form asks for a new
 * summary, and a preview remembers its scroll position before a row action redraws it.
 *
 * @returns {void}
 */
export function initTitleTagSync() {
    if (document.body.dataset.ttagSyncBound === "1") {
        return;
    }
    document.body.dataset.ttagSyncBound = "1";
    ["input", "change"].forEach((type) => {
        document.addEventListener(type, (event) => {
            const target = event.target instanceof Element ? event.target : null;
            const settingsForm = target?.closest("#ttag-sync-form");
            if (settingsForm instanceof HTMLFormElement) {
                const kind = target?.hasAttribute("data-ttag-editor-color") ? "color"
                    : (target?.hasAttribute("data-ttag-editor-icon") ? "icon" : null);
                // A picked color or icon switches its control to Color or Icon, and No Color or No
                // Icon switches it from there to None. A choice the control cleared itself leaves
                // None, Random, or Follow Group as it is.
                const current = settingsForm.querySelector(`input[type="hidden"][name="${kind}_source"]`);
                const clearedByHand = target instanceof HTMLInputElement && target.value === ""
                    && current instanceof HTMLInputElement && current.value === "custom";
                if (kind !== null && target instanceof HTMLInputElement && (target.value !== "" || clearedByHand)) {
                    const source = settingsForm.querySelector(`[data-name="${kind}_source"][data-value="${target.value === "" ? "none" : "custom"}"]`);
                    if (source instanceof HTMLElement) {
                        pressSegment(source, false);
                    }
                }
                applyConditions(settingsForm);
                if (type === "change" || !(target instanceof HTMLSelectElement)) {
                    announce(settingsForm);
                }
            }
        });
    });
    // Adding or removing a filter row changes no field, so its click announces it once the
    // editor module's own action has run. The form is found in the capture phase, before
    // Remove takes the button off the page.
    document.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const control = target?.closest('[data-action="ttag-editor.add-filter"], [data-action="ttag-editor.remove-filter"]');
        const settingsForm = control?.closest("#ttag-sync-form");
        if (settingsForm instanceof HTMLFormElement) {
            window.setTimeout(() => announce(settingsForm), 0);
        }
    }, true);
    document.addEventListener("keydown", handleKeydown, true);
    window.addEventListener("task-progress-event", (event) => followRead(/** @type {CustomEvent} */ (event).detail));
    document.body.addEventListener("live-updates-opened", rereadWaitingNames);
    document.addEventListener("htmx:beforeRequest", (event) => {
        const origin = htmxRequestOrigin(event);
        const previewForm = form("ttag-preview-form");
        if (previewForm && origin instanceof Element && previewForm.contains(origin)) {
            const body = previewForm.querySelector(".modal-body");
            previewScroll = body instanceof HTMLElement ? body.scrollTop : null;
        }
    });
}

registerActions({
    "ttag-sync.mount-dialog": (element) => mountDialog(element),
    "ttag-sync.mount-preview": (element) => mountPreview(element),
    "ttag-sync.segment": (element) => pressSegment(element),
    "ttag-sync.close-preview": () => {
        closeStackedPreview();
    },
    "ttag-sync.rename": (element) => startRename(element),
});
