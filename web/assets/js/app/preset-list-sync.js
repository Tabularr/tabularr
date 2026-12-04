/** Puts a preset list the server returned into the page without changing what the table shows. */
import {appState} from "app/state";
import {syncColumnPresetsBootstrap, syncFilterPresetsBootstrap} from "app/bootstrap";
import {renderColumnPresetSelect, renderFilterPresetSelect} from "app/presets";
import {renderStylePresetSelect, syncStylePresetsBootstrap} from "app/style-builder";
import {fbPopulatePresetCombo} from "app/filter-builder";

/**
 * Refreshes saved preset options, in the toolbar and in the builder, while preserving the
 * active table selection. Each builder's list decides afterward whether it takes a choice.
 * @param {"column"|"filter"|"style"} type
 * @param {Array<*>} presets
 */
export function syncPresetList(type, presets) {
    appState[type + "Presets"] = presets;
    const data = {presets};
    switch (type) {
        case "column":
            syncColumnPresetsBootstrap(data);
            renderColumnPresetSelect();
            break;
        case "filter":
            syncFilterPresetsBootstrap(data);
            renderFilterPresetSelect();
            fbPopulatePresetCombo();
            break;
        case "style":
            syncStylePresetsBootstrap(data);
            renderStylePresetSelect();
            break;
    }
}
