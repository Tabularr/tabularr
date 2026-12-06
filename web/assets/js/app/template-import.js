/** Saves templates through the preset endpoints without applying them to the table. */
import {extractErrorMessage, isolate} from "app/core";
import {countText, formatCount} from "app/count-formatter";
import {appState} from "app/state";
import {dom} from "app/dom";
import {postForm} from "app/column-builder";
import {syncPresetList} from "app/preset-list-sync";
import {uniquePresetDraftName} from "app/source-options";
import {setInlineStatus} from "app/inline-status";
import {markBuilderButtonBusy} from "app/builder-modes";
import {copiedDescriptionFields} from "app/preset-description";

const importing = new Set();

/** @param {string} type */
export function templateImportIsBusy(type) {
    return importing.has(type);
}

/**
 * The save request's config fields for a template. A filter template's config holds its rules
 * and its default Also Show mode, which save as two fields.
 * @param {"column"|"filter"|"style"} type
 * @param {*} config
 * @returns {Record<string, string>}
 */
export function templateSaveFields(type, config) {
    if (type === "filter") {
        return {
            rules_json: JSON.stringify(Array.isArray(config?.rules) ? config.rules : []),
            additional_files: String(config?.additional_files || ""),
        };
    }
    return {[type === "column" ? "columns_json" : "config_json"]: JSON.stringify(config)};
}

/** Saves a batch and removes successful selections so retrying keeps only failed templates.
 * @param {"column"|"filter"|"style"} type
 * @param {string[]} templateIds
 * @returns {Promise<boolean>}
 */
export async function importTemplates(type, templateIds) {
    const ids = templateIds.slice();
    if (templateImportIsBusy(type) || ids.length === 0) {
        return false;
    }
    const templates = ids.map(id => appState.presetTemplates[type].find(t => t.id === id));
    const status = dom.templateEl(type, "status");
    importing.add(type);
    const restore = markBuilderButtonBusy(dom.templateEl(type, "import"));
    let imported = 0;
    let failure = "";
    try {
        for (const template of templates) {
            if (!template) {
                failure = "A selected template is no longer available.";
                break;
            }
            setInlineStatus(status, `Importing ${formatCount(imported + 1)} of ${formatCount(ids.length)} templates…`);
            const name = uniquePresetDraftName(template.name, appState[type + "Presets"]);
            const result = await postForm("/ui/media/" + type + "-presets/save", {
                name,
                preset_id: "",
                template_id: String(template.id),
                ...templateSaveFields(type, template.config),
                ...copiedDescriptionFields(template),
            });
            if (!result.ok || !Array.isArray(result.data?.presets) || !result.data?.saved_preset_id) {
                failure = `Could not import ${isolate(template.name)}: ${extractErrorMessage(result, "The preset could not be saved.")}`;
                break;
            }
            const data = /** @type {Record<string, unknown>} */ (result.data || {});
            if (Array.isArray(data.presets)) {
                syncPresetList(type, data.presets);
            }
            appState.templateImportIds[type] = appState.templateImportIds[type].filter(id => id !== template.id);
            imported++;
        }
    } catch {
        failure = "The import was interrupted. Check your presets before retrying.";
    } finally {
        importing.delete(type);
        restore();
    }
    const summary = countText(imported, "preset imported.", "presets imported.");
    setInlineStatus(status, failure ? `${summary} ${failure}` : summary, {tone: failure ? "error" : "success"});
    return failure === "";
}
