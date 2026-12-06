/**
 * The Task Presets settings page: the row kebabs, the New Preset dialog and the refresh of
 * `#task-presets-list`. It exports `initTaskPresetsPage`, which the page-init registry calls
 * for the task-presets page.
 *
 * Each row carries a kebab, `.task-presets-actions-combo`, holding Edit, Rename, Duplicate
 * and Delete, or View and Duplicate for a built-in preset. Edit and View open the shared
 * preset editor of `app/task-preset-dialog`, which shows a built-in read-only. Rename,
 * Duplicate and Delete write through the `/ui/tasks/presets/*` endpoints, and an Edit Tracks
 * copy goes through its recipe builder's route, which gives the copy new rule ids. Every
 * change asks the server for the list again rather than patching rows.
 *
 * New Preset asks for the task on the kind picker of `app/kind-picker`, its type and then
 * the task. A task closes the dialog and opens the preset editor, whose Back reopens the
 * dialog on the page the task was chosen from.
 *
 * Copy JSON puts a preset on the clipboard as a JSON string, and Import Preset saves one.
 * The import dialog's preview is a server partial that htmx swaps in as the text changes,
 * and its `data-import-ready` decides whether Import may save.
 */

import {isolate, setParts} from "app/core";
import {registerActions} from "app/actions";
import {closeModal, openModal, setModalMessageEl, wireModalBackdropClose} from "app/settings-editor-core";
import {createComboBox, getCombobox} from "app/combobox";
import {confirmAsk} from "app/confirm";
import {countText} from "app/count-formatter";
import {createKindPicker} from "app/kind-picker";
import {requestJson} from "app/json-request";
import {taskKey as roleKey} from "app/dom";
import {copyTaskPresetJson, openTaskPresetDialog} from "app/task-preset-dialog";
import {toast} from "app/toast";

const LIST_ID = "task-presets-list";
const NEW_MODAL_ID = "task-preset-new-modal";
const IMPORT_MODAL_ID = "task-preset-import-modal";
const IMPORT_JSON_ID = "task-preset-import-json";
const IMPORT_PREVIEW_ID = "task-preset-import-preview";
const IMPORT_SAVE_ID = "task-preset-import-save";
const IMPORT_MESSAGE_ID = "task-preset-import-message";

registerActions({
    "task-presets.new": () => openNewPresetModal(),
    "task-presets.close-new": () => closeNewPresetModal(),
    "task-presets.back-new": () => newPresetPicker?.back(),
    "task-presets.import": () => openImportModal(),
    "task-presets.close-import": () => closeImportModal(),
    "task-presets.import-save": () => void importPreset(),
});

/** @type {import('app/kind-picker').KindPicker|null} */
let newPresetPicker = null;

/** The header's bookmark as the view renders it, put back on the task types. */
let newPresetMarkHtml = "";

/** Asks the server for the list again. */
export function refreshPresetList() {
    const list = document.getElementById(LIST_ID);
    if (list && window.htmx && typeof window.htmx.trigger === "function") {
        window.htmx.trigger(list, "task-presets-refresh");
    }
}

/**
 * Runs one kebab action for the preset a row names.
 * @param {HTMLElement} row the `.task-presets-row`
 * @param {string} action
 * @returns {Promise<void>}
 */
export async function handlePresetAction(row, action) {
    const id = Number(row.dataset.presetId || 0);
    const name = row.dataset.presetName || "";
    const taskKey = row.dataset.taskKey || "";
    if (id < 1) {
        return;
    }
    switch (action) {
        case "edit":
            if (await openTaskPresetDialog(taskKey, id) !== undefined) {
                if (row.dataset.builtIn !== "1") {
                    toast.success("Preset saved.");
                }
                refreshPresetList();
            }
            break;
        case "rename":
            if (await renamePreset(id, name)) {
                refreshPresetList();
            }
            break;
        case "duplicate":
            await duplicatePreset(id, taskKey);
            break;
        case "copy-json":
            await copyTaskPresetJson(id);
            break;
        case "delete":
            if (await deletePreset(id, name)) {
                refreshPresetList();
            }
            break;
        default:
            break;
    }
}

/**
 * Asks for a new name and renames the preset, keeping the dialog open on a refusal.
 * @param {number} id @param {string} name
 * @returns {Promise<boolean>} whether the preset was renamed
 */
export async function renamePreset(id, name) {
    const result = await confirmAsk({
        title: "Rename Preset",
        message: "The preset keeps its options, and every schedule and trigger that uses it.",
        input: {label: "Preset Name", value: name},
        okLabel: "Rename",
        task: {
            submit: async (_requestId, state) => {
                const next = state.inputValue.trim();
                if (next === "") {
                    return {ok: false, error: "A preset needs a name."};
                }
                const response = await requestJson("/ui/tasks/presets/rename", {json: {preset_id: id, preset_name: next}});
                return response.ok ? {ok: true} : {ok: false, error: response.message || "Could not rename the preset."};
            },
        },
    });
    return result.confirmed;
}

/**
 * Copies the preset under a free name, then offers to rename the copy at once.
 * @param {number} id @param {string} taskKey
 * @returns {Promise<void>}
 */
export async function duplicatePreset(id, taskKey) {
    const response = taskKey !== "" && taskKey === roleKey("editTracks")
        ? await requestJson(`/partials/ctx-dialog/edit-tracks/presets/${encodeURIComponent(String(id))}/duplicate`, {json: {}})
        : await requestJson("/ui/tasks/presets/duplicate", {json: {preset_id: id}});
    if (!response.ok) {
        toast.error(response.message || "The preset could not be duplicated.");
        return;
    }
    refreshPresetList();
    const copyId = Number(response.data?.data?.preset_id || 0);
    if (copyId > 0 && await renamePreset(copyId, String(response.data?.data?.preset_name || ""))) {
        refreshPresetList();
    }
}

/**
 * Confirms and deletes the preset. A preset in use is refused, and the dialog names every
 * schedule and trigger that holds it.
 * @param {number} id @param {string} name
 * @returns {Promise<boolean>} whether the preset was deleted
 */
export async function deletePreset(id, name) {
    const result = await confirmAsk({
        title: "Delete Preset",
        message: `This deletes the preset “${isolate(name)}”. Tasks that already ran with it keep their results.`,
        variant: "danger",
        okLabel: "Delete",
        task: {
            submit: async () => {
                const response = await requestJson("/ui/tasks/presets/delete", {json: {preset_id: id}});
                return response.ok ? {ok: true} : {ok: false, error: response.message || "Could not delete the preset."};
            },
        },
    });
    return result.confirmed;
}

// The New Preset dialog.

/**
 * Follows the picker's pages: the bookmark on the task types, and on a type's tasks its icon,
 * its name and its count under the title, with Back.
 * @param {import('app/kind-picker').KindPickerPage} page
 */
function followNewPresetPage(page) {
    if (page.page === "done") {
        return;
    }
    const onType = page.page === "services";
    const mark = document.getElementById("task-preset-new-mark");
    const logo = onType ? document.querySelector(`#${NEW_MODAL_ID} .kind-card[data-kind="${CSS.escape(page.kind)}"] .kind-picker-logo`) : null;
    if (mark) {
        if (logo) {
            mark.replaceChildren(logo.cloneNode(true));
        } else {
            mark.innerHTML = newPresetMarkHtml;
        }
    }
    const line = document.getElementById("task-preset-new-subtitle");
    if (line) {
        setParts(line, onType ? [page.kindLabel, countText(page.count, "task", "tasks")] : []);
        line.hidden = !onType;
    }
    const back = document.getElementById("task-preset-new-back");
    if (back) {
        back.hidden = !onType;
    }
}

export function openNewPresetModal() {
    const modal = document.getElementById(NEW_MODAL_ID);
    if (!modal) {
        return;
    }
    openModal(modal);
    newPresetPicker?.open();
}

function closeNewPresetModal() {
    const modal = document.getElementById(NEW_MODAL_ID);
    if (modal) {
        closeModal(modal);
    }
}

/** Reopens the dialog on the page its last task was chosen from, with that task focused. */
function reopenNewPresetModal() {
    const modal = document.getElementById(NEW_MODAL_ID);
    if (!modal) {
        return;
    }
    openModal(modal);
    newPresetPicker?.back();
}

/**
 * Closes the task dialog and opens the preset editor for the chosen task.
 * @param {import('app/kind-picker').KindPickerChoice} choice
 */
export async function chooseNewPresetTask(choice) {
    closeNewPresetModal();
    if (await openTaskPresetDialog(choice.service, null, {onBack: reopenNewPresetModal}) !== undefined) {
        toast.success("Preset saved.");
        refreshPresetList();
    }
}

// The Import Preset dialog.

/** @param {string} id @returns {HTMLElement|null} */
function byId(id) {
    return document.getElementById(id);
}

/** Enables Import when the preview on screen is a preset the import can save. */
function syncImportReady() {
    const save = byId(IMPORT_SAVE_ID);
    if (save instanceof HTMLButtonElement) {
        save.disabled = byId(IMPORT_PREVIEW_ID)?.querySelector("[data-import-ready]")?.getAttribute("data-import-ready") !== "1";
    }
}

/** @param {string} text an error, or "" to clear the line */
function setImportMessage(text) {
    setModalMessageEl(byId(IMPORT_MESSAGE_ID), text, "error");
}

export function openImportModal() {
    const modal = byId(IMPORT_MODAL_ID);
    if (!modal) {
        return;
    }
    const json = byId(IMPORT_JSON_ID);
    if (json instanceof HTMLTextAreaElement) {
        json.value = "";
    }
    byId(IMPORT_PREVIEW_ID)?.replaceChildren();
    setImportMessage("");
    syncImportReady();
    openModal(modal);
    json?.focus();
}

function closeImportModal() {
    const modal = byId(IMPORT_MODAL_ID);
    if (modal) {
        closeModal(modal);
    }
}

/**
 * Saves the pasted JSON as a new preset. The server reads it again, so a preview that has
 * not caught up with the text cannot save something else.
 * @returns {Promise<void>}
 */
export async function importPreset() {
    const json = byId(IMPORT_JSON_ID);
    const save = byId(IMPORT_SAVE_ID);
    if (!(json instanceof HTMLTextAreaElement) || !(save instanceof HTMLButtonElement) || save.disabled) {
        return;
    }
    save.disabled = true;
    setImportMessage("");
    const response = await requestJson("/settings/task-presets/import", {json: {preset_json: json.value}});
    if (!response.ok) {
        setImportMessage(response.message || "Could not import the preset.");
        syncImportReady();
        return;
    }
    closeImportModal();
    toast.success(`Imported the preset as “${isolate(String(response.data?.data?.preset_name || ""))}”.`);
    refreshPresetList();
}

// The row kebabs.

/**
 * Builds the kebab of every row in `root` that has none yet.
 * @param {ParentNode} root
 */
function initRowMenus(root) {
    root.querySelectorAll(".task-presets-actions-combo:not(.combo-initialized)").forEach((element) => {
        const container = /** @type {HTMLElement} */ (element);
        container.classList.add("combo-initialized");
        const row = /** @type {HTMLElement|null} */ (container.closest(".task-presets-row"));
        let cfg;
        try {
            cfg = JSON.parse(container.getAttribute("data-preset-combo") || "{}");
        } catch {
            return;
        }
        if (!row || !Array.isArray(cfg.options)) {
            return;
        }
        const name = (row.dataset.presetName || "").trim();
        createComboBox({
            container,
            options: cfg.options,
            selectedValue: "",
            icon: cfg.icon || "",
            placeholder: "",
            ariaLabel: name === "" ? "Actions" : "Actions for " + name,
            closeOnSelect: true,
            checkmark: false,
            className: "combobox--icon-menu combobox--icon-menu-quiet combobox--sm",
            registryId: container.id || undefined,
            onChange: (value) => {
                getCombobox(container.id)?.setValue("", true);
                void handlePresetAction(row, String(value));
            },
        });
    });
}

export function initTaskPresetsPage() {
    const list = document.getElementById(LIST_ID);
    if (!list) {
        return;
    }
    initRowMenus(list);
    document.body.addEventListener("htmx:afterSettle", (event) => {
        const target = event.target;
        if (target === list || (target instanceof Element && list.contains(target))) {
            initRowMenus(list);
        }
        if (target instanceof Element && target.id === IMPORT_PREVIEW_ID) {
            syncImportReady();
        }
    });
    const modal = document.getElementById(NEW_MODAL_ID);
    if (modal) {
        wireModalBackdropClose(modal, closeNewPresetModal);
    }
    const importModal = byId(IMPORT_MODAL_ID);
    if (importModal) {
        wireModalBackdropClose(importModal, closeImportModal);
        // Import waits for the preview of the text on screen.
        byId(IMPORT_JSON_ID)?.addEventListener("input", () => {
            const save = byId(IMPORT_SAVE_ID);
            if (save instanceof HTMLButtonElement) {
                save.disabled = true;
            }
        });
    }
    newPresetMarkHtml = document.getElementById("task-preset-new-mark")?.innerHTML ?? "";
    const pickerRoot = document.getElementById("task-preset-new-picker");
    newPresetPicker = pickerRoot ? createKindPicker(pickerRoot, {onChoose: (choice) => void chooseNewPresetTask(choice), onPage: followNewPresetPage}) : null;
}
