/**
 * The Templates view of the column, filter, and style builders: entering and leaving it, and what
 * it does with a preset. `app/preset-browser` draws it, and `app/online-presets` holds Online.
 *
 * A template is a read-only JSON file shipped under web/assets/templates/<type>/. It is imported as
 * a saved preset, loaded into the builder as an unsaved draft, or added to the open preset.
 */

import {requestJson} from "app/json-request";
import {countText} from "app/count-formatter";
import {appState} from "app/state";
import {dom} from "app/dom";
import {clearBuilderStatus, closeBuilderHamburger, setBuilderView} from "app/builder-modes";
import {columnBuilderHeaderHtml, loadColumnPresetDraft, markColumnBuilderDirty} from "app/column-builder";
import {filterBuilderHeaderHtml, loadFilterPresetDraft} from "app/filter-builder";
import {loadStylePresetDraft, styleBuilderHeaderHtml} from "app/style-builder";
import {chooseOnline, enterOnline, importOnline, leaveOnline, showsOnline} from "app/online-presets";
import {closePreset, drawBrowser, forgetOpenPreset, openPreset, openPresetId, setDetailsRowsDrawer, setIncludedFailedAgain, setIncludedProblem} from "app/preset-browser";
import {openSavedPreset} from "app/preset-check";
import {holdDraftSource} from "app/preset-source";
import {withTemplatesAdded} from "app/template-add";
import {setTemplateBuffer, templateBuffer, templateRowNormalizer, templateRowRenderer} from "app/template-preview";
import {importTemplates, templateImportIsBusy} from "app/template-import";
import {setInlineStatus} from "app/inline-status";
import {toast} from "app/toast";

/**
 * What Import… does with a tag set, which the Title Tags page sets: its own review.
 * @type {((origin: "included"|"online", id: string) => Promise<void>)|null}
 */
let tagSetImport = null;

/** Sets what Import… does with a tag set. @param {(origin: "included"|"online", id: string) => Promise<void>} importSet */
export function setTagSetImport(importSet) {
    tagSetImport = importSet;
}

// Helpers.

/** The header row over each builder's rows, as the builder draws it. */
const ROW_HEADERS = Object.freeze({column: columnBuilderHeaderHtml, filter: filterBuilderHeaderHtml, style: styleBuilderHeaderHtml});

/**
 * Draws a preset's rows read-only in its details, under the header the builder draws over them. The
 * builder's row renderer draws from the builder's buffer, so the buffer holds the preset's rows while
 * they are drawn and the builder's own rows again after. Entering the view hands it to the browser.
 *
 * @param {"column"|"filter"|"style"} type
 * @param {HTMLElement} holder
 * @param {*} config the config of the preset's file
 */
function drawTemplateRows(type, holder, config) {
    const stored = type === "column" ? config : type === "filter" ? config?.rules : config?.styles;
    const normalize = templateRowNormalizer(type);
    const rows = Array.isArray(stored) ? stored.map((/** @type {*} */ row) => normalize(row)) : [];
    if (rows.length === 0) {
        holder.replaceChildren();
        return;
    }
    const held = templateBuffer(type);
    setTemplateBuffer(type, rows);
    try {
        templateRowRenderer(type)(holder.id);
    } finally {
        setTemplateBuffer(type, held);
    }
    holder.insertAdjacentHTML("afterbegin", ROW_HEADERS[type]());
}

/**
 * Reads the stash slot for a builder type.
 * @param {"column"|"filter"|"style"} type
 * @returns {*|null}
 */
function getStash(type) {
    switch (type) {
        case "column":
            return appState._columnBuilderStash;
        case "filter":
            return appState._filterBuilderStash;
        case "style":
            return appState._styleBuilderStash;
    }
}

/**
 * Writes the stash slot for a builder type.
 * @param {"column"|"filter"|"style"} type
 * @param {*|null} value
 */
function setStash(type, value) {
    switch (type) {
        case "column":
            appState._columnBuilderStash = value;
            break;
        case "filter":
            appState._filterBuilderStash = value;
            break;
        case "style":
            appState._styleBuilderStash = value;
            break;
    }
}

/**
 * @param {"column"|"filter"|"style"} type
 * @returns {boolean}
 */
function isTemplatesLoaded(type) {
    return appState[type + "TemplatesLoaded"] === true;
}

/**
 * @param {"column"|"filter"|"style"} type
 */
function setTemplatesLoaded(type) {
    appState[type + "TemplatesLoaded"] = true;
}

/** What a template of each type holds. */
const ROW_NOUNS = Object.freeze({column: ["column", "columns"], filter: ["condition", "conditions"], style: ["style", "styles"]});

/**
 * Switches between opening a preset and checking several of Tabularr's own.
 * @param {"column"|"filter"|"style"} type
 */
export function toggleTemplateMultiSelect(type) {
    if (templateImportIsBusy(type)) {
        return;
    }
    appState.templateMultiSelect[type] = !appState.templateMultiSelect[type];
    appState.templateImportIds[type] = [];
    setInlineStatus(dom.templateEl(type, "status"), "");
    drawBrowser(type);
}

/**
 * The templates Add to Preset adds: the checked ones, or the one whose details are open.
 * @param {"column"|"filter"|"style"} type
 * @returns {Array<*>}
 */
function templatesToAdd(type) {
    const openId = openPresetId(type);
    const ids = appState.templateMultiSelect[type] && openId === null ? appState.templateImportIds[type] : openId === null ? [] : [openId];
    return ids.flatMap((id) => appState.presetTemplates[type].find((template) => template.id === id) ?? []);
}

/**
 * Adds the chosen templates to the end of the rows the builder holds, as an unsaved edit, and
 * returns to the builder. A preset that already holds every column stays in the view.
 * @param {"column"|"filter"|"style"} type
 * @returns {void}
 */
export function addSelectedTemplates(type) {
    const templates = templatesToAdd(type);
    const held = getStash(type);
    if (templateImportIsBusy(type) || templates.length === 0 || !Array.isArray(held)) {
        return;
    }
    const {rows, added, skipped} = withTemplatesAdded(type, held, templates);
    if (added === 0) {
        setInlineStatus(dom.templateEl(type, "status"), "The preset already holds every column.");
        return;
    }
    const normalize = templateRowNormalizer(type);
    setStash(type, rows.map((row) => held.includes(row) ? row : normalize(row)));
    leaveTemplatesView(type);
    if (type === "column") {
        markColumnBuilderDirty();
    } else {
        appState[type + "BuilderDirty"] = true;
        clearBuilderStatus(type);
    }
    const [one, many] = ROW_NOUNS[type];
    const already = skipped > 0 ? ` ${countText(skipped, "column was", "columns were")} already there.` : "";
    setInlineStatus(document.getElementById(type + "-builder-status"), `${countText(added, one, many)} added. Save to keep the change.${already}`);
}

/**
 * Checks or unchecks one of Tabularr's own, which Select Multiple imports or adds together.
 * @param {"column"|"filter"|"style"} type
 * @param {string} id
 * @param {boolean} checked
 */
export function selectTemplateForImport(type, id, checked) {
    if (!appState.templateMultiSelect[type] || templateImportIsBusy(type) || !appState.presetTemplates[type].some(t => t.id === id)) {
        return;
    }
    appState.templateImportIds[type] = appState.templateImportIds[type].filter(value => value !== id);
    if (checked) {
        appState.templateImportIds[type].push(id);
    }
    setInlineStatus(dom.templateEl(type, "status"), "");
    drawBrowser(type);
}

/** Checks a card that is not checked, and unchecks one that is. @param {"column"|"filter"|"style"} type @param {string} id */
export function toggleTemplateCheck(type, id) {
    selectTemplateForImport(type, id, !appState.templateImportIds[type].includes(id));
}

/**
 * Saves the open template, or the checked ones, and returns to the builder on success. Online's
 * Import… opens the review, and its Save saves.
 * @param {"column"|"filter"|"style"} type
 * @returns {Promise<void>}
 */
export async function importSelectedTemplates(type) {
    if (templateImportIsBusy(type)) {
        return;
    }
    if (/** @type {string} */ (type) === "tag_set") {
        const id = openPresetId(type);
        if (id !== null && tagSetImport !== null) {
            await tagSetImport(showsOnline(type) ? "online" : "included", id);
        }
        return;
    }
    if (showsOnline(type)) {
        await importOnline(type, (id, name) => {
            leaveTemplatesView(type);
            openSavedPreset(type, id, name);
        });
        return;
    }
    const openId = openPresetId(type);
    const ids = openId !== null ? [openId] : appState.templateMultiSelect[type] ? appState.templateImportIds[type] : [];
    const pending = importTemplates(type, ids);
    drawBrowser(type);
    let saved = false;
    try {
        saved = await pending;
    } finally {
        drawBrowser(type);
    }
    if (saved) {
        leaveTemplatesView(type);
        toast.success(countText(ids.length, "preset imported.", "presets imported."),
            {anchor: document.getElementById(type + "-builder-preset-combo")});
    }
}

/**
 * Narrows the browser to the words, without a server request.
 * @param {"column"|"filter"|"style"} type
 * @param {string} query
 */
export function searchTemplates(type, query) {
    appState.templateSearch[type] = query;
    const list = dom.templateEl(type, "list");
    if (list) {
        list.scrollTop = 0;
    }
    drawBrowser(type);
}

// Public API.

/**
 * Enters the templates view. It stashes the current builder buffer, fetches the templates
 * where they are not loaded, and draws the browser on Included.
 *
 * The builder menu's Templates item calls it.
 *
 * @param {"column"|"filter"|"style"} type
 * @returns {Promise<void>}
 */
export async function enterTemplatesView(type) {
    if (!templateImportIsBusy(type)) {
        appState.templateImportIds[type] = [];
        appState.templateMultiSelect[type] = false;
        setInlineStatus(dom.templateEl(type, "status"), "");
    }
    // The browser draws a preset's rows through the builders, which it cannot import, because they import it.
    setDetailsRowsDrawer(drawTemplateRows);
    forgetOpenPreset(type);
    appState._selectedTemplateId[type] = null;
    leaveOnline(type);
    // Stash the current rules buffer, so an unsaved edit survives Cancel.
    const current = templateBuffer(type);
    setStash(type, Array.isArray(current) ? current.slice() : current);

    // Switch to the templates view, which the CSS uses to hide the default-only parts.
    setBuilderView(type, "templates");
    closeBuilderHamburger(type);
    drawBrowser(type);

    // Fetch the template list, which is cached and fetched once per session.
    await fetchPresetTemplates(type);
    const modal = document.getElementById(type + "-builder-modal");
    if (!modal || modal.hidden || modal.getAttribute("data-view") !== "templates") {
        return;
    }
    drawBrowser(type);
}

/**
 * Returns to the default view, restoring the stashed builder buffer, so an edit in progress
 * there is not lost.
 *
 * @param {"column"|"filter"|"style"} type
 * @returns {void}
 */
export function leaveTemplatesView(type) {
    // Restore the stashed buffer.
    const stashed = getStash(type);
    if (stashed !== null && stashed !== undefined) {
        setTemplateBuffer(type, stashed);
        setStash(type, null);
    }

    appState._selectedTemplateId[type] = null;
    forgetOpenPreset(type);
    leaveOnline(type);

    // Switch back to the default view and render the builder rows again.
    setBuilderView(type, "default");
    templateRowRenderer(type)();
}

/**
 * Goes back from a preset to the browser, and from the browser to the builder.
 *
 * @param {"column"|"filter"|"style"} type
 * @returns {void}
 */
export function backFromTemplates(type) {
    if (openPresetId(type) !== null) {
        closeTemplate(type);
        return;
    }
    // The Title Tags page's tag sets have no builder to go back to.
    if (/** @type {string} */ (type) !== "tag_set") {
        leaveTemplatesView(type);
    }
}

/**
 * Opens one preset's details.
 * @param {"column"|"filter"|"style"} type
 * @param {string} id
 */
export function openTemplate(type, id) {
    if (showsOnline(type)) {
        chooseOnline(type, id);
    }
    void openPreset(type, id);
}

/** Goes back from a preset's details to the browser. @param {"column"|"filter"|"style"} type */
export function closeTemplate(type) {
    if (showsOnline(type)) {
        chooseOnline(type, null);
    }
    setInlineStatus(dom.templateEl(type, "status"), "");
    closePreset(type);
}

/**
 * Switches between the templates that come with the app and the website's presets. The view opens on
 * the included ones, so nothing is asked by opening it.
 *
 * @param {"column"|"filter"|"style"} type
 * @param {string} origin
 * @returns {void}
 */
export function setTemplateOrigin(type, origin) {
    if (templateImportIsBusy(type) || (origin === "online") === showsOnline(type)) {
        return;
    }
    forgetOpenPreset(type);
    appState._selectedTemplateId[type] = null;
    setInlineStatus(dom.templateEl(type, "status"), "");
    if (origin === "online") {
        void enterOnline(type);
        return;
    }
    leaveOnline(type);
    drawBrowser(type);
}

/**
 * Fetches the template list with each template's card. It is cached per type for the life of the page.
 * A list that could not be read is said in the browser, whose Try Again asks for it again.
 *
 * @param {"column"|"filter"|"style"} type
 * @returns {Promise<void>}
 */
export async function fetchPresetTemplates(type) {
    if (isTemplatesLoaded(type)) {
        return;
    }
    setIncludedProblem(type, "");

    const response = await requestJson("/ui/media/presets/browse?type=" + encodeURIComponent(type), {
        headers: {"HX-Request": "true"},
    });
    const json = response.ok ? response.data : null;
    if (!json) {
        setIncludedProblem(type, response.message || "Tabularr’s own presets could not be read.");
        return;
    }

    const data = json.data || json;
    const list = Array.isArray(data) ? data : [];
    appState.presetTemplates[type] = /** @type {Array<{id: string, name: string, category: string, description: string, keywords: string[], preset_type: string, config: *}>} */ (list);
    setTemplatesLoaded(type);
}

/**
 * Try Again after Tabularr's own presets could not be read: the browser says they are being read, and
 * draws them once they are.
 *
 * @param {"column"|"filter"|"style"} type
 * @returns {Promise<void>}
 */
export async function retryPresetTemplates(type) {
    const pressedAt = Date.now();
    setIncludedProblem(type, "");
    drawBrowser(type);
    await fetchPresetTemplates(type);
    setIncludedFailedAgain(type, pressedAt);
    drawBrowser(type);
}

/**
 * Loads the open template as a new builder draft.
 *
 * @param {"column"|"filter"|"style"} type
 * @returns {void}
 */
export function customizeSelectedTemplate(type) {
    if (templateImportIsBusy(type) || showsOnline(type)) {
        return;
    }
    const selectedId = openPresetId(type);
    if (!selectedId) {
        toast.warning("Open a template first.");
        return;
    }

    const templates = appState.presetTemplates[type];
    const template = templates ? templates.find(function (t) {
        return t.id === selectedId;
    }) : null;
    if (!template) {
        toast.warning("Template not found.");
        return;
    }

    // Clear the stash because the draft replaces the earlier builder content.
    setStash(type, null);
    appState._selectedTemplateId[type] = null;
    forgetOpenPreset(type);

    switch (type) {
        case "column":
            loadColumnPresetDraft(template.name, Array.isArray(template.config) ? template.config : [], [], String(template.description || ""));
            break;
        case "filter":
            loadFilterPresetDraft(
                template.name,
                Array.isArray(template.config?.rules) ? template.config.rules : [],
                String(template.config?.additional_files || ""),
                [],
                String(template.description || ""),
            );
            break;
        case "style":
            loadStylePresetDraft(template.name, Array.isArray(template.config?.styles) ? template.config.styles : [], [], String(template.description || ""));
            break;
    }
    holdDraftSource(type, {templateId: String(template.id)});
}
