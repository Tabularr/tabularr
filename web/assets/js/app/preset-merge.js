/**
 * Merge Presets, a view of the column and style builders that saves several presets as one.
 *
 * The person checks presets and orders them, and the result is drawn in the builder's own rows.
 * The builder's rows are set aside while the view is open and come back when it closes. A filter
 * preset has no merge, because nothing says whether two filters join with AND or OR.
 */

import {registerActions} from "app/actions";
import {markBuilderButtonBusy, setBuilderView} from "app/builder-modes";
import {calloutContent} from "app/callout";
import {
    applyColumnPresetSort,
    columnBuilderHasUnsavedEdit,
    columnBuilderHeaderHtml,
    columnPresetSort,
    normalizeBuilderColumn,
    openColumnBuilder,
    postForm,
    renderColumnBuilderRows,
} from "app/column-builder";
import {columnDraftHeld} from "app/column-draft";
import {isMultiTrackSource} from "app/condition-catalog";
import {escapeHtml, extractErrorMessage, isolate, nameHtml} from "app/core";
import {countText, formatCount} from "app/count-formatter";
import {markDropLine} from "app/drop-line";
import {emptyLineHtml} from "app/empty-state";
import {setInlineStatus} from "app/inline-status";
import {syncPresetList} from "app/preset-list-sync";
import {HIDDEN_PRESETS_GROUP, isHiddenPreset, presetOptions} from "app/preset-lists";
import {mergedPresets, reorderedPairs, shownAfterMerge, styleOverlaps} from "app/preset-merge-rules";
import {fetchTable, renderColumnPresetSelect} from "app/presets";
import {uniquePresetDraftName} from "app/source-options";
import {appState} from "app/state";
import {
    openStyleBuilder,
    renderStyleBuilderRows,
    renderStylePresetSelect,
    sbNormalizeStyle,
    styleBuilderHasUnsavedEdit,
    styleBuilderHeaderHtml,
    syncStylePresetsBootstrap,
} from "app/style-builder";
import {columnLabel} from "app/builder-columns";
import {toast} from "app/toast";
import {destinationIndex} from "app/track-preset-rank";

/** @typedef {"column"|"style"} MergeKind */

/** How many pairs of presets the note names before it counts the rest. */
const MAX_NAMED_PAIRS = 3;

/** The toolbar menu each kind of merged preset is hidden from. */
const MENU_NAMES = Object.freeze({column: "Columns", style: "Styles"});

/** What differs between the two builders. */
const KINDS = Object.freeze({
    column: {one: "column", many: "columns", name: "Merged Columns"},
    style: {one: "style", many: "styles", name: "Merged Styles"},
});

/** The checked presets of each kind, in merge order. @type {Record<MergeKind, string[]>} */
const checked = {column: [], style: []};

/** The rows each builder held when its merge opened. @type {Record<MergeKind, Array<*>|null>} */
const setAside = {column: null, style: null};

/** Counts the times each view opened, so a save that ends late knows its own. @type {Record<MergeKind, number>} */
const openings = {column: 0, style: 0};

/** The kinds whose merge is being saved. @type {Set<MergeKind>} */
const saving = new Set();

/** @param {string} kind @returns {kind is MergeKind} */
function isMergeKind(kind) {
    return Object.hasOwn(KINDS, kind);
}

/** @param {Element} element @returns {MergeKind|null} the builder a control belongs to, when it merges */
function kindOf(element) {
    const modal = element.closest("[data-builder]");
    const kind = modal instanceof HTMLElement ? String(modal.dataset.builder || "") : "";
    return isMergeKind(kind) ? kind : null;
}

/** @param {MergeKind} kind @param {string} part @returns {HTMLElement|null} */
function mergeEl(kind, part) {
    return document.getElementById(kind + "-builder-merge-" + part);
}

/** @param {MergeKind} kind @returns {string} */
function typedName(kind) {
    const input = mergeEl(kind, "name");
    return input instanceof HTMLInputElement ? input.value.trim() : "";
}

/** The saved presets of a kind. @param {MergeKind} kind @returns {Array<*>} */
function savedPresets(kind) {
    return appState[kind + "Presets"].filter((/** @type {*} */ preset) => String(preset?.id || "") !== "");
}

/** @param {MergeKind} kind @returns {Array<*>} the checked presets in merge order */
function checkedPresets(kind) {
    const byId = new Map(savedPresets(kind).map((preset) => [String(preset.id), preset]));
    return checked[kind].flatMap((id) => byId.has(id) ? [byId.get(id)] : []);
}

/** @param {MergeKind} kind @returns {string} the saved preset the builder edits, or "" for a draft */
function editedPresetId(kind) {
    const input = document.getElementById(kind + "-builder-preset-id");
    return input instanceof HTMLInputElement ? input.value.trim() : "";
}

/** @param {MergeKind} kind @returns {boolean} */
function hasUnsavedEdit(kind) {
    return kind === "style" ? styleBuilderHasUnsavedEdit() : columnBuilderHasUnsavedEdit();
}

/** @param {MergeKind} kind @returns {Array<*>} the rows the builder's renderer reads */
function builderRows(kind) {
    return kind === "style" ? appState.styleBuilderRules : appState.columnBuilderColumns;
}

/** @param {MergeKind} kind @param {Array<*>} rows */
function setBuilderRows(kind, rows) {
    if (kind === "style") {
        appState.styleBuilderRules = rows;
    } else {
        appState.columnBuilderColumns = rows;
    }
}

/** @param {MergeKind} kind @param {string} [target] */
function renderBuilderRows(kind, target) {
    if (kind === "style") {
        renderStyleBuilderRows(target);
    } else {
        renderColumnBuilderRows(target);
    }
}

/**
 * Holds a builder's Merge Presets entry while there are not two presets to merge.
 *
 * @param {string} kind
 * @returns {void}
 */
export function syncPresetMergeEntry(kind) {
    const entry = isMergeKind(kind) ? mergeEl(kind, "open") : null;
    if (isMergeKind(kind) && entry instanceof HTMLButtonElement) {
        entry.disabled = savedPresets(kind).length < 2;
    }
}

/**
 * Opens the view with the preset the builder edits checked.
 *
 * @param {string} kind
 * @returns {void}
 */
export function openPresetMerge(kind) {
    if (!isMergeKind(kind)) {
        return;
    }
    openings[kind]++;
    checked[kind] = [editedPresetId(kind)];
    setAside[kind] = builderRows(kind).slice();
    const name = mergeEl(kind, "name");
    if (name instanceof HTMLInputElement) {
        name.value = uniquePresetDraftName(KINDS[kind].name, appState[kind + "Presets"]);
    }
    const hide = mergeEl(kind, "hide");
    if (hide instanceof HTMLInputElement) {
        hide.checked = true;
    }
    setInlineStatus(mergeEl(kind, "status"), "");
    setBuilderView(kind, "merge");
    render(kind);
}

/**
 * Returns to the builder with the rows it held.
 *
 * @param {MergeKind} kind
 * @returns {void}
 */
function leavePresetMerge(kind) {
    if (saving.has(kind)) {
        return;
    }
    const rows = setAside[kind];
    if (rows !== null) {
        setBuilderRows(kind, rows);
        setAside[kind] = null;
    }
    setBuilderView(kind, "default");
    renderBuilderRows(kind);
}

/**
 * Checks a preset, which goes last, or unchecks it.
 *
 * @param {MergeKind} kind
 * @param {string} id
 * @param {boolean} on
 */
function checkPreset(kind, id, on) {
    const held = checked[kind].filter((other) => other !== id);
    checked[kind] = on ? [...held, id] : held;
    render(kind);
    focusItem(kind, id, "input");
}

/**
 * Moves a checked preset to another place in the order.
 *
 * @param {MergeKind} kind
 * @param {string} id
 * @param {number} to
 */
function move(kind, id, to) {
    const order = checked[kind];
    const from = order.indexOf(id);
    if (saving.has(kind) || from < 0 || to < 0 || to >= order.length || to === from) {
        return;
    }
    order.splice(to, 0, ...order.splice(from, 1));
    render(kind);
    focusItem(kind, id, "[draggable]");
}

/** @param {MergeKind} kind @param {string} id @param {string} control */
function focusItem(kind, id, control) {
    const found = mergeEl(kind, "list")?.querySelector(`.preset-merge-item[data-preset-id="${id}"] ${control}`);
    if (found instanceof HTMLElement) {
        found.focus();
    }
}

// Drawing the view.

/** @param {MergeKind} kind */
function render(kind) {
    const presets = checkedPresets(kind);
    checked[kind] = presets.map((preset) => String(preset.id));
    renderList(kind, presets);
    renderResult(kind, presets);
    syncControls(kind);
}

/** @param {MergeKind} kind @param {Array<*>} presets the checked presets in order */
function renderList(kind, presets) {
    const list = mergeEl(kind, "list");
    if (!list) {
        return;
    }
    const byId = new Map(savedPresets(kind).map((preset) => [String(preset.id), preset]));
    const others = presetOptions(savedPresets(kind)).filter((option) => !checked[kind].includes(option.value));
    const inGroup = (/** @type {string|undefined} */ group) => others.filter((option) => option.group === group).map((option) => byId.get(option.value));
    const scrollTop = list.scrollTop;
    list.innerHTML = sectionHtml(kind, "Merge in This Order", presets, true)
        + sectionHtml(kind, "Other Presets", inGroup(undefined), false)
        + sectionHtml(kind, HIDDEN_PRESETS_GROUP, inGroup(HIDDEN_PRESETS_GROUP), false);
    list.scrollTop = scrollTop;
}

/**
 * @param {MergeKind} kind
 * @param {string} title
 * @param {Array<*>} presets
 * @param {boolean} ordered whether these are the checked presets
 * @returns {string}
 */
function sectionHtml(kind, title, presets, ordered) {
    if (presets.length === 0) {
        return "";
    }
    return `<h3 class="shared-builder-templates-category">${escapeHtml(title)}</h3>`
        + `<div role="list" aria-label="${escapeHtml(title)}">`
        + presets.map((preset, index) => itemHtml(kind, preset, ordered ? index : -1, presets.length)).join("") + "</div>";
}

/**
 * @param {MergeKind} kind
 * @param {*} preset
 * @param {number} place the preset's place in the merge order, or -1 when it is not checked
 * @param {number} total how many presets its list holds
 * @returns {string}
 */
function itemHtml(kind, preset, place, total) {
    const id = escapeHtml(String(preset.id));
    const name = escapeHtml(String(preset.name || "Preset"));
    const inputId = `${kind}-builder-merge-preset-${id}`;
    const on = place >= 0;
    const rows = kind === "style" ? preset.styles : preset.columns;
    const count = Array.isArray(rows) ? rows.length : 0;
    const handle = on
        ? `<button class="shared-builder-drag-handle" type="button" draggable="true" aria-label="Move ${name}, ${formatCount(place + 1)} of ${formatCount(total)}"`
        + " aria-keyshortcuts=\"Alt+ArrowUp Alt+ArrowDown\" data-tooltip=\"Drag, or press Alt and an arrow key, to move this preset.\">⣿</button>"
        + `<span class="shared-builder-row-num" aria-hidden="true">${formatCount(place + 1)}</span>`
        : "";
    return `<div class="preset-merge-item${on ? " is-checked" : ""}" role="listitem" data-preset-id="${id}"${on ? " data-merge-item" : ""}>`
        + handle
        + `<label class="checkbox-hit-area"><input type="checkbox" id="${inputId}" data-preset-id="${id}"`
        + ` data-action-change="builder.merge-check"${on ? " checked" : ""}><span class="checkbox-hit-area__ring"></span></label>`
        + `<label class="preset-merge-name" for="${inputId}" data-tooltip="${name}">${nameHtml(String(preset.name || "Preset"))}</label>`
        + `<span class="preset-merge-count" data-tooltip="${countText(count, KINDS[kind].one, KINDS[kind].many)}">${formatCount(count)}</span></div>`;
}

/** @param {MergeKind} kind @param {Array<*>} presets */
function renderResult(kind, presets) {
    const {one, many} = KINDS[kind];
    const result = mergedPresets(kind, presets);
    const overlaps = kind === "style" ? styleOverlaps(presets, hasTracks) : [];
    const description = mergeEl(kind, "description");
    if (description) {
        description.textContent = presets.length < 2 ? "Check two or more presets to merge them."
            : `${countText(result.rows.length, one, many)} from ${formatCount(presets.length)} presets. `
            + (kind === "style" ? "A value takes the first style that matches it." : "The table draws them in this order.");
    }
    renderNote(kind, noteLines(kind, presets, result, overlaps));

    const container = mergeEl(kind, "rows");
    if (!container) {
        return;
    }
    const empty = mergeEl(kind, "empty");
    container.hidden = result.rows.length === 0;
    if (empty) {
        empty.hidden = !container.hidden;
        empty.innerHTML = emptyLineHtml(presets.length === 0 ? "No preset is checked." : `The checked presets hold no ${many}.`);
    }
    if (container.hidden) {
        return;
    }
    setBuilderRows(kind, result.rows.map((item) => kind === "style" ? sbNormalizeStyle(item) : normalizeBuilderColumn(item)));
    renderBuilderRows(kind, container.id);
    const drawn = [...container.querySelectorAll(".shared-builder-row")];
    result.parts.forEach((part, index) => {
        const heading = document.createElement("div");
        heading.className = "preset-merge-part";
        heading.innerHTML = partHtml(kind, part, index, overlaps);
        container.insertBefore(heading, drawn[part.start] ?? null);
    });
    container.insertAdjacentHTML("afterbegin", kind === "style" ? styleBuilderHeaderHtml() : columnBuilderHeaderHtml());
}

/**
 * The heading over the rows one preset gives the result.
 *
 * @param {MergeKind} kind
 * @param {import("app/preset-merge-rules").MergePart} part
 * @param {number} index
 * @param {import("app/preset-merge-rules").StyleOverlap[]} overlaps
 * @returns {string}
 */
function partHtml(kind, part, index, overlaps) {
    const facts = [countText(part.added, KINDS[kind].one, KINDS[kind].many)];
    if (part.repeated > 0) {
        facts.push(`${formatCount(part.repeated)} more already above`);
    }
    for (const {first, columns} of overlaps.filter((pair) => pair.second === part.preset)) {
        facts.push(`after ${isolate(first.name)} on ${countText(columns.length, "column", "columns")}`);
    }
    return `<strong>${formatCount(index + 1)}. ${nameHtml(String(part.preset.name))}</strong> <span>${escapeHtml(facts.join(", "))}</span>`;
}

/**
 * What the order decides, one escaped line each.
 *
 * @param {MergeKind} kind
 * @param {Array<*>} presets
 * @param {import("app/preset-merge-rules").MergeResult} result
 * @param {import("app/preset-merge-rules").StyleOverlap[]} overlaps
 * @returns {string[]}
 */
function noteLines(kind, presets, result, overlaps) {
    const lines = [];
    const strong = (/** @type {*} */ preset) => `<strong>${nameHtml(String(preset.name))}</strong>`;
    if (kind === "style" && presets.length > 1) {
        for (const {first, second, columns} of overlaps.slice(0, MAX_NAMED_PAIRS)) {
            const marked = columns.length === 1
                ? escapeHtml(columnLabel(appState.styleBuilderCatalog, columns[0]))
                : countText(columns.length, "column", "columns");
            lines.push(`The order matters for ${strong(first)} and ${strong(second)}. Both mark ${marked}, and a value that matches both takes its look from ${strong(first)}.`);
        }
        const unnamed = overlaps.length - MAX_NAMED_PAIRS;
        if (unnamed > 0) {
            lines.push(`The order matters for ${countText(unnamed, "more pair of presets", "more pairs of presets")}.`);
        }
        if (overlaps.length === 0) {
            lines.push("No two of these presets can mark the same value, so every order draws the same.");
        }
        for (const {first, second} of tableReorders(presets).slice(0, MAX_NAMED_PAIRS)) {
            lines.push(`In the table, ${strong(first)} then comes before ${strong(second)}. Both mark a column of the same name, and today ${strong(second)} comes first.`);
        }
    }
    const repeated = result.parts.reduce((sum, part) => sum + part.repeated, 0);
    if (repeated > 0) {
        lines.push(`${countText(repeated, "column is", "columns are")} repeated. A repeated column appears once, with the place, width, format, and name of the first preset that holds it.`);
    }
    for (const preset of presets.filter((entry) => (entry.notes ?? []).length > 0)) {
        lines.push(`${strong(preset)} is merged without the parts this version does not draw. ${escapeHtml(preset.notes.join(" "))}`);
    }
    const edited = presets.find((preset) => String(preset.id) === editedPresetId(kind));
    if (edited && hasUnsavedEdit(kind)) {
        lines.push(`Your unsaved changes to ${strong(edited)} are left out.`);
    }
    return lines;
}

/** @param {string} source @returns {boolean} */
const hasTracks = (source) => isMultiTrackSource(appState.styleBuilderCatalog, source);

/**
 * The presets the table draws in another order once these are merged.
 *
 * All Styles tries the presets the menu lists, oldest first, so the merged preset comes last
 * there. A table that shows styles by name tries it where its first part stood.
 *
 * @param {Array<*>} parts
 * @returns {import("app/preset-merge-rules").StyleOverlap[]}
 */
function tableReorders(parts) {
    const saved = savedPresets("style");
    const shown = appState.activeStylePresetIds;
    if (!shown.includes("__all__")) {
        const before = shown.flatMap((id) => saved.find((preset) => String(preset.id) === id) ?? []);
        const after = shownAfterMerge(shown, parts.map((preset) => String(preset.id)), "merged")
            .flatMap((id) => id === "merged" ? parts : saved.find((preset) => String(preset.id) === id) ?? []);
        return reorderedPairs(before, after, parts, hasTracks);
    }
    if (!hidesOriginals("style")) {
        return [];
    }
    const before = saved.filter((preset) => !isHiddenPreset(preset)).sort((a, b) => Number(a.id) - Number(b.id));
    return reorderedPairs(before, [...before.filter((preset) => !parts.includes(preset)), ...parts], parts, hasTracks);
}

/** @param {MergeKind} kind @returns {boolean} */
function hidesOriginals(kind) {
    const hide = mergeEl(kind, "hide");
    return hide instanceof HTMLInputElement && hide.checked;
}

/** @param {MergeKind} kind @param {string[]} lines */
function renderNote(kind, lines) {
    const note = mergeEl(kind, "note");
    if (note) {
        note.hidden = lines.length === 0;
        if (note.parentElement) {
            note.parentElement.hidden = note.hidden;
        }
        note.innerHTML = calloutContent(lines.map((line) => `<div>${line}</div>`).join(""), {markup: true, bodyTag: "div"});
    }
}

/** @param {MergeKind} kind */
function syncControls(kind) {
    const busy = saving.has(kind);
    const button = mergeEl(kind, "save");
    if (button instanceof HTMLButtonElement) {
        button.disabled = busy || checked[kind].length < 2 || typedName(kind) === "";
    }
    for (const control of [mergeEl(kind, "back"), mergeEl(kind, "name"), mergeEl(kind, "hide"), ...mergeEl(kind, "list")?.querySelectorAll("input") ?? []]) {
        if (control instanceof HTMLButtonElement || control instanceof HTMLInputElement) {
            control.disabled = busy;
        }
    }
    const count = mergeEl(kind, "count");
    if (count) {
        count.textContent = `${formatCount(checked[kind].length)} selected`;
    }
}

// Saving.

/**
 * Saves the result as a new preset, shows it in the table in place of its parts, and hides the
 * originals when asked. A failed save changes nothing and leaves the view open.
 *
 * @param {MergeKind} kind
 * @returns {Promise<void>}
 */
async function saveMerge(kind) {
    const presets = checkedPresets(kind);
    const name = typedName(kind);
    if (saving.has(kind)) {
        return;
    }
    if (presets.length < 2 || name === "") {
        render(kind);
        return;
    }
    const opening = openings[kind];
    const hide = hidesOriginals(kind);
    const restore = markBuilderButtonBusy(mergeEl(kind, "save"));
    saving.add(kind);
    syncControls(kind);
    let savedId = "";
    /** @type {string[]} */
    let stillShown = [];
    // A preset hidden before the merge stays hidden and is not named as one the merge hid.
    const shownBefore = presets.filter((preset) => !isHiddenPreset(preset)).map((preset) => String(preset.name));
    try {
        savedId = await postMerge(kind, name, mergedPresets(kind, presets).rows);
        if (savedId !== "") {
            showMerged(kind, presets.map((preset) => String(preset.id)), savedId);
            stillShown = hide ? await hidePresets(kind, presets) : [];
        }
        // All Styles draws the presets the menu lists, and that set has changed.
        if (savedId !== "" && kind === "style" && appState.activeStylePresetIds.includes("__all__")) {
            fetchTable({nocache: true});
        }
    } finally {
        saving.delete(kind);
        restore();
        syncControls(kind);
    }
    if (savedId === "") {
        return;
    }
    // The originals the merge hid are found later under Hidden, beside a preset the person hides,
    // so the merge says which it hid.
    const hidden = hide ? shownBefore.filter((shown) => !stillShown.includes(shown)) : [];
    const hiddenLine = hidden.length === 0 ? ""
        : ` ${new Intl.ListFormat("en", {style: "long", type: "conjunction"}).format(hidden)} ${hidden.length === 1 ? "is" : "are"} now hidden from the ${MENU_NAMES[kind]} menu.`;
    toast.success(`${formatCount(presets.length)} presets merged into ${isolate(name)}.${hiddenLine}`, {anchor: document.getElementById(kind + "-builder-preset-combo")});
    if (stillShown.length > 0) {
        toast.warning(`Could not hide ${stillShown.join(", ")}.`);
    }
    // The person may have closed the builder while the save ran, and what it shows now is theirs.
    const modal = document.getElementById(kind + "-builder-modal");
    const open = openings[kind] === opening && modal?.hidden === false && modal.dataset.view === "merge";
    if (open && hasUnsavedEdit(kind)) {
        leavePresetMerge(kind);
    } else if (open) {
        setAside[kind] = null;
        await (kind === "style" ? openStyleBuilder(savedId) : openColumnBuilder(savedId));
    }
}

/**
 * @param {MergeKind} kind
 * @param {string} name
 * @param {Array<*>} rows
 * @returns {Promise<string>} the new preset's id, or "" with the reason in the status line
 */
async function postMerge(kind, name, rows) {
    setInlineStatus(mergeEl(kind, "status"), "");
    const result = await postForm(`/ui/media/${kind}-presets/save`, {
        name,
        preset_id: "",
        ...(kind === "style" ? {config_json: JSON.stringify({styles: rows})} : {columns_json: JSON.stringify(rows)}),
    });
    const savedId = String(result.data?.saved_preset_id || "");
    if (!result.ok || savedId === "" || !Array.isArray(result.data?.presets)) {
        setInlineStatus(mergeEl(kind, "status"), extractErrorMessage(result, "The presets could not be merged."), {tone: "error"});
        return "";
    }
    syncPresetList(kind, result.data.presets);
    return savedId;
}

/**
 * @param {MergeKind} kind
 * @param {Array<*>} presets
 * @returns {Promise<string[]>} the names of the presets that could not be hidden
 */
async function hidePresets(kind, presets) {
    /** @type {string[]} */
    const failed = [];
    for (const preset of presets.filter((candidate) => !isHiddenPreset(candidate))) {
        const result = await postForm(`/ui/media/${kind}-presets/hidden`, {preset_id: String(preset.id), hidden: "1"});
        if (result.ok && Array.isArray(result.data?.presets)) {
            syncPresetList(kind, result.data.presets);
        } else {
            failed.push(String(preset.name));
        }
    }
    return failed;
}

/**
 * Shows the merged preset in the table in place of its parts. A table that shows none of them
 * keeps what it shows, and so does one that shows All Styles or holds this tab's column changes.
 *
 * @param {MergeKind} kind
 * @param {string[]} partIds
 * @param {string} mergedId
 */
function showMerged(kind, partIds, mergedId) {
    if (kind === "style") {
        const before = appState.activeStylePresetIds;
        appState.activeStylePresetIds = shownAfterMerge(before, partIds, mergedId);
        writeInput("style-preset-ids", appState.activeStylePresetIds.join(","));
        syncStylePresetsBootstrap({});
        renderStylePresetSelect();
        if (before.some((id) => partIds.includes(id))) {
            fetchTable({nocache: true});
        }
        return;
    }
    const before = String(appState.currentColumnPresetId || "");
    if (!partIds.includes(before) || columnDraftHeld()) {
        return;
    }
    const sortOf = (/** @type {string} */ id) => JSON.stringify(columnPresetSort(
        savedPresets("column").find((preset) => String(preset.id) === id)?.columns, appState.columnSortKeys));
    appState.currentColumnPresetId = mergedId;
    // Another preset states a layout, so a width dragged in the table ends here.
    appState.temporaryColumnWidths = {};
    writeInput("column-preset-id", mergedId);
    if (window.mediaUiBootstrap) {
        window.mediaUiBootstrap.currentColumnPresetId = mergedId;
    }
    renderColumnPresetSelect();
    if (sortOf(before) !== sortOf(mergedId)) {
        applyColumnPresetSort(mergedId);
    }
    fetchTable();
}

/** @param {string} id @param {string} value */
function writeInput(id, value) {
    const input = document.getElementById(id);
    if (input instanceof HTMLInputElement) {
        input.value = value;
    }
}

// Moving a checked preset by its handle. The listeners sit on the document, so a redrawn list
// needs nothing rewired.

/** The drag handle of a checked preset. */
const HANDLE = "[data-merge-item] [draggable='true']";

/** @type {{kind: MergeKind, id: string, item: HTMLElement}|null} */
let dragged = null;

/** @type {{item: HTMLElement, placement: "before"|"after"}|null} */
let dropAt = null;

/** @param {EventTarget|null} target @returns {{kind: MergeKind, id: string, item: HTMLElement}|null} */
function itemAt(target) {
    const item = target instanceof Element ? target.closest("[data-merge-item]") : null;
    const kind = item ? kindOf(item) : null;
    return item instanceof HTMLElement && kind ? {kind, id: String(item.dataset.presetId || ""), item} : null;
}

function clearDropLine() {
    dropAt?.item.classList.remove("is-drag-over-before", "is-drag-over-after");
    dropAt = null;
}

document.addEventListener("dragstart", (event) => {
    dragged = itemAt(event.target instanceof Element ? event.target.closest(HANDLE) : null);
    if (dragged && event.dataTransfer) {
        dragged.item.classList.add("is-dragging");
        event.dataTransfer.effectAllowed = "move";
        // Firefox starts no drag unless dragstart sets transfer data.
        event.dataTransfer.setData("text/plain", dragged.id);
    }
});

document.addEventListener("dragover", (event) => {
    if (!dragged) {
        return;
    }
    const over = itemAt(event.target);
    if (!over || over.kind !== dragged.kind || over.item === dragged.item) {
        clearDropLine();
        return;
    }
    event.preventDefault();
    const bounds = over.item.getBoundingClientRect();
    const placement = event.clientY - bounds.top > bounds.height / 2 ? "after" : "before";
    if (dropAt?.item !== over.item || dropAt.placement !== placement) {
        clearDropLine();
        dropAt = {item: over.item, placement};
        markDropLine(over.item, placement === "after");
    }
});

document.addEventListener("drop", (event) => {
    if (!dragged || !dropAt) {
        return;
    }
    event.preventDefault();
    const {kind, id} = dragged;
    const order = checked[kind];
    const to = destinationIndex(order.indexOf(id), order.indexOf(String(dropAt.item.dataset.presetId || "")), dropAt.placement);
    clearDropLine();
    move(kind, id, to);
});

document.addEventListener("dragend", () => {
    clearDropLine();
    dragged?.item.classList.remove("is-dragging");
    dragged = null;
});

document.addEventListener("keydown", (event) => {
    if (!event.altKey || !["ArrowUp", "ArrowDown"].includes(event.key)) {
        return;
    }
    const held = event.target instanceof HTMLElement && event.target.matches(HANDLE) ? itemAt(event.target) : null;
    if (held) {
        event.preventDefault();
        move(held.kind, held.id, checked[held.kind].indexOf(held.id) + (event.key === "ArrowUp" ? -1 : 1));
    }
});

/** @param {(kind: MergeKind, element: HTMLElement) => void} run @returns {(element: HTMLElement) => void} */
function forKind(run) {
    return (element) => {
        const kind = kindOf(element);
        if (kind) {
            run(kind, element);
        }
    };
}

registerActions({
    "builder.leave-merge": forKind((kind) => leavePresetMerge(kind)),
    "builder.merge-check": forKind((kind, element) => {
        checkPreset(kind, String(element.dataset.presetId || ""), element instanceof HTMLInputElement && element.checked);
    }),
    "builder.merge-name": forKind((kind) => syncControls(kind)),
    "builder.merge-hide": forKind((kind) => render(kind)),
    "builder.merge-presets": forKind((kind) => void saveMerge(kind)),
});
