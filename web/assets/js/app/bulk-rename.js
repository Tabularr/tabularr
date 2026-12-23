/**
 * Previews bulk renames from rules, a name list or a metadata template.
 * The server validates the submitted plan before the worker changes files.
 */

import {requestJson} from "app/json-request";
import {setCalloutText} from "app/callout";
import {confirmDialog} from "app/confirm";
import {extractErrorMessage, isolate, setParts} from "app/core";
import {countText, formatCount} from "app/count-formatter";
import {EMPTIED_REASON, NO_NAME_REASON, computeSubtitleName, restoreSubtitleTags, numberedConflictName, conflictKey, findSidecarConflicts, diffSegments, leavesNoName, numberIndexes, replaceError, rulesFromForm, sidecarTarget, splitExtension} from "app/rename-rules";
import {applyEdits, emptyEditList, holdsASeparator, parseEditListJson, serializeEditList} from "app/rename-edits";
import {getCombobox, getComboboxFromElement, initComboboxAuto} from "app/combobox";
import {parseParts, renderFilenameTemplate, requiredKeysFor} from "app/filename-template";
import {createFilenameTemplateInput} from "app/filename-template-input";
import {createFilenameTokenBuilder} from "app/filename-token-builder";
import {beginDelayedButtonBusy} from "app/ctx-busy";
import {registerActions} from "app/actions";
import {hiddenSentence, onReason, paintHiddenLine, searchReason} from "app/hidden-line";
import {closeEditorIfDetached, closeNameEditor, initNameEditor, isEditingRow, markSkippedEdits, previewPaintedRow, refreshSelectionPreview, syncEditPanel} from "app/bulk-rename-editor";
import {openMenu} from "app/menu-controller";
import {presetDescription, withPresetDescription} from "app/preset-description";
import {describeBy} from "app/option-reason";
import {GLOBAL_READ_ONLY_REASON, isLibraryReadOnly} from "app/library-access";

/** Form field names that are not rename rules. */
const NON_RULE_FIELDS = new Set([
    "_csrf",
    "file_ids[]",
    "mode",
    "template",
    "edits",
    "name_list",
    "keep_original_extension",
    "number_conflicts",
    "preserve_subtitle_tags",
    "rename_sidecars",
    "long_names",
    "ordered_file_ids[]",
    "then_cleanup_problematic_chars",
    "then_cleanup_collapse_spaces",
    "then_normalize_diacritics",
    "then_include_extension",
]);

/**
 * Neutral display values for a control a preset omits, mirroring the partial's defaults.
 * @type {Record<string, string>}
 */
const NEUTRAL_VALUES = {
    number_start: "1",
    number_increment: "1",
    number_padding: "2",
    number_separator: "",
    number_placement: "suffix",
    case_transform: "keep",
    ext_transform: "keep",
    match_mode: "literal",
    occurrence: "all",
    remove_position: "0",
    remove_count: "0",
    cleanup_problematic_replacement: "-",
    symbol_replacement: "-",
    insert_pos: "0",
    number_pos: "0",
    remove_from: "start",
    insert_from: "start",
    number_pos_from: "start",
    number_order: "selection",
    pad_numbers_width: "2",
};

/** Each position field keyed by its id, with the name of the Count from radios beside it. */
const COUNT_FROM_BY_POSITION = {
    "br-remove-position": "remove_from",
    "br-insert-pos": "insert_from",
    "br-num-pos": "number_pos_from",
};

/** Per-dialog preset state, keyed by the form element. */
const presetStateByForm = new WeakMap();

/** The name the active mode gives each row the edits apply to, before the edits. */
const editBaseByRow = new WeakMap();

/** The names the edits apply to in the last repaint, in row order, keyed by the form element. */
const editBasesByForm = new WeakMap();

/** The repaint a direct edit scheduled and has not run yet, keyed by the form element. */
const pendingRefreshByForm = new WeakMap();

/** Rows the browser skips rendering because they are off screen. */
const offscreenRows = new WeakSet();

/** The names an off-screen row shows once it renders or the browser is idle, keyed by the row. */
const pendingNamesByRow = new WeakMap();

/**
 * The off-screen rows still waiting for their names, keyed by the form element.
 * @type {WeakMap<HTMLElement, HTMLElement[]>}
 */
const pendingRowsByForm = new WeakMap();

/** Off-screen rows painted per idle slice. */
const IDLE_PAINT_BATCH = 200;

/** The route that fits preview names through the shortener the run uses. */
const FITTED_NAMES_URL = "/partials/ctx-dialog/bulk-rename/fitted-names";

/** How long typing pauses before the names not fitted yet are asked for. */
const FIT_REQUEST_DELAY_MS = 250;

/**
 * The route that reads the library fields a template names for the dialog's files. The dialog
 * holds every field for its first file alone, because every field of 1,000 files takes seconds.
 */
const FIELD_VALUES_URL = "/partials/ctx-dialog/bulk-rename/field-values";

/**
 * The fitted names each dialog knows, keyed by the form element. `signature` is the Long Name Handling
 * choice and the sidecar toggle the answers hold for, and a change to either drops them.
 * @typedef {{fitted: string, refusal: string}} FitAnswer
 * @typedef {{signature: string, answers: Map<string, FitAnswer>, asked: Set<string>, queued: Array<{id: number, name: string}>, timer: ReturnType<typeof setTimeout>|null, reason: string}} FitState
 * @type {WeakMap<HTMLElement, FitState>}
 */
const fitStateByForm = new WeakMap();

/**
 * What a row's new name says on hover: the name asked for when it was shortened, or why it
 * was refused. Keyed by the row.
 * @type {WeakMap<HTMLElement, string>}
 */
const fitNoteByRow = new WeakMap();

/**
 * The values of a form when the server refused its launch, keyed by the form, which the status
 * line keeps the refusal for.
 * @type {WeakMap<HTMLElement, string>}
 */
const refusedValuesByForm = new WeakMap();

/**
 * The values a form posts, but its CSRF token, as one string to compare.
 * @param {HTMLElement} form
 * @returns {string}
 */
function postedValues(form) {
    if (!(form instanceof HTMLFormElement)) {
        return "";
    }
    const values = new URLSearchParams();
    new FormData(form).forEach((value, name) => {
        if (name !== "_csrf" && typeof value === "string") {
            values.append(name, value);
        }
    });
    return values.toString();
}

/**
 * The status line the preview may write, or null while it holds the reason the server refused
 * the last launch.
 *
 * The server draws the dialog again with its reason in the status line, marked
 * `data-br-refusal`, and the preview runs again as the dialog opens. The reason stays until the
 * person changes what the dialog would post, the rules, the names, or the files chosen, because a
 * count of the files that would be renamed says nothing of why they were not.
 * @param {HTMLElement} root
 * @returns {HTMLElement|null}
 */
function previewStatus(root) {
    const status = root.querySelector("#br-status");
    if (!(status instanceof HTMLElement)) {
        return null;
    }
    if (status.dataset.brRefusal === undefined) {
        return status;
    }
    const form = getForm(root);
    const values = postedValues(form);
    const refused = refusedValuesByForm.get(form);
    if (refused === undefined) {
        refusedValuesByForm.set(form, values);
        return null;
    }
    if (refused === values) {
        return null;
    }
    delete status.dataset.brRefusal;
    refusedValuesByForm.delete(form);
    return status;
}

/**
 * @param {HTMLElement} root
 * @returns {HTMLElement}
 */
function getForm(root) {
    if (root instanceof HTMLElement && root.id === "bulk-rename-form") {
        return root;
    }
    const form = root.querySelector("#bulk-rename-form");
    return form instanceof HTMLElement ? form : root;
}

/**
 * Reads the rule controls into a plain object keyed by form name, skipping non-rule fields,
 * unchecked checkboxes and unchosen radios.
 * @param {HTMLElement} root
 * @returns {Record<string, string>}
 */
function readForm(root) {
    /** @type {Record<string, string>} */
    const out = {};
    root.querySelectorAll("[name]").forEach((el) => {
        const input = /** @type {HTMLInputElement|HTMLSelectElement} */ (el);
        const name = input.name;
        if (NON_RULE_FIELDS.has(name)) {
            return;
        }
        if (input instanceof HTMLInputElement && input.type === "checkbox") {
            if (input.checked) {
                out[name] = input.value || "1";
            }
        } else if (input instanceof HTMLInputElement && input.type === "radio") {
            if (input.checked) {
                out[name] = input.value;
            }
        } else {
            out[name] = input.value;
        }
    });
    return out;
}

/**
 * Parses the embedded preset JSON block.
 * @param {HTMLElement} root
 * @returns {{
 *   presets: Array<Record<string, unknown>>,
 *   lastMode: string,
 *   modes: string[],
 *   contexts: Record<string, {scope?: string|null, values?: Record<string, unknown>}>,
 *   fieldGroups: Array<Record<string, unknown>>,
 *   tokenScopes: Record<string, {label: string, required?: Array<string>, categories: Array<Record<string, unknown>>}>,
 *   subtitleNaming: {extensions: string[], words: string[], flags: string[]},
 *   extensions: string[],
 *   caseVocabulary: import("app/rename-rules").CaseVocabulary,
 *   folderNames: Record<string, string[]>,
 * }}
 */
function parsePresetData(root) {
    const empty = {presets: [], modes: [], lastMode: "current_name", contexts: {}, loadedFields: [], fieldGroups: [], tokenScopes: {}, subtitleNaming: {extensions: [], words: [], flags: []}, extensions: [], caseVocabulary: {spellings: {}, audioCodecs: [], smallWords: []}, folderNames: {}};
    const el = root.querySelector("#br-preset-data");
    if (!el) {
        return empty;
    }
    try {
        const data = JSON.parse(el.textContent || "{}");
        return {
            presets: Array.isArray(data.presets) ? data.presets : [],
            modes: Array.isArray(data.modes) ? data.modes : [],
            lastMode: data.lastMode || "current_name",
            contexts: data.contexts && typeof data.contexts === "object" ? data.contexts : {},
            loadedFields: Array.isArray(data.loadedFields) ? data.loadedFields : [],
            fieldGroups: Array.isArray(data.fieldGroups) ? data.fieldGroups : [],
            tokenScopes: data.tokenScopes && typeof data.tokenScopes === "object" ? data.tokenScopes : {},
            subtitleNaming: data.subtitleNaming || empty.subtitleNaming,
            extensions: Array.isArray(data.extensions) ? data.extensions : [],
            caseVocabulary: data.caseVocabulary || empty.caseVocabulary,
            folderNames: data.folderNames && typeof data.folderNames === "object" ? data.folderNames : {},
        };
    } catch {
        return empty;
    }
}

/**
 * @param {HTMLElement} root
 * @returns {string}
 */
function currentMode(root) {
    const input = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-mode"));
    return input?.value || "current_name";
}

/**
 * @param {HTMLElement} root
 * @returns {string[]}
 */
function nameListLines(root) {
    const value = /** @type {HTMLTextAreaElement|null} */ (root.querySelector("#br-name-list"))?.value || "";
    if (value === "") {
        return [];
    }
    const lines = value.split(/\r\n|\n|\r/);
    if (lines.at(-1) === "") {
        lines.pop();
    }
    return lines;
}

/**
 * A typed name with the extension of the file, as `TypedFileName` gives it when the rename runs. The text after
 * the last dot is an extension only where Tabularr knows it as one or the file itself has it.
 * @param {string} name
 * @param {string} original
 * @param {string[]} extensions
 * @returns {string}
 */
function nameWithOriginalExtension(name, original, extensions) {
    const [stem, typed] = splitExtension(name, false);
    const [, extension] = splitExtension(original, false);
    const isExtension = typed !== "" && [extension.slice(1).toLowerCase(), ...extensions].includes(typed.slice(1).toLowerCase());
    return (isExtension ? stem : name) + extension;
}

/**
 * @param {HTMLElement} root
 * @returns {import("app/rename-rules").RenameRules}
 */
function readThenRules(root) {
    return rulesFromForm({
        cleanup_problematic_chars: /** @type {HTMLInputElement|null} */ (root.querySelector("#br-then-problematic"))?.checked ? "1" : "",
        cleanup_collapse_spaces: /** @type {HTMLInputElement|null} */ (root.querySelector("#br-then-spaces"))?.checked ? "1" : "",
        normalize_diacritics: /** @type {HTMLInputElement|null} */ (root.querySelector("#br-then-diacritics"))?.checked ? "1" : "",
        include_extension: /** @type {HTMLInputElement|null} */ (root.querySelector("#br-then-ext"))?.checked ? "1" : "",
        cleanup_problematic_replacement: "-",
    });
}

/**
 * @param {string} original
 * @param {string} stem
 * @returns {string}
 */
function attachExtension(original, stem) {
    const dot = original.lastIndexOf(".");
    const ext = dot > 0 ? original.slice(dot) : "";
    return stem + ext;
}

/**
 * Reads the current rule set from the modal's form controls.
 * @param {HTMLElement} root
 * @returns {import("app/rename-rules").RenameRules}
 */
function readRules(root) {
    return rulesFromForm(readForm(root), presetStateByForm.get(getForm(root))?.caseVocabulary);
}

/**
 * Renders one diff into a name element, as text nodes for a `same` segment and styled spans
 * for the highlighted kind.
 *
 * Only textContent is written, because a filename can hold `&`, `'` and `<`.
 * @param {Element} target
 * @param {import("app/rename-rules").DiffSegment[]} segments
 * @param {"del"|"ins"} highlightKind
 */
function renderDiff(target, segments, highlightKind) {
    target.textContent = "";
    for (const seg of segments) {
        if (seg.kind === "del" && highlightKind !== "del") {
            continue;
        }
        if (seg.kind === "ins" && highlightKind !== "ins") {
            continue;
        }
        if (seg.kind === "same") {
            target.appendChild(document.createTextNode(seg.text));
        } else {
            const span = document.createElement("span");
            span.className = seg.kind === "del" ? "br-seg-del" : "br-seg-ins";
            span.textContent = seg.text;
            target.appendChild(span);
        }
    }
}

/**
 * Toggles each tab's dirty dot from whether its rule family is neutral.
 * @param {HTMLElement} root
 * @param {import("app/rename-rules").RenameRules} rules
 */
function updateTabDots(root, rules) {
    /** @type {Record<string, boolean>} */
    const active = {
        replace: rules.find !== "",
        add: rules.prefix !== "" || rules.suffix !== "" || rules.insertText !== "",
        remove: rules.removePosition > 0 && rules.removeCount > 0,
        number: rules.numberEnabled || rules.padNumbers,
        case: rules.caseTransform !== "keep",
        cleanup: rules.cleanupProblematicChars || rules.cleanupEmptyBrackets || rules.cleanupCollapseSpaces || rules.cleanupTrim,
        characters: rules.normalizeDiacritics || rules.replaceSymbols,
        extension: rules.extTransform !== "keep",
    };
    root.querySelectorAll(".br-families .tabs__tab").forEach((tab) => {
        const dot = tab.querySelector(".tabs__dot");
        if (dot instanceof HTMLElement) {
            dot.hidden = !active[/** @type {HTMLElement} */ (tab).dataset.tab || ""];
        }
    });
}

/**
 * What numberIndexes() reads from a preview row: its name, its folder, its modified time and
 * the season and episode the dialog rendered on it.
 * @param {HTMLElement} row
 * @returns {import("app/rename-rules").NumberingFile}
 */
function numberingFileOf(row) {
    /** @param {string|undefined} value @returns {number|null} */
    const number = (value) => (value === undefined || value === "" ? null : Number(value));
    return {
        filename: row.dataset.original || "",
        directory: row.dataset.dir || "",
        modified: number(row.dataset.modified) ?? 0,
        season: number(row.dataset.season),
        episode: number(row.dataset.episode),
    };
}

/**
 * The extension replacement input is only meaningful when the transform is "replace".
 * @param {HTMLElement} root
 * @param {import("app/rename-rules").RenameRules} rules
 */
function updateExtReplaceState(root, rules) {
    const el = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-ext-replace"));
    if (el) {
        el.disabled = rules.extTransform !== "replace";
    }
}

/**
 * The number-position input and its Count from control carry meaning only while the
 * placement is "at pos", and otherwise read as an unlabeled "0" beside the placement select.
 * They are hidden rather than disabled, so the fields still post with the form.
 * @param {HTMLElement} root
 * @param {import("app/rename-rules").RenameRules} rules
 */
function updateNumberPosState(root, rules) {
    root.querySelectorAll("#br-num-pos, #br-num-pos-from, #br-num-pos-from-label").forEach((el) => {
        /** @type {HTMLElement} */ (el).hidden = rules.numberPlacement !== "pos";
    });
}

/**
 * Occurrences has no meaning for a wildcard, which matches the whole name once, so it is
 * disabled there. The wildcard line shows under the fields then, and describes Occurrences
 * and Find, because it says why the one is off and how the other is written.
 * @param {HTMLElement} root
 * @param {import("app/rename-rules").RenameRules} rules
 */
function updateMatchState(root, rules) {
    const wildcard = rules.matchMode === "wildcard";
    getCombobox("br-occurrence")?.setDisabled(wildcard);
    const hint = root.querySelector("#br-wildcard-hint");
    if (hint instanceof HTMLElement) {
        hint.hidden = !wildcard;
        root.querySelectorAll("#br-occurrence-input, #br-find").forEach((control) => describeBy(control, hint.id, wildcard));
    }
}

/**
 * Turns a negative number typed in a position field into Count from End and the number
 * without its sign, so `-2` reads as position 2 counted from the end.
 * @param {HTMLElement} root
 * @param {EventTarget|null} target
 */
function applyNegativePosition(root, target) {
    if (!(target instanceof HTMLInputElement) || !Object.hasOwn(COUNT_FROM_BY_POSITION, target.id)) {
        return;
    }
    const value = parseInt(target.value, 10);
    if (!(value < 0)) {
        return;
    }
    target.value = String(-value);
    const name = COUNT_FROM_BY_POSITION[/** @type {keyof typeof COUNT_FROM_BY_POSITION} */ (target.id)];
    const end = root.querySelector(`input[type="radio"][name="${name}"][value="end"]`);
    if (end instanceof HTMLInputElement) {
        end.checked = true;
    }
}

/**
 * Raises the remove count to one when the position control moves and the count is still
 * zero, so choosing a position shows the character it affects. An explicit non-zero count is
 * left alone.
 * @param {HTMLElement} root
 * @param {EventTarget|null} target
 */
function activateRemoveCount(root, target) {
    const position = root.querySelector("#br-remove-position");
    const count = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-remove-count"));
    if (target === position && position instanceof HTMLInputElement && count
        && parseInt(position.value, 10) > 0 && parseInt(count.value, 10) === 0) {
        count.value = "1";
    }
}

/**
 * Keeps the master file checkbox in step with the selected rows, including the mixed state
 * for a partly selected batch.
 * @param {HTMLElement} root
 * @param {number} selectedCount
 * @param {number} rowCount
 */
function updateMasterSelection(root, selectedCount, rowCount) {
    const master = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-select-all"));
    if (!master) {
        return;
    }
    master.disabled = rowCount === 0;
    master.checked = rowCount > 0 && selectedCount === rowCount;
    master.indeterminate = selectedCount > 0 && selectedCount < rowCount;
    master.setAttribute("aria-checked", master.indeterminate ? "mixed" : master.checked ? "true" : "false");
}

/**
 * Applies the master checkbox state to every file row.
 * @param {HTMLElement} root
 */
function applyMasterSelection(root) {
    const master = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-select-all"));
    if (!master) {
        return;
    }
    root.querySelectorAll(".br-row-check").forEach((element) => {
        const checkbox = /** @type {HTMLInputElement} */ (element);
        if (!checkbox.disabled) {
            checkbox.checked = master.checked;
        }
    });
}

/**
 * Stable serialization of a rule set for dirty-comparison.
 * @param {import("app/rename-rules").RenameRules} rules
 * @returns {string}
 */
function serializeRules(rules) {
    return JSON.stringify(rules, Object.keys(rules).sort());
}

/**
 * Reflects the preset dirty dot from the current rules against the loaded snapshot.
 * @param {HTMLElement} root
 * @param {import("app/rename-rules").RenameRules} rules
 */
function updatePresetDirty(root, rules) {
    const form = getForm(root);
    const state = presetStateByForm.get(form);
    const dot = root.querySelector("#br-preset-dirty");
    if (!(dot instanceof HTMLElement)) {
        return;
    }
    if (!state || state.loadedId === "") {
        dot.hidden = true;
        return;
    }
    dot.hidden = presetSnapshot(root, rules) === state.snapshot;
}

/**
 * The part of the dialog a preset holds, serialized for the dirty comparison: the rules or
 * the template with its cleanup.
 * @param {HTMLElement} root
 * @param {import("app/rename-rules").RenameRules} [rules]
 * @returns {string}
 */
function presetSnapshot(root, rules = readRules(root)) {
    const recipe = currentMode(root) === "template" ? serializeTemplateState(root) : serializeRules(rules);
    return JSON.stringify(recipe);
}

/**
 * @param {HTMLElement} root
 * @returns {string}
 */
function serializeTemplateState(root) {
    const form = getForm(root);
    const state = presetStateByForm.get(form);
    const template = state?.templateInput ? state.templateInput.getValue() : "";
    return JSON.stringify({template, then: readThenRules(root)});
}

/**
 * Numbers list targets that collide with files that keep their names or with earlier targets, and
 * picks a number that also keeps each row's sidecar names free of them and of the folder's files. A
 * name that another file of the list gives up is free, so files that trade names get the typed ones.
 * The worker checks the full directory again when the task runs.
 * @param {string[]} directories
 * @param {string[]} originals
 * @param {string[]} newNames
 * @param {number[]} selectedIndices
 * @param {{extensions: string[], words: string[], flags: string[]}} vocabulary
 * @param {boolean} preserve
 * @param {string[][]} sidecarNames  each row's sidecars
 * @param {Record<string, string[]>} folderNames  the file names each directory holds
 */
function numberListConflicts(directories, originals, newNames, selectedIndices, vocabulary, preserve, sidecarNames, folderNames) {
    const moving = new Set(selectedIndices.filter((index) => newNames[index] !== originals[index]));
    const reserved = new Set(originals.flatMap((name, index) => moving.has(index) ? [] : [conflictKey(directories[index], name)]));
    const givenUp = new Set([...moving].flatMap((index) => [originals[index], ...sidecarNames[index].filter((name) => sidecarTarget(name, originals[index], newNames[index]) !== name)]
        .map((name) => conflictKey(directories[index], name))));
    /** @type {Map<string, Set<string>>} */
    const stayingByDirectory = new Map();
    const staying = (/** @type {string} */ directory) => {
        const known = stayingByDirectory.get(directory)
            ?? new Set((folderNames[directory] || []).filter((name) => !givenUp.has(conflictKey(directory, name))));
        stayingByDirectory.set(directory, known);
        return known;
    };
    selectedIndices.forEach((index) => {
        const requested = newNames[index];
        if (requested === originals[index]) {
            return;
        }
        const directory = directories[index];
        const own = new Set(sidecarNames[index]);
        const targets = (/** @type {string} */ name) => sidecarNames[index]
            .map((sidecar) => sidecarTarget(sidecar, originals[index], name))
            .filter((target) => !own.has(target));
        const free = (/** @type {string} */ name) => !reserved.has(conflictKey(directory, name))
            && targets(name).every((target) => !reserved.has(conflictKey(directory, target)) && !staying(directory).has(target));
        let candidate = requested;
        let number = 1;
        while (!free(candidate)) {
            candidate = numberedConflictName(requested, number, vocabulary, preserve);
            number++;
        }
        newNames[index] = candidate;
        reserved.add(conflictKey(directory, candidate));
        targets(candidate).forEach((target) => reserved.add(conflictKey(directory, target)));
    });
}

/**
 * The direct edits the dialog's `edits` field holds, or no edits when it holds none it can read.
 * @param {HTMLElement} root
 * @returns {import("app/rename-edits").RenameEditList}
 */
function readEditList(root) {
    const field = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-edits"));
    return parseEditListJson(field?.value || "").list || emptyEditList();
}

/**
 * Stores the direct edits in the dialog's `edits` field, which the form posts, and repaints.
 *
 * A deferred write repaints once per animation frame, after the frame that shows the editor's
 * own input, so a burst of keystrokes costs one repaint of the list.
 * @param {HTMLElement} root
 * @param {import("app/rename-edits").RenameEditList} list
 * @param {{defer?: boolean}} [options]
 */
function writeEditList(root, list, {defer = false} = {}) {
    const field = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-edits"));
    if (field) {
        field.value = serializeEditList(list);
    }
    if (defer) {
        scheduleRefresh(root);
    } else {
        refreshPreview(root);
    }
}

/**
 * Schedules one repaint for the next animation frame, unless one is already waiting.
 * @param {HTMLElement} root
 */
function scheduleRefresh(root) {
    const form = getForm(root);
    if (pendingRefreshByForm.has(form)) {
        return;
    }
    const run = () => {
        if (pendingRefreshByForm.get(form) === run) {
            refreshPreview(root);
        }
    };
    pendingRefreshByForm.set(form, run);
    if (typeof requestAnimationFrame === "function") {
        requestAnimationFrame(() => setTimeout(run, 0));
    } else {
        setTimeout(run, 0);
    }
}

/**
 * Runs a scheduled repaint now, as the editor does when it closes.
 * @param {HTMLElement} root
 */
function flushRefresh(root) {
    pendingRefreshByForm.get(getForm(root))?.();
}

/**
 * Replays the direct edits on one row's new name, with the reason the worker skips the file.
 *
 * A skipped file keeps its current name. The worker checks for emptied edits first and for a
 * name left starting with a dot second, and the reasons come in that order.
 * @param {string} name
 * @param {string} original
 * @param {import("app/rename-edits").RenameEditList} edits
 * @param {{extensions: string[], words: string[], flags: string[]}} vocabulary
 * @param {boolean} preserve
 * @param {import("app/rename-rules").CaseVocabulary|undefined} caseVocabulary
 * @returns {{name: string, skipped: number[], skipReason: string|null}}
 */
function editedName(name, original, edits, vocabulary, preserve, caseVocabulary) {
    const edited = applyEdits(name, edits, vocabulary, preserve, caseVocabulary);
    const skipReason = edited.empty ? EMPTIED_REASON : leavesNoName(edited.name, original) ? NO_NAME_REASON : null;
    return {name: skipReason === null ? edited.name : original, skipped: edited.skipped, skipReason};
}

/**
 * The dialog's Long Name Handling choice, which its combobox posts as `long_names`.
 * @param {HTMLElement} root
 * @returns {string}
 */
function longNamesChoice(root) {
    const value = getComboboxFromElement(root.querySelector("#br-long-names"))?.getValue();
    return typeof value === "string" ? value : "";
}

/**
 * The fit state for the dialog's current Long Name Handling choice and sidecar toggle.
 * @param {HTMLElement} root
 * @returns {FitState}
 */
function fitState(root) {
    const form = getForm(root);
    const choice = longNamesChoice(root);
    const sidecars = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-rename-sidecars"))?.checked ?? false;
    // A template's names are cut by the titles of each file's episodes, so its answers are its own.
    const signature = choice + "|" + (sidecars ? "1" : "0") + "|" + (currentMode(root) === "template" ? "template" : "");
    let state = fitStateByForm.get(form);
    if (!state || state.signature !== signature) {
        if (state?.timer) {
            clearTimeout(state.timer);
        }
        state = {signature, answers: new Map(), asked: new Set(), queued: [], timer: null, reason: state?.reason || "the new name is too long"};
        fitStateByForm.set(form, state);
    }
    return state;
}

/**
 * Puts each changed row's fitted name in place of the name asked for, as the run writes it,
 * and skips a row whose name the Long Name Handling choice refuses. A name not fitted yet shows as
 * asked, and the preview repaints once the server answers.
 * @param {HTMLElement} root
 * @param {HTMLElement[]} rows
 * @param {string[]} originals
 * @param {string[]} newNames
 * @param {boolean[]} selected
 * @param {Array<string|null>} skipReasons
 * @returns {Set<number>} the rows whose name was shortened
 */
function applyFittedNames(root, rows, originals, newNames, selected, skipReasons) {
    const state = fitState(root);
    /** @type {Set<number>} */
    const shortened = new Set();
    rows.forEach((row, index) => {
        fitNoteByRow.delete(row);
        if (!selected[index] || skipReasons[index] !== null || newNames[index] === originals[index]) {
            return;
        }
        const id = Number(row.dataset.fileId || "0");
        const key = id + "\u0000" + newNames[index];
        const answer = state.answers.get(key);
        if (!answer) {
            if (id > 0 && !state.asked.has(key)) {
                state.asked.add(key);
                state.queued.push({id, name: newNames[index]});
            }
            return;
        }
        if (answer.refusal !== "") {
            skipReasons[index] = state.reason;
            fitNoteByRow.set(row, answer.refusal);
            newNames[index] = originals[index];
            return;
        }
        if (answer.fitted !== newNames[index]) {
            fitNoteByRow.set(row, "Shortened by Long Name Handling from " + newNames[index]);
            newNames[index] = answer.fitted;
            shortened.add(index);
        }
    });
    if (state.queued.length > 0 && state.timer === null) {
        state.timer = setTimeout(() => void requestFittedNames(root, state), FIT_REQUEST_DELAY_MS);
    }
    return shortened;
}

/**
 * Asks the server to fit the queued names and repaints with the answers. A name the server
 * could not answer shows as asked, and is not asked again until the choice changes.
 * @param {HTMLElement} root
 * @param {FitState} state
 */
async function requestFittedNames(root, state) {
    state.timer = null;
    const names = state.queued;
    state.queued = [];
    // A dialog closed or switched to another choice since the names were queued needs no answer.
    if (fitStateByForm.get(getForm(root)) !== state || !getForm(root).isConnected) {
        return;
    }
    const choice = longNamesChoice(root);
    const sidecars = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-rename-sidecars"))?.checked ?? false;
    const response = await requestJson(FITTED_NAMES_URL, {
        form: new URLSearchParams({long_names: choice, rename_sidecars: sidecars ? "1" : "0", template: currentMode(root) === "template" ? "1" : "0", names: JSON.stringify(names)}),
        headers: {"HX-Request": "true"},
    });
    const data = response.ok ? /** @type {{data?: {names?: Array<{id: number, name: string, fitted: string, refusal: string}>, reason?: string}}} */ (response.data).data : undefined;
    if (typeof data?.reason === "string" && data.reason !== "") {
        state.reason = data.reason;
    }
    const answered = new Set();
    (data?.names || []).forEach((item) => {
        const key = item.id + "\u0000" + item.name;
        answered.add(key);
        state.answers.set(key, {fitted: item.fitted || item.name, refusal: item.refusal || ""});
    });
    names.forEach((item) => {
        const key = item.id + "\u0000" + item.name;
        if (!answered.has(key)) {
            state.answers.set(key, {fitted: item.name, refusal: ""});
        }
    });
    if (fitStateByForm.get(getForm(root)) === state && getForm(root).isConnected) {
        scheduleRefresh(root);
    }
}

/**
 * Says how many files the filter leaves out of the rename, and how many Hide Unchanged hides.
 *
 * @param {HTMLElement} root
 * @param {number} leftOut
 * @param {number} unchanged
 */
function paintHiddenFiles(root, leftOut, unchanged) {
    const filter = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-file-filter"))?.value || "";
    paintHiddenLine(root.querySelector("#br-hidden-line"), [
        hiddenSentence(leftOut, "file", "files", [searchReason(filter, "filter")], "and left out"),
        hiddenSentence(unchanged, "unchanged file", "unchanged files", [onReason("Hide Unchanged")]),
    ].filter((sentence) => sentence !== "").join(" "));
}

/**
 * Recomputes the preview and repaints the list, the status line, Apply, the tab dots and
 * the dirty state.
 * @param {HTMLElement} root
 */
function refreshPreview(root) {
    pendingRefreshByForm.delete(getForm(root));
    const allRows = /** @type {HTMLElement[]} */ ([...root.querySelectorAll(".br-row")]);
    const rules = readRules(root);
    const mode = currentMode(root);
    const fileFilter = (/** @type {HTMLInputElement|null} */ (root.querySelector("#br-file-filter"))?.value || "").trim().toLowerCase();

    allRows.forEach((row) => {
        const matches = (row.dataset.original || "").toLowerCase().includes(fileFilter);
        row.hidden = !matches;
        const checkbox = /** @type {HTMLInputElement|null} */ (row.querySelector(".br-row-check"));
        const orderedId = /** @type {HTMLInputElement|null} */ (row.querySelector('[name="ordered_file_ids[]"]'));
        if (checkbox) {
            checkbox.disabled = !matches;
        }
        if (orderedId) {
            orderedId.disabled = !matches;
        }
    });
    const rows = allRows.filter((row) => !row.hidden);

    updateTabDots(root, rules);
    updateExtReplaceState(root, rules);
    updateNumberPosState(root, rules);
    updateMatchState(root, rules);
    updatePresetDirty(root, rules);
    presetStateByForm.get(getForm(root))?.tokenBuilder?.refresh();

    const findError = mode === "current_name" ? replaceError(rules) : null;
    root.querySelector("#br-find")?.classList.toggle("is-invalid", findError !== null);

    if (rows.length === 0) {
        setVisibleRowCount(root, 0);
        editBasesByForm.set(getForm(root), []);
        allRows.forEach((row) => row.classList.remove("br-row--editable"));
        closeEditorIfDetached(getForm(root));
        syncEditPanel(getForm(root), readEditList(root), mode);
        updateMasterSelection(root, 0, 0);
        const status = previewStatus(root);
        if (status) {
            status.textContent = fileFilter === "" ? "No files to rename." : "No files match the filter.";
            status.classList.remove("is-error", "is-ok");
        }
        const meta = root.querySelector("#br-preview-meta");
        if (meta) {
            meta.textContent = "0 / 0 selected";
        }
        const apply = /** @type {HTMLButtonElement|null} */ (root.querySelector("#br-apply"));
        if (apply) {
            apply.disabled = true;
            apply.textContent = "Rename";
        }
        const warning = root.querySelector("#br-list-warning");
        if (warning instanceof HTMLElement) {
            warning.hidden = true;
        }
        paintHiddenFiles(root, allRows.length, 0);
        return;
    }

    const vocabulary = presetStateByForm.get(getForm(root))?.subtitleNaming || {extensions: [], words: [], flags: []};
    const caseVocabulary = presetStateByForm.get(getForm(root))?.caseVocabulary;
    const preserve = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-preserve-subtitle-tags"))?.checked ?? false;
    const originals = rows.map((r) => r.dataset.original || "");
    const directories = rows.map((r) => r.dataset.dir || "");
    const skipReasons = rows.map(() => /** @type {string|null} */ (null));
    const listLines = mode === "name_list" ? nameListLines(root) : [];
    const extensions = presetStateByForm.get(getForm(root))?.extensions || [];
    const keepOriginalExtension = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-keep-original-extension"))?.checked ?? false;
    const numberConflicts = mode === "name_list" &&
        (/** @type {HTMLInputElement|null} */ (root.querySelector("#br-number-conflicts"))?.checked ?? false);
    const listWarning = /** @type {HTMLElement|null} */ (root.querySelector("#br-list-warning"));
    const listWarningText = root.querySelector("#br-list-warning-text");
    if (listWarning && listWarningText) {
        const nameListInput = /** @type {HTMLTextAreaElement|null} */ (root.querySelector("#br-name-list"));
        listWarning.hidden = mode !== "name_list" || !nameListInput?.value.trim() || listLines.length === rows.length;
        setCalloutText(listWarningText, listWarning.hidden ? "" : "The number of new names (" + formatCount(listLines.length)
            + ") does not match the number of visible files (" + formatCount(rows.length)
            + "). Extra names are ignored; files without a name stay unchanged.");
    }

    if (mode === "template") {
        applyTemplateNames(root, rows, originals, skipReasons);
    }

    const selected = rows.map((row, index) => {
        const checkbox = /** @type {HTMLInputElement|null} */ (row.querySelector(".br-row-check"));
        if (skipReasons[index]) {
            if (checkbox) {
                checkbox.checked = false;
            }
            return false;
        }
        return checkbox?.checked ?? true;
    });
    const selectedIndices = selected.flatMap((isSelected, index) => isSelected ? [index] : []);
    const newNames = [...originals];
    const edits = readEditList(root);
    /** @type {Array<string|null>} */
    const bases = rows.map(() => null);
    if (mode === "current_name") {
        // The rows keep their order, because List mode pairs lines with rows, and only the
        // numbers follow the rules' order.
        const indexes = numberIndexes(selectedIndices.map((rowIndex) => numberingFileOf(rows[rowIndex])), rules);
        selectedIndices.forEach((rowIndex, selectedIndex) => {
            bases[rowIndex] = computeSubtitleName(originals[rowIndex], rules, indexes[selectedIndex], vocabulary, preserve);
        });
    } else if (mode === "name_list") {
        selectedIndices.forEach((index) => {
            const line = listLines[index]?.trim() || "";
            if (line !== "") {
                bases[index] = restoreSubtitleTags(keepOriginalExtension ? nameWithOriginalExtension(line, originals[index], extensions) : line, originals[index], vocabulary, preserve);
            }
        });
    } else if (mode === "edit") {
        selectedIndices.forEach((index) => { bases[index] = originals[index]; });
    } else {
        rows.forEach((row, index) => {
            if (skipReasons[index]) {
                return;
            }
            const name = row.dataset.previewName || originals[index];
            if (selected[index]) {
                bases[index] = name;
            } else {
                newNames[index] = name;
            }
        });
    }
    /** @type {number[][]} */
    const skippedEdits = rows.map(() => []);
    bases.forEach((base, index) => {
        if (base === null) {
            editBaseByRow.delete(rows[index]);
            return;
        }
        if (mode === "edit") {
            editBaseByRow.set(rows[index], base);
        } else {
            editBaseByRow.delete(rows[index]);
        }
        const edited = editedName(base, originals[index], mode === "edit" ? edits : emptyEditList(), vocabulary, preserve, caseVocabulary);
        newNames[index] = edited.name;
        skippedEdits[index] = edited.skipped;
        if (selected[index] && edited.skipReason !== null) {
            skipReasons[index] = edited.skipReason;
        }
    });
    editBasesByForm.set(getForm(root), bases.filter((base) => base !== null));
    const folderNames = presetStateByForm.get(getForm(root))?.folderNames || {};
    const sidecarNames = sidecarsOf(root, rows, originals, directories, selected);
    if (mode === "name_list" && numberConflicts) {
        numberListConflicts(directories, originals, newNames, selectedIndices, vocabulary, preserve, sidecarNames, folderNames);
    }
    const shortened = applyFittedNames(root, rows, originals, newNames, selected, skipReasons);
    const sidecars = rows.map((_, i) => selected[i] && skipReasons[i] === null && newNames[i] !== originals[i]
        ? sidecarNames[i].map((name) => ({name, target: sidecarTarget(name, originals[i], newNames[i])})).filter((move) => move.target !== move.name)
        : []);
    // A row that is not renamed keeps its name, which another file then cannot take.
    const namesAfter = rows.map((_, i) => selected[i] && skipReasons[i] === null ? newNames[i] : originals[i]);
    const collisions = findSidecarConflicts(directories, originals, namesAfter, sidecars, folderNames);
    const conflicts = new Set([...collisions.rows].filter((index) => selected[index]));
    const hideUnchangedRequested = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-hide-unchanged"))?.checked ?? false;
    const hideUnchanged = hideUnchangedRequested && (mode !== "edit" || edits.items.length > 0);
    const selectedCount = selectedIndices.length;

    updateMasterSelection(root, selectedCount, rows.length);

    let changed = 0;
    let skipped = 0;
    /** @type {HTMLElement[]} */
    const pendingRows = [];
    rows.forEach((row, i) => {
        const isSelected = selected[i];
        const skipReason = skipReasons[i];
        const isSkipped = skipReason !== null;
        if (isSkipped) {
            skipped++;
        }
        const isChanged = isSelected && newNames[i] !== originals[i];
        const isConflict = conflicts.has(i);
        if (isChanged) {
            changed++;
        }
        row.classList.toggle("br-row--changed", isChanged && !isConflict && !isSkipped);
        row.classList.toggle("br-row--shortened", shortened.has(i) && !isConflict && !isSkipped);
        row.classList.toggle("br-row--conflict", isConflict);
        row.classList.toggle("br-row--blocked", isSkipped);
        row.classList.toggle("br-row--unchanged", isSelected && !isChanged && !isConflict && !isSkipped);
        row.classList.toggle("br-row--excluded", !isSelected && !isSkipped);
        row.classList.toggle("br-row--hidden", hideUnchanged && isSelected && !isChanged && !isConflict && !isSkipped && !isEditingRow(getForm(root), row));
        row.classList.toggle("br-row--editable", mode === "edit" && bases[i] !== null);
        // The row grows by its sidecar lines now, painted or not, so the scroller's size holds.
        const sidecarLineCount = isSkipped ? 0 : sidecars[i].length;
        if (row.dataset.brSidecarLines !== String(sidecarLineCount)) {
            row.dataset.brSidecarLines = String(sidecarLineCount);
            row.style.setProperty("--br-sidecar-lines", String(sidecarLineCount));
        }
        markSkippedEdits(row, skippedEdits[i]);

        const mark = row.querySelector(".br-mark");
        if (mark) {
            mark.textContent = isSkipped ? "⚠" : !isSelected ? "" : isConflict ? "⚠" : shortened.has(i) ? "…" : isChanged ? "→" : "·";
        }

        if (offscreenRows.has(row)) {
            pendingNamesByRow.set(row, {original: originals[i], name: newNames[i], skipReason, sidecars: sidecarLines(sidecars[i], i, collisions.sidecars)});
            pendingRows.push(row);
            return;
        }
        paintRowNames(row, originals[i], newNames[i], skipReason, sidecarLines(sidecars[i], i, collisions.sidecars));
    });
    pendingRowsByForm.set(getForm(root), pendingRows);
    const shownRows = rows.filter((row) => !row.classList.contains("br-row--hidden"));
    paintHiddenFiles(root, allRows.length - rows.length, rows.length - shownRows.length);
    setVisibleRowCount(root, shownRows.length, shownRows.reduce((sum, row) => sum + Number(row.dataset.brSidecarLines || "0"), 0));
    if (pendingRows.length > 0) {
        scheduleIdlePaint(getForm(root));
    }
    root.dataset.brSkipped = String(skipped);
    allRows.forEach((row) => {
        if (row.hidden) {
            row.classList.remove("br-row--editable");
            editBaseByRow.delete(row);
        }
    });
    closeEditorIfDetached(getForm(root));
    syncEditPanel(getForm(root), edits, mode);
    refreshSelectionPreview(getForm(root));

    const status = previewStatus(root);
    const meta = root.querySelector("#br-preview-meta");
    const apply = /** @type {HTMLButtonElement|null} */ (root.querySelector("#br-apply"));
    // The server refuses a writing task while library access is read only, so Apply says why here.
    const refusal = isLibraryReadOnly() ? GLOBAL_READ_ONLY_REASON : "";
    if (apply) {
        apply.dataset.tooltip = refusal;
    }
    const conflictCount = collisions.keys.size;
    const sidecarCount = sidecars.reduce((sum, list, i) => sum + (selected[i] && skipReasons[i] === null ? list.length : 0), 0);
    const invalidLine = mode === "name_list" ? selectedIndices.find((index) => {
        const name = listLines[index]?.trim() || "";
        return name !== "" && (name === "." || name === ".." || holdsASeparator(name));
    }) : undefined;

    const skippedCount = Number(root.dataset.brSkipped || "0");
    if (meta) {
        setParts(meta, [
            formatCount(selectedCount) + " / " + formatCount(rows.length) + " selected",
            formatCount(changed) + " changed",
            shortened.size > 0 ? formatCount(shortened.size) + " shortened" : "",
            sidecarCount > 0 ? countText(sidecarCount, "sidecar", "sidecars") : "",
            skippedCount > 0 ? formatCount(skippedCount) + " skipped" : "",
            conflictCount > 0 ? countText(conflictCount, "conflict", "conflicts") : "",
        ]);
    }

    if (selectedCount === 0) {
        if (status) {
            status.textContent = "No files selected.";
            status.classList.remove("is-error", "is-ok");
        }
        if (apply) {
            apply.disabled = true;
            apply.textContent = "Rename";
        }
        return;
    }

    // A replace the engine cannot run outranks every other state. The engine previews it as a
    // replace that does nothing, so without this check the preview shows the remaining rules
    // applying, Apply stays live, and the server rejects it after a round trip.
    if (findError !== null) {
        if (status) {
            status.textContent = findError;
            status.classList.add("is-error");
            status.classList.remove("is-ok");
        }
        if (apply) {
            apply.disabled = true;
            apply.textContent = "Rename";
        }
        return;
    }

    if (invalidLine !== undefined) {
        if (status) {
            status.textContent = "Line " + (invalidLine + 1) + " must contain a filename without a path.";
            status.classList.add("is-error");
            status.classList.remove("is-ok");
        }
        if (apply) {
            apply.disabled = true;
            apply.textContent = "Rename";
        }
        return;
    }

    if (conflictCount > 0) {
        if (status) {
            status.textContent = countText(conflictCount, "name collision", "name collisions") + ". Nothing is renamed.";
            status.classList.add("is-error");
            status.classList.remove("is-ok");
        }
        if (apply) {
            apply.disabled = true;
            apply.textContent = "Rename";
        }
        return;
    }

    if (status) {
        status.classList.remove("is-error");
        if (changed === 0) {
            status.textContent = skippedCount > 0
                ? skippedCount + " skipped. No selected files will change."
                : "No selected files will change.";
            status.classList.remove("is-ok");
        } else {
            status.textContent = formatCount(changed) + " of " + formatCount(selectedCount) + " selected will be renamed."
                + (skippedCount > 0 ? " " + formatCount(skippedCount) + " skipped." : "");
            status.classList.add("is-ok");
        }
    }
    if (apply) {
        apply.disabled = changed === 0 || refusal !== "";
        apply.textContent = changed > 0 ? "Rename " + changed : "Rename";
    }
}

/**
 * Tells the list how many rows and sidecar lines show, which sizes its scroller without
 * laying out the rows.
 * @param {HTMLElement} root
 * @param {number} count
 * @param {number} [sidecarLines]
 */
function setVisibleRowCount(root, count, sidecarLines = 0) {
    const list = /** @type {HTMLElement|null} */ (root.querySelector("#bulk-rename-list"));
    const value = String(count);
    if (list && list.style.getPropertyValue("--br-visible-rows") !== value) {
        list.style.setProperty("--br-visible-rows", value);
    }
    const lines = String(sidecarLines);
    if (list && list.style.getPropertyValue("--br-visible-sidecars") !== lines) {
        list.style.setProperty("--br-visible-sidecars", lines);
    }
}

/**
 * The sidecars that follow each checked row while Rename Sidecars is on, as the server
 * listed them from the row's folder. A sidecar that is itself a checked row follows its
 * own row instead.
 * @param {HTMLElement} root
 * @param {HTMLElement[]} rows
 * @param {string[]} originals
 * @param {string[]} directories
 * @param {boolean[]} selected
 * @returns {string[][]}
 */
function sidecarsOf(root, rows, originals, directories, selected) {
    const enabled = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-rename-sidecars"))?.checked ?? false;
    const checked = new Set(rows.flatMap((_, i) => selected[i] ? [conflictKey(directories[i], originals[i])] : []));
    return rows.map((row, i) => {
        if (!enabled || !selected[i] || !row.dataset.sidecars) {
            return [];
        }
        /** @type {unknown} */
        let names = [];
        try {
            names = JSON.parse(row.dataset.sidecars);
        } catch {
            names = [];
        }
        return (Array.isArray(names) ? names : [])
            .filter((name) => typeof name === "string" && !checked.has(conflictKey(directories[i], name)));
    });
}

/**
 * The characters the row's longest sidecar line takes, its indent included.
 * @param {HTMLElement} row
 * @returns {number}
 */
function sidecarColumns(row) {
    try {
        const names = JSON.parse(row.dataset.sidecars || "[]");
        return Array.isArray(names) ? names.reduce((max, name) => Math.max(max, Array.from(String(name)).length + 2), 0) : 0;
    } catch {
        return 0;
    }
}

/**
 * One row's sidecar lines for painting, each flagged when its new name collides.
 * @param {Array<{name: string, target: string}>} moves
 * @param {number} row
 * @param {Set<string>} conflicting  colliding sidecars as `row:index`
 * @returns {Array<{name: string, target: string, conflict: boolean}>}
 */
function sidecarLines(moves, row, conflicting) {
    return moves.map((move, index) => ({...move, conflict: conflicting.has(row + ":" + index)}));
}

/**
 * Writes a row's old and new names with their diff highlights, and its sidecars as indented
 * lines under them.
 * @param {HTMLElement} row
 * @param {string} original
 * @param {string} name
 * @param {string|null} skipReason
 * @param {Array<{name: string, target: string, conflict: boolean}>} [sidecars]
 */
function paintRowNames(row, original, name, skipReason, sidecars = []) {
    pendingNamesByRow.delete(row);
    paintSidecars(row, skipReason === null ? sidecars : []);
    const oldEl = row.querySelector(".br-old-name");
    const newEl = row.querySelector(".br-new-name");
    if (newEl instanceof HTMLElement) {
        newEl.dataset.tooltip = fitNoteByRow.get(row) || "";
    }
    if (skipReason !== null) {
        if (oldEl) {
            oldEl.textContent = original;
        }
        if (newEl) {
            newEl.textContent = "Skipped: " + skipReason;
        }
        return;
    }
    const segments = diffSegments(original, name);
    if (oldEl) {
        renderDiff(oldEl, segments, "del");
    }
    if (newEl) {
        renderDiff(newEl, segments, "ins");
    }
}

/**
 * Replaces a row's sidecar lines, each the sidecar's old name over its new one.
 * @param {HTMLElement} row
 * @param {Array<{name: string, target: string, conflict: boolean}>} sidecars
 */
function paintSidecars(row, sidecars) {
    let host = row.querySelector(".br-sidecars");
    if (sidecars.length === 0) {
        host?.remove();
        return;
    }
    if (!host) {
        host = document.createElement("div");
        host.className = "br-sidecars";
        host.setAttribute("aria-label", "Sidecars");
        row.querySelector(".br-names")?.append(host);
    }
    host.replaceChildren(...sidecars.map((sidecar) => {
        const line = document.createElement("div");
        line.className = "br-sidecar" + (sidecar.conflict ? " br-sidecar--conflict" : "");
        const oldName = document.createElement("div");
        oldName.className = "br-sidecar-old";
        const newName = document.createElement("div");
        newName.className = "br-sidecar-new";
        const segments = diffSegments(sidecar.name, sidecar.target);
        renderDiff(oldName, segments, "del");
        renderDiff(newName, segments, "ins");
        line.append(oldName, newName);
        return line;
    }));
}

/**
 * Paints a row whose names a repaint left for later.
 * @param {HTMLElement} row
 */
function paintPendingRow(row) {
    const pending = pendingNamesByRow.get(row);
    if (pending) {
        paintRowNames(row, pending.original, pending.name, pending.skipReason, pending.sidecars);
    }
}

/**
 * Paints the off-screen rows a repaint skipped, a batch per idle slice, so the names a
 * screen reader or find in page reads catch up once typing stops.
 * @param {HTMLElement} form
 */
function scheduleIdlePaint(form) {
    const idle = typeof requestIdleCallback === "function"
        ? (/** @type {() => void} */ callback) => requestIdleCallback(callback)
        : (/** @type {() => void} */ callback) => setTimeout(callback, 50);
    const rows = pendingRowsByForm.get(form);
    const step = () => {
        if (pendingRowsByForm.get(form) !== rows || !rows) {
            return;
        }
        rows.splice(0, IDLE_PAINT_BATCH).forEach((row) => {
            paintPendingRow(row);
            previewPaintedRow(form, row);
        });
        if (rows.length > 0) {
            idle(step);
        }
    };
    idle(step);
}

/**
 * Renders template names onto each row and fills skipReasons in place.
 * @param {HTMLElement} root
 * @param {HTMLElement[]} rows
 * @param {string[]} originals
 * @param {Array<string|null>} skipReasons
 */
function applyTemplateNames(root, rows, originals, skipReasons) {
    const form = getForm(root);
    const state = presetStateByForm.get(form);
    const template = state?.templateInput ? state.templateInput.getValue() : "";
    const hidden = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-template"));
    if (hidden) {
        hidden.value = template;
    }
    const vocabulary = state?.subtitleNaming || {extensions: [], words: [], flags: []};
    const preserve = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-preserve-subtitle-tags"))?.checked ?? false;
    const thenRules = readThenRules(root);
    const contexts = state?.contexts || {};
    const tokenScopes = state?.tokenScopes || {};
    if (state) {
        askForFields(root, state, template);
    }
    rows.forEach((row, index) => {
        const id = row.dataset.fileId || "";
        const blob = contexts[id] || {};
        const ctx = blob.values && typeof blob.values === "object" ? blob.values : blob;
        const required = requiredKeysFor(tokenScopes, scopeOf(blob));
        if (template.trim() === "") {
            row.dataset.previewName = originals[index];
            return;
        }
        // The server marks a file whose title's only match is a search match nobody confirmed, which
        // the run leaves as it is, so the preview says why in place of a new name.
        if (typeof blob.held === "string" && blob.held !== "") {
            skipReasons[index] = blob.held;
            delete row.dataset.previewName;
            return;
        }
        const rendered = renderFilenameTemplate(template, ctx, {required});
        if (rendered.skipReason) {
            skipReasons[index] = rendered.skipReason;
            delete row.dataset.previewName;
            return;
        }
        let name = attachExtension(originals[index], rendered.stem || "");
        name = restoreSubtitleTags(name, originals[index], vocabulary, preserve);
        name = computeSubtitleName(name, thenRules, index, vocabulary, preserve);
        row.dataset.previewName = name;
    });
}

/**
 * Asks once for the values of each library field the template names that the dialog did not
 * load, and repaints when they arrive. A field asked for is not asked again, even when the
 * answer fails, so a repaint never repeats a request.
 * @param {HTMLElement} root
 * @param {{contexts: Record<string, any>, fieldsAsked: Set<string>}} state
 * @param {string} template
 */
function askForFields(root, state, template) {
    const fields = [...new Set(parseParts(template)
        .filter((part) => part.kind === "field")
        .map((part) => part.group + "." + part.field))]
        .filter((field) => !state.fieldsAsked.has(field));
    if (fields.length === 0) {
        return;
    }
    fields.forEach((field) => state.fieldsAsked.add(field));
    const ids = Object.keys(state.contexts).map(Number).filter((id) => id > 0);
    void requestJson(FIELD_VALUES_URL, {
        form: new URLSearchParams({file_ids: JSON.stringify(ids), fields: JSON.stringify(fields)}),
        headers: {"HX-Request": "true"},
    }).then((response) => {
        const values = response.ok ? /** @type {{data?: {values?: Record<string, Record<string, unknown>>}}} */ (response.data).data?.values : undefined;
        if (!values || !getForm(root).isConnected) {
            return;
        }
        Object.entries(values).forEach(([id, fileValues]) => {
            const blob = state.contexts[id];
            if (blob && typeof blob === "object") {
                Object.assign(blob.values && typeof blob.values === "object" ? blob.values : blob, fileValues);
            }
        });
        scheduleRefresh(root);
    });
}

/**
 * The token builder's view of the first selected file: the context its samples render
 * against, and the filename its sample column is headed by.
 *
 * It is null when no file carries a context, and the builder then falls back to the
 * catalog's own sample values rather than claiming a value for this file.
 *
 * @param {HTMLElement} root
 * @returns {{values: Record<string, unknown>, scope: string, filename: string}|null}
 */
function firstFileContext(root) {
    const form = getForm(root);
    const state = presetStateByForm.get(form);
    const contexts = state?.contexts || {};
    const firstRow = /** @type {HTMLElement|null} */ (root.querySelector(".br-row"));
    if (!firstRow) {
        return null;
    }
    const blob = contexts[firstRow.dataset.fileId || ""];
    if (!blob || typeof blob !== "object") {
        return null;
    }
    const values = blob.values && typeof blob.values === "object" ? blob.values : blob;
    return {values, scope: scopeOf(blob), filename: firstRow.dataset.original || ""};
}

/**
 * The token table scope the server gave a file's context, or "" when it has none.
 *
 * @param {Record<string, unknown>} blob
 * @returns {string}
 */
function scopeOf(blob) {
    return typeof blob.scope === "string" ? blob.scope : "";
}

/**
 * @param {HTMLElement} root
 * @param {string} mode
 */
function switchMode(root, mode) {
    const modes = presetStateByForm.get(getForm(root))?.modes || parsePresetData(root).modes;
    const next = modes.includes(mode) ? mode : "current_name";
    const hidden = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-mode"));
    if ((hidden?.value || "current_name") === next) {
        return;
    }
    closeNameEditor(getForm(root));
    if (hidden) {
        hidden.value = next;
    }
    root.querySelectorAll("#br-mode-switch .segmented-control__item").forEach((btn) => {
        const on = /** @type {HTMLElement} */ (btn).dataset.mode === next;
        btn.classList.toggle("is-active", on);
        btn.setAttribute("aria-pressed", on ? "true" : "false");
    });
    const current = /** @type {HTMLElement|null} */ (root.querySelector("#br-current-name"));
    const nameList = /** @type {HTMLElement|null} */ (root.querySelector("#br-name-list-panel"));
    const template = /** @type {HTMLElement|null} */ (root.querySelector("#br-template-panel"));
    if (current) {
        current.hidden = next !== "current_name";
    }
    if (nameList) {
        nameList.hidden = next !== "name_list";
    }
    if (template) {
        template.hidden = next !== "template";
    }
    const presetBar = /** @type {HTMLElement|null} */ (root.querySelector(".br-preset-bar"));
    if (presetBar) {
        presetBar.hidden = next === "name_list" || next === "edit";
    }
    const saveAsRow = /** @type {HTMLElement|null} */ (root.querySelector("#br-preset-saveas-row"));
    if (saveAsRow) {
        saveAsRow.hidden = true;
    }
    const form = getForm(root);
    const state = presetStateByForm.get(form);
    if (state) {
        state.loadedId = "";
        state.snapshot = "";
    }
    // Template opens with its drawer shut, so entering it never moves the mode switch.
    if (next !== "template") {
        state?.tokenBuilder?.close();
    }
    rebuildPresetSelect(root, state ? state.presets : parsePresetData(root).presets, "");
    updatePresetButtons(root);
    refreshPreview(root);
}

// Tabs.

/**
 * @param {HTMLElement} root
 * @param {string} tabName
 */
function switchTab(root, tabName) {
    root.querySelectorAll(".br-families .tabs__tab").forEach((tab) => {
        const on = /** @type {HTMLElement} */ (tab).dataset.tab === tabName;
        tab.classList.toggle("is-active", on);
        tab.setAttribute("aria-selected", on ? "true" : "false");
    });
    root.querySelectorAll(".br-tabpanel").forEach((panel) => {
        const on = /** @type {HTMLElement} */ (panel).dataset.panel === tabName;
        panel.classList.toggle("is-active", on);
        /** @type {HTMLElement} */ (panel).hidden = !on;
    });
}

// Presets.

/**
 * Writes a rules map keyed by form name into the controls, resetting an omitted field to
 * its neutral value, so loading a preset replaces the one before it.
 * @param {HTMLElement} root
 * @param {Record<string, unknown>} rulesMap
 */
function setControls(root, rulesMap) {
    root.querySelectorAll("[name]").forEach((el) => {
        const input = /** @type {HTMLInputElement|HTMLSelectElement} */ (el);
        const name = input.name;
        if (NON_RULE_FIELDS.has(name)) {
            return;
        }
        if (input instanceof HTMLInputElement && input.type === "checkbox") {
            const v = rulesMap[name];
            input.checked = v === true || v === "1" || v === 1 || v === "true";
        } else if (input instanceof HTMLInputElement && input.type === "radio") {
            input.checked = input.value === String(rulesMap[name] ?? NEUTRAL_VALUES[name] ?? "");
        } else {
            let v = rulesMap[name];
            if (v === undefined || v === null) {
                v = NEUTRAL_VALUES[name] ?? "";
            }
            const combo = getComboboxFromElement(input);
            if (combo) {
                combo.setValue(String(v), true);
            } else {
                input.value = String(v);
            }
        }
    });
}

/**
 * @param {HTMLElement} root
 * @param {string} id
 * @returns {Record<string, unknown>|null}
 */
function findPreset(root, id) {
    const state = presetStateByForm.get(getForm(root));
    const presets = state ? state.presets : parsePresetData(root).presets;
    return presets.find((/** @type {Record<string, unknown>} */ p) => String(p.id) === String(id)) || null;
}

/**
 * Enables or disables Save and Delete for the loaded preset. Both are off with no preset
 * loaded and for a built-in system preset.
 * @param {HTMLElement} root
 */
function updatePresetButtons(root) {
    const state = presetStateByForm.get(getForm(root));
    const loadedId = state ? state.loadedId : "";
    const preset = loadedId !== "" ? findPreset(root, loadedId) : null;
    const isSystem = preset ? Boolean(preset.is_system) : false;
    const save = /** @type {HTMLButtonElement|null} */ (root.querySelector("#br-preset-save"));
    const del = /** @type {HTMLButtonElement|null} */ (root.querySelector("#br-preset-delete"));
    if (save) {
        save.disabled = loadedId === "" || isSystem;
    }
    if (del) {
        del.disabled = loadedId === "" || isSystem;
    }
}

/**
 * Rebuilds the preset combobox options from a preset list, keeping `selectedId` selected.
 * @param {HTMLElement} root
 * @param {Array<Record<string, unknown>>} presets
 * @param {string} selectedId
 */
function rebuildPresetSelect(root, presets, selectedId) {
    const combo = getCombobox("br-preset-select");
    if (!combo) {
        return;
    }
    const mode = currentMode(root);
    const visible = presets.filter((preset) => preset.mode === mode);
    combo.setOptions([
        {value: "", label: "No Preset"},
        ...visible.map((preset) => withPresetDescription({
            value: String(preset.id),
            label: String(preset.name),
            optClass: preset.is_system ? "combobox-option--system" : "",
        }, preset)),
    ], selectedId);
}

/**
 * Loads a preset into the controls, or resets them to neutral when the id is empty.
 * @param {HTMLElement} root
 * @param {string} id
 */
function loadPreset(root, id) {
    const form = getForm(root);
    const state = presetStateByForm.get(form);
    if (!state) {
        return;
    }
    if (id === "") {
        if (currentMode(root) === "template") {
            state.templateInput?.setValue("");
            setThenControls(root, {});
        } else {
            setControls(root, {});
        }
        state.loadedId = "";
    } else {
        const preset = findPreset(root, id);
        const rulesMap = preset && preset.rules ? /** @type {Record<string, unknown>} */ (preset.rules) : {};
        if (currentMode(root) === "template") {
            state.templateInput?.setValue(String(preset?.template ?? ""));
            setThenControls(root, rulesMap);
        } else {
            setControls(root, rulesMap);
        }
        state.loadedId = id;
    }
    // Snapshot the rules just loaded, so the dirty dot lights on a later edit alone.
    state.snapshot = presetSnapshot(root);
    updatePresetButtons(root);
    refreshPreview(root);
}

/**
 * @param {HTMLElement} root
 * @param {Record<string, unknown>} rulesMap
 */
function setThenControls(root, rulesMap) {
    const map = {
        "br-then-problematic": rulesMap.cleanup_problematic_chars,
        "br-then-spaces": rulesMap.cleanup_collapse_spaces,
        "br-then-diacritics": rulesMap.normalize_diacritics,
        "br-then-ext": rulesMap.include_extension,
    };
    Object.entries(map).forEach(([id, value]) => {
        const input = /** @type {HTMLInputElement|null} */ (root.querySelector("#" + id));
        if (input) {
            input.checked = value === true || value === "1" || value === 1 || value === "true";
        }
    });
}

/**
 * Posts a form body to a preset endpoint with the session's CSRF token attached.
 * @param {HTMLElement} root
 * @param {string} url
 * @param {Record<string, string>} body
 * @param {string} buttonId
 * @returns {Promise<Record<string, unknown>>}
 */
async function postPreset(root, url, body, buttonId) {
    const button = root.querySelector("#" + buttonId);
    const endBusy = button instanceof HTMLButtonElement ? beginDelayedButtonBusy(button) : () => {};
    try {
        const response = await requestJson(url, {form: new URLSearchParams(body), headers: {"HX-Request": "true"}});
        return response.ok ? response.data : {ok: false, error: response.message};
    } finally {
        endBusy();
    }
}

/**
 * Shows a preset error in the status bar without disturbing the preview.
 * @param {HTMLElement} root
 * @param {string} message
 */
function showPresetError(root, message) {
    const status = root.querySelector("#br-status");
    if (status instanceof HTMLElement) {
        delete status.dataset.brRefusal;
        status.textContent = message;
        status.classList.add("is-error");
        status.classList.remove("is-ok");
    }
}

/**
 * Applies a successful save or delete response. It rebuilds the select, adopts the new
 * loaded id and takes a fresh snapshot, so the dirty dot clears.
 * @param {HTMLElement} root
 * @param {Record<string, unknown>} data
 * @param {string} selectedId
 */
function adoptPresetState(root, data, selectedId) {
    const form = getForm(root);
    const state = presetStateByForm.get(form);
    const presets = Array.isArray(data.presets) ? /** @type {Array<Record<string, unknown>>} */ (data.presets) : [];
    if (state) {
        state.presets = presets;
        state.loadedId = selectedId;
        state.snapshot = presetSnapshot(root);
    }
    rebuildPresetSelect(root, presets, selectedId);
    updatePresetButtons(root);
    updatePresetDirty(root, readRules(root));
}

/**
 * Opens the save popover over the loaded preset, filled with its name and description, so Save
 * writes the rules with whatever name and description the popover holds when it is confirmed.
 * @param {HTMLElement} root
 */
function savePreset(root) {
    const state = presetStateByForm.get(getForm(root));
    if (!state || state.loadedId === "" || !findPreset(root, state.loadedId)) {
        return;
    }
    const row = root.querySelector("#br-preset-saveas-row");
    const open = row instanceof HTMLElement && !row.hidden && row.dataset.overLoaded === "1";
    toggleSaveAsRow(root, !open, true);
}

/** @type {WeakMap<HTMLElement, import("app/menu-controller").MenuHandle>} */
const saveAsMenus = new WeakMap();

/**
 * Opens or closes the save popover. Save As opens it for a new preset, with an empty name, and
 * Save opens it over the loaded preset, with that preset's name, and the button that opened it
 * is the one it returns to.
 *
 * @param {HTMLElement} root
 * @param {boolean} show
 * @param {boolean} [overLoaded] whether a confirm saves over the loaded preset
 */
function toggleSaveAsRow(root, show, overLoaded = false) {
    const row = root.querySelector("#br-preset-saveas-row");
    const saveAs = /** @type {HTMLButtonElement|null} */ (root.querySelector("#br-preset-saveas"));
    const save = /** @type {HTMLButtonElement|null} */ (root.querySelector("#br-preset-save"));
    const trigger = show && overLoaded ? save : saveAs;
    const wasOverLoaded = row instanceof HTMLElement && row.dataset.overLoaded === "1";
    if (row instanceof HTMLElement) {
        row.hidden = !show;
        row.dataset.overLoaded = show && overLoaded ? "1" : "";
        // The menu controller closes the popover on an outside click, and Escape closes it
        // alone, with the rename dialog left open.
        saveAsMenus.get(row)?.release();
        saveAsMenus.delete(row);
        if (show) {
            saveAsMenus.set(row, openMenu({element: row, anchor: saveAs, dismiss: () => toggleSaveAsRow(root, false), returnFocus: trigger}));
        }
    }
    saveAs?.setAttribute("aria-expanded", show && !overLoaded ? "true" : "false");
    save?.setAttribute("aria-expanded", show && overLoaded ? "true" : "false");
    if (show) {
        const input = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-preset-name"));
        const loadedId = presetStateByForm.get(getForm(root))?.loadedId ?? "";
        const loaded = loadedId === "" ? null : findPreset(root, loadedId);
        // A new preset starts with the description of the one loaded, as Save as New in a builder keeps it.
        const description = root.querySelector("#br-preset-description");
        if (description instanceof HTMLInputElement) {
            description.value = loaded ? presetDescription(loaded) : "";
        }
        if (input) {
            input.value = overLoaded && loaded ? String(loaded.name ?? "") : "";
            input.focus();
        }
    } else if (row?.contains(document.activeElement)) {
        (wasOverLoaded ? save : saveAs)?.focus();
    }
}

/**
 * @param {HTMLElement} root
 */
async function confirmSaveAs(root) {
    const input = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-preset-name"));
    const name = (input?.value || "").trim();
    if (name === "") {
        input?.focus();
        return;
    }
    const description = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-preset-description"));
    const row = /** @type {HTMLElement|null} */ (root.querySelector("#br-preset-saveas-row"));
    const loadedId = presetStateByForm.get(getForm(root))?.loadedId ?? "";
    // Save opened the popover over the loaded preset, and Save As for a new one.
    const overLoaded = row?.dataset.overLoaded === "1" && loadedId !== "";
    const payload = await postPreset(root, "/ui/media/rename-presets/save", {
        ...(overLoaded ? {preset_id: loadedId} : {}),
        name,
        ...presetSaveBody(root),
        ...(description ? {description: description.value.trim()} : {}),
    }, "br-preset-saveas-confirm");
    if (payload.ok && payload.data) {
        const data = /** @type {Record<string, unknown>} */ (payload.data);
        const savedId = String(data.saved_preset_id ?? (overLoaded ? loadedId : ""));
        adoptPresetState(root, data, savedId);
        toggleSaveAsRow(root, false);
    } else {
        showPresetError(root, extractErrorMessage(payload, "Could not save preset."));
    }
}

/**
 * @param {HTMLElement} root
 */
async function deletePreset(root) {
    const state = presetStateByForm.get(getForm(root));
    if (!state || state.loadedId === "") {
        return;
    }
    const name = String(findPreset(root, state.loadedId)?.name ?? "");
    if (!await confirmDialog({
        title: "Delete Rename Preset",
        message: `This deletes the rename preset “${isolate(name)}”. The rules in this dialog stay, and no file is renamed.`,
        variant: "danger",
        okLabel: "Delete Preset",
    })) {
        return;
    }
    const payload = await postPreset(root, "/ui/media/rename-presets/delete", {
        preset_id: state.loadedId,
    }, "br-preset-delete");
    if (payload.ok && payload.data) {
        const data = /** @type {Record<string, unknown>} */ (payload.data);
        // Deleting the loaded preset deselects it but keeps the current rules in the form.
        adoptPresetState(root, data, "");
    } else {
        showPresetError(root, extractErrorMessage(payload, "Could not delete preset."));
    }
}

/**
 * @param {HTMLElement} root
 * @returns {Record<string, string>}
 */
function presetSaveBody(root) {
    const mode = currentMode(root);
    const form = getForm(root);
    const state = presetStateByForm.get(form);
    if (mode === "template") {
        const then = {
            cleanup_problematic_chars: /** @type {HTMLInputElement|null} */ (root.querySelector("#br-then-problematic"))?.checked || false,
            cleanup_collapse_spaces: /** @type {HTMLInputElement|null} */ (root.querySelector("#br-then-spaces"))?.checked || false,
            normalize_diacritics: /** @type {HTMLInputElement|null} */ (root.querySelector("#br-then-diacritics"))?.checked || false,
            include_extension: /** @type {HTMLInputElement|null} */ (root.querySelector("#br-then-ext"))?.checked || false,
            cleanup_problematic_replacement: "-",
        };
        return {
            mode: "template",
            template: state?.templateInput ? state.templateInput.getValue() : "",
            rules_json: JSON.stringify(then),
        };
    }
    return {
        mode: "current_name",
        template: "",
        rules_json: JSON.stringify(readForm(root)),
    };
}

// Init.

/**
 * Wires the live preview, the tabs and the preset bar for a dialog that has just been
 * swapped in. Calling it again is safe, because the form carries a bound marker.
 * @param {HTMLElement} root  The #ctx-dialog-anchor (or any element containing the form).
 */
function initBulkRenameDialog(root) {
    initComboboxAuto();

    const form = root.querySelector("#bulk-rename-form");
    if (!(form instanceof HTMLElement) || form.dataset.brBound === "1") {
        return;
    }
    form.dataset.brBound = "1";

    const data = parsePresetData(root);
    const editorHost = root.querySelector("#br-tpl-editor");
    const templateInput = editorHost instanceof HTMLElement
        ? createFilenameTemplateInput(editorHost, {
            ariaLabel: "Filename template",
            onChange: () => {
                const hidden = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-template"));
                if (hidden) {
                    hidden.value = templateInput?.getValue() ?? "";
                }
                refreshPreview(root);
            },
        })
        : null;

    presetStateByForm.set(form, {
        loadedId: "",
        snapshot: "",
        presets: data.presets,
        modes: data.modes,
        contexts: data.contexts,
        fieldsAsked: new Set(data.loadedFields),
        subtitleNaming: data.subtitleNaming,
        extensions: data.extensions,
        caseVocabulary: data.caseVocabulary,
        folderNames: data.folderNames,
        fieldGroups: data.fieldGroups,
        tokenScopes: data.tokenScopes,
        templateInput,
        tokenBuilder: null,
    });

    const builderHost = root.querySelector("#br-token-builder");
    const tokenBuilder = builderHost instanceof HTMLElement
        ? createFilenameTokenBuilder(builderHost, {
            tip: builderHost.dataset.tipKey ? {id: builderHost.dataset.tipId || "", key: builderHost.dataset.tipKey} : null,
            scopes: data.tokenScopes,
            fieldGroups: data.fieldGroups,
            getTemplate: () => (templateInput ? templateInput.getValue() : ""),
            getContext: () => firstFileContext(root),
            onInsert: (raw) => templateInput?.insertRaw(raw),
        })
        : null;
    const state = presetStateByForm.get(form);
    if (state) {
        state.tokenBuilder = tokenBuilder;
    }
    // The builder opens on the first file's scope, so an episode opens on Sonarr's
    // tokens, a movie on Radarr's and a track on Lidarr's. The switch in the strip is
    // the way to another set.
    const first = firstFileContext(root);
    if (first && first.scope !== "") {
        tokenBuilder?.setScope(first.scope);
    }

    const list = root.querySelector("#bulk-rename-list");
    if (list instanceof HTMLElement) {
        const longest = [...list.querySelectorAll(".br-row")].reduce(
            (max, row) => Math.max(max, Array.from(/** @type {HTMLElement} */ (row).dataset.original || "").length, sidecarColumns(/** @type {HTMLElement} */ (row))), 0);
        list.style.setProperty("--br-name-columns", String(longest));
        // A repaint writes the names of rendered rows only, and a row painted later catches up
        // as it scrolls into view. The event does not bubble, so the list listens while capturing.
        list.addEventListener("contentvisibilityautostatechange", (event) => {
            const row = event.target;
            if (!(row instanceof HTMLElement) || !row.classList.contains("br-row")) {
                return;
            }
            if (/** @type {Event & {skipped: boolean}} */ (event).skipped) {
                offscreenRows.add(row);
            } else {
                offscreenRows.delete(row);
                paintPendingRow(row);
                previewPaintedRow(form, row);
            }
        }, true);
    }

    // Enter in a one-line field would submit the form, so only the Rename button launches.
    // A textarea keeps its new line, and an IME keeps the key that ends its composition.
    form.addEventListener("keydown", (event) => {
        if (event.key === "Enter" && !event.isComposing && event.target instanceof HTMLInputElement) {
            event.preventDefault();
        }
    });

    form.addEventListener("input", (event) => {
        applyNegativePosition(root, event.target);
        activateRemoveCount(root, event.target);
        refreshPreview(root);
    });
    form.addEventListener("change", (event) => {
        applyNegativePosition(root, event.target);
        activateRemoveCount(root, event.target);
        refreshPreview(root);
    });

    root.querySelector("#br-select-all")?.addEventListener("click", () => applyMasterSelection(root));
    root.querySelector("#br-file-filter")?.addEventListener("keydown", (event) => {
        if (/** @type {KeyboardEvent} */ (event).key === "Enter") {
            event.preventDefault();
        }
    });

    root.querySelectorAll(".br-families .tabs__tab").forEach((tab) => {
        tab.addEventListener("click", () => switchTab(root, /** @type {HTMLElement} */ (tab).dataset.tab || ""));
    });

    root.querySelectorAll("#br-mode-switch .segmented-control__item").forEach((btn) => {
        btn.addEventListener("click", () => switchMode(root, /** @type {HTMLElement} */ (btn).dataset.mode || "current_name"));
    });

    initNameEditor(form, {
        readList: () => readEditList(root),
        writeList: (list) => {
            writeEditList(root, list, {defer: true});
        },
        flush: () => flushRefresh(root),
        rowBase: (row) => editBaseByRow.get(row) ?? null,
        checkedBases: () => editBasesByForm.get(form) ?? [],
        vocabulary: () => presetStateByForm.get(form)?.subtitleNaming || {extensions: [], words: [], flags: []},
        caseVocabulary: () => presetStateByForm.get(form)?.caseVocabulary,
        preserve: () => /** @type {HTMLInputElement|null} */ (root.querySelector("#br-preserve-subtitle-tags"))?.checked ?? false,
        isPainted: (row) => !pendingNamesByRow.has(row),
    });

    const presetCombo = getCombobox("br-preset-select");
    if (presetCombo) {
        presetCombo.subscribe((value) => loadPreset(root, value));
    }
    root.querySelector("#br-preset-save")?.addEventListener("click", () => savePreset(root));
    root.querySelector("#br-preset-delete")?.addEventListener("click", () => void deletePreset(root));
    root.querySelector("#br-preset-saveas")?.addEventListener("click", () => {
        const panel = root.querySelector("#br-preset-saveas-row");
        toggleSaveAsRow(root, panel instanceof HTMLElement && panel.hidden === true);
    });
    root.querySelector("#br-preset-saveas-confirm")?.addEventListener("click", () => void confirmSaveAs(root));
    root.querySelector("#br-preset-saveas-cancel")?.addEventListener("click", () => toggleSaveAsRow(root, false));

    // Enter in the save-as name or description input saves the preset. Without this it
    // submits the surrounding form, which performs the rename.
    for (const id of ["#br-preset-name", "#br-preset-description"]) {
        root.querySelector(id)?.addEventListener("keydown", (e) => {
            const key = /** @type {KeyboardEvent} */ (e).key;
            if (key === "Enter") {
                e.preventDefault();
                void confirmSaveAs(root);
            }
        });
    }

    const hiddenMode = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-mode"));
    if (hiddenMode) {
        hiddenMode.value = data.lastMode;
    }
    rebuildPresetSelect(root, data.presets, "");
    updatePresetButtons(root);
    refreshPreview(root);
}

export {initBulkRenameDialog, readEditList, readRules, refreshPreview, switchTab, switchMode, loadPreset, writeEditList};

registerActions({
    "bulk-rename.show-all": (element) => {
        const form = element.closest("form");
        const filter = form?.querySelector("#br-file-filter");
        const unchanged = form?.querySelector("#br-hide-unchanged");
        if (filter instanceof HTMLInputElement && unchanged instanceof HTMLInputElement) {
            filter.value = "";
            unchanged.checked = false;
            // The form's own listener reads the list again.
            filter.dispatchEvent(new Event("change", {bubbles: true}));
        }
    },
});
