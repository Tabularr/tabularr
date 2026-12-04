/**
 * Hide Preset and Show Preset, in the preset menu of the column, filter, and style builders.
 *
 * Hiding changes no preset and no selection. The toolbar's menu stops listing the preset once
 * the table no longer shows it.
 */

import {postForm} from "app/column-builder";
import {extractErrorMessage} from "app/core";
import {setInlineStatus} from "app/inline-status";
import {isHiddenPreset} from "app/preset-lists";
import {syncPresetList} from "app/preset-list-sync";
import {fetchTable} from "app/presets";
import {appState} from "app/state";
import {toast} from "app/toast";

/** The toolbar menu each kind of preset is hidden from. */
const MENUS = Object.freeze({column: "Columns", filter: "Filters", style: "Styles"});

/**
 * The saved preset a builder edits, or null for a draft that is not saved.
 *
 * @param {"column"|"filter"|"style"} kind
 * @returns {Record<string, *>|null}
 */
function editedPreset(kind) {
    const input = document.getElementById(kind + "-builder-preset-id");
    const id = input instanceof HTMLInputElement ? input.value.trim() : "";
    return id === "" ? null : appState[kind + "Presets"].find((/** @type {*} */ preset) => String(preset?.id || "") === id) ?? null;
}

/**
 * Offers Show Preset on a hidden preset and Hide Preset on any other. A draft that is not
 * saved is on no menu, so its Hide Preset is off.
 *
 * @param {string} kind
 * @returns {void}
 */
export function syncPresetHideEntry(kind) {
    if (!isBuilderKind(kind)) {
        return;
    }
    const preset = editedPreset(kind);
    const hidden = isHiddenPreset(preset);
    const hide = document.getElementById(kind + "-builder-hide");
    const show = document.getElementById(kind + "-builder-show");
    if (hide instanceof HTMLButtonElement) {
        hide.hidden = hidden;
        hide.disabled = preset === null;
    }
    if (show instanceof HTMLButtonElement) {
        show.hidden = !hidden;
    }
}

/**
 * Hides the preset a builder edits from the toolbar's menu, or shows it there again. An
 * unsaved edit in the builder stays as it is.
 *
 * @param {string} kind
 * @param {boolean} hidden
 * @returns {Promise<void>}
 */
export async function setEditedPresetHidden(kind, hidden) {
    const preset = isBuilderKind(kind) ? editedPreset(kind) : null;
    if (!isBuilderKind(kind) || preset === null) {
        return;
    }
    const result = await postForm(`/ui/media/${kind}-presets/hidden`, {preset_id: String(preset.id), hidden: hidden ? "1" : "0"});
    if (!result.ok || !Array.isArray(result.data?.presets)) {
        toast.error(extractErrorMessage(result, hidden ? "Failed to hide the preset." : "Failed to show the preset."));
        return;
    }
    syncPresetList(kind, result.data.presets);
    setInlineStatus(document.getElementById(kind + "-builder-status"), hidden
        ? `Preset hidden from the ${MENUS[kind]} menu.`
        : `Preset shown in the ${MENUS[kind]} menu.`);
    // All Styles applies the styles the menu lists, and that set has changed.
    if (kind === "style" && appState.activeStylePresetIds.includes("__all__")) {
        fetchTable({nocache: true});
    }
}

/**
 * @param {string} kind
 * @returns {kind is "column"|"filter"|"style"}
 */
function isBuilderKind(kind) {
    return Object.hasOwn(MENUS, kind);
}
