/**
 * The Delete dialog's own behavior: the Files, Folders and Titles switch, the removal
 * from Sonarr, Radarr or Lidarr held behind Confirm Removal, and Dry Run, which turns every
 * button into one that starts a dry run.
 *
 * The server renders every mode, each in a fieldset, and this shows one and disables the
 * others, so a post carries the active mode's options alone. partials/ctx-dialog-trash.php
 * renders the markup, and app/context-menus opens it.
 */

import {registerActions} from "app/actions";
import {postJson} from "app/csrf";
import {formFieldsAsJson} from "app/htmx-json-body";
import {setOptionOff} from "app/option-reason";

/** How long the open dialog waits after the last live row change before it reads its selection again. */
export const TRASH_REREAD_DELAY_MS = 1000;

/** The event app/row-mutation sends on document.body when a live update adds, replaces or removes rows. */
export const ROWS_CHANGED_EVENT = "media-rows-changed";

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
    submit.textContent = dryRunOn(form) ? DRY_RUN_LABEL : String(removing ? submit.dataset.labelRemoval : submit.dataset.labelPlain);
    submit.disabled = removing && !confirmed;
}

/** What every button of the dialog says while Dry Run is on. */
const DRY_RUN_LABEL = "Dry Run";

/** @param {Element} form @returns {boolean} whether Dry Run is checked */
function dryRunOn(form) {
    const box = form.querySelector("input[data-trash-dry-run]");
    return box instanceof HTMLInputElement && box.checked;
}

/**
 * Sets every button from Dry Run: while it is on, each says Dry Run in the primary style, because
 * it moves nothing, and otherwise each names what it trashes or deletes in the danger style.
 *
 * @param {Element} form
 */
export function syncTrashDryRun(form) {
    const dry = dryRunOn(form);
    form.querySelectorAll("button[type=\"submit\"][data-trash-mode-for]").forEach((button) => {
        button.classList.toggle("btn--primary", dry);
        button.classList.toggle("btn--danger", !dry);
        const own = /** @type {HTMLElement} */ (button);
        if (own.matches("[data-trash-titles-submit]")) {
            return;
        }
        // A button drawn without its own label keeps the one it was drawn with.
        own.dataset.labelPlain ??= String(own.textContent);
        own.textContent = dry ? DRY_RUN_LABEL : own.dataset.labelPlain;
    });
    syncTitlesSubmit(form);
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

/** @type {ReturnType<typeof setTimeout>|undefined} */
let rereadTimer;
let rereadRound = 0;

/**
 * Reads the open Delete dialog again once live row changes have stopped for
 * {@link TRASH_REREAD_DELAY_MS}, so its counts, folder coverage and file lists say what is true
 * now rather than what was true when it opened.
 */
export function scheduleTrashDialogReread() {
    if (!document.querySelector("#ctx-dialog-anchor form[data-trash-dialog]")) {
        return;
    }
    clearTimeout(rereadTimer);
    rereadTimer = setTimeout(() => void rereadTrashDialog(), TRASH_REREAD_DELAY_MS);
}

/**
 * Asks the server for the dialog of the same selection, filters and mode, and puts its content
 * in place of the open one's, keeping the mode, the checks, the open lists, the scroll and the
 * focus. A dialog that is posting, has closed, or reads the same is left alone, and so is one
 * whose read fails, which keeps what it showed.
 *
 * @returns {Promise<void>}
 */
export async function rereadTrashDialog() {
    const form = document.querySelector("#ctx-dialog-anchor form[data-trash-dialog]");
    const dialog = form?.closest(".modal-content");
    if (!(form instanceof HTMLFormElement) || !(dialog instanceof HTMLElement) || form.classList.contains("htmx-request")) {
        return;
    }
    const round = ++rereadRound;
    const url = new URL(form.getAttribute("hx-post") || "/partials/ctx-dialog/trash", window.location.origin);
    const params = new URLSearchParams(url.search);
    form.querySelectorAll('input[type="hidden"]').forEach((input) => {
        const name = /** @type {HTMLInputElement} */ (input).name;
        if (["files[]", "folders[]", "titles[]", "title_locked", "files_locked"].includes(name)) {
            params.append(name, /** @type {HTMLInputElement} */ (input).value);
        }
    });
    const modeInput = form.querySelector('input[name="operation_mode"]');
    if (modeInput instanceof HTMLInputElement && modeInput.value !== "") {
        params.set("mode", modeInput.value);
    }
    let html;
    try {
        const response = await postJson(url.pathname + "/open", formFieldsAsJson(params.entries()));
        if (!response.ok) {
            return;
        }
        html = await response.text();
    } catch {
        return;
    }
    if (round !== rereadRound || !form.isConnected || form.classList.contains("htmx-request")) {
        return;
    }
    const fresh = new DOMParser().parseFromString(html, "text/html").querySelector(".modal-content");
    const freshForm = fresh?.querySelector("form[data-trash-dialog]");
    if (!fresh || !freshForm || readsTheSame(form, freshForm)) {
        return;
    }
    const kept = keptState(form, dialog);
    dialog.replaceChildren(...Array.from(fresh.childNodes, (node) => document.importNode(node, true)));
    const swapped = dialog.querySelector("form[data-trash-dialog]");
    if (swapped instanceof HTMLFormElement) {
        restoreState(swapped, dialog, kept);
    }
    window.htmx?.process(dialog);
}

/**
 * Whether two renders of the dialog say the same: the same text and the same selection hashes.
 *
 * @param {Element} open @param {Element} fresh
 */
function readsTheSame(open, fresh) {
    const hashes = (/** @type {Element} */ form) => Array.from(form.querySelectorAll('input[name$="_hash"]'), (input) => /** @type {HTMLInputElement} */ (input).value).join("|");
    const text = (/** @type {Element|null} */ element) => (element?.textContent || "").replace(/\s+/g, " ").trim();
    return hashes(open) === hashes(fresh) && text(open.closest(".modal-content")) === text(fresh.closest(".modal-content"));
}

/**
 * @typedef {{mode: string, checked: Map<string, boolean>, open: boolean[], scroll: number,
 *     focus: string, titlesHash: string}} KeptState
 */

/**
 * What the person set in the open dialog.
 *
 * @param {HTMLFormElement} form @param {HTMLElement} dialog
 * @returns {KeptState}
 */
function keptState(form, dialog) {
    /** @type {Map<string, boolean>} */
    const checked = new Map();
    form.querySelectorAll('input[type="checkbox"][name]').forEach((input) => {
        const box = /** @type {HTMLInputElement} */ (input);
        checked.set(boxKey(box), box.checked);
    });
    const active = document.activeElement;
    return {
        mode: String(/** @type {HTMLInputElement|null} */ (form.querySelector('input[name="operation_mode"]'))?.value || ""),
        checked,
        open: Array.from(form.querySelectorAll("details"), (details) => /** @type {HTMLDetailsElement} */ (details).open),
        scroll: form.querySelector(".modal-body")?.scrollTop ?? 0,
        focus: active instanceof HTMLElement && dialog.contains(active) ? focusKey(active) : "",
        titlesHash: String(/** @type {HTMLInputElement|null} */ (form.querySelector('input[name="titles_hash"]'))?.value || ""),
    };
}

/**
 * Puts what the person set back on the fresh dialog. Confirm Removal is kept only while the
 * titles are the ones it was given to, as a refused post's re-render does.
 *
 * @param {HTMLFormElement} form @param {HTMLElement} dialog @param {KeptState} kept
 */
function restoreState(form, dialog, kept) {
    if (kept.mode !== "") {
        applyTrashMode(form, kept.mode);
    }
    const titlesHash = String(/** @type {HTMLInputElement|null} */ (form.querySelector('input[name="titles_hash"]'))?.value || "");
    /** @param {HTMLInputElement} box */
    const restore = (box) => {
        const was = kept.checked.get(boxKey(box));
        if (was !== undefined && !box.disabled) {
            box.checked = was;
        }
    };
    const boxes = Array.from(form.querySelectorAll('input[type="checkbox"][name]'), (input) => /** @type {HTMLInputElement} */ (input));
    boxes.filter((box) => !box.matches("[data-trash-exclusion], [data-trash-confirm]")).forEach(restore);
    const removal = form.querySelector("input[data-trash-removal]");
    if (removal instanceof HTMLInputElement) {
        onRemovalChange(removal);
    }
    boxes.filter((box) => box.matches("[data-trash-exclusion]")).forEach(restore);
    if (titlesHash === kept.titlesHash) {
        boxes.filter((box) => box.matches("[data-trash-confirm]")).forEach(restore);
    }
    syncTrashDryRun(form);
    form.querySelectorAll("details").forEach((details, index) => {
        if (index < kept.open.length) {
            /** @type {HTMLDetailsElement} */ (details).open = kept.open[index];
        }
    });
    const body = form.querySelector(".modal-body");
    if (body) {
        body.scrollTop = kept.scroll;
    }
    if (kept.focus !== "") {
        const target = Array.from(dialog.querySelectorAll("input, button, select, textarea, summary, [tabindex]"))
            .find((element) => element instanceof HTMLElement && focusKey(element) === kept.focus);
        (target instanceof HTMLElement ? target : dialog).focus({preventScroll: true});
    }
}

/** A checkbox's place: its mode's fieldset, its name and its value. @param {HTMLInputElement} box */
function boxKey(box) {
    return (box.closest("fieldset[data-trash-mode]")?.getAttribute("data-trash-mode") || "") + "|" + box.name + "|" + box.value;
}

/** What tells a focused control from the others when the dialog is drawn again. @param {HTMLElement} element */
function focusKey(element) {
    const fieldset = element.closest("fieldset[data-trash-mode]")?.getAttribute("data-trash-mode") || "";
    const name = element.getAttribute("name") || element.getAttribute("data-operation-mode")
        || element.getAttribute("data-trash-mode-for") || element.getAttribute("data-action") || "";
    return element.tagName + "|" + fieldset + "|" + name + "|" + (element.getAttribute("value") || "");
}

if (typeof document !== "undefined") {
    document.addEventListener(ROWS_CHANGED_EVENT, scheduleTrashDialogReread);
}

registerActions({
    "trash.removal": (element) => {
        if (element instanceof HTMLInputElement) {
            onRemovalChange(element);
        }
    },
    "trash.dry-run": (element) => {
        const form = element.closest("[data-trash-dialog]");
        if (form) {
            syncTrashDryRun(form);
        }
    },
    "trash.confirm-removal": (element) => {
        const form = element.closest("[data-trash-dialog]");
        if (form) {
            syncTitlesSubmit(form);
        }
    },
});
