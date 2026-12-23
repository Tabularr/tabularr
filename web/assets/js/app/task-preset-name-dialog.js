/**
 * The Save as Preset dialog of Run Task: the preset's name and description, over the list of what
 * the preset will keep.
 */
import {registerActions} from "app/actions";
import {escapeHtml} from "app/core";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {setInlineStatus} from "app/inline-status";
import {modalCloseHtml, modalHelpHtml, modalTitleHtml} from "app/modal-chrome";

/**
 * @typedef {{name: string, value: string}} KeptItem
 * @typedef {{taskLabel: string, kept: KeptItem[],
 *   create: (name: string, description: string) => Promise<string>}} NewPresetOptions
 */

let sequence = 0;

/** @type {WeakMap<Element, {commit: () => Promise<void>, close: () => void}>} */
const dialogs = new WeakMap();

/** @param {Element} element */
function dialogFor(element) {
    const dialog = element.closest("[data-new-preset-dialog]");
    return dialog ? dialogs.get(dialog) : undefined;
}

registerActions({
    "new-preset.close": (el) => dialogFor(el)?.close(),
    "new-preset.save": (el) => void dialogFor(el)?.commit(),
});

/**
 * Opens the dialog. `create` saves the preset and answers the reason it could not, or "" once
 * it is saved, which closes the dialog.
 * @param {NewPresetOptions} options
 * @returns {Promise<boolean>} whether a preset was saved
 */
export function openNewPresetDialog({taskLabel, kept, create}) {
    return new Promise((resolve) => {
        const id = `new-preset-dialog-${++sequence}`;
        const opener = focusedOpener();
        const backdrop = document.createElement("div");
        backdrop.className = "modal-backdrop";
        backdrop.dataset.newPresetDialog = "";
        const rowsHtml = kept.map((item) => `<div><dt>${escapeHtml(item.name)}</dt><dd>${escapeHtml(item.value)}</dd></div>`).join("");
        backdrop.innerHTML = `<div class="modal-content modal-size--sm" role="dialog" aria-modal="true" aria-labelledby="${escapeHtml(id)}-title">
            <div class="modal-header"><div class="modal-header__main modal-header__main--wrap">${modalTitleHtml("Save as Preset", {id: id + "-title"})}
                <p class="modal-header__subtitle">${escapeHtml(taskLabel)}</p></div>
                <div class="modal-header__actions">${modalHelpHtml("task-preset-save")}${modalCloseHtml({action: "new-preset.close"})}</div></div>
            <div class="modal-body">
                <div class="field"><label for="${escapeHtml(id)}-name">Preset Name</label>
                    <input id="${escapeHtml(id)}-name" class="control" type="text" data-new-preset-name autocomplete="off" required></div>
                <div class="field"><label for="${escapeHtml(id)}-description">Description</label>
                    <input id="${escapeHtml(id)}-description" class="control" type="text" data-new-preset-description autocomplete="off" maxlength="300">
                    <small class="field-help">Every preset menu shows this description under the preset's name.</small></div>
                <p class="task-picker-kept-title">This preset keeps</p>
                <dl class="task-picker-kept">${rowsHtml}</dl>
                <p class="field-help">The files and folders are chosen for each run.</p>
            </div>
            <div class="modal-footer">
                <span data-new-preset-status role="status"></span>
                <button type="button" class="btn btn--ghost" data-action="new-preset.close">Cancel</button>
                <button type="button" class="btn btn--primary" data-new-preset-save data-action="new-preset.save">Save</button>
            </div>
        </div>`;
        document.body.appendChild(backdrop);
        const name = /** @type {HTMLInputElement} */ (backdrop.querySelector("[data-new-preset-name]"));
        const description = /** @type {HTMLInputElement} */ (backdrop.querySelector("[data-new-preset-description]"));
        const save = /** @type {HTMLButtonElement} */ (backdrop.querySelector("[data-new-preset-save]"));
        const status = backdrop.querySelector("[data-new-preset-status]");
        let saving = false;
        let closed = false;

        const close = (saved = false) => {
            if (closed || (saving && !saved)) {
                return;
            }
            closed = true;
            dialogs.delete(backdrop);
            layer.release();
            backdrop.remove();
            opener?.focus();
            resolve(saved);
        };
        const commit = async () => {
            if (saving || closed) {
                return;
            }
            if (name.value.trim() === "") {
                setInlineStatus(status, "Enter a preset name.", {tone: "error"});
                name.focus();
                return;
            }
            saving = true;
            save.disabled = true;
            save.setAttribute("aria-busy", "true");
            setInlineStatus(status, "Saving…");
            const refusal = await create(name.value.trim(), description.value.trim());
            saving = false;
            if (refusal === "") {
                close(true);
                return;
            }
            save.disabled = false;
            save.removeAttribute("aria-busy");
            setInlineStatus(status, refusal, {tone: "error"});
        };
        const layer = pushLayer({element: backdrop, dismiss: () => close(), returnFocus: opener});
        dialogs.set(backdrop, {commit, close: () => close()});
        backdrop.addEventListener("keydown", (event) => {
            if (event.key === "Enter" && !event.isComposing && event.target instanceof HTMLInputElement) {
                event.preventDefault();
                void commit();
            }
        });
        let pressed = false;
        backdrop.addEventListener("pointerdown", (event) => { pressed = event.target === backdrop; });
        backdrop.addEventListener("click", (event) => {
            if (event.target === backdrop && pressed) {
                close();
            }
        });
        name.focus();
    });
}
