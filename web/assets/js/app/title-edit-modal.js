/**
 * The Edit Title dialog: one title's settings in one Sonarr or Radarr connection. It exports
 * `openTitleEditDialog` and `initTitleEditModal`.
 *
 * The title actions menu opens it into the detail panel's dialog mount, the mount Edit Title
 * Tags uses. partials/title-edit-dialog.php renders the rows. This module writes the changed
 * fields into the form's `changes` input, so Save posts only those and app/dialog-commit holds
 * Save while it is blank. The Save answers no HTML, and its `titleEditSaved` trigger carries
 * what the app kept, which becomes the result lines. Edit Title Tags, Move Title and Delete
 * Title close this dialog and hand the title to the dialogs the menu opens.
 *
 * See docs/MEDIA_MANAGER_TITLE_EDIT.md.
 */

import {badgeHtml} from "app/badge";
import {getComboboxFromElement, initComboboxAuto} from "app/combobox";
import {beginDelayedButtonBusy, beginDelayedDialogBusy} from "app/ctx-busy";
import {refreshCommit} from "app/dialog-commit";
import {joinedList} from "app/list-words";
import {dom} from "app/dom";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {inlineStatusHtml, setInlineStatus} from "app/inline-status";
import {parsePayload} from "app/json-payload";
import {toast} from "app/toast";

/**
 * The title action a hand-off button starts once this dialog has closed.
 * @typedef {"edit-tags" | "move-title" | "delete-title"} TitleEditHandOff
 */

/**
 * What a Save answers in its `titleEditSaved` trigger, as MediaManagerTitleSaveResult::toArray() builds it.
 * @typedef {object} TitleEditSaveResult
 * @property {string} connection_name
 * @property {boolean} accepted
 * @property {boolean} kept_everything
 * @property {boolean} refresh_settled
 * @property {string[]} kept
 * @property {Array<{key: string, label: string, value: string, value_label: string}>} refused
 * @property {Array<{id: string, label: string, change: string, rules: string[]}>} tag_changes
 * @property {Record<string, string[]>|Array<never>} field_errors
 * @property {Record<string, boolean|string>|Array<never>} [values] the value the app holds for each field the form can change
 */

/** The hand-off buttons and the title action each one starts. */
const HAND_OFFS = /** @type {const} */ ([
    ["[data-title-edit-tags]", "edit-tags"],
    ["[data-title-edit-move]", "move-title"],
    ["[data-title-edit-delete]", "delete-title"],
]);

/** @type {HTMLElement|null} */
let opener = null;
/** @type {import("app/escape-layers").EscapeLayer|null} */
let escapeLayer = null;
/** @type {(action: TitleEditHandOff) => void} */
let handOff = () => {};
/** @type {() => void} */
let refreshDetail = () => {};
/** @type {(() => void)|null} */
let endSaveBusy = null;
let pressOnBackdrop = false;

/**
 * Fetches the dialog of one title in one connection into the dialog mount.
 *
 * @param {string} titleId
 * @param {number} connectionId
 * @param {(action: TitleEditHandOff) => void} onHandOff starts the title action a hand-off button names
 */
export function openTitleEditDialog(titleId, connectionId, onHandOff) {
    const mount = dom.titleTagDialogMount();
    if (!mount || !window.htmx || typeof window.htmx.ajax !== "function") {
        return;
    }
    opener = focusedOpener();
    handOff = onHandOff;
    // The dialog reads the app before it renders, which took 3.35 s on php -S, so the
    // loader shows while it does.
    const endBusy = beginDelayedDialogBusy(mount);
    void Promise.resolve(/** @type {any} */ (window.htmx).ajax(
        "GET",
        `/partials/title/${encodeURIComponent(titleId)}/edit?connection_id=${encodeURIComponent(String(connectionId))}`,
        {target: mount, swap: "innerHTML"},
    )).catch(() => toast.error("Could not load the Edit Title dialog.")).finally(endBusy);
}

/**
 * The fields the dialog shows now that differ from what it rendered with, by field key.
 *
 * A toggle answers a bool and a choice its option value. A locked control and an empty
 * choice are never a change.
 *
 * @param {ParentNode} dialog
 * @returns {Record<string, boolean|string>}
 */
export function changedFields(dialog) {
    /** @type {Record<string, boolean|string>} */
    const changes = {};
    dialog.querySelectorAll("[data-title-edit-field]").forEach((node) => {
        const control = /** @type {HTMLElement} */ (node);
        const key = String(control.dataset.titleEditField || "");
        if (key === "" || isLocked(control)) {
            return;
        }
        const initial = String(control.dataset.initial ?? "");
        if (control.dataset.titleEditKind === "toggle" && control instanceof HTMLInputElement) {
            if ((control.checked ? "1" : "0") !== initial) {
                changes[key] = control.checked;
            }
        } else if (choiceOf(control) !== "" && choiceOf(control) !== initial) {
            changes[key] = choiceOf(control);
        }
    });
    return changes;
}

/**
 * The option a choice shows, whose list is a combobox.
 *
 * @param {HTMLElement} control the choice's host
 * @returns {string}
 */
function choiceOf(control) {
    const value = getComboboxFromElement(control)?.getValue();
    return typeof value === "string" ? value : "";
}

/**
 * Whether a field is locked, as a toggle is by its own `disabled` and a choice by its list's.
 *
 * @param {HTMLElement} control
 * @returns {boolean}
 */
function isLocked(control) {
    if (control instanceof HTMLInputElement) {
        return control.disabled;
    }
    return control.querySelector(".combobox-input")?.matches(":disabled") ?? true;
}

/**
 * The result lines of an accepted Save, as text and tone: the fields the app did not keep,
 * the tags its rules changed, and a refresh that was still running.
 *
 * @param {TitleEditSaveResult} result
 * @returns {Array<{message: string, tone: "" | "warning"}>}
 */
export function resultLines(result) {
    const app = String(result.connection_name || "The media manager");
    /** @type {Array<{message: string, tone: "" | "warning"}>} */
    const lines = [];
    (result.refused || []).forEach((refusal) => {
        lines.push({message: `${app} kept ${refusal.label} as ${refusal.value_label}.`, tone: "warning"});
    });
    (result.tag_changes || []).forEach((change) => {
        lines.push({message: tagChangeLine(app, change), tone: ""});
    });
    if (result.refresh_settled === false) {
        lines.push({message: `${app} is still refreshing this title, so its values can still change.`, tone: "warning"});
    }
    return lines;
}

/**
 * One tag change, naming the stored rules that hold the tag. A tag no stored rule names gets
 * the line without a rule, because the stored rules can be a day old.
 *
 * @param {string} app
 * @param {{label: string, change: string, rules: string[]}} change
 * @returns {string}
 */
function tagChangeLine(app, change) {
    const added = change.change === "added";
    const lead = `${app} ${added ? "added" : "removed"} the tag ${change.label}.`;
    const rules = Array.isArray(change.rules) ? change.rules.filter((rule) => rule !== "") : [];
    if (rules.length === 0) {
        return lead;
    }
    const names = joinedList(rules);
    const one = rules.length === 1;
    const rule = `${one ? "Rule" : "Rules"} ${names}`;
    return added
        ? `${lead} ${rule} ${one ? "adds" : "add"} it to titles ${one ? "it matches" : "they match"}.`
        : `${lead} ${rule} ${one ? "removes" : "remove"} it from titles ${one ? "it does" : "they do"} not match.`;
}

/**
 * The page-level wiring of the dialog, which is delegated handlers alone, so it keeps working
 * across every swap of the mount.
 *
 * @param {{refreshDetail?: () => void}} [options] `refreshDetail` reloads the detail panel
 *     after a Save the app accepted, because the panel's media manager chip reads the row a
 *     Save updates and no event reaches it
 */
export function initTitleEditModal(options = {}) {
    refreshDetail = options.refreshDetail || (() => {});

    document.body.addEventListener("htmx:afterSwap", (event) => {
        const target = event.target;
        const backdrop = target instanceof Element ? target.querySelector("[data-title-edit-dialog]") : null;
        if (!(backdrop instanceof HTMLElement) || target !== dom.titleTagDialogMount()) {
            return;
        }
        // Escape closes the dialog and nothing else, and focus goes back to the menu that
        // opened it. A choice's open list is a layer of its own above the dialog, and closes first.
        escapeLayer?.release();
        escapeLayer = pushLayer({element: backdrop, dismiss: closeTitleEditDialog, returnFocus: opener});
        initComboboxAuto();
        const field = Array.from(backdrop.querySelectorAll("[data-title-edit-field]")).find((node) => node instanceof HTMLElement && !isLocked(node));
        const first = (field instanceof HTMLInputElement ? field : field?.querySelector(".combobox-input"))
            || backdrop.querySelector("[data-title-edit-dialog-close]");
        if (first instanceof HTMLElement) {
            first.focus();
        }
    });

    const onEdit = (/** @type {Event} */ event) => {
        const target = event.target instanceof Element ? event.target : null;
        const dialog = target?.closest("[data-title-edit-dialog]");
        if (dialog && target?.matches("[data-title-edit-field]")) {
            writeChanges(dialog);
        }
    };
    document.body.addEventListener("change", onEdit);
    document.body.addEventListener("input", onEdit);

    document.body.addEventListener("mousedown", (event) => {
        pressOnBackdrop = event.target instanceof Element && event.target.matches("[data-title-edit-dialog]");
    });
    document.body.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const dialog = target?.closest("[data-title-edit-dialog]");
        if (!target || !dialog) {
            return;
        }
        // A press inside the dialog that ends on the backdrop, such as a text selection, keeps it open.
        if (target === dialog) {
            if (pressOnBackdrop) {
                closeTitleEditDialog();
            }
            return;
        }
        if (target.closest("[data-title-edit-dialog-close]")) {
            closeTitleEditDialog();
            return;
        }
        for (const [selector, action] of HAND_OFFS) {
            const button = target.closest(selector);
            if (button instanceof HTMLButtonElement && !button.disabled) {
                const next = handOff;
                closeTitleEditDialog();
                next(action);
                return;
            }
        }
    });

    document.body.addEventListener("htmx:beforeRequest", (event) => {
        const form = saveForm(event);
        if (!form) {
            return;
        }
        clearMessages(form);
        const submit = form.querySelector("button[type='submit']");
        if (submit instanceof HTMLButtonElement) {
            endSaveBusy?.();
            endSaveBusy = beginDelayedButtonBusy(submit);
        }
    });

    document.body.addEventListener("htmx:afterRequest", (event) => {
        const form = saveForm(event);
        if (!form) {
            return;
        }
        endSaveBusy?.();
        endSaveBusy = null;
        const xhr = /** @type {CustomEvent} */ (event).detail?.xhr;
        const status = xhr ? Number(xhr.status) : 0;
        const dialog = form.closest("[data-title-edit-dialog]");
        if (!(dialog instanceof HTMLElement)) {
            return;
        }
        if (!dialog.isConnected) {
            // The dialog closed while the app answered, and a dialog opened since is another Save's.
            if (status >= 200 && status < 300 && savedResult(xhr)?.accepted) {
                refreshDetail();
            }
            return;
        }
        if (status < 200 || status >= 300) {
            setInlineStatus(dialog.querySelector("[data-title-edit-status]"), responseText(xhr) || "Could not save the title.", {tone: "error"});
        } else {
            const result = savedResult(xhr);
            if (result) {
                applySaveResult(dialog, result);
            }
        }
        const content = dialog.querySelector(".modal-content");
        if (content instanceof HTMLElement) {
            refreshCommit(content);
        }
    });
}

/** Removes the dialog from the mount and gives focus back to the control that opened it. */
export function closeTitleEditDialog() {
    endSaveBusy?.();
    endSaveBusy = null;
    escapeLayer?.release();
    escapeLayer = null;
    const mount = dom.titleTagDialogMount();
    if (mount?.querySelector("[data-title-edit-dialog]")) {
        mount.replaceChildren();
    }
    if (opener?.isConnected) {
        opener.focus();
    }
    opener = null;
}

/**
 * Writes the changed fields into the form's `changes` input, blank when nothing differs, so
 * the commit gate holds Save.
 *
 * @param {Element} dialog
 */
function writeChanges(dialog) {
    const input = dialog.querySelector("input[data-title-edit-changes]");
    if (!(input instanceof HTMLInputElement)) {
        return;
    }
    const changes = changedFields(dialog);
    input.value = Object.keys(changes).length === 0 ? "" : JSON.stringify(changes);
}

/**
 * Shows what a Save did. A Save the app stored in full closes the dialog. One the app stored
 * with a field it did not keep or a tag its rules changed stays open on the saved state, with
 * the result lines above the rows. One the app refused keeps the person's values and shows its
 * field errors.
 *
 * @param {HTMLElement} dialog
 * @param {TitleEditSaveResult} result
 */
function applySaveResult(dialog, result) {
    if (!result.accepted) {
        showFieldErrors(dialog, result);
        return;
    }
    refreshDetail();
    const lines = resultLines(result);
    if (lines.length === 0) {
        closeTitleEditDialog();
        return;
    }
    settleControls(dialog, result);
    settleTags(dialog, result);
    const host = dialog.querySelector("[data-title-edit-results]");
    if (host instanceof HTMLElement) {
        host.innerHTML = lines.map((line) => inlineStatusHtml(line.message, {
            tone: line.tone,
            icon: line.tone === "" ? "status-info" : "",
            small: true,
        })).join("");
        host.scrollIntoView?.({block: "nearest"});
    }
    dialog.querySelectorAll("[data-title-edit-dialog-close]:not(.modal-close)").forEach((button) => {
        button.textContent = "Close";
    });
}

/**
 * Makes the saved values the dialog's baseline. Each control shows the value the app holds,
 * which covers a refused field and a field changed in the app while the dialog was open.
 *
 * @param {HTMLElement} dialog
 * @param {TitleEditSaveResult} result
 */
function settleControls(dialog, result) {
    /** @type {Map<string, string>} */
    const held = new Map((result.refused || []).map((refusal) => [refusal.key, String(refusal.value)]));
    const values = result.values && !Array.isArray(result.values) ? result.values : {};
    Object.entries(values).forEach(([key, value]) => held.set(key, String(value)));
    dialog.querySelectorAll("[data-title-edit-field]").forEach((node) => {
        const control = /** @type {HTMLElement} */ (node);
        const key = String(control.dataset.titleEditField || "");
        const toggle = control.dataset.titleEditKind === "toggle" && control instanceof HTMLInputElement;
        const combo = toggle ? null : getComboboxFromElement(control);
        const value = held.get(key);
        if (value !== undefined) {
            if (control instanceof HTMLInputElement && toggle) {
                control.checked = value === "true";
            } else if (combo?.getOptions().some((option) => option.value === value)) {
                combo.setValue(value, true);
            }
        }
        control.dataset.initial = control instanceof HTMLInputElement && toggle ? (control.checked ? "1" : "0") : choiceOf(control);
    });
    writeChanges(dialog);
}

/**
 * Adds the tags the app's rules added to the Tags row and takes away the ones they removed.
 *
 * @param {HTMLElement} dialog
 * @param {TitleEditSaveResult} result
 */
function settleTags(dialog, result) {
    const list = dialog.querySelector("[data-title-edit-tags-list]");
    if (!(list instanceof HTMLElement)) {
        return;
    }
    (result.tag_changes || []).forEach((change) => {
        const id = String(change.id);
        const existing = Array.from(list.querySelectorAll("[data-title-edit-tag]"))
            .find((tag) => tag instanceof HTMLElement && tag.dataset.titleEditTag === id);
        if (change.change === "added" && !existing) {
            list.querySelector("[data-title-edit-no-tags]")?.remove();
            list.insertAdjacentHTML("beforeend", badgeHtml(String(change.label), {small: true, attributes: {"data-title-edit-tag": id}}));
        } else if (change.change === "removed") {
            existing?.remove();
        }
    });
    if (!list.querySelector("[data-title-edit-tag], [data-title-edit-no-tags]")) {
        list.insertAdjacentHTML("beforeend", '<span class="field-help" data-title-edit-no-tags>No tags</span>');
    }
}

/**
 * Puts each field error under its row, and an error for the whole form, or for a field the
 * dialog has no row for, in the footer.
 *
 * @param {HTMLElement} dialog
 * @param {TitleEditSaveResult} result
 */
function showFieldErrors(dialog, result) {
    const errors = result.field_errors && !Array.isArray(result.field_errors) ? result.field_errors : {};
    /** @type {string[]} */
    const footer = [];
    Object.entries(errors).forEach(([key, messages]) => {
        const text = (Array.isArray(messages) ? messages : []).join(" ");
        const line = key === "" ? null : Array.from(dialog.querySelectorAll("[data-title-edit-error]"))
            .find((host) => host instanceof HTMLElement && host.dataset.titleEditError === key);
        if (line) {
            setInlineStatus(line, text, {tone: "error"});
        } else if (text !== "") {
            footer.push(text);
        }
    });
    const app = String(result.connection_name || "The media manager");
    setInlineStatus(
        dialog.querySelector("[data-title-edit-status]"),
        footer.length > 0 ? footer.join(" ") : `${app} did not save the changes.`,
        {tone: "error"},
    );
}

/** @param {HTMLElement} form */
function clearMessages(form) {
    const dialog = form.closest("[data-title-edit-dialog]") || form;
    dialog.querySelectorAll("[data-title-edit-error], [data-title-edit-status]").forEach((line) => setInlineStatus(line, ""));
    const results = dialog.querySelector("[data-title-edit-results]");
    if (results) {
        results.innerHTML = "";
    }
}

/**
 * The `titleEditSaved` payload of a Save's `HX-Trigger` header, or null.
 * @param {XMLHttpRequest|undefined} xhr
 * @returns {TitleEditSaveResult|null}
 */
function savedResult(xhr) {
    const trigger = parsePayload(xhr?.getResponseHeader?.("HX-Trigger") || "", {objectOnly: true});
    return trigger && trigger.titleEditSaved && typeof trigger.titleEditSaved === "object" ? trigger.titleEditSaved : null;
}

/**
 * The Edit Title form an htmx request event belongs to, or null.
 * @param {Event} event
 * @returns {HTMLFormElement|null}
 */
function saveForm(event) {
    const elt = /** @type {CustomEvent} */ (event).detail?.elt;
    return elt instanceof HTMLFormElement && elt.matches("[data-title-edit-form]") ? elt : null;
}

/**
 * The text of a refused Save, which the endpoint renders as an empty-state line.
 * @param {XMLHttpRequest|undefined} xhr
 * @returns {string}
 */
function responseText(xhr) {
    const body = xhr && typeof xhr.responseText === "string" ? xhr.responseText : "";
    if (body === "") {
        return "";
    }
    return (new DOMParser().parseFromString(body, "text/html").body.textContent || "").trim();
}
