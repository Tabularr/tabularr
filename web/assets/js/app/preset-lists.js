import {withPresetDescription} from "app/preset-description";

/**
 * Which column, filter, and style presets each list shows, and in what order.
 *
 * A hidden preset stays out of the toolbar's menus unless the table is showing it. The
 * builders, the settings, and the workspaces list every preset, the hidden ones last.
 */

/** The heading over the hidden presets of a list. */
export const HIDDEN_PRESETS_GROUP = "Hidden";

/**
 * @param {*} preset
 * @returns {boolean}
 */
export function isHiddenPreset(preset) {
    return Boolean(preset?.is_hidden);
}

/**
 * The same presets in the same order, with every hidden one after the rest. It picks the
 * preset to fall back on, so a fallback lands on a hidden preset only when no other is left.
 *
 * @param {Array<*>} presets
 * @returns {Array<*>}
 */
export function shownPresetsFirst(presets) {
    return [...presets.filter((preset) => !isHiddenPreset(preset)), ...presets.filter(isHiddenPreset)];
}

/**
 * The presets a toolbar menu lists, by name.
 *
 * @param {Array<*>} presets
 * @param {string[]} shownIds the presets the table is showing, which stay listed when hidden
 * @returns {Array<*>}
 */
export function toolbarPresets(presets, shownIds) {
    return sortedByName(presets.filter((preset) => !isHiddenPreset(preset) || shownIds.includes(String(preset?.id || ""))));
}

/**
 * The options of a builder's list, which keeps hidden presets: every preset by name with its
 * description as a builder's menu shows it, the hidden ones last under their heading.
 *
 * @param {Array<*>} presets
 * @param {(preset: *) => string} [labelOf]
 * @returns {import("app/combobox").ComboboxOption[]}
 */
export function presetOptions(presets, labelOf = (preset) => String(preset?.name || "Preset")) {
    const listed = presets.filter((preset) => String(preset?.id || "") !== "");
    return shownPresetsFirst(sortedByName(listed)).map((preset) => withPresetDescription({
        value: String(preset.id),
        label: labelOf(preset),
        ...(isHiddenPreset(preset) ? {group: HIDDEN_PRESETS_GROUP} : {}),
    }, preset, {builder: true}));
}

/**
 * @param {Array<*>} presets
 * @returns {Array<*>}
 */
function sortedByName(presets) {
    return presets.slice().sort((a, b) => String(a?.name || "").localeCompare(String(b?.name || "")));
}
