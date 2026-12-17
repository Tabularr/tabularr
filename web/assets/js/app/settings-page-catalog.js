import {registerPageInit} from "app/page-init";
import {initSettingsForms} from "app/settings-form";
import {initAdvancedSettingsToggle} from "app/settings-advanced";
import {initSettingsRail} from "app/settings-rail";
import {initSaveStatusPlace} from "app/settings-save-place";
import {initSettingsSearch} from "app/settings-search";
import {initAutomaticSettingFields} from "app/settings-automatic";

/**
 * Registers shared settings controls for the server's page catalog.
 * @param {string[]} settingsPageIds
 */
export function registerSettingsPageInitializers(settingsPageIds) {
    // Settings forms install document listeners even without a form, so their page list stays explicit.
    ["general", "database", "backups", "task-config", "subtitles", "file-naming", "media-table-settings", "scanning", "tools", "events", "logs", "trash", "file-icons", "connections", "metadata", "developer", "security"]
        .forEach(function (p) {
            registerPageInit(p, initSettingsForms);
        });

    // These initializers leave pages without their controls unchanged.
    settingsPageIds.forEach(function (p) {
        registerPageInit(p, initAdvancedSettingsToggle);
        registerPageInit(p, initSettingsRail);
        registerPageInit(p, initAutomaticSettingFields);
        registerPageInit(p, initSaveStatusPlace);
    });

    // The not-found page also renders the settings search trigger.
    settingsPageIds.concat(["none"]).forEach(function (p) {
        registerPageInit(p, initSettingsSearch);
    });
}
