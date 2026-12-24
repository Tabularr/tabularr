// @ts-nocheck
/**
 * The Tracks Preset Builder's shell: opening and closing it, its preset menu and picker,
 * saving, renaming, duplicating, exporting, importing and deleting a preset, and Apply to
 * These Tracks.
 *
 * The settings form is server rendered and driven by htmx. A save posts that form, whose
 * field names mirror the recipe, so nothing here knows the recipe's shape. Typing in a text
 * field posts the form after a pause, so the result panel follows the typing.
 */
import {requestJson} from "app/json-request";
import {extractErrorMessage} from "app/core";
import {registerActions} from "app/actions";
import {builderImportTooLarge, chooseBuilderImportFile, copyBuilderExport, downloadBuilderExport, resetBuilderImportFile} from "app/builder-io";
import {toast} from "app/toast";
import {confirmAsk, confirmDialog} from "app/confirm";
import {beginDelayedButtonBusy} from "app/ctx-busy";
import {gateCommit, refreshCommit} from "app/dialog-commit";
import {pushLayer} from "app/escape-layers";
import {openMenu} from "app/menu-controller";
import {iconHtml} from "app/icons";
import {getComboboxFromElement, initComboboxAuto, upsertComboboxOption} from "app/combobox";
import {DRAFTS_CHANGED, UNSAVED_PRESET_LABEL, appliedDraft, isModifiedPreset, markedOption, newUnsavedKey} from "app/track-editor-drafts";
import {setInlineStatus} from "app/inline-status";
import {csrfToken, csrfHeaders, postForm} from "app/csrf";
import {mountTemplates} from "app/track-preset-template";
import {enterTrackTemplates, leaveTrackTemplates} from "app/track-preset-templates";
import {countText} from "app/count-formatter";
import {withRemovesTracks} from "app/removes-tracks";
import {presetMenuOption} from "app/task-preset-menu";
import {initTrackPresetTokens} from "app/track-preset-tokens";
import {supportedFiles} from "app/track-editor-model";
import {handEditsByStreamOrder} from "app/track-editor-state";

const PRESETS_URL = "/partials/ctx-dialog/edit-tracks/presets";
const RECIPE_URL = "/partials/ctx-dialog/edit-tracks/preset-builder/recipe";
/** Where the builder dialog comes from. Edit Tracks posts to it, and the builder on its own asks for it. */
const BUILDER_URL = "/partials/ctx-dialog/edit-tracks/preset-builder";
const REOPEN_URL = "/partials/ctx-dialog/edit-tracks/preset-builder/reopen";
const IMPORT_URL = "/partials/ctx-dialog/edit-tracks/preset-builder/import";

/** The `preset_type` of an exported tracks preset, which an import requires. */
const PRESET_TYPE = "tracks";

/**
 * How long typing in a text field rests before the form posts, in ms. A post compiles one
 * file in about 1 ms on a copy of a large library, so the pause is set by the rhythm of typing alone.
 */
const INPUT_PAUSE_MS = 250;

/** @type {ReturnType<typeof setTimeout> | null} */
let inputPauseTimer = null;

/**
 * Each mounted builder's name and settings as last loaded or saved, which tells an unsaved
 * edit apart from a builder there is nothing to lose in.
 * @type {WeakMap<HTMLElement, string>}
 */
const savedSnapshots = new WeakMap();

/** @type {((id?: number) => void)|null} */
let presetDialogComplete = null;

/** What the dialog's Back hands control to, while the opener asked for one. @type {(() => void)|null} */
let presetDialogBack = null;

/**
 * Opens the recipe editor and returns the next saved preset, or nothing on dismissal. With
 * `onBack` the standalone builder's footer carries Back, which closes it as Close does and
 * then calls it.
 * @param {number} [id] @param {{onBack?: () => void}} [options]
 */
export function openTrackPresetDialog(id = 0, options = {}) {
    return new Promise((resolve) => {
        presetDialogComplete?.();
        presetDialogComplete = resolve;
        presetDialogBack = options.onBack ?? null;
        void openTrackPresetBuilder(id).then((opened) => {
            if (!opened) {
                presetDialogComplete?.();
                presetDialogComplete = null;
                presetDialogBack = null;
            }
        });
    });
}

/** Closes the standalone builder as Close does, then hands back to the dialog that opened it. */
async function backFromTrackPresetBuilder(root) {
    const back = presetDialogBack;
    if (builderIsDirty(root) && !await confirmDialog({
        title: "Discard changes?",
        message: "Going back discards your unsaved tracks preset changes.",
        variant: "warning",
        okLabel: "Discard",
    })) {
        return;
    }
    closeTrackPresetBuilder();
    back?.();
}

function setStatus(message, isError = false) {
    setInlineStatus(document.getElementById("track-preset-builder-status"), message, {tone: isError ? "error" : ""});
}

function presetId(root) {
    return Number(root.getAttribute("data-preset-id") || 0);
}

/** The builder's Description field as a save stores it. @param {ParentNode} root */
function presetDescription(root) {
    return String(root.querySelector("#track-preset-description")?.value || "").trim();
}

/**
 * The builder's name, its description, and every field of its settings form, as one string.
 *
 * Custom rules and their order live in the form's fields, so a structural edit changes it
 * as typing does.
 */
function builderSnapshot(root) {
    const form = root.querySelector("#track-preset-form");
    // A field whose name starts with `_` carries no setting.
    const settings = form instanceof HTMLFormElement ? [...new FormData(form)].filter(([key]) => !key.startsWith("_")) : [];
    const fields = new URLSearchParams(settings.map(([key, value]) => [key, String(value)])).toString();
    return JSON.stringify([String(root.querySelector("#track-preset-name")?.value || "").trim(), presetDescription(root), fields]);
}

/** Whether the builder holds an edit its last load or save does not. */
function builderIsDirty(root) {
    return savedSnapshots.has(root) && savedSnapshots.get(root) !== builderSnapshot(root);
}

/** The key a preset that has never been saved is applied under, or "" once it has an id. */
function draftKey(root) {
    return String(root.dataset.draftKey || "");
}

/**
 * Marks the preset picker while the tracks of Edit Tracks use an unsaved version of a preset,
 * and each such preset in its list.
 */
function syncAppliedMarks(root) {
    const selector = getComboboxFromElement(root.querySelector("#track-preset-selector"));
    // Outside Edit Tracks no tracks use a draft.
    if (!selector || !root.closest("#et-builder-view")) {
        return;
    }
    const options = selector.getOptions().map(markedOption);
    if (JSON.stringify(options) !== JSON.stringify(selector.getOptions())) {
        selector.setOptions(options);
    }
    selector.setMark(isModifiedPreset(String(presetId(root)))
        ? {label: "Modified", title: "The tracks in Edit Tracks use a version of this preset that is not saved"}
        : null);
}

/** Whether the builder holds something to save. A preset not saved yet has no id. */
function builderHasSomethingToSave(root) {
    return presetId(root) < 1 || builderIsDirty(root);
}

/** Whether the builder opened from Edit Tracks holds an unsaved edit, shown or not. */
function inlineBuilderIsDirty() {
    const root = document.querySelector("#et-builder-view #track-preset-builder");
    return root instanceof HTMLElement && builderIsDirty(root);
}

/** @type {import("app/menu-controller").MenuHandle|null} */
let menuEscapeLayer = null;
/** @type {import("app/escape-layers").EscapeLayer|null} */
let builderEscapeLayer = null;

/**
 * Puts the shown builder on the Escape stack. Opened from Edit Tracks, Escape goes back to the
 * tracks and keeps the builder's edit. The standalone builder asks about an unsaved edit
 * first, as its Close does.
 *
 * @param {HTMLElement} builder
 */
function holdBuilderEscape(builder) {
    builderEscapeLayer?.release();
    const inline = document.getElementById("et-builder-view");
    if (inline instanceof HTMLElement && inline.contains(builder)) {
        builderEscapeLayer = pushLayer({element: inline, dismiss: closeTrackPresetBuilder});
        return;
    }
    const backdrop = builder.closest("[data-track-preset-backdrop]");
    builderEscapeLayer = backdrop instanceof HTMLElement
        ? pushLayer({element: backdrop, dismiss: () => void requestCloseTrackPresetBuilder(builder)})
        : null;
}

function closeBuilderMenu(root) {
    menuEscapeLayer?.release();
    menuEscapeLayer = null;
    root.querySelectorAll("[data-track-preset-menu]").forEach((menu) => {
        menu.hidden = true;
    });
    root.querySelectorAll("[data-track-preset-menu-toggle]").forEach((toggle) => {
        toggle.setAttribute("aria-expanded", "false");
    });
}

/**
 * Shows the builder's settings, its export or its import, and focuses the first control of
 * the view it shows.
 * @param {HTMLElement} root
 * @param {"default"|"export"|"import"} view
 */
function setBuilderView(root, view) {
    root.setAttribute("data-view", view);
    const box = view === "default" ? null : root.querySelector(`.tpb-io[data-tpb-view="${view}"] textarea`);
    if (box instanceof HTMLTextAreaElement) {
        box.focus();
        // Focus can scroll a long export to its caret, so it opens at the top.
        box.setSelectionRange(0, 0);
        box.scrollTop = 0;
    }
}

function syncBuilderMenuState(root) {
    const enabled = presetId(root) > 0;
    root.querySelectorAll("[data-track-preset-action='duplicate'], [data-track-preset-action='rename'], [data-track-preset-action='delete']").forEach((button) => {
        if (button instanceof HTMLButtonElement) {
            button.disabled = !enabled;
        }
    });
}

/**
 * Shows a preset that has just been saved in the builder's own preset picker.
 *
 * The picker's options were rendered with the builder, so a preset saved since is not among
 * them. setOptions() notifies no subscriber, so selecting it here does not reload the builder.
 * A `description` of null leaves the option's description as it is, as a rename does.
 * @param {HTMLElement} root @param {string} id @param {string} name
 * @param {boolean|null} [removesTracks] @param {string|null} [description]
 */
function selectSavedPreset(root, id, name, removesTracks = null, description = null) {
    const selector = getComboboxFromElement(root.querySelector("#track-preset-selector"));
    const held = selector?.getOptions().find((option) => option.value === id);
    const option = withDescription({...held, value: id, label: name}, description);
    upsertComboboxOption(
        selector,
        // A rename says nothing of the settings, so the badge stays as it is.
        removesTracks === null ? option : withRemovesTracks(option, removesTracks),
        {select: true, pinnedLeading: 1}, // "New preset" stays at the top
    );
}

/**
 * Reads a JSON body without letting a body that is not JSON look like a transport fault.
 *
 * A failing endpoint can answer with an HTML error page, and `response.json()` throwing on
 * that would report a network error for a request that arrived and failed on the server.
 */
async function readJsonBody(response) {
    try {
        return await response.json();
    } catch {
        return null;
    }
}

function jsonRequest(url, method, payload = {}) {
    const token = csrfToken();
    return fetch(url, {
        method,
        credentials: "same-origin",
        headers: {"Content-Type": "application/json", ...csrfHeaders(token)},
        body: JSON.stringify({...payload, _csrf: token}),
    });
}

/**
 * A picker option with the description a save stored, or as it is when the description is not
 * known. An empty description stays on the option, because an upsert merges the option into the
 * one listed and would keep the old text, and the picker draws no second line for it. The option
 * is marked as a preset's, so the preset descriptions setting decides whether the line shows.
 * @template {{description?: string, presetDescription?: "toolbar"|"menu"}} T
 * @param {T} option @param {string|null} description
 * @returns {T}
 */
export function withDescription(option, description) {
    return description === null ? option : {...option, description, presetDescription: "menu"};
}

/**
 * Announces a saved or renamed preset by name, which every listener shows.
 *
 * @param {string|number} id @param {string} name
 * @param {{settings?: boolean, key?: string, removesTracks?: boolean|null, description?: string|null}} [saved] whether the settings
 *     were stored, the key the preset was applied under before its first save, and whether it
 *     removes tracks and its description, where the save said so. A description of null is not
 *     known, as after a rename, and is left out.
 */
function announceSaved(id, name, {settings = false, key = "", removesTracks = null, description = null} = {}) {
    document.dispatchEvent(new CustomEvent("track-preset-saved", {
        detail: {preset_id: Number(id), preset_name: name, settings_saved: settings, draft_key: key, removes_tracks: removesTracks, ...(description === null ? {} : {description})},
    }));
}

/**
 * Saves the builder's preset, with the button that asked showing busy.
 * @param {HTMLElement} root
 * @param {string} [busySelector] the button that shows busy, Save unless Save & Close asked
 */
async function saveTrackPreset(root, busySelector = "[data-track-preset-save]") {
    const id = presetId(root);
    const name = String(root.querySelector("#track-preset-name")?.value || "").trim();
    const form = root.querySelector("#track-preset-form");
    if (name === "") {
        setStatus("Enter a preset name.", true);
        root.querySelector("#track-preset-name")?.focus();
        return;
    }
    if (!(form instanceof HTMLFormElement)) {
        return;
    }
    const description = presetDescription(root);
    const body = new FormData(form);
    body.append("preset_name", name);
    body.append("preset_description", description);
    const saveButton = root.querySelector(busySelector);
    const endBusy = saveButton instanceof HTMLButtonElement ? beginDelayedButtonBusy(saveButton) : () => {};
    // The builder stays open through the save, so it records what was sent, and an edit
    // made while the save is in flight stays unsaved.
    const sent = builderSnapshot(root);
    setStatus("Saving…");
    const response = await requestJson(id > 0 ? `${PRESETS_URL}/${encodeURIComponent(String(id))}` : PRESETS_URL, {form: body});
    try {
        const payload = response.data;
        if (!response.ok || !payload?.ok) {
            setStatus(extractErrorMessage(payload, `Unable to save the preset (HTTP ${response.status}).`), true);
            return;
        }
        const savedId = String(payload?.data?.preset_id || id);
        const savedDescription = typeof payload?.data?.description === "string" ? payload.data.description : description;
        savedSnapshots.set(root, sent);
        setStatus(builderIsDirty(root) ? "" : "Preset saved.");
        if (savedId !== "0") {
            // Saving again updates this preset rather than creating a second one.
            root.setAttribute("data-preset-id", savedId);
            selectSavedPreset(root, savedId, name, payload?.data?.removes_tracks === true, savedDescription);
        }
        announceSaved(savedId, name, {settings: true, key: draftKey(root), removesTracks: payload?.data?.removes_tracks === true, description: savedDescription});
        delete root.dataset.draftKey;
        syncAppliedMarks(root);
        syncBuilderMenuState(root);
        if (presetDialogComplete) {
            const complete = presetDialogComplete;
            presetDialogComplete = null;
            closeTrackPresetBuilder();
            complete(Number(savedId));
        }
    } catch {
        setStatus("Network error saving the preset.", true);
    } finally {
        endBusy();
        refreshCommit(root);
    }
}

/**
 * Saves, then closes the standalone builder or goes back to the tracks. A save that fails or
 * is refused leaves the edit unsaved, so the builder stays open showing why. A builder a
 * dialog opened closes on its own save.
 * @param {HTMLElement} root
 */
async function saveAndCloseTrackPreset(root) {
    await saveTrackPreset(root, "[data-track-preset-save-close]");
    if (root.isConnected && !builderHasSomethingToSave(root)) {
        closeTrackPresetBuilder();
    }
}

async function renameTrackPreset(root) {
    const id = presetId(root);
    if (id < 1) {
        return;
    }
    const nameInput = root.querySelector("#track-preset-name");
    const result = await confirmAsk({
        title: "Rename Tracks Preset",
        message: "The preset's settings stay as they are saved.",
        input: {label: "Preset Name"},
        okLabel: "Rename",
    });
    const name = result.inputValue.trim();
    if (!result.confirmed || name === "") {
        return;
    }
    const response = await requestJson(`${PRESETS_URL}/${encodeURIComponent(String(id))}/rename`, {json: {preset_name: name}});
    const payload = response.data;
    if (!response.ok || !payload?.ok) {
        setStatus(extractErrorMessage(payload, "Unable to rename the preset."), true);
        return;
    }
    try {
        if (nameInput instanceof HTMLInputElement) {
            nameInput.value = name;
        }
        selectSavedPreset(root, String(id), name);
        setStatus("Preset renamed.");
        toast.success("Tracks preset renamed.");
        announceSaved(id, name);
    } catch {
        setStatus("Network error renaming the preset.", true);
    }
}

async function duplicateTrackPreset(root) {
    const id = presetId(root);
    if (id < 1) {
        return;
    }
    const response = await requestJson(`${PRESETS_URL}/${encodeURIComponent(String(id))}/duplicate`, {json: {}});
    const payload = response.data;
    if (!response.ok || !payload?.ok) {
        setStatus(extractErrorMessage(payload, "Unable to duplicate the preset."), true);
        return;
    }
    try {
        announceSaved(payload?.data?.preset_id, String(payload?.data?.preset_name || ""), {removesTracks: payload?.data?.removes_tracks === true});
        discardTrackPresetBuilder();
        await openTrackPresetBuilder(Number(payload?.data?.preset_id || 0));
    } catch {
        setStatus("Network error duplicating the preset.", true);
    }
}

async function deleteTrackPreset(root) {
    const id = presetId(root);
    if (id < 1 || !await confirmDialog({
        title: "Delete Tracks Preset",
        message: "This deletes the preset. Files it already changed stay as they are.",
        variant: "danger",
        okLabel: "Delete",
    })) {
        return;
    }
    const response = await requestJson(`${PRESETS_URL}/${encodeURIComponent(String(id))}`, {method: "DELETE"});
    const payload = response.data;
    if (!response.ok || !payload?.ok) {
        // The server sends a reason that can be acted on, such as a schedule that uses
        // the preset, and the status code stands in where it sent nothing usable.
        const reason = extractErrorMessage(payload, `Unable to delete the preset (HTTP ${response.status}).`);
        setStatus(reason, true);
        toast.error(reason);
        return;
    }
    try {
        discardTrackPresetBuilder(true);
        document.dispatchEvent(new CustomEvent("track-preset-deleted", {detail: {preset_id: id}}));
        toast.success("Tracks preset deleted.");
    } catch {
        setStatus("Network error deleting the preset.", true);
    }
}

/**
 * The recipe the form describes, as the server validates it, or the reason it refuses it.
 * @param {HTMLElement} root
 * @param {string} verb What the caller does with the recipe, which a failure names.
 * @returns {Promise<{recipe: Record<string, unknown>, matchesSaved: boolean, removesTracks: boolean} | {error: string}>}
 */
async function validatedRecipe(root, verb) {
    const form = root.querySelector("#track-preset-form");
    if (!(form instanceof HTMLFormElement)) {
        return {error: `Unable to ${verb} the preset.`};
    }
    const body = new FormData(form);
    body.append("_preset_id", String(presetId(root)));
    const response = await requestJson(RECIPE_URL, {form: body});
    const payload = response.data;
    if (!response.ok || !payload?.ok || typeof payload?.data?.recipe !== "object") {
        return {error: extractErrorMessage(payload, `Unable to ${verb} the preset (HTTP ${response.status}).`)};
    }
    return {recipe: payload.data.recipe, matchesSaved: payload.data.matches_saved === true, removesTracks: payload.data.removes_tracks === true};
}

/**
 * Runs the preset as it stands in the form on the tracks of Edit Tracks, and goes back to
 * them. The server turns the form into a validated recipe, and Edit Tracks applies it in
 * place of the saved preset, or after its chosen presets when this one is not among them.
 */
async function applyTrackPresetToTracks(root) {
    const button = root.querySelector("[data-track-preset-apply]");
    const endBusy = button instanceof HTMLButtonElement ? beginDelayedButtonBusy(button) : () => {};
    try {
        const result = await validatedRecipe(root, "apply");
        if ("error" in result) {
            setStatus(result.error, true);
            return;
        }
        document.dispatchEvent(new CustomEvent("track-preset-apply-draft", {
            detail: {
                recipe: result.recipe,
                presetId: presetId(root),
                draftKey: draftKey(root),
                matchesSaved: result.matchesSaved,
                removesTracks: result.removesTracks,
            },
        }));
        setStatus("");
        closeTrackPresetBuilder();
    } finally {
        endBusy();
    }
}

/**
 * Shows the preset as it stands in the form as JSON, with its name, for Copy to Clipboard
 * and Download. An unsaved edit is exported too. A form the server refuses stays on the
 * settings with the reason.
 * @param {HTMLElement} root
 */
async function openTrackPresetExport(root) {
    const result = await validatedRecipe(root, "export");
    if ("error" in result) {
        setStatus(result.error, true);
        return;
    }
    const textarea = root.querySelector("#track-builder-export-textarea");
    if (textarea instanceof HTMLTextAreaElement) {
        textarea.value = JSON.stringify({
            version: 1,
            preset_type: PRESET_TYPE,
            name: String(root.querySelector("#track-preset-name")?.value || "").trim(),
            description: presetDescription(root),
            config: result.recipe,
        }, null, 2);
    }
    setBuilderView(root, "export");
}

/** Shows the import view, empty. */
function openTrackPresetImport(root) {
    resetBuilderImportFile("track");
    const textarea = root.querySelector("#track-builder-import-textarea");
    if (textarea instanceof HTMLTextAreaElement) {
        textarea.value = "";
    }
    setInlineStatus(root.querySelector("#track-builder-import-status"), "");
    setBuilderView(root, "import");
}

/**
 * Shows the shipped templates. Import saves one, or the checked ones, and Customize opens one
 * as a new preset that is not saved, after asking about an unsaved edit.
 * @param {HTMLElement} root
 */
function openTrackTemplates(root) {
    void enterTrackTemplates(root, {
        customize: async (template) => {
            if (!await mayReplaceBuilder(root, "Customizing a template discards your unsaved tracks preset changes.")) {
                return false;
            }
            try {
                const response = await jsonRequest(IMPORT_URL, "POST", {name: template.name, description: template.description, recipe: template.recipe, ...importPlace()});
                if (!response.ok) {
                    const failure = await readJsonBody(response);
                    toast.error(extractErrorMessage(failure, "Unable to open the template."));
                    return false;
                }
                const html = await response.text();
                discardTrackPresetBuilder();
                return showUnsavedBuilderHtml(html) !== null;
            } catch {
                toast.error("Unable to open the template.");
                return false;
            }
        },
        imported: (preset) => {
            const id = String(preset.preset_id);
            addSavedPreset(root, preset);
            announceSaved(id, preset.preset_name, {removesTracks: preset.removes_tracks, description: preset.description});
        },
        done: (count) => toast.success(countText(count, "preset imported.", "presets imported.")),
    });
}

/** Lists a preset in the builder's picker and leaves the choice as it is. */
function addSavedPreset(root, preset) {
    upsertComboboxOption(
        getComboboxFromElement(root.querySelector("#track-preset-selector")),
        presetMenuOption({...preset, id: preset.preset_id}),
        {pinnedLeading: 1},
    );
}

/** Where a builder on an unsaved preset opens: the dialog of its own, or Edit Tracks and its files. */
function importPlace() {
    const inline = document.getElementById("et-builder-view");
    return {
        standalone: !(inline instanceof HTMLElement),
        file_ids: inline instanceof HTMLElement ? editTracksFileIds().join(",") : "",
        hand_edits: handEditsValue(),
    };
}

/**
 * The hand edits of Edit Tracks as the result panel reads them, or an empty text outside
 * Edit Tracks or when there are none, so the result shows what Apply writes.
 * @returns {string}
 */
function handEditsValue() {
    if (!(document.getElementById("et-builder-view") instanceof HTMLElement)) {
        return "";
    }
    const edits = handEditsByStreamOrder();
    return Object.keys(edits).length > 0 ? JSON.stringify(edits) : "";
}

/**
 * Gives a builder kept in Edit Tracks the hand edits as they stand now, and draws its result
 * again when they changed while it was out of sight.
 * @param {HTMLElement} builder
 */
function syncHandEdits(builder) {
    const field = builder.querySelector("[data-tpb-hand-edits]");
    const value = handEditsValue();
    if (!(field instanceof HTMLInputElement) || field.value === value) {
        return;
    }
    field.value = value;
    if (field.form && window.htmx && typeof window.htmx.trigger === "function") {
        window.htmx.trigger(field.form, "tpb-input-pause");
    }
}

/**
 * Opens the pasted or loaded export as a new preset. The server checks it first, so a file
 * it refuses never asks about an unsaved edit. Nothing is saved until Save.
 * @param {HTMLElement} root
 */
async function importTrackPreset(root) {
    const status = root.querySelector("#track-builder-import-status");
    const textarea = root.querySelector("#track-builder-import-textarea");
    const text = textarea instanceof HTMLTextAreaElement ? textarea.value.trim() : "";
    setInlineStatus(status, "");
    if (text === "") {
        setInlineStatus(status, "Paste preset JSON first.", {tone: "error"});
        return;
    }
    const refused = builderImportTooLarge("track", text);
    if (refused !== "") {
        setInlineStatus(status, refused, {tone: "error"});
        return;
    }
    let payload;
    try {
        payload = JSON.parse(text);
    } catch {
        setInlineStatus(status, "Invalid JSON. The text could not be parsed.", {tone: "error"});
        return;
    }
    const config = payload?.config;
    if (payload?.preset_type !== PRESET_TYPE || config === null || typeof config !== "object" || Array.isArray(config)) {
        setInlineStatus(status, "This file is not a tracks preset.", {tone: "error"});
        return;
    }
    try {
        const response = await jsonRequest(IMPORT_URL, "POST", {
            name: String(payload.name || ""),
            description: typeof payload.description === "string" ? payload.description : "",
            recipe: config,
            ...importPlace(),
        });
        if (!response.ok) {
            const failure = await readJsonBody(response);
            setInlineStatus(status, extractErrorMessage(failure, `Unable to import the preset (HTTP ${response.status}).`), {tone: "error"});
            return;
        }
        const html = await response.text();
        if (!await mayReplaceBuilder(root, "Importing discards your unsaved tracks preset changes.")) {
            return;
        }
        discardTrackPresetBuilder();
        if (showUnsavedBuilderHtml(html)) {
            setStatus("Imported. Save keeps it.");
        }
    } catch {
        setInlineStatus(status, "Network error importing the preset.", {tone: "error"});
    }
}

/**
 * Posts the settings form once typing in one of its text or number fields rests. The Track
 * names template is a hidden field its template input fires `input` on. A field whose name
 * starts with `_` carries no setting. A token field posts its list through its change, so
 * typing there posts nothing.
 */
function onBuilderInput(event) {
    const target = event.target;
    if (!(target instanceof HTMLInputElement) || !["text", "number", "hidden"].includes(target.type) || target.name.startsWith("_") || target.closest(".token-field")) {
        return;
    }
    const form = target.form;
    if (!(form instanceof HTMLFormElement) || form.id !== "track-preset-form") {
        return;
    }
    if (inputPauseTimer !== null) {
        clearTimeout(inputPauseTimer);
    }
    inputPauseTimer = setTimeout(() => {
        inputPauseTimer = null;
        if (form.isConnected && window.htmx && typeof window.htmx.trigger === "function") {
            window.htmx.trigger(form, "tpb-input-pause");
        }
    }, INPUT_PAUSE_MS);
}

/**
 * Drops a pending input-pause post when the settings form changes, because the change posts
 * the whole form. The later post would replace a structural edit queued behind the change,
 * such as Exception clicked as the template loses focus, and htmx would drop that edit.
 */
function onBuilderChange(event) {
    if (inputPauseTimer === null || !(event.target instanceof Element) || event.target.closest("#track-preset-form") === null) {
        return;
    }
    clearTimeout(inputPauseTimer);
    inputPauseTimer = null;
}

/**
 * Shows the result in place of the settings, which a dialog too narrow for both holds one at a
 * time. A wider one shows both whatever this says.
 * @param {HTMLElement} root @param {boolean} shown
 */
function showBuilderResult(root, shown) {
    root.querySelector(".tpb-body")?.toggleAttribute("data-result", shown);
    root.querySelector("[data-track-preset-result]")?.setAttribute("aria-pressed", String(shown));
}

/**
 * Writes a checked radio's value onto its nearest `data-checked` holder, the body, a setting,
 * the If None Match row or the result panel. CSS reads the holder to show the track type's
 * section, the mode's controls, the choice's hint and the result list.
 */
function onBuilderRadio(event) {
    const radio = event.target;
    if (!(radio instanceof HTMLInputElement) || !radio.matches(".tpb-nav-radio, .tpb-mode-radio, .tpb-choice-radio, .tpb-result-view-radio")) {
        return;
    }
    const holder = radio.closest("[data-checked]");
    if (holder instanceof HTMLElement) {
        holder.dataset.checked = radio.value;
    }
    const root = radio.closest("#track-preset-builder");
    if (root instanceof HTMLElement && radio.classList.contains("tpb-nav-radio")) {
        showBuilderResult(root, false);
    }
}

/** The backdrop of Edit Tracks, when the page shows it. @returns {HTMLElement|null} */
function editTracksBackdrop() {
    const backdrop = document.querySelector(".modal-content.et-modal")?.closest(".modal-backdrop");
    return backdrop instanceof HTMLElement ? backdrop : null;
}

/** The control of Edit Tracks the builder was opened from. @type {HTMLElement|null} */
let editTracksOpener = null;

/**
 * Shows the builder in place of Edit Tracks, or Edit Tracks again.
 *
 * Edit Tracks is inert and unseen meanwhile rather than `hidden`, so its list keeps its scroll
 * position and it keeps its place on the Escape stack.
 * @param {boolean} shown
 */
function showBuilderInPlaceOfEditTracks(shown) {
    const inline = document.getElementById("et-builder-view");
    const backdrop = editTracksBackdrop();
    if (!(inline instanceof HTMLElement)) {
        return;
    }
    const active = document.activeElement;
    if (shown && inline.hidden) {
        // The preset menu closes before the builder comes, so its toggle stands for its items.
        editTracksOpener = active instanceof HTMLElement && backdrop?.contains(active) && !active.closest("#et-preset-menu")
            ? active
            : document.getElementById("et-preset-menu-toggle");
    }
    const returns = !shown && !inline.hidden;
    inline.hidden = !shown;
    backdrop?.classList.toggle("is-replaced", shown);
    backdrop?.toggleAttribute("inert", shown);
    if (shown) {
        const nav = inline.querySelector(".tpb-nav-radio:checked");
        if (nav instanceof HTMLElement) {
            nav.focus();
        }
    } else if (returns && editTracksOpener?.isConnected) {
        editTracksOpener.focus();
    }
}

/**
 * Closes the builder. Opened from Edit Tracks, it stays in the page unseen with its unsaved
 * changes, and opening the same preset again shows it as it was left.
 */
function closeTrackPresetBuilder(complete = true) {
    if (complete) {
        presetDialogComplete?.();
        presetDialogComplete = null;
        presetDialogBack = null;
    }
    builderEscapeLayer?.release();
    builderEscapeLayer = null;
    document.querySelectorAll("#track-preset-builder").forEach((root) => {
        if (root instanceof HTMLElement) {
            leaveTrackTemplates(root);
        }
        root.setAttribute("data-view", "default");
    });
    if (document.getElementById("et-builder-view") instanceof HTMLElement) {
        showBuilderInPlaceOfEditTracks(false);
        return;
    }
    document.getElementById("track-preset-builder-modal")?.remove();
}

/**
 * Closes the builder: its Close, its close button, a click on its backdrop and Escape come
 * here. The standalone one asks first when an edit is unsaved. Opened from Edit Tracks, the
 * builder keeps its edit, so it asks nothing.
 */
async function requestCloseTrackPresetBuilder(root) {
    if (document.getElementById("et-builder-view") === null && builderIsDirty(root) && !await confirmDialog({
        title: "Discard changes?",
        message: "Closing discards your unsaved tracks preset changes.",
        variant: "warning",
        okLabel: "Discard",
    })) {
        return;
    }
    closeTrackPresetBuilder();
}

/**
 * Says whether the builder may give way to another preset, asking first when an edit is
 * unsaved, as Close does.
 * @param {HTMLElement} root
 * @param {string} message The consequence the question states.
 * @returns {Promise<boolean>}
 */
async function mayReplaceBuilder(root, message) {
    return !builderIsDirty(root) || await confirmDialog({
        title: "Discard changes?",
        message,
        variant: "warning",
        okLabel: "Discard",
    });
}

/** Opens a new preset in place of the one shown, after asking about an unsaved edit. */
async function startNewTrackPreset(root) {
    if (!await mayReplaceBuilder(root, "Starting a new preset discards your unsaved tracks preset changes.")) {
        return;
    }
    discardTrackPresetBuilder();
    void openTrackPresetBuilder();
}

/**
 * Drops what the builder holds, after a delete or before another preset loads. Opened from
 * Edit Tracks, the builder stays in view until the next one takes its place, so Edit Tracks
 * never shows between two presets.
 */
function discardTrackPresetBuilder(complete = false) {
    const inline = document.getElementById("et-builder-view");
    const kept = keptInlineBuilder();
    if (complete || !(inline instanceof HTMLElement) || inline.hidden || !kept) {
        closeTrackPresetBuilder(complete);
        if (inline instanceof HTMLElement) {
            inline.innerHTML = "";
        }
        return;
    }
    savedSnapshots.delete(kept);
    kept.dataset.presetId = "0";
    kept.inert = true;
}

function onBuilderClick(event) {
    const target = /** @type {HTMLElement} */ (event.target);
    const root = target.closest?.("#track-preset-builder");
    const backdrop = target.closest?.("[data-track-preset-backdrop]");
    if (backdrop && target === backdrop) {
        const standalone = backdrop.querySelector("#track-preset-builder");
        if (standalone instanceof HTMLElement) {
            void requestCloseTrackPresetBuilder(standalone);
        } else {
            closeTrackPresetBuilder();
        }
        return;
    }
    if (!root) {
        return;
    }
    const toggle = target.closest("[data-track-preset-menu-toggle]");
    if (toggle) {
        const menu = root.querySelector("[data-track-preset-menu]");
        if (menu) {
            const isOpen = !menu.hidden;
            closeBuilderMenu(root);
            menu.hidden = isOpen;
            toggle.setAttribute("aria-expanded", isOpen ? "false" : "true");
            if (!isOpen) {
                // The menu controller closes any other open menu and closes this one on a click
                // outside it and its toggle. Escape closes it alone and returns focus to its
                // toggle.
                menuEscapeLayer = openMenu({
                    element: menu,
                    anchor: toggle,
                    dismiss: () => closeBuilderMenu(root),
                    returnFocus: /** @type {HTMLElement} */ (toggle),
                });
                menu.querySelector(".menu-item:not(:disabled)")?.focus();
            }
        }
        return;
    }
    const action = target.closest("[data-track-preset-action]");
    if (action instanceof HTMLButtonElement && !action.disabled) {
        closeBuilderMenu(root);
        const name = String(action.getAttribute("data-track-preset-action") || "");
        if (name === "new") {
            void startNewTrackPreset(root);
        } else if (name === "duplicate") {
            void mayReplaceBuilder(root, "Duplicating copies the saved preset and discards your unsaved tracks preset changes.")
                .then((proceed) => proceed ? duplicateTrackPreset(root) : undefined);
        } else if (name === "rename") {
            void renameTrackPreset(root);
        } else if (name === "delete") {
            void deleteTrackPreset(root);
        } else if (name === "export") {
            void openTrackPresetExport(root);
        } else if (name === "import") {
            openTrackPresetImport(root);
        } else if (name === "templates") {
            openTrackTemplates(root);
        } else if (name === "view-default") {
            setBuilderView(root, "default");
        } else if (name === "copy-export") {
            void copyBuilderExport("track");
        } else if (name === "download-export") {
            downloadBuilderExport("track");
        } else if (name === "choose-import-file") {
            chooseBuilderImportFile("track");
        } else if (name === "import-preset") {
            void importTrackPreset(root);
        }
        return;
    }
    const result = target.closest("[data-track-preset-result]");
    if (result) {
        showBuilderResult(root, result.getAttribute("aria-pressed") !== "true");
        return;
    }
    if (target.closest("[data-track-preset-close]")) {
        void requestCloseTrackPresetBuilder(root);
        return;
    }
    if (target.closest("[data-track-preset-dialog-back]")) {
        void backFromTrackPresetBuilder(root);
        return;
    }
    if (target.closest("[data-track-preset-back]")) {
        closeTrackPresetBuilder();
        return;
    }
    if (target.closest("[data-track-preset-save]")) {
        void saveTrackPreset(root);
        return;
    }
    if (target.closest("[data-track-preset-save-close]")) {
        void saveAndCloseTrackPreset(root);
        return;
    }
    const apply = target.closest("[data-track-preset-apply]");
    if (apply instanceof HTMLButtonElement && !apply.disabled) {
        void applyTrackPresetToTracks(root);
    }
}

/**
 * Empties the status line once the builder holds an unsaved edit, so it never says saved
 * over a change. A structural edit redraws its section, and typing and choosing fire input
 * and change. A redraw that settles after a failed save keeps the reason.
 */
function onBuilderEdit(event) {
    const root = event.target instanceof Element ? event.target.closest("#track-preset-builder") : null;
    const failed = document.getElementById("track-preset-builder-status")?.classList.contains("inline-status--error") === true;
    if (root instanceof HTMLElement && builderIsDirty(root) && !(failed && event.type === "htmx:afterSettle")) {
        setStatus("");
    }
}

/**
 * Opens the builder on a preset, or on a new one when `presetId` is 0.
 *
 * Opened from Edit Tracks it takes that dialog's place, reshows a builder left there with the
 * same preset, and opens a preset applied unsaved on the version the tracks use.
 */
async function openTrackPresetBuilder(presetIdToOpen = 0, action = "") {
    const anchor = document.getElementById("ctx-dialog-anchor");
    if (!anchor) {
        return false;
    }
    const inline = document.getElementById("et-builder-view");
    const kept = keptInlineBuilder();
    // A new preset left with edits is reached by New Preset alone, unless its chip names it.
    const keptAsNew = kept !== null && presetIdToOpen < 1 && builderIsDirty(kept) && appliedDraft(draftKey(kept)) === null;
    if (kept && action === "" && presetId(kept) === presetIdToOpen && (presetIdToOpen > 0 || keptAsNew)) {
        showKeptBuilder(kept);
        return true;
    }
    if (kept && !await mayReplaceBuilder(kept, "Opening another preset discards your unsaved tracks preset changes.")) {
        return false;
    }
    const draft = inline instanceof HTMLElement && action === "" ? appliedDraft(String(presetIdToOpen)) : null;
    if (draft) {
        return await openAppliedTrackPreset({preset_id: presetIdToOpen, recipe: draft}) !== null;
    }
    const query = new URLSearchParams();
    if (presetIdToOpen > 0) {
        query.set("preset_id", String(presetIdToOpen));
    }
    if (!(inline instanceof HTMLElement)) {
        query.set("standalone", "1");
    } else {
        const fileIds = editTracksFileIds();
        if (fileIds.length > 0) {
            query.set("file_ids", fileIds.join(","));
        }
        const handEdits = handEditsValue();
        if (handEdits !== "") {
            query.set("hand_edits", handEdits);
        }
    }
    const queryString = query.toString();
    try {
        // Edit Tracks posts its files and hand edits, because those of a few hundred files make
        // an address longer than the server reads, and the builder would not open.
        const response = inline instanceof HTMLElement
            ? await postForm(BUILDER_URL, query)
            : await fetch(`${BUILDER_URL}${queryString ? `?${queryString}` : ""}`, {credentials: "same-origin"});
        if (!response.ok) {
            throw new Error("builder request failed");
        }
        const builder = showBuilderHtml(await response.text());
        if (builder instanceof HTMLElement && action === "duplicate") {
            void duplicateTrackPreset(builder);
        }
        return builder instanceof HTMLElement;
    } catch {
        dropFailedBuilder();
        return false;
    }
}

/**
 * The builder opened from Edit Tracks as a reload needs it, or null when there is none to keep.
 * A builder out of sight with nothing unsaved is none.
 */
function heldTrackPresetBuilder() {
    const root = keptInlineBuilder();
    const shown = document.getElementById("et-builder-view")?.hidden === false;
    const form = root?.querySelector("#track-preset-form");
    if (!root || root.inert || !(form instanceof HTMLFormElement) || (!shown && !builderIsDirty(root))) {
        return null;
    }
    return {
        presetId: presetId(root),
        name: String(root.querySelector("#track-preset-name")?.value || ""),
        description: String(root.querySelector("#track-preset-description")?.value || ""),
        fields: [...new FormData(form)].filter(([key]) => !key.startsWith("_")).map(([key, value]) => [key, String(value)]),
        draftKey: draftKey(root),
        dirty: builderIsDirty(root),
        shown,
        section: String(root.querySelector(".tpb-body")?.dataset.checked || ""),
        scroll: form.scrollTop,
    };
}

/**
 * Opens the builder a reload closed, with its settings as they stood.
 * @param {NonNullable<ReturnType<typeof heldTrackPresetBuilder>>} held
 * @returns {Promise<void>}
 */
async function reopenTrackPresetBuilder(held) {
    const body = new URLSearchParams(held.fields);
    body.append("_preset_id", String(held.presetId));
    body.append("_name", held.name);
    body.append("_description", held.description ?? "");
    body.append("_file_ids", editTracksFileIds().join(","));
    body.append("_hand_edits", handEditsValue());
    const response = await postForm(REOPEN_URL, body).catch(() => null);
    const builder = response?.ok ? showBuilderHtml(await response.text()) : null;
    if (!builder) {
        dropFailedBuilder();
        return;
    }
    if (held.dirty) {
        savedSnapshots.set(builder, "");
        refreshCommit(builder);
    }
    if (held.draftKey !== "") {
        builder.dataset.draftKey = held.draftKey;
    }
    const nav = builder.querySelector(`.tpb-nav-radio[value="${CSS.escape(held.section)}"]`);
    if (nav instanceof HTMLInputElement) {
        nav.click();
    }
    const form = builder.querySelector("#track-preset-form");
    if (form) {
        form.scrollTop = held.scroll;
    }
    if (!held.shown) {
        closeTrackPresetBuilder(false);
    }
}

/** Says that a builder could not open, and goes back to the tracks from the one it was to follow. */
function dropFailedBuilder() {
    if (keptInlineBuilder()?.inert === true) {
        discardTrackPresetBuilder(true);
    }
    toast.error("Unable to open the Tracks Preset Builder.");
}

/** The builder opened from Edit Tracks, shown or not. @returns {HTMLElement|null} */
function keptInlineBuilder() {
    const kept = document.querySelector("#et-builder-view #track-preset-builder");
    return kept instanceof HTMLElement ? kept : null;
}

/** Shows the builder opened from Edit Tracks again, as it was left. @param {HTMLElement} kept */
function showKeptBuilder(kept) {
    showBuilderInPlaceOfEditTracks(true);
    holdBuilderEscape(kept);
    syncHandEdits(kept);
}

/**
 * Puts in place a builder on a preset that is not saved, so leaving it asks first.
 * @param {string} html
 * @returns {HTMLElement|null}
 */
function showUnsavedBuilderHtml(html) {
    const builder = showBuilderHtml(html);
    if (builder) {
        savedSnapshots.set(builder, "");
    }
    return builder;
}

/**
 * Opens the builder on a preset applied in Edit Tracks that has never been saved: the form it
 * was applied from where that is still kept, and its recipe otherwise.
 *
 * @param {string} key @param {Record<string, unknown>|null} recipe
 */
async function openUnsavedTrackPreset(key, recipe) {
    const kept = keptInlineBuilder();
    if (kept && draftKey(kept) === key) {
        showKeptBuilder(kept);
        return;
    }
    if (!recipe || (kept && !await mayReplaceBuilder(kept, "Opening another preset discards your unsaved tracks preset changes."))) {
        return;
    }
    const builder = await openAppliedTrackPreset({name: UNSAVED_PRESET_LABEL, recipe});
    if (builder) {
        builder.dataset.draftKey = key;
    }
}

/**
 * Opens the builder inside Edit Tracks on a recipe its tracks use and nothing has saved.
 *
 * @param {{name?: string, preset_id?: number, recipe: Record<string, unknown>}} applied
 * @returns {Promise<HTMLElement|null>}
 */
async function openAppliedTrackPreset(applied) {
    try {
        const response = await jsonRequest(IMPORT_URL, "POST", {...applied, standalone: false, file_ids: editTracksFileIds().join(","), hand_edits: handEditsValue()});
        if (!response.ok) {
            throw new Error("builder request failed");
        }
        return showUnsavedBuilderHtml(await response.text());
    } catch {
        dropFailedBuilder();
        return null;
    }
}

/**
 * Puts a rendered builder in place and wires it. Opened from Edit Tracks it takes that
 * dialog's place, and elsewhere it is the only dialog.
 * @param {string} html
 * @returns {HTMLElement|null} the builder root
 */
function showBuilderHtml(html) {
    const anchor = document.getElementById("ctx-dialog-anchor");
    if (!anchor) {
        return null;
    }
    const inline = document.getElementById("et-builder-view");
    let host = anchor;
    if (inline instanceof HTMLElement) {
        inline.innerHTML = html;
        showBuilderInPlaceOfEditTracks(true);
        host = inline;
    } else {
        anchor.innerHTML = html;
    }
    if (window.htmx && typeof window.htmx.process === "function") {
        window.htmx.process(host);
    }
    initComboboxAuto();
    initTrackPresetTokens(host);
    const builder = host.querySelector("#track-preset-builder");
    if (!(builder instanceof HTMLElement)) {
        return null;
    }
    mountBuilder(builder);
    holdBuilderEscape(builder);
    // The standalone dialog draws Back for the opener that asked, on every preset it shows.
    const footer = document.querySelector('#track-preset-builder-modal .modal-footer[data-tpb-view="default"]');
    if (presetDialogBack && footer) {
        footer.insertAdjacentHTML("afterbegin", `<button class="btn btn--ghost" type="button" data-track-preset-dialog-back>${iconHtml("back", "button-icon")}Back</button>`);
    }

    return builder;
}

/** The files of Edit Tracks the builder's result panel can show, in their order, drawn or not. */
function editTracksFileIds() {
    return supportedFiles().map((file) => file.id).filter((id) => id !== "");
}

/**
 * Opens the preset chosen in the picker, after asking about an unsaved edit. Kept, the
 * picker goes back to the preset the builder still holds.
 * @param {HTMLElement} root
 * @param {{setValue: (value: string, silent?: boolean) => void}} selector
 * @param {number} nextId
 */
async function switchTrackPreset(root, selector, nextId) {
    if (!await mayReplaceBuilder(root, "Switching presets discards your unsaved tracks preset changes.")) {
        selector.setValue(String(presetId(root)), true);
        return;
    }
    discardTrackPresetBuilder();
    void openTrackPresetBuilder(nextId);
}

/**
 * Wires the preset menu and the preset picker of a freshly rendered builder. Save and
 * Save & Close wait for an unsaved edit while the builder shows a saved preset.
 */
function mountBuilder(root) {
    if (presetId(root) < 1) {
        root.dataset.draftKey = newUnsavedKey();
    }
    syncBuilderMenuState(root);
    syncAppliedMarks(root);
    mountTemplates(root);
    savedSnapshots.set(root, builderSnapshot(root));
    const saves = Array.from(root.querySelectorAll("[data-track-preset-save], [data-track-preset-save-close]"))
        .filter((button) => button instanceof HTMLButtonElement);
    if (saves.length > 0) {
        gateCommit(root, () => saves, () => builderHasSomethingToSave(root));
    }
    const selectorRoot = root.querySelector("#track-preset-selector");
    const selector = getComboboxFromElement(selectorRoot);
    if (selector && selectorRoot instanceof HTMLElement && selectorRoot.dataset.builderWired !== "1") {
        selectorRoot.dataset.builderWired = "1";
        selector.subscribe((value) => {
            const nextId = Number(Array.isArray(value) ? value[0] : value || 0);
            if (nextId !== presetId(root)) {
                void switchTrackPreset(root, selector, nextId);
            }
        });
    }
}

document.addEventListener("click", onBuilderClick);
document.addEventListener("input", onBuilderInput);
// Capture runs before htmx's own change handler queues the form's post.
document.addEventListener("change", onBuilderChange, true);
document.addEventListener("input", onBuilderEdit);
document.addEventListener("change", onBuilderEdit);
document.addEventListener("change", onBuilderRadio);
document.addEventListener("htmx:afterSettle", onBuilderEdit);
document.addEventListener(DRAFTS_CHANGED, () => {
    const root = document.getElementById("track-preset-builder");
    if (root instanceof HTMLElement) {
        syncAppliedMarks(root);
    }
});

// The task picker's preset bar opens this builder, and names the action rather than calling
// it inline, so the partial carries no script a Content Security Policy has to allow. The
// builder sits over Run Task, so its Back closes it and puts the cursor on Edit Presets again.
registerActions({
    "track-preset-builder.open": (el) => void openTrackPresetDialog(0, {
        onBack: () => {
            if (el instanceof HTMLElement && el.isConnected) {
                el.focus();
            }
        },
    }),
});

export {
    applyTrackPresetToTracks,
    closeTrackPresetBuilder,
    discardTrackPresetBuilder,
    heldTrackPresetBuilder,
    INPUT_PAUSE_MS,
    inlineBuilderIsDirty,
    mountBuilder,
    openTrackPresetBuilder,
    openUnsavedTrackPreset,
    reopenTrackPresetBuilder,
    syncBuilderMenuState,
};
