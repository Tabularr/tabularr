// @ts-check
/**
 * The Templates view of the Tracks Preset Builder: the shipped templates in the chosen
 * Language, their settings in words, and Import Template and Customize.
 *
 * Entering the view changes nothing the settings form holds, so Back returns to the edit in
 * progress. Two hidden fields of that form name the chosen template, and the form's own post
 * then shows its settings and what it does to the file of the result panel.
 *
 * The server writes a template for the Language, so a name, a description, and a recipe never
 * disagree. The choice is remembered in the browser.
 */
import {registerActions} from "app/actions";
import {getComboboxFromElement} from "app/combobox";
import {extractErrorMessage} from "app/core";
import {countText, formatCount} from "app/count-formatter";
import {dom} from "app/dom";
import {emptyLineHtml} from "app/empty-state";
import {setInlineStatus} from "app/inline-status";
import {requestJson} from "app/json-request";
import {removesTracksBadgeHtml} from "app/removes-tracks";
import {matchTemplates, storeTemplateCategories, storedTemplateCategories, templateRowsHtml} from "app/template-list";
import {beginDelayedButtonBusy} from "app/ctx-busy";

const TEMPLATES_URL = "/partials/ctx-dialog/edit-tracks/preset-builder/templates";
const IMPORT_URL = "/partials/ctx-dialog/edit-tracks/preset-templates";
const LANGUAGE_STORAGE_KEY = "media_ui_track_template_language";
const DEFAULT_LANGUAGE = "en";
const TYPE = "tracks";

/**
 * @typedef {{id: string, name: string, category: string, description: string, keywords: string[],
 *     recipe: Record<string, unknown>, removes_tracks: boolean}} TrackTemplate
 * @typedef {{customize: (template: TrackTemplate) => Promise<boolean>|boolean,
 *     imported: (preset: {preset_id: number, preset_name: string, description: string, removes_tracks: boolean}) => void,
 *     done: (count: number) => void}} TemplateHooks
 */

/** The templates per language, fetched once per page. @type {Map<string, TrackTemplate[]>} */
const loaded = new Map();

const view = {
    language: storedLanguage(),
    query: "",
    categories: true,
    multiple: false,
    busy: false,
    /** @type {string|null} */
    selectedId: null,
    /** @type {string[]} */
    checkedIds: [],
    /** @type {TemplateHooks|null} */
    hooks: null,
};

/** Counts the fetches, so a slow answer never replaces a later Language. */
let generation = 0;

/** @returns {string} */
function storedLanguage() {
    try {
        return localStorage.getItem(LANGUAGE_STORAGE_KEY) || DEFAULT_LANGUAGE;
    } catch {
        return DEFAULT_LANGUAGE;
    }
}

/** @returns {TrackTemplate[]} */
function templates() {
    return loaded.get(view.language) ?? [];
}

/** @returns {HTMLElement|null} */
function root() {
    return document.getElementById("track-preset-builder");
}

/** Whether the view shows. */
function isShown() {
    return root()?.getAttribute("data-view") === "templates";
}

/** @param {string} message @param {"error"|"success"|""} [tone] */
function setStatus(message, tone = "") {
    setInlineStatus(dom.templateEl(TYPE, "status"), message, {tone});
}

/**
 * Shows the chosen template's settings and its result, or the form's own result again where
 * none is chosen. The form posts itself, as a change of a setting does.
 *
 * @param {string} id
 */
function postTemplate(id) {
    const template = document.getElementById("tracks-builder-template");
    const language = document.getElementById("tracks-builder-template-language");
    const form = document.getElementById("track-preset-form");
    if (!(template instanceof HTMLInputElement) || !(language instanceof HTMLInputElement) || !form) {
        return;
    }
    template.value = id;
    language.value = id === "" ? "" : view.language;
    window.htmx?.trigger(form, "tpb-input-pause");
}

/** Draws the list and brings the buttons into step. */
function render() {
    const list = dom.templateEl(TYPE, "list");
    if (!list) {
        return;
    }
    const matching = matchTemplates([...templates()], view.query, view.categories);
    const scrollTop = list.scrollTop;
    list.innerHTML = matching.length === 0
        ? emptyLineHtml(view.query.trim() ? "No matching templates." : "No templates found.")
        : templateRowsHtml(matching, {
            categories: view.categories,
            selectedId: view.selectedId,
            checkedIds: view.checkedIds,
            multiple: view.multiple,
            busy: view.busy,
            previewActionHtml: 'data-action="track-templates.preview"',
            selectActionHtml: 'data-action-change="track-templates.select"',
            badgeHtml: (template) => /** @type {TrackTemplate} */ (template).removes_tracks ? removesTracksBadgeHtml() : "",
        });
    list.scrollTop = scrollTop;
    syncControls();
}

function syncControls() {
    const count = dom.templateEl(TYPE, "count");
    if (count) {
        count.textContent = `${formatCount(view.checkedIds.length)} selected`;
        count.hidden = !view.multiple;
    }
    for (const checkbox of dom.templateCheckboxes(TYPE)) {
        checkbox.closest(".shared-builder-templates-choice")?.classList.toggle("is-checked", checkbox instanceof HTMLInputElement && checkbox.checked);
    }
    const mode = dom.templateEl(TYPE, "selection-mode");
    if (mode instanceof HTMLInputElement) {
        mode.checked = view.multiple;
        mode.disabled = view.busy;
    }
    const label = dom.templateEl(TYPE, "import-label");
    if (label) {
        label.textContent = view.multiple ? "Import Selected" : "Import Template";
    }
    const customize = dom.templateEl(TYPE, "customize");
    const importButton = dom.templateEl(TYPE, "import");
    const back = dom.templateEl(TYPE, "back");
    if (customize instanceof HTMLButtonElement) {
        customize.hidden = view.multiple;
        customize.disabled = view.busy || view.selectedId === null;
    }
    if (importButton instanceof HTMLButtonElement) {
        importButton.disabled = view.busy || (view.multiple ? view.checkedIds.length === 0 : view.selectedId === null);
    }
    if (back instanceof HTMLButtonElement) {
        back.disabled = view.busy;
    }
}

/** Shows a template's name, badge, and description, and draws its settings. @param {string|null} id */
function preview(id) {
    const template = templates().find((candidate) => candidate.id === id) ?? null;
    view.selectedId = template?.id ?? null;
    const name = dom.templateEl(TYPE, "name");
    const description = dom.templateEl(TYPE, "description");
    const removal = dom.templateEl(TYPE, "removal");
    if (name) {
        name.textContent = template ? template.name : "Select a template";
    }
    if (description) {
        description.textContent = template ? template.description : "";
    }
    if (removal) {
        removal.innerHTML = template?.removes_tracks ? removesTracksBadgeHtml() : "";
    }
    if (!template) {
        dom.templateEl(TYPE, "rows")?.replaceChildren();
    }
    render();
    postTemplate(template?.id ?? "");
}

/** Keeps the selection inside the search's results. */
function refresh() {
    const matching = matchTemplates([...templates()], view.query, view.categories);
    const selected = matching.find((template) => template.id === view.selectedId) ?? matching[0] ?? null;
    preview(selected?.id ?? null);
}

/** Fetches the templates of the chosen Language, once per page. @returns {Promise<boolean>} */
async function load() {
    const language = view.language;
    const own = ++generation;
    if (!loaded.has(language)) {
        const response = await requestJson(`${TEMPLATES_URL}?language=${encodeURIComponent(language)}`);
        const list = response.data?.data?.templates;
        if (!response.ok || !Array.isArray(list)) {
            setStatus(extractErrorMessage(response.data, "Unable to list the templates."), "error");
            return false;
        }
        loaded.set(language, list);
    }
    if (own === generation) {
        setStatus("");
    }
    return own === generation && isShown();
}

/** Writes the templates for another language. @param {string} language */
async function chooseLanguage(language) {
    if (language === "" || language === view.language) {
        return;
    }
    view.language = language;
    try {
        localStorage.setItem(LANGUAGE_STORAGE_KEY, language);
    } catch {
        // The choice still applies until the page reloads.
    }
    if (await load()) {
        refresh();
    }
}

/** Wires the Language of a freshly rendered builder. */
function mountLanguage() {
    const host = dom.templateEl(TYPE, "language");
    const combo = getComboboxFromElement(host);
    if (!combo || !(host instanceof HTMLElement)) {
        return;
    }
    combo.setValue(view.language, true);
    if (combo.getValue() !== view.language) {
        // A language the catalog no longer holds reads as English.
        view.language = DEFAULT_LANGUAGE;
        combo.setValue(DEFAULT_LANGUAGE, true);
    }
    if (host.dataset.wired !== "1") {
        host.dataset.wired = "1";
        combo.subscribe((/** @type {string|string[]} */ value) => void chooseLanguage(String(Array.isArray(value) ? value[0] ?? "" : value)));
    }
}

/**
 * Shows the Templates view.
 * @param {HTMLElement} builder
 * @param {TemplateHooks} hooks
 */
export async function enterTrackTemplates(builder, hooks) {
    view.hooks = hooks;
    view.multiple = false;
    view.checkedIds = [];
    view.categories = storedTemplateCategories();
    builder.setAttribute("data-view", "templates");
    mountLanguage();
    setStatus("");
    const categories = dom.templateEl(TYPE, "categories");
    const search = dom.templateEl(TYPE, "search");
    if (categories instanceof HTMLInputElement) {
        categories.checked = view.categories;
    }
    if (search instanceof HTMLInputElement) {
        search.value = view.query;
        search.focus();
    }
    render();
    if (await load()) {
        refresh();
    }
}

/**
 * Goes back to the settings, and shows the form's own result again.
 * @param {HTMLElement} builder
 */
export function leaveTrackTemplates(builder) {
    if (view.busy || builder.getAttribute("data-view") !== "templates") {
        return;
    }
    generation += 1;
    view.selectedId = null;
    builder.setAttribute("data-view", "default");
    postTemplate("");
}

/** Saves the previewed or the checked templates, and goes back once every one is saved. */
async function importChosen() {
    const ids = view.multiple ? [...view.checkedIds] : view.selectedId ? [view.selectedId] : [];
    const builder = root();
    if (view.busy || ids.length === 0 || !builder) {
        return;
    }
    view.busy = true;
    render();
    const button = dom.templateEl(TYPE, "import");
    const endBusy = button instanceof HTMLButtonElement ? beginDelayedButtonBusy(button) : () => {};
    let saved = 0;
    let failure = "";
    for (const id of ids) {
        setStatus(`Importing ${formatCount(saved + 1)} of ${formatCount(ids.length)} templates…`);
        const response = await requestJson(IMPORT_URL, {json: {template: id, language: view.language}});
        const preset = response.data?.data;
        if (!response.ok || !preset?.preset_id) {
            failure = extractErrorMessage(response.data, "The template could not be saved.");
            break;
        }
        saved += 1;
        view.checkedIds = view.checkedIds.filter((checked) => checked !== id);
        view.hooks?.imported(preset);
    }
    endBusy();
    view.busy = false;
    const summary = countText(saved, "preset imported.", "presets imported.");
    if (failure !== "") {
        setStatus(saved > 0 ? `${summary} ${failure}` : failure, "error");
        render();
        return;
    }
    setStatus("");
    leaveTrackTemplates(builder);
    view.hooks?.done(saved);
}

/** Opens the previewed template as a new preset that is not saved. */
async function customize() {
    const template = templates().find((candidate) => candidate.id === view.selectedId);
    if (view.busy || view.multiple || !template) {
        return;
    }
    await view.hooks?.customize(template);
}

registerActions({
    "track-templates.preview": (element) => preview(String(element.dataset.templateId || "")),
    "track-templates.select": (element) => {
        const id = String(element.dataset.templateId || "");
        view.checkedIds = view.checkedIds.filter((checked) => checked !== id);
        if (/** @type {HTMLInputElement} */ (element).checked) {
            view.checkedIds.push(id);
        }
        syncControls();
    },
    "track-templates.search": (element) => {
        view.query = /** @type {HTMLInputElement} */ (element).value;
        refresh();
    },
    "track-templates.categories": (element) => {
        view.categories = /** @type {HTMLInputElement} */ (element).checked;
        storeTemplateCategories(view.categories);
        render();
    },
    "track-templates.selection-mode": () => {
        view.multiple = !view.multiple;
        view.checkedIds = [];
        render();
    },
    "track-templates.leave": () => {
        const builder = root();
        if (builder) {
            leaveTrackTemplates(builder);
        }
    },
    "track-templates.import": () => void importChosen(),
    "track-templates.customize": () => void customize(),
});
