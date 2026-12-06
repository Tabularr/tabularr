/**
 * The Path Translation rows on the Media Table settings page. It exports
 * `initPathTranslation`, which adds and removes a row and tracks the Save button's state.
 *
 * HTMX posts the values through `hx-include` on the Save button and the server validates
 * them. This module exists because a repeating list needs a row added and removed in the
 * browser, and it holds no fetch and no persistence.
 *
 * Save mirrors `#settings-save-btn` on the same page. It ships `disabled` in the markup and
 * is enabled only while the rows differ from what the server rendered, so the button states
 * that there is unsaved work.
 */

import {iconHtml} from "app/icons";
import {settingsSaveSucceeded, settleSettingsSaveState} from "app/settings-form";

const ROWS_ID = "path-translation-rows";
const BLOCK_ID = "path-translation-block";
const ADD_ID = "add-path-translation";
const SAVE_ID = "save-path-translation";

/** @returns {HTMLElement|null} */
function rowsContainer() {
    return document.getElementById(ROWS_ID);
}

/** Builds an empty mapping row with the same labels as the server-rendered rows. */
function buildRow() {
    const row = document.createElement("div");
    row.className = "path-mapping-row";
    row.innerHTML =
        '<input type="text" dir="auto" class="control" name="server_path[]" aria-label="Server path">'
        + `<span class="path-mapping-arrow" aria-hidden="true">${iconHtml("path-mapping")}</span>`
        + '<input type="text" dir="auto" class="control" name="client_prefix[]" aria-label="Client root">'
        + '<button type="button" class="btn btn--ghost path-mapping-remove" aria-label="Remove mapping">'
        + iconHtml("remove-item") + "</button>";
    return row;
}

/**
 * Serializes the rows into a comparable string.
 *
 * A row blank on both sides is skipped, because it contributes nothing to the saved map, so
 * adding an empty row, or clearing one out, is not a change. Values are trimmed for the
 * reason the server trims them.
 *
 * @param {HTMLElement} block
 * @returns {string}
 */
function serialize(block) {
    // Any control carrying the name, rather than a `<select>`, because the field is a
    // combobox and commits through a hidden `<input>`. A test for HTMLSelectElement falls
    // through to the "windows" literal, so changing the filesystem stops counting as a change
    // and leaves Save grayed out.
    const filesystem = block.querySelector('[name="client_filesystem"]');
    const out = [
        (filesystem instanceof HTMLSelectElement || filesystem instanceof HTMLInputElement)
            ? filesystem.value
            : "windows",
    ];
    block.querySelectorAll(".path-mapping-row").forEach((row) => {
        const server = row.querySelector('input[name="server_path[]"]');
        const client = row.querySelector('input[name="client_prefix[]"]');
        const serverValue = server instanceof HTMLInputElement ? server.value.trim() : "";
        const clientValue = client instanceof HTMLInputElement ? client.value.trim() : "";
        if (serverValue === "" && clientValue === "") {
            return;
        }
        out.push([serverValue, clientValue]);
    });
    // JSON rather than a joined string, because no separator can collide with a path value.
    return JSON.stringify(out);
}

/**
 * Wires the Add button, delegates row removal and tracks the Save button's state.
 *
 * Delegation covers a row added after load without a rebind.
 */
export function initPathTranslation() {
    const block = document.getElementById(BLOCK_ID);
    const rows = rowsContainer();
    const addBtn = document.getElementById(ADD_ID);
    if (block === null || rows === null || addBtn === null) {
        return; // not on this page
    }

    const saveBtn = document.getElementById(SAVE_ID);
    let baseline = serialize(block);

    function recompute() {
        if (saveBtn instanceof HTMLButtonElement) {
            saveBtn.disabled = serialize(block) === baseline;
        }
    }

    ["input", "change", "focusout"].forEach((eventName) => {
        block.addEventListener(eventName, (event) => {
            recompute();
            // These controls are saved by this block's own route, so the General page's
            // own Save button does not claim the same change.
            event.stopPropagation();
        });
    });

    addBtn.addEventListener("click", () => {
        const row = buildRow();
        rows.appendChild(row);
        recompute();
        const firstInput = row.querySelector("input");
        if (firstInput instanceof HTMLInputElement) {
            firstInput.focus();
        }
    });

    rows.addEventListener("click", (event) => {
        const target = event.target;
        if (!(target instanceof Element)) {
            return;
        }
        const removeBtn = target.closest(".path-mapping-remove");
        if (removeBtn === null) {
            return;
        }
        removeBtn.closest(".path-mapping-row")?.remove();
        recompute();
    });

    if (saveBtn instanceof HTMLButtonElement) {
        saveBtn.addEventListener("htmx:beforeRequest", () => {
            saveBtn.disabled = true;
        });

        // A successful save makes the current rows what the server has.
        saveBtn.addEventListener("htmx:afterRequest", (event) => {
            const detail = /** @type {CustomEvent} */ (event).detail;
            if (!settingsSaveSucceeded(detail)) {
                settleSettingsSaveState(recompute);
                return;
            }
            baseline = serialize(block);
            settleSettingsSaveState(recompute);
        });
        recompute();
    }
}
