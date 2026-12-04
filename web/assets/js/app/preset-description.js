/**
 * A preset's description: the Description field of the column, filter, and style preset builders,
 * and the second line a preset menu shows under a preset's name, or its hover text where the
 * preset descriptions setting hides that line.
 *
 * Each builder keeps the description its last load or save held, so an edit of the field counts as
 * an unsaved change, as an edit of the name does.
 */

/** @typedef {"column"|"filter"|"style"} Builder */

/** The description each builder's last load or save held. @type {Record<string, string>} */
const held = {column: "", filter: "", style: ""};

/** @param {Builder} builder @returns {HTMLInputElement|null} */
function field(builder) {
    const input = document.getElementById(builder + "-builder-description");
    return input instanceof HTMLInputElement ? input : null;
}

/** The description in a builder's field, as a save stores it. @param {Builder} builder @returns {string} */
export function builderDescription(builder) {
    return String(field(builder)?.value || "").trim();
}

/**
 * Shows a description in a builder's field. A saved preset's is what the builder holds, so it is no
 * edit, and a draft's, such as a template's, is one, because nothing holds it yet.
 *
 * @param {Builder} builder
 * @param {string} text
 * @param {{saved?: boolean}} [options]
 */
export function showBuilderDescription(builder, text, {saved = true} = {}) {
    const input = field(builder);
    if (input) {
        input.value = String(text ?? "");
    }
    held[builder] = saved ? String(text ?? "").trim() : "";
}

/** Records the description a save sent as the one the builder holds. @param {Builder} builder @param {string} text */
export function markBuilderDescriptionSaved(builder, text) {
    held[builder] = String(text ?? "").trim();
}

/** Whether a builder's Description field holds an edit its last load or save does not. @param {Builder} builder @returns {boolean} */
export function builderDescriptionIsDirty(builder) {
    return field(builder) !== null && builderDescription(builder) !== held[builder];
}

/**
 * What a save sends of the builder's description. A page without the field sends nothing, which keeps
 * the stored description.
 *
 * @param {Builder} builder
 * @returns {Record<string, string>}
 */
export function descriptionFields(builder) {
    return field(builder) ? {description: builderDescription(builder)} : {};
}

/**
 * What the save of a copy sends of the description it came with: a template's, a file's, or the one the
 * website gives, in that order of what the copy holds. A copy without one sends none.
 *
 * @param {*} copied a template, or what a review or a collection holds of a preset
 * @returns {Record<string, string>}
 */
export function copiedDescriptionFields(copied) {
    const description = [copied?.description, copied?.entry?.description, copied?.source?.description]
        .map((text) => (typeof text === "string" ? text.trim() : ""))
        .find((text) => text !== "") ?? "";
    return description === "" ? {} : {description};
}

/** A saved preset's description, or "" for a preset without one. @param {*} preset @returns {string} */
export function presetDescription(preset) {
    return typeof preset?.description === "string" ? preset.description.trim() : "";
}

/**
 * Where a preset menu is, which the preset descriptions setting reads: one of the Media page's
 * Style, Columns, and Filters menus, the toolbar; the Preset menu of the column, filter, or style
 * builder; or any other preset menu.
 *
 * @typedef {"toolbar"|"builder"|"menu"} PresetMenuPlace
 */

/**
 * A preset menu's option with its preset's description as the line under the name, or the option as
 * it is for a preset without one. The option says which menu it is in, because the preset
 * descriptions setting treats the Media page's menus and the builders' menus apart from every other
 * preset menu.
 *
 * @template {object} T
 * @param {T} option
 * @param {*} preset
 * @param {{toolbar?: boolean, builder?: boolean}} [place] whether the menu is one of the Media page's toolbar menus, or a builder's
 * @returns {T & {description?: string, presetDescription?: PresetMenuPlace}}
 */
export function withPresetDescription(option, preset, {toolbar = false, builder = false} = {}) {
    const description = presetDescription(preset);
    return description === "" ? option : {...option, description, presetDescription: toolbar ? "toolbar" : builder ? "builder" : "menu"};
}

/**
 * Whether a menu draws a description as the line under an option's name. A preset's description
 * follows the preset descriptions setting of the Media Table settings page: Automatic, the
 * default, hides it in the Style, Columns, and Filters menus of the Media page and in the Preset
 * menus of the column, filter, and style builders, because their presets explain themselves and a
 * menu where some presets have a line and some do not reads as untidy, and shows it in every other
 * preset menu, such as Task Presets, whose presets are harder to tell apart. Show and Hide apply
 * to every preset menu. A description that is no preset's is always drawn.
 *
 * @param {PresetMenuPlace|undefined} place where the preset menu is, or undefined for a description that is no preset's
 * @returns {boolean}
 */
export function presetDescriptionShown(place) {
    if (place !== "toolbar" && place !== "builder" && place !== "menu") {
        return true;
    }
    const mode = String(globalThis.window?.mediaUiBootstrap?.presetMenuDescriptions || "automatic");
    if (mode === "show") {
        return true;
    }
    if (mode === "hide") {
        return false;
    }
    return place === "menu";
}
