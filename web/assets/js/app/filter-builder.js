import {syncFilterPresetsBootstrap} from "app/bootstrap";
import {
    clearBuilderStatus,
    holdBuilderDraft,
    setBuilderView,
    showBuilderSaved,
    showPresetNotes,
    syncBuilderDeleteButton,
    syncBuilderPresetList,
    withBuilderSaveBusy,
} from "app/builder-modes";
import {loadConditionCatalog, prepareBuilderCatalog} from "app/builder-catalogs";
import {loadBuilderExport, resetBuilderImportFile} from "app/builder-io";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {extractErrorMessage, flashBuilderRow, getDefaultPresetId, isolate, SHOW_ALL_FILTER_PRESET_ID} from "app/core";
import {getCombobox} from "app/combobox";
import {
    createEmptyRule,
    createMediaSuggest,
    comparisonRuleError,
    defaultFieldForSource,
    defaultOperatorForField,
    getFieldMeta,
    getGroup,
    isNoValueOperator,
    isUnfinishedRule,
    normalizeRule,
    normalizeRuleValues,
    renderFieldOptions,
    renderOperatorOptions,
    renderSourceOptions,
    rulesWithout,
} from "app/condition-catalog";
import {createConditionRows} from "app/condition-rows";
import {
    dateTimeInputToDisplay,
    dateTimePickerHtml,
    formatDateTimeDisplay,
    formatDateTimeLocal,
    hintValues,
    lookupLabel,
    valueHint,
} from "app/condition-values";
import {confirmDialog} from "app/confirm";
import {postForm} from "app/detail-panel";
import {dom} from "app/dom";
import {applyFilterPresetAdditionalFiles} from "app/filters";
import {resetImportView, reviewImportedPreset} from "app/preset-check";
import {presetSourceFields} from "app/preset-source";
import {builderDescriptionIsDirty, descriptionFields, markBuilderDescriptionSaved, presetDescription, showBuilderDescription} from "app/preset-description";
import {presetOptions, shownPresetsFirst} from "app/preset-lists";
import {fetchTable, renderFilterPresetSelect} from "app/presets";
import {appState} from "app/state";
import {sourceIsAvailable, uniquePresetDraftName, updateBuilderSourceWarning} from "app/source-options";
import {toast} from "app/toast";

/**
 * The filter builder modal: its rows, its preset bar, and the temporary filter it can be
 * seeded from and graduate into a preset.
 *
 * It opens on a preset or on a set of ad-hoc rules, applies the rules as a temporary filter
 * or saves them as a preset, and exports, imports and deletes a preset. The rows themselves
 * come from the shared condition engine in app/condition-rows.
 */


/** Name the currently loaded preset had when the builder opened, for dirty comparison. */
let _filterBuilderOriginalName = "";

// The preset form's Additional files menu. Matching files is the stored default "", which the
// menu names by a value of its own, as the toolbar's menu does.
const ADDITIONAL_FILES_COMBO_ID = "filter-builder-additional-files-combo";
const MATCHING_FILES_OPTION = "matches";

/**
 * Shows a preset's default Also Show mode in the form, "" for Matching files.
 * @param {string} additionalFiles
 */
function fbSetAdditionalFiles(additionalFiles) {
    getCombobox(ADDITIONAL_FILES_COMBO_ID)?.setValue(additionalFiles || MATCHING_FILES_OPTION, true);
}

/**
 * The default Also Show mode the form holds, "" for Matching files.
 * @returns {string}
 */
function fbReadAdditionalFiles() {
    const value = String(getCombobox(ADDITIONAL_FILES_COMBO_ID)?.getValue() || "");
    return value === MATCHING_FILES_OPTION ? "" : value;
}

/** A change to the default is an edit the builder asks about before discarding it. */
function onFilterBuilderAdditionalFilesChange() {
    appState.filterBuilderDirty = true;
}

/**
 * True while the builder holds a draft seeded from the active temporary filter.
 *
 * Saving such a draft turns the temporary filter into a preset. Saving any other draft
 * leaves the temporary filter alone, because the two are independent.
 */
let _filterBuilderSeededFromTempFilter = false;

// --- Combobox option-array builders ---


/**
 * Field options for one source. Fields flagged `hidden` by the server (superseded
 * legacy field, which MediaTableMetadata::LEGACY_HIDDEN_FIELDS lists, stays out of the menu,
 * except when a rule already selects one, so an old preset still shows its own label.
 *
 * @param {string} source @param {string} [currentField] @returns {import('app/combobox').ComboboxOption[]}
 */

/** @param {string} source @param {string} field @returns {import('app/combobox').ComboboxOption[]} */

/** @param {string} source */
const fbGetGroupBySource = (source) => getGroup(appState.filterBuilderCatalog, source);

/** @param {string} source @param {string} field */
const fbGetFieldMeta = (source, field) => getFieldMeta(appState.filterBuilderCatalog, source, field);

/** @param {{source?: string, field?: string, operator?: string, values?: *, value?: *, id?: string}} rule */
const fbNormalizeRuleValues = normalizeRuleValues;

/** @param {{source?: string, field?: string, operator?: string, values?: *, value?: *, id?: string, enabled?: boolean, connector?: string}} rule */
const fbNormalizeRule = normalizeRule;
const fbCreateEmptyRule = createEmptyRule;

/** @param {string} [_source] @returns {string} */
const fbDefaultFieldForSource = defaultFieldForSource;

/** @param {string} source @param {string} field */
const fbDefaultOperatorForField = (source, field) => defaultOperatorForField(appState.filterBuilderCatalog, source, field);

/** @param {string} operator */
const fbIsNoValueOperator = isNoValueOperator;

/** @param {string} lookupType @param {string|number} id */
const fbLookupLabel = (lookupType, id) => lookupLabel(appState.filterLookupData, lookupType, id);

/** @param {*} meta */
const fbValueHint = valueHint;

/** @param {*} meta */
const fbHintValues = hintValues;

/** @param {*} rule @param {*} meta */
const fbDateTimePickerHtml = dateTimePickerHtml;

// The format of the value being authored in the input widget. It is fixed and exempt from
// the general.date_format setting, which is server-side only. See
// docs/CODING_STANDARDS.md "Displaying dates & times".
/** @param {Date} date */
const fbFormatDateTimeLocal = formatDateTimeLocal;

/** @param {Date} date */
const fbFormatDateTimeDisplay = formatDateTimeDisplay;

/** @param {HTMLInputElement} input */
const fbDateTimeInputToDisplay = dateTimeInputToDisplay;

/** Shared media-filter condition engine bound to the filter preset buffer. */
const filterSuggest = createMediaSuggest({
    getCatalog: () => appState.filterBuilderCatalog,
    getLookupData: () => appState.filterLookupData,
});
const filterConditionRows = createConditionRows({
    containerId: "filter-builder-rows",
    getCatalog: () => appState.filterBuilderCatalog,
    getLookupData: () => appState.filterLookupData,
    getRules: () => appState.filterBuilderRules,
    setRules: (rules) => {
        appState.filterBuilderRules = rules;
    },
    onChange: () => {
        appState.filterBuilderDirty = true;
        clearBuilderStatus("filter");
        syncFilterBuilderConditionGuide();
    },
    features: {connector: true, drag: true, fieldComparison: true},
    onRowDrawn: (row, rule, container) => {
        row.classList.toggle("is-source-unavailable", container.id === "filter-builder-rows"
            && (!sourceIsAvailable(appState.filterBuilderCatalog, rule.source)
                || (Boolean(rule.compare_to?.source)
                    && !sourceIsAvailable(appState.filterBuilderCatalog, rule.compare_to.source))));
    },
    suggest: filterSuggest,
});

const fbApplyDateTimeValue = filterConditionRows.applyDateTimeValue;
const fbRenderValueCell = filterConditionRows.renderValueCell;
const fbRenderSourceOptions = (selectedSource) => renderSourceOptions(appState.filterBuilderCatalog, selectedSource);
const fbRenderFieldOptions = (source, selectedField) => renderFieldOptions(appState.filterBuilderCatalog, source, selectedField);
const fbRenderOperatorOptions = (source, field, selectedOperator) => renderOperatorOptions(appState.filterBuilderCatalog, source, field, selectedOperator);
function renderFilterBuilderRows(targetId = "filter-builder-rows") {
    filterConditionRows.render(targetId);
    if (targetId === "filter-builder-rows") {
        syncFilterBuilderConditionGuide();
    }
    updateBuilderSourceWarning("filter", appState.filterBuilderCatalog, filterBuilderCurrentSources(),
        appState.filterBuilderRules.filter((rule) => rule?.compare_to?.source && rule.enabled !== false)
            .flatMap((rule) => [String(rule.source || ""), String(rule.compare_to.source)]));
}

/** Shows the grouping guide when the filter has multiple conditions. */
function syncFilterBuilderConditionGuide() {
    const guide = dom.filterBuilderConditionGuide();
    if (guide) {
        guide.hidden = appState.filterBuilderRules.length < 2;
    }
}

/** @returns {Set<string>} */
function filterBuilderCurrentSources() {
    return new Set(appState.filterBuilderRules
        .flatMap((rule) => [String(rule?.source || ""), String(rule?.compare_to?.source || "")])
        .filter(Boolean));
}

/** @returns {boolean} */
function validateBuilderComparisons() {
    for (const rule of appState.filterBuilderRules) {
        const error = comparisonRuleError(appState.filterBuilderCatalog, rule);
        if (error) {
            renderFilterBuilderRows();
            toast.error(error);
            const row = document.querySelector(`#filter-builder-rows .condition-row[data-rule-id="${CSS.escape(String(rule.id || ""))}"]`);
            if (row instanceof HTMLElement) {
                flashBuilderRow(row);
                row.querySelector("button, input")?.focus();
            }
            return false;
        }
    }
    return true;
}
const fbBindRowEvents = filterConditionRows.bindRowEvents;
const fbOnSourceChange = filterConditionRows.onSourceChange;
const fbOnFieldChange = filterConditionRows.onFieldChange;
const fbOnOperatorChange = filterConditionRows.onOperatorChange;
const fbOnConnectorChange = filterConditionRows.onConnectorChange;
const fbOnBoolChange = filterConditionRows.onBoolChange;
const fbRemoveRule = filterConditionRows.removeRule;
const fbAddToken = filterConditionRows.addToken;
const addFilterBuilderRow = filterConditionRows.addRule;
const fbDuplicateRule = filterConditionRows.duplicateRule;
/** @param {string} presetId */
function resolveEditableFilterPresetId(presetId) {
    const availableIds = shownPresetsFirst(appState.filterPresets)
        .map((preset) => String(preset?.id || ""))
        .filter((id) => id !== "");
    if (availableIds.length === 0) {
        return "";
    }

    const requestedId = String(presetId || "").trim();
    if (requestedId !== "" && requestedId !== SHOW_ALL_FILTER_PRESET_ID && availableIds.includes(requestedId)) {
        return requestedId;
    }

    const currentId = String(appState.currentFilterPresetId || "").trim();
    if (currentId !== "" && currentId !== SHOW_ALL_FILTER_PRESET_ID && availableIds.includes(currentId)) {
        return currentId;
    }

    return availableIds[0];
}

/** Fills the builder's preset combobox from appState. Every open path calls it. */
function fbPopulatePresetCombo() {
    const fbCombo = getCombobox("filter-builder-preset-combo");
    if (!fbCombo) {
        return;
    }
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-preset-id"));

    // The settings gate decides which preset is the default. See getDefaultPresetId().
    const opts = presetOptions(appState.filterPresets, (preset) =>
        getDefaultPresetId("ui.default_filter_preset") === String(preset.id) ? String(preset.name) + " (Default)" : String(preset.name));
    // The list keeps naming the preset the builder edits, or none for a draft.
    fbCombo.setOptions(opts, String(presetIdInput?.value || ""));
    syncBuilderPresetList("filter");
}

/**
 * The open builder's place on the Escape stack. Escape does what Close does, so an unsaved
 * edit is asked about first.
 * @type {import("app/escape-layers").EscapeLayer|null}
 */
let builderEscapeLayer = null;

/** Reveals the builder modal. Every open path calls it. */
function fbShowBuilderModal() {
    const modal = document.getElementById("filter-builder-modal");
    if (!modal) {
        return;
    }
    if (modal.hidden) {
        builderEscapeLayer = pushLayer({element: modal, dismiss: () => void closeFilterBuilder(), returnFocus: focusedOpener()});
    }
    modal.hidden = false;
    document.body.classList.add("filter-builder-open");
}

/** @param {string} presetId */
async function openFilterBuilder(presetId) {
    const modal = document.getElementById("filter-builder-modal");
    if (!modal) {
        return;
    }

    // Always reset to the default builder view.
    setBuilderView("filter", "default");

    appState.filterBuilderDirty = false;
    fbShowBuilderModal();
    if (!await prepareBuilderCatalog("filter", loadConditionCatalog)) {
        return;
    }

    fbSetSeededFromTempFilter(false);

    fbPopulatePresetCombo();

    const resolvedId = resolveEditableFilterPresetId(
        presetId || appState.currentFilterPresetId || "",
    );

    // Load the rules from the selected preset.
    fbLoadPresetIntoBuilder(resolvedId);

}

/**
 * Opens the builder in create mode seeded with the given rules, which is the route the
 * toolbar chip takes to edit a temporary filter.
 *
 * It is create mode rather than edit, because a temporary filter has no preset identity and
 * seeding an existing preset's id would let a Save overwrite that preset with the ad-hoc
 * rules. Saving the seeded draft is how a temporary filter becomes a preset.
 *
 * The draft is not marked dirty. Closing loses nothing, because the temporary filter is still
 * in the chip and the URL, so a discard prompt would say nothing.
 *
 * @param {Array<Object>} rules rules in preset-config shape, as `?temp_filters=` carries them
 */
async function openFilterBuilderWithRules(rules) {
    const modal = document.getElementById("filter-builder-modal");
    if (!modal) {
        return;
    }

    setBuilderView("filter", "default");
    appState.filterBuilderDirty = false;
    fbShowBuilderModal();
    if (!await prepareBuilderCatalog("filter", loadConditionCatalog)) {
        return;
    }

    fbSetSeededFromTempFilter(true);

    fbPopulatePresetCombo();

    const seeded = (Array.isArray(rules) ? rules : []).map(fbNormalizeRule);
    fbResetBuilderFieldsForNewPreset();
    appState.filterBuilderRules = seeded.length > 0 ? seeded : [fbCreateEmptyRule()];

    // Create mode, but the list stays usable: unlike a from-scratch draft, a seeded one costs
    // nothing to abandon, because the temporary filter still lives in the chip and the URL.
    holdBuilderDraft("filter", false);

    syncBuilderDeleteButton("filter", "create");
    clearBuilderStatus("filter");
    renderFilterBuilderRows();

}

/**
 * Mark whether the open draft came from the temporary-filter chip, and keep the "Apply"
 * action in step with it.
 *
 * Apply exists for a temporary filter alone, because applying rules without persisting them
 * means nothing for a preset draft, which exists to be saved. Every change to the
 * marker goes through here so the button cannot disagree with the mode it represents.
 *
 * @param {boolean} seeded
 */
function fbSetSeededFromTempFilter(seeded) {
    _filterBuilderSeededFromTempFilter = seeded;
    const applyBtn = document.getElementById("filter-builder-apply-btn");
    if (applyBtn) {
        applyBtn.hidden = !seeded;
    }
}

/**
 * Applies the edited rules as the temporary filter and closes. Nothing is
 * persisted: the rules live in the URL exactly as a tooltip-link click leaves them, so this
 * is the ad-hoc counterpart to Save rather than a lesser version of it. No name is
 * required precisely because there is nothing to name.
 */
async function applyFilterBuilderAsTempFilter() {
    // Commit text still sitting in a token input before serializing, as saveFilterPreset()
    // does.
    if (!fbFlushPendingTokens() || !validateBuilderComparisons()) {
        return;
    }

    // Leave out the half-built rows. The builder keeps at least one rule so there is something
    // to type into, and Save refuses such a row while Apply has no such gate. In the URL a rule
    // with no value matches no file, and this keeps the shareable URL true to what is filtering.
    const rules = rulesWithout(appState.filterBuilderRules, (rule) => !rule?.source || !rule?.field || isUnfinishedRule(rule));

    const tempFilter = await import("app/temp-filter");
    // This is the apply, so it is not silent and setTempFilterRules() owns the refetch. An
    // empty list clears the temporary filter, which is what deleting every rule means.
    tempFilter.setTempFilterRules(rules);

    fbSetSeededFromTempFilter(false);
    appState.filterBuilderDirty = false;
    // The close is forced, because the edits were applied rather than discarded and a discard
    // prompt would misstate that.
    void closeFilterBuilder(true);
}

/**
 * Clears the builder's identity fields, so a Save creates a preset rather than overwriting
 * one. "New Preset" and the seeded temporary-filter path both call it.
 */
function fbResetBuilderFieldsForNewPreset() {
    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-name"));
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-preset-id"));

    _filterBuilderOriginalName = "";
    if (nameInput) {
        nameInput.value = "";
    }
    showBuilderDescription("filter", "");
    if (presetIdInput) {
        presetIdInput.value = "";
    }
    fbSetAdditionalFiles("");
    // Blank the preset combobox, silently. It reflects a draft with no preset identity rather
    // than a choice, and firing the subscriber would load a preset back over the draft being
    // created. The setValue("") is required, because setOptions() falls back to the first
    // option when the current value matches none and the dropdown would otherwise name a real
    // preset while the draft underneath is blank.
    getCombobox("filter-builder-preset-combo")?.setValue("", true);
}

/** @param {string} presetId */
function fbLoadPresetIntoBuilder(presetId) {
    const modal = document.getElementById("filter-builder-modal");
    if (!modal) {
        return;
    }

    // Loading a preset replaces a seeded temporary-filter draft, so a later save is an
    // ordinary preset save and clears no temporary filter.
    fbSetSeededFromTempFilter(false);

    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-name"));
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-preset-id"));

    const preset = appState.filterPresets.find((p) => String(p?.id) === presetId);

    if (preset) {
        appState.filterBuilderRules = Array.isArray(preset.rules)
            ? preset.rules.map(fbNormalizeRule)
            : [];
        _filterBuilderOriginalName = String(preset.name || "");
        if (nameInput) {
            nameInput.value = _filterBuilderOriginalName;
        }
        showBuilderDescription("filter", presetDescription(preset));
        if (presetIdInput) {
            presetIdInput.value = String(preset.id || "");
        }
        fbSetAdditionalFiles(String(preset.additional_files || ""));
        // Show the preset being edited, silently. It reflects a load from code rather than a
        // choice from the list, so the subscriber does not fire and reload it. It is required
        // for the reason the blank in fbResetBuilderFieldsForNewPreset is: setOptions() falls
        // back to the first option when the current value matches none, so the dropdown would
        // name whatever sorts first while the builder edits this one.
        getCombobox("filter-builder-preset-combo")?.setValue(String(preset.id || ""), true);
    } else {
        fbResetBuilderFieldsForNewPreset();
        appState.filterBuilderRules = [fbCreateEmptyRule()];
    }

    if (appState.filterBuilderRules.length === 0) {
        appState.filterBuilderRules = [fbCreateEmptyRule()];
    }

    // Loading a preset, or the empty builder of a page with none, holds no draft the person
    // started, so the list takes a choice once it lists a preset.
    holdBuilderDraft("filter", false);

    syncBuilderDeleteButton("filter", preset ? "edit" : "create");
    clearBuilderStatus("filter");
    renderFilterBuilderRows();
    appState.filterBuilderDirty = false;
}

function openFilterBuilderFromSelect() {
    void openFilterBuilder(appState.currentFilterPresetId || "");
}

/** @returns {boolean} */
function fbNameIsDirty() {
    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-name"));
    if (!nameInput) {
        return false;
    }
    return nameInput.value.trim() !== _filterBuilderOriginalName.trim();
}

/**
 * Whether the filter builder holds an edit its last load or save does not. Close, the
 * preset picker, New Preset and Duplicate ask before discarding one.
 * @returns {boolean}
 */
function filterBuilderHasUnsavedEdit() {
    return appState.filterBuilderDirty || fbNameIsDirty() || builderDescriptionIsDirty("filter");
}

/** @param {boolean} [force] */
async function closeFilterBuilder(force) {
    if (!force && filterBuilderHasUnsavedEdit()) {
        if (!await confirmDialog({
            title: "Discard changes?",
            message: "Closing discards your unsaved filter preset changes.",
            variant: "warning",
            okLabel: "Discard",
        })) {
            return;
        }
    }
    builderEscapeLayer?.release();
    builderEscapeLayer = null;
    const modal = document.getElementById("filter-builder-modal");
    if (modal) {
        modal.hidden = true;
    }
    document.body.classList.remove("filter-builder-open");
    // Closing without saving abandons the draft rather than the temporary filter, which is
    // still in the chip and the URL, so only the seeded marker is dropped.
    fbSetSeededFromTempFilter(false);
}

/** @param {string} value */
async function onFilterBuilderPresetSelectChange(value) {
    // Guard against discarding unsaved edits when another preset is picked in the combobox.
    if (filterBuilderHasUnsavedEdit()) {
        const discard = await confirmDialog({
            title: "Discard changes?",
            message: "Switching presets discards your unsaved filter preset changes.",
            variant: "warning",
            okLabel: "Discard",
        });
        if (!discard) {
            // Snap the combobox back to the preset the builder still holds.
            const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-preset-id"));
            const fbCombo = getCombobox("filter-builder-preset-combo");
            if (fbCombo && presetIdInput) {
                fbCombo.setValue(presetIdInput.value, true);
            }
            return;
        }
    }
    fbLoadPresetIntoBuilder(value);
}

function startNewFilterPreset() {
    // Remember what was selected, so Cancel restores it.
    appState.filterBuilderPreCreatePresetId = getActiveFilterBuilderPresetId() || null;

    // "New Preset" replaces the seeded draft with a blank one, as loading a preset does, so a
    // later Save is an ordinary save and clears no temporary filter, which this new preset
    // has nothing to do with.
    fbSetSeededFromTempFilter(false);

    appState.filterBuilderRules = [fbCreateEmptyRule()];
    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-name"));
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-preset-id"));
    _filterBuilderOriginalName = "";
    if (nameInput) {
        nameInput.value = "";
    }
    showBuilderDescription("filter", "");
    if (presetIdInput) {
        presetIdInput.value = "";
    }
    fbSetAdditionalFiles("");
    getCombobox("filter-builder-preset-combo")?.setValue("", true);
    holdBuilderDraft("filter", true);
    appState.filterBuilderDirty = false;
    syncBuilderDeleteButton("filter", "create");
    clearBuilderStatus("filter");
    renderFilterBuilderRows();
    if (nameInput) {
        nameInput.focus();
    }
}

/**
 * Loads portable filter rules and their default Also Show mode as a new draft.
 *
 * @param {string} name
 * @param {Array<*>} rules
 * @param {string} [additionalFiles] "" for Matching files
 * @param {string[]} [notes] what an import left out
 * @param {string} [description] what the template or the file says the preset does
 */
function loadFilterPresetDraft(name, rules, additionalFiles = "", notes = [], description = "") {
    appState.filterBuilderPreCreatePresetId = getActiveFilterBuilderPresetId() || null;
    fbSetSeededFromTempFilter(false);
    appState.filterBuilderRules = rules.map((rule) => fbNormalizeRule(rule));
    if (appState.filterBuilderRules.length === 0) {
        appState.filterBuilderRules = [fbCreateEmptyRule()];
    }

    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-name"));
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-preset-id"));
    _filterBuilderOriginalName = "";
    if (nameInput) {
        nameInput.value = uniquePresetDraftName(name, appState.filterPresets);
    }
    showBuilderDescription("filter", description, {saved: false});
    if (presetIdInput) {
        presetIdInput.value = "";
    }
    fbSetAdditionalFiles(additionalFiles);
    getCombobox("filter-builder-preset-combo")?.setValue("", true);
    holdBuilderDraft("filter", true);

    appState.filterBuilderDirty = true;
    syncBuilderDeleteButton("filter", "create");
    clearBuilderStatus("filter");
    setBuilderView("filter", "default");
    renderFilterBuilderRows();
    showPresetNotes("filter", notes);
}

/**
 * Cancels "New Preset" mode and restores the preset that was selected before it.
 */
function cancelNewFilterPreset() {
    // Releasing the draft is fbLoadPresetIntoBuilder()'s job, and every branch below either
    // routes through it or closes the modal.
    const prevId = appState.filterBuilderPreCreatePresetId;
    appState.filterBuilderPreCreatePresetId = null;

    if (prevId) {
        void openFilterBuilder(prevId);
        return;
    }
    const availableIds = shownPresetsFirst(appState.filterPresets)
        .map(p => String(/** @type {Record<string,unknown>} */ (p).id || ""))
        .filter(id => id !== "");
    if (availableIds.length > 0) {
        void openFilterBuilder(availableIds[0]);
        return;
    }
    void closeFilterBuilder();
}

/**
 * Commits text still typed into a value field as a token, before saving.
 *
 * A save can run while focus is still in the field, so without this a value typed and saved
 * straight away is lost.
 *
 * @returns {boolean} whether every text was committed
 */
function fbFlushPendingTokens() {
    const container = document.getElementById("filter-builder-rows");
    return !container || filterConditionRows.flushPendingText(container);
}

/**
 * Points the next table fetch at whichever preset the select is showing.
 *
 * The active filter preset has four homes that have to agree, which selectFilterPreset
 * covers: `#preset-id`, which is the select's own value and the canonical one, appState, the
 * bootstrap object parseBootstrap() rereads on every table swap, and `#filter-preset-id`,
 * which is the input collectRequestParams() sends. Only submitFilters() copies the canonical
 * value into that last mirror, and the builder saves and deletes by calling fetchTable()
 * directly. Without this the request carries the previous preset, which is no parameter at
 * all and therefore the whole library when that was Show All, while the select shows the new
 * one and the save looks like it did nothing.
 *
 * Call it after renderFilterPresetSelect(), which normalizes an unknown id back to the
 * default, so the mirror carries the value that survived rather than the one asked for.
 */
function fbSyncFilterPresetRequestMirror() {
    const canonical = /** @type {HTMLInputElement | null} */ (document.getElementById("preset-id"));
    const requestMirror = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-preset-id"));
    if (requestMirror) {
        requestMirror.value = String(canonical?.value || appState.currentFilterPresetId || "");
    }
}

/**
 * Saves the filter preset, with the Save button spinning for the whole round trip, which is
 * the server save, the preset list refresh and the table refetch.
 * @returns {Promise<void>}
 */
async function saveFilterPreset() {
    return withBuilderSaveBusy("filter", saveFilterPresetNow);
}

async function saveFilterPresetNow() {
    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-name"));
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-preset-id"));

    const name = nameInput ? nameInput.value.trim() : "";
    if (!name) {
        toast.warning("A preset name is required.");
        nameInput?.focus();
        return;
    }

    // Commit text still sitting in a token input before serializing.
    if (!fbFlushPendingTokens() || !validateBuilderComparisons()) {
        return;
    }

    const additionalFiles = fbReadAdditionalFiles();
    const payload = {
        name,
        rules_json: JSON.stringify(appState.filterBuilderRules),
        additional_files: additionalFiles,
        preset_id: presetIdInput?.value || "",
        ...presetSourceFields("filter"),
        ...descriptionFields("filter"),
    };
    // The table follows the saved preset's default when the save chooses another preset or
    // changes the default of the one shown.
    const shownPresetId = String(appState.currentFilterPresetId || "");
    const storedAdditionalFiles = String(appState.filterPresets.find((p) => String(p?.id) === payload.preset_id)?.additional_files || "");

    // The builder stays open through the save, so an edit made while it is in flight marks
    // the builder dirty again and is not reported as saved.
    const wasDirty = appState.filterBuilderDirty;
    appState.filterBuilderDirty = false;
    const result = await postForm("/ui/media/filter-presets/save", payload);
    if (!result.ok) {
        appState.filterBuilderDirty = appState.filterBuilderDirty || wasDirty;
        toast.error(extractErrorMessage(result, "Failed to save filter preset."));
        return;
    }

    const data = /** @type {Record<string, unknown>} */ (result.data || {});
    markBuilderDescriptionSaved("filter", payload.description ?? "");
    if (Array.isArray(data.presets)) {
        appState.filterPresets = /** @type {Record<string, unknown>[]} */ (data.presets);
    }
    if (data.saved_preset_id) {
        appState.currentFilterPresetId = String(data.saved_preset_id);
    }
    syncFilterPresetsBootstrap(data);

    // renderFilterPresetSelect() prefers the hidden input's value over appState, so it is set
    // before that call or the select reverts to the preset that was showing before this save.
    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("preset-id"));
    if (hiddenInput) {
        hiddenInput.value = appState.currentFilterPresetId;
    }

    // A draft seeded from the temporary filter has become a preset, so the temporary filter
    // is done. It is cleared before the fetch below, because leaving it on would combine the
    // same rules with the new preset and strand the chip. The clear is silent, so this stays
    // one table fetch.
    if (_filterBuilderSeededFromTempFilter) {
        fbSetSeededFromTempFilter(false);
        const tempFilter = await import("app/temp-filter");
        tempFilter.setTempFilterRules([], {silent: true});
    }

    fbAdoptSavedPreset(String(data.saved_preset_id || presetIdInput?.value || ""), name);
    if (appState.currentFilterPresetId !== shownPresetId || additionalFiles !== storedAdditionalFiles) {
        applyFilterPresetAdditionalFiles(appState.currentFilterPresetId);
    }
    renderFilterPresetSelect();
    fbSyncFilterPresetRequestMirror();
    fetchTable();
}

/**
 * Makes the preset just saved the one the open builder edits, and says it was saved.
 *
 * The builder stays open after a save. A new preset takes its id here, so the next save
 * updates it rather than creating a second one, and the draft's controls become a saved
 * preset's. The rows are not redrawn, so focus and scroll stay where they were.
 *
 * @param {string} savedId
 * @param {string} name the name the save sent
 */
function fbAdoptSavedPreset(savedId, name) {
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-preset-id"));
    _filterBuilderOriginalName = name;
    if (presetIdInput) {
        presetIdInput.value = savedId;
    }
    appState.filterBuilderPreCreatePresetId = null;

    holdBuilderDraft("filter", false);
    fbPopulatePresetCombo();
    getCombobox("filter-builder-preset-combo")?.setValue(savedId, true);
    syncBuilderDeleteButton("filter", "edit");
    if (!appState.filterBuilderDirty && !fbNameIsDirty() && !builderDescriptionIsDirty("filter")) {
        showBuilderSaved("filter");
    }
}

async function duplicateSelectedFilterPreset() {
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-preset-id"));
    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("preset-id"));
    const presetId = presetIdInput?.value || "";
    if (!presetId) {
        toast.warning("Save the current preset before duplicating.");
        return;
    }

    const result = await postForm("/ui/media/filter-presets/duplicate", {preset_id: presetId});
    if (!result.ok) {
        toast.error(extractErrorMessage(result, "Failed to duplicate."));
        return;
    }

    const data = /** @type {Record<string, unknown>} */ (result.data || {});
    if (Array.isArray(data.presets)) {
        appState.filterPresets = /** @type {Record<string, unknown>[]} */ (data.presets);
    }
    if (data.saved_preset_id) {
        appState.currentFilterPresetId = String(data.saved_preset_id);
        if (hiddenInput) {
            hiddenInput.value = appState.currentFilterPresetId;
        }
        fbLoadPresetIntoBuilder(appState.currentFilterPresetId);
    }
    syncFilterPresetsBootstrap(data);
    renderFilterPresetSelect();
}

async function deleteSelectedFilterPreset() {
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-preset-id"));
    const presetId = presetIdInput?.value || "";

    // Create mode has nothing to delete, so it cancels.
    if (!presetId) {
        cancelNewFilterPreset();
        return;
    }

    const preset = appState.filterPresets.find((p) => String(p.id) === presetId);
    const name = preset ? preset.name : presetId;
    const shownPresetId = String(appState.currentFilterPresetId || "");
    if (!await confirmDialog({
        title: "Delete Preset",
        message: `Delete filter preset "${isolate(name)}"?`,
        variant: "danger",
        okLabel: "Delete",
        detail: "A tab that uses it goes back to your default filter, or to every file when you have none, and an API search that names it is refused. This cannot be undone.",
    })) {
        return;
    }

    const result = await postForm("/ui/media/filter-presets/delete", {preset_id: presetId});
    if (!result.ok) {
        toast.error(extractErrorMessage(result, "Failed to delete."));
        return;
    }

    const data = /** @type {Record<string, unknown>} */ (result.data || {});
    if (Array.isArray(data.presets)) {
        appState.filterPresets = /** @type {Record<string, unknown>[]} */ (data.presets);
    }
    if (data.saved_preset_id) {
        appState.currentFilterPresetId = String(data.saved_preset_id);
    }
    syncFilterPresetsBootstrap(data);
    appState.filterBuilderDirty = false;
    // Load the next available preset before rendering the select, so the combobox sees the
    // right value.
    const nextId = String(data.saved_preset_id || (Array.isArray(data.presets) && data.presets.length > 0 ? (shownPresetsFirst(data.presets)[0]?.id ?? "") : ""));
    if (nextId) {
        const pageInput = /** @type {HTMLInputElement | null} */ (document.getElementById("preset-id"));
        if (pageInput) {
            pageInput.value = nextId;
        }
        appState.currentFilterPresetId = nextId;
        fbLoadPresetIntoBuilder(nextId);
    } else {
        startNewFilterPreset();
    }
    renderFilterPresetSelect();

    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("preset-id"));
    if (hiddenInput) {
        hiddenInput.value = appState.currentFilterPresetId;
    }
    if (appState.currentFilterPresetId !== shownPresetId) {
        applyFilterPresetAdditionalFiles(appState.currentFilterPresetId);
    }
    fbSyncFilterPresetRequestMirror();
    fetchTable();
}

// Export / Import.

/** @returns {string} */
function getActiveFilterBuilderPresetId() {
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-builder-preset-id"));
    return String(presetIdInput?.value || "").trim();
}

/**
 * Switches to the export view and fetches the export JSON for the loaded filter preset.
 */
async function openFilterExport() {
    const presetId = getActiveFilterBuilderPresetId();
    if (!presetId) {
        toast.warning("Save the current preset before exporting.");
        return;
    }

    setBuilderView("filter", "export");
    await loadBuilderExport("filter", () => postForm("/ui/media/filter-presets/export", {preset_id: presetId}));
}

/** Switches to the import view, clearing any earlier input. */
function openFilterImport() {
    setBuilderView("filter", "import");
    resetBuilderImportFile("filter");
    resetImportView("filter");
}

/** Review…: opens the preset file or the linked preset of the import view in the review. */
async function importFilterPreset() {
    await reviewImportedPreset("filter");
}

/**
 * The column header row above a template preview, matching the builder's own headers.
 *
 * @returns {string}
 */
function filterBuilderHeaderHtml() {
    return '<div class="condition-col-headers shared-builder-col-headers">'
        + '<span class="fbh-ctl"></span>'
        + '<span class="fbh-column">Column</span>'
        + '<span class="fbh-track">Track</span>'
        + '<span class="fbh-operator">Operator</span>'
        + '<span class="fbh-value">Value</span>'
        + '<span class="fbh-connector">And/Or</span>'
        + '<span class="fbh-actions"></span>'
        + "</div>";
}

export {
    filterBuilderHasUnsavedEdit,
    addFilterBuilderRow,
    closeFilterBuilder,
    deleteSelectedFilterPreset,
    duplicateSelectedFilterPreset,
    fbAddToken,
    fbApplyDateTimeValue,
    fbBindRowEvents,
    fbCreateEmptyRule,
    fbDateTimeInputToDisplay,
    fbDateTimePickerHtml,
    fbDefaultFieldForSource,
    fbDefaultOperatorForField,
    fbDuplicateRule,
    fbFormatDateTimeDisplay,
    fbFormatDateTimeLocal,
    fbGetFieldMeta,
    fbGetGroupBySource,
    fbHintValues,
    fbIsNoValueOperator,
    fbLoadPresetIntoBuilder,
    fbLookupLabel,
    fbNormalizeRule,
    fbNormalizeRuleValues,
    fbOnBoolChange,
    fbOnConnectorChange,
    fbOnFieldChange,
    fbPopulatePresetCombo,
    fbOnOperatorChange,
    fbOnSourceChange,
    fbRemoveRule,
    fbRenderFieldOptions,
    fbRenderOperatorOptions,
    fbRenderSourceOptions,
    fbRenderValueCell,
    fbValueHint,
    onFilterBuilderAdditionalFilesChange,
    onFilterBuilderPresetSelectChange,
    openFilterBuilder,
    openFilterBuilderFromSelect,
    openFilterBuilderWithRules,
    applyFilterBuilderAsTempFilter,
    renderFilterBuilderRows,
    resolveEditableFilterPresetId,
    saveFilterPreset,
    startNewFilterPreset,
    openFilterExport,
    openFilterImport,
    importFilterPreset,
    loadFilterPresetDraft,
    filterBuilderHeaderHtml,
};
