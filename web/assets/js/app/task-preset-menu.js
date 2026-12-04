import {iconClasses} from "app/icons";
import {withRemovesTracks} from "app/removes-tracks";

/**
 * One task preset as a combobox option, the shape every preset menu draws, as
 * `App\Web\Presenters\TaskPresetMenuOption` builds it on the server. A built-in carries the
 * lock and the Built-in group, any preset carries its description as a second line that the
 * preset descriptions setting may make its hover text instead, and a track
 * preset that removes tracks carries a badge. A menu
 * of more than one task groups each preset under its task's label, and a built-in keeps its lock.
 */

export const BUILT_IN_GROUP = "Built-in";

/**
 * @param {{id: number|string, preset_name?: string, description?: string|null, is_built_in?: boolean, removes_tracks?: boolean}} preset
 *   a preset in the `/ui/tasks/presets` shape
 * @param {string} [label] the option's label, the preset's name unless given
 * @param {string} [group] the task's label, in a menu that lists presets of more than one task
 * @returns {import("app/combobox").ComboboxOption}
 */
export function presetMenuOption(preset, label = String(preset.preset_name || ""), group = "") {
    /** @type {import("app/combobox").ComboboxOption} */
    const option = {value: String(preset.id), label};
    const description = String(preset.description || "").trim();
    if (description !== "") {
        option.description = description;
        option.presetDescription = "menu";
    }
    if (group !== "") {
        option.group = group;
    }
    if (preset.is_built_in) {
        option.group = option.group || BUILT_IN_GROUP;
        option.icon = iconClasses("locked");
        option.iconTitle = "Built-in preset";
    }
    return withRemovesTracks(option, preset.removes_tracks === true);
}
