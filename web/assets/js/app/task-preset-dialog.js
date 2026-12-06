import {requestJson} from "app/json-request";
import {copyText} from "app/clipboard";
import {taskKey as roleKey} from "app/dom";
import {csrfToken} from "app/csrf";
import {registerActions} from "app/actions";
import {calloutHtml} from "app/callout";
import {escapeHtml, partsHtml} from "app/core";
import {iconClasses, iconHtml} from "app/icons";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {confirmDialog} from "app/confirm";
import {modalCloseHtml, modalHelpHtml, modalTitleHtml} from "app/modal-chrome";
import {setInlineStatus} from "app/inline-status";
import {createTaskOptionsEditor} from "app/task-options-editor";
import {taskNoticesHtml} from "app/task-picker-fields";
import {openTrackPresetDialog} from "app/track-preset-builder";
import {toast} from "app/toast";

let dialogSequence = 0;
const dialogs = new WeakMap();

/** Finds a preset dialog's registered lifecycle action. */
function dialogFor(element) {
    return dialogs.get(element.closest("[data-task-preset-dialog]"));
}

registerActions({
    "task-preset.close": (el) => void dialogFor(el)?.dismiss(),
    "task-preset.save": (el) => void dialogFor(el)?.commit(),
    "task-preset.back": (el) => void dialogFor(el)?.back(),
    "task-preset.copy-json": (el) => void dialogFor(el)?.copyJson(),
});

/**
 * Copies the saved preset as the JSON string Import Preset reads, and says so in a toast.
 * @param {number} presetId
 * @returns {Promise<boolean>} whether the JSON reached the clipboard
 */
export async function copyTaskPresetJson(presetId) {
    const response = await requestJson("/ui/tasks/presets/export?preset_id=" + encodeURIComponent(String(presetId)));
    const json = String(response.data?.data?.json || "");
    if (!response.ok || json === "") {
        toast.error(response.message || "Could not export the preset.");
        return false;
    }
    if (!await copyText(json)) {
        toast.error("Could not copy the preset JSON to the clipboard.");
        return false;
    }
    toast.success("Preset JSON copied to the clipboard.");
    return true;
}

/**
 * Opens a task preset and returns its saved id, or nothing when dismissed. With `onBack` the
 * footer carries Back, which closes the editor as Cancel does and then calls it. A built-in
 * preset opens read-only with Duplicate, which makes a copy and opens it for editing, and
 * then the copy's id is returned. A saved preset's footer carries Copy JSON.
 * @param {string} taskKey @param {number|string|null} [presetId]
 * @param {{onBack?: () => void}} [options]
 * @returns {Promise<number|undefined>}
 */
export async function openTaskPresetDialog(taskKey, presetId = null, options = {}) {
    // A caller may pass the id read from a data attribute.
    presetId = presetId === null || presetId === "" ? null : Number(presetId);
    if (taskKey !== "" && taskKey === roleKey("editTracks")) {
        return openTrackPresetDialog(presetId ?? 0, options);
    }
    const catalog = await requestJson("/ui/media/task-definitions");
    if (!catalog.ok || !Array.isArray(catalog.data?.data)) {
        toast.error(catalog.message || "Could not load task options.");
        return;
    }
    const def = catalog.data.data.find((item) => item.key === taskKey);
    if (!def) {
        toast.error("This task is unavailable.");
        return;
    }
    let preset = null;
    if (presetId !== null) {
        const response = await requestJson("/ui/tasks/presets?task_key=" + encodeURIComponent(taskKey));
        if (!response.ok || !Array.isArray(response.data?.data?.presets)) {
            toast.error(response.message || "Could not load the preset.");
            return;
        }
        preset = response.data.data.presets.find((item) => Number(item.id) === presetId && item.task_key === taskKey);
        if (!preset) {
            toast.error("This preset is unavailable for the task.");
            return;
        }
    }
    const saved = await mountPresetDialog(def, preset, options.onBack ?? null);
    if (preset?.is_built_in && saved !== undefined) {
        return (await openTaskPresetDialog(taskKey, saved)) ?? saved;
    }
    return saved;
}

/**
 * The editor's header: the task's icon, the dialog's title and the task with its type under it.
 * @param {Record<string, unknown>} def @param {string} title @param {string} id
 */
function presetHeaderHtml(def, title, id) {
    const icon = String(def.icon || "") === "" ? iconClasses("task-fallback") : "fa-solid " + String(def.icon);
    const category = String(def.category || "");
    const type = category === "" ? "" : category.charAt(0).toUpperCase() + category.slice(1);
    return `<div class="modal-header__main modal-header__main--icon">
            <span class="kind-picker-logo kind-picker-logo--head kind-picker-logo--icon" aria-hidden="true"><i class="${escapeHtml(icon)}"></i></span>
            ${modalTitleHtml(title, {id})}
            <p class="modal-header__subtitle parts">${partsHtml([String(def.label || def.key || ""), type])}</p>
        </div>`;
}

/** Mounts the preset name and shared options editor for one dialog lifetime. */
function mountPresetDialog(def, preset, onBack) {
    return new Promise((resolve) => {
        const prefix = `task-preset-dialog-${++dialogSequence}`;
        const builtIn = Boolean(preset?.is_built_in);
        const title = builtIn ? "Built-in Preset" : (preset ? "Edit Preset" : "New Preset");
        const opener = focusedOpener();
        const backdrop = document.createElement("div");
        backdrop.dataset.taskPresetDialog = "";
        backdrop.className = "modal-backdrop";
        backdrop.innerHTML = `<div class="modal-content modal-size--lg modal-size--tall task-picker-dialog" role="dialog" aria-modal="true" aria-labelledby="${escapeHtml(prefix)}-title">
            <div class="modal-header">${presetHeaderHtml(def, title, prefix + "-title")}${modalHelpHtml("task-preset")}${modalCloseHtml()}</div>
            <div class="modal-body task-picker-preset-body">
                ${builtIn ? calloutHtml("A built-in preset is read-only. Duplicate makes a copy to change.", {icon: "locked", small: true}) : ""}
                <div class="field"><label for="${escapeHtml(prefix)}-name">Preset Name</label>
                    <input id="${escapeHtml(prefix)}-name" class="control" type="text" data-preset-name autocomplete="off" required${builtIn ? " readonly" : ""}></div>
                <div class="field"><label for="${escapeHtml(prefix)}-description">Description</label>
                    <input id="${escapeHtml(prefix)}-description" class="control" type="text" data-preset-description autocomplete="off" maxlength="300"${builtIn ? " readonly" : ""}>
                    <small class="field-help">Every preset menu shows this description under the preset's name.</small></div>
                ${taskNoticesHtml(def)}
                <p class="field-help">Files are chosen when the task runs.</p>
                <div class="task-picker-frame"><div class="task-picker-option-fields" data-preset-options></div></div>
            </div>
            <div class="modal-footer${onBack ? " modal-footer--split" : ""}">
                ${onBack ? `<button type="button" class="btn btn--ghost" data-preset-back data-action="task-preset.back">${iconHtml("back")} Back</button><div class="modal-footer__actions">` : ""}
                <span data-preset-status role="status"></span>
                ${preset ? `<button type="button" class="btn btn--ghost" data-action="task-preset.copy-json" data-tooltip="Copies the saved preset as JSON">${iconHtml("export")} Copy JSON</button>` : ""}
                <button type="button" class="btn btn--ghost" data-preset-cancel data-action="task-preset.close">${builtIn ? "Close" : "Cancel"}</button>
                <button type="button" class="btn btn--primary" data-preset-save data-action="task-preset.save">${builtIn ? "Duplicate" : "Save"}</button>
                ${onBack ? "</div>" : ""}
            </div>
        </div>`;
        document.body.appendChild(backdrop);
        backdrop.querySelector(".modal-close")?.setAttribute("data-action", "task-preset.close");
        const name = /** @type {HTMLInputElement} */ (backdrop.querySelector("[data-preset-name]"));
        name.value = String(preset?.preset_name || "");
        const description = /** @type {HTMLInputElement} */ (backdrop.querySelector("[data-preset-description]"));
        description.value = String(preset?.description || "");
        const fields = /** @type {HTMLElement} */ (backdrop.querySelector("[data-preset-options]"));
        const save = /** @type {HTMLButtonElement} */ (backdrop.querySelector("[data-preset-save]"));
        const status = backdrop.querySelector("[data-preset-status]");
        let saving = false;
        let closed = false;
        const refresh = () => {
            save.disabled = saving || (!builtIn && name.value.trim() === "");
            save.setAttribute("aria-busy", String(saving));
            const body = /** @type {HTMLElement} */ (backdrop.querySelector(".modal-body"));
            body.inert = saving;
        };
        const editor = createTaskOptionsEditor(fields, def, {
            readOnly: builtIn,
            onChange: () => {
                setInlineStatus(status, "");
                refresh();
            },
        });
        editor.render(preset?.options ?? {});
        refresh();
        const snapshot = () => JSON.stringify([name.value.trim(), description.value.trim(), editor.collect()]);
        const original = snapshot();
        const close = (id = undefined) => {
            if (closed) {
                return;
            }
            closed = true;
            editor.destroy();
            dialogs.delete(backdrop);
            backdrop.remove();
            layer.release();
            opener?.focus();
            resolve(id);
        };
        /** @param {string} [leaving] how the confirmation names the way out, "Closing" or "Going back" */
        const dismiss = async (leaving = "Closing") => {
            if (saving || (snapshot() !== original && !await confirmDialog({
                title: "Discard Changes", message: `${leaving} discards your unsaved preset changes.`,
                variant: "warning", okLabel: "Discard",
            }))) {
                return false;
            }
            close();
            return true;
        };
        /** Closes as Cancel does, then hands back to the dialog that opened the editor. */
        const back = async () => {
            if (await dismiss("Going back")) {
                onBack?.();
            }
        };
        const layer = pushLayer({element: backdrop, dismiss: () => { void dismiss(); }, returnFocus: opener});
        name.addEventListener("input", refresh);
        description.addEventListener("input", refresh);
        let backdropPress = false;
        backdrop.addEventListener("pointerdown", (event) => { backdropPress = event.target === backdrop; });
        backdrop.addEventListener("click", (event) => {
            if (event.target === backdrop && backdropPress) {
                void dismiss();
            }
        });
        /**
         * Saves the name, the description and the collected options together through the
         * preset endpoint. A built-in is copied instead.
         */
        async function commit() {
            if (save.disabled || closed) {
                return;
            }
            const missing = builtIn ? null : editor.missing();
            if (missing !== null) {
                editor.reveal(missing.keys[0] ?? "");
                setInlineStatus(status, missing.message, {tone: "error"});
                return;
            }
            saving = true;
            refresh();
            setInlineStatus(status, builtIn ? "Duplicating…" : "Saving…");
            const response = builtIn
                ? await requestJson("/ui/tasks/presets/duplicate", {json: {preset_id: Number(preset.id), _csrf: csrfToken()}})
                : await requestJson(preset ? "/ui/tasks/presets/save" : "/ui/tasks/presets/create", {json: {
                    task_key: String(def.key), preset_name: name.value.trim(), description: description.value.trim(),
                    options: editor.collect(), ...(preset ? {preset_id: Number(preset.id)} : {}), _csrf: csrfToken(),
                }});
            if (!response.ok || !response.data?.ok) {
                saving = false;
                setInlineStatus(status, response.message || (builtIn ? "The preset could not be duplicated." : "Could not save the preset."), {tone: "error"});
                refresh();
                return;
            }
            close(Number(response.data.data?.preset_id || preset?.id));
        }
        const copyJson = () => (preset ? copyTaskPresetJson(Number(preset.id)) : Promise.resolve(false));
        dialogs.set(backdrop, {dismiss, back, commit, copyJson});
        (builtIn ? save : name).focus();
    });
}
