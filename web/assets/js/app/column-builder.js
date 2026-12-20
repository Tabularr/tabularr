import {loadColumnCatalog, prepareBuilderCatalog} from "app/builder-catalogs";
import {requestJson} from "app/json-request";
import {markDropLine} from "app/drop-line";
import {syncColumnPresetsBootstrap} from "app/bootstrap";
import {
    clearBuilderStatus,
    holdBuilderDraft,
    setBuilderView,
    showBuilderSaved,
    showPresetNotes,
    syncBuilderDeleteButton,
    withBuilderSaveBusy,
} from "app/builder-modes";
import {loadBuilderExport, resetBuilderImportFile} from "app/builder-io";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {escapeHtml, extractErrorMessage, flashBuilderRow, isBuiltInColumnPreset, isolate, UNSAVED_COLUMN_PRESET_ID} from "app/core";
import {showsTitles} from "app/control-registry";
import {isWholeColumn} from "app/builder-columns";
import {createBuilderRows} from "app/builder-rows";
import {closeColumnPicker, columnTriggerHtml, toggleColumnPicker} from "app/column-picker";
import {createComboBox, getCombobox} from "app/combobox";
import {clearColumnDraft, columnDraftHeld, tabColumns} from "app/column-draft";
import {confirmAsk, confirmDialog} from "app/confirm";
import {submitFilters} from "app/filters";
import {iconClasses} from "app/icons";
import {resetImportView, reviewImportedPreset} from "app/preset-check";
import {presetSourceFields} from "app/preset-source";
import {builderDescriptionIsDirty, descriptionFields, markBuilderDescriptionSaved, presetDescription, showBuilderDescription} from "app/preset-description";
import {shownPresetsFirst} from "app/preset-lists";
import {closePresetDropdown, fetchTable, isColumnBuilderOpen, renderColumnPresetSelect} from "app/presets";
import {bindRestingComboboxes, cellLabelHtml, restingComboboxHtml, wokenComboboxValue} from "app/resting-combobox";
import {appState} from "app/state";
import {toast} from "app/toast";
import {sourceGroupsForReferences, sourceIsAvailable, uniquePresetDraftName, updateBuilderSourceWarning} from "app/source-options";
import {refreshCommit} from "app/dialog-commit";
import {applyPinnedColumnOffsets, redrawCanvasColumns} from "app/table-layout";
/**
 * The column builder modal: its rows, their controls, row dragging, and saving,
 * duplicating, deleting, exporting and importing a column preset.
 *
 * A row's controls are built when they are first used, and an edit redraws the rows it changes.
 *
 * A save that changes only which columns are pinned is applied to the live table in place
 * through `isLayoutOnlyChange` and `applyLayoutOnlyUpdate`, and every other save reloads the
 * table from the server.
 */

/** Name the currently loaded preset had when the builder opened, for dirty comparison. */
let _columnBuilderOriginalName = "";

/**
 * Whether the builder's rows opened with this tab's unsaved changes from the table's header.
 * They count as an edit to save, and closing the builder leaves them with the tab.
 */
let _columnBuilderShowsTabDraft = false;

/**
 * @typedef {{key: string, label: string, width: string, format: string, pinned: boolean, wrap: boolean, enabled: boolean, highlight: boolean, sort: ColumnSortDirection, shows_for?: string}} ColumnBuilderColumn
 */

/**
 * A column's sort in a preset. The empty string means the column does not sort the table.
 * @typedef {"" | "asc" | "desc"} ColumnSortDirection
 */

/**
 * @param {unknown} value
 * @returns {ColumnSortDirection}
 */
function normalizeColumnSortDirection(value) {
    const dir = String(value || "").toLowerCase();
    return dir === "asc" || dir === "desc" ? dir : "";
}

/**
 * @param {Record<string, unknown>} column
 * @returns {ColumnBuilderColumn}
 */
function normalizeBuilderColumn(column) {
    const key = normalizeColumnKey(String(column?.key || column?.column_key || "file.filename"));
    const savedLabel = String(column?.label || "").trim();
    const defaultLabels = getColumnMeta(key)?.default_labels;
    const label = !savedLabel || (Array.isArray(defaultLabels) && defaultLabels.includes(savedLabel))
        ? getDefaultLabel(key)
        : savedLabel;
    const width = normalizeWidthInput(String(column?.width || "auto"));
    const format = String(column?.format || "auto");
    const options = formatOptionsForColumn(key);

    return {
        key, label, width, format: Object.prototype.hasOwnProperty.call(options, format) ? format : "auto", pinned: Boolean(column?.pinned ?? false), wrap: Boolean(column?.wrap ?? false), enabled: column?.enabled !== false, highlight: Boolean(column?.highlight ?? false), sort: normalizeColumnSortDirection(column?.sort),
        // The kind of file a column shows for, which a shipped preset marks, so an edit keeps it.
        ...(typeof column?.shows_for === "string" && column.shows_for !== "" ? {shows_for: column.shows_for} : {}),
    };
}

/** @returns {ColumnBuilderColumn} */
function createBlankBuilderColumn() {
    return {
        key: "", label: "", width: "", format: "", pinned: false, wrap: false, enabled: true, highlight: false, sort: "",
    };
}

/** @returns {ColumnBuilderColumn[]} */
function defaultNewPresetBuilderColumns() {
    return [
        normalizeBuilderColumn({key: "file.filename", pinned: true}),
        normalizeBuilderColumn({key: "title.release_year", label: "Year"}),
        normalizeBuilderColumn({key: "video.resolution"}),
        normalizeBuilderColumn({key: "video.format", label: "Video Codec"}),
        normalizeBuilderColumn({key: "file.file_type"}),
        normalizeBuilderColumn({key: "file.file_size"}),
        normalizeBuilderColumn({key: "file.file_mtime"}),
    ];
}

/**
 * @param {string} groupKey
 * @param {string} columnKey
 * @returns {string}
 */
function buildBuilderColumnKey(groupKey, columnKey) {
    const group = String(groupKey || "").trim();
    const column = String(columnKey || "").trim();
    if (group === "") {
        return "";
    }
    if (column === "") {
        // Keep the source selection while the field is blank.
        return group + ".";
    }

    return group + "." + column;
}

/**
 * @param {number} index
 * @param {string} groupKey
 * @param {string} columnKey
 */
function applyBuilderColumnSelection(index, groupKey, columnKey) {
    const nextKey = buildBuilderColumnKey(groupKey, columnKey);
    const prevKey = appState.columnBuilderColumns[index].key;
    appState.columnBuilderColumns[index].key = nextKey;
    appState.columnBuilderColumns[index].label = nextKey === "" ? "" : getDefaultLabel(nextKey);
    appState.columnBuilderColumns[index].format = nextKey === "" ? "" : "auto";
    // eslint-disable-next-line no-console
    console.debug("[ColumnPresetSave] applyBuilderColumnSelection idx=" + index + " group=" + groupKey + " column=" + columnKey + " prevKey=" + JSON.stringify(prevKey) + " nextKey=" + JSON.stringify(nextKey) + " format=auto");
}

/**
 * @param {string} columnKey
 * @returns {{group: string, column: string, key: string}}
 */
function splitColumnKey(columnKey) {
    const normalized = normalizeColumnKey(columnKey);
    if (normalized === "") {
        return {group: "", column: "", key: ""};
    }

    // A temporary source-only builder row, such as "file.", is accepted.
    if (/^[^.]+\.$/.test(normalized)) {
        return {group: normalized.slice(0, -1), column: "", key: normalized};
    }

    const parts = normalized.split(".");
    if (parts.length >= 2 && parts[0] !== "" && parts[1] !== "") {
        return {group: parts[0], column: parts[1], key: normalized};
    }

    return {group: "", column: "", key: normalized};
}

/** @returns {Set<string>} */
function columnBuilderCurrentSources() {
    return new Set(appState.columnBuilderColumns
        .map((column) => splitColumnKey(String(column?.key || "")).group)
        .filter(Boolean));
}

/** The column groups the catalog was last built from, and that catalog. @type {{groups: *, catalog: Array<*>}} */
let pickerCatalog = {groups: null, catalog: []};

/**
 * The builder's column groups in the shape the column picker reads.
 *
 * @returns {Array<*>}
 */
function columnPickerCatalog() {
    const groups = Array.isArray(appState.columnBuilderGroups) ? appState.columnBuilderGroups : [];
    if (pickerCatalog.groups !== groups) {
        pickerCatalog = {groups, catalog: groups.map((group) => ({
            ...group,
            group: String(group?.key || ""),
            fields: (Array.isArray(group?.options) ? group.options : []).filter((option) => String(option?.key || "") !== "").map((option) => ({
                field: String(option.key),
                label: String(option.label || option.key),
                key: String(option.column_key || (String(group.key) + "." + String(option.key))),
                help: String(option.help || ""),
            })),
        }))};
    }
    return pickerCatalog.catalog;
}

/**
 * The catalog for one column. A column the server no longer offers, which happens for a
 * superseded column in MediaColumnReferenceCatalog::LEGACY_HIDDEN_COLUMNS, still renders in the
 * table, so it is added and the row keeps showing which one it is.
 *
 * @param {{source: string, field: string}} column
 * @returns {Array<*>}
 */
function columnPickerCatalogFor(column) {
    const catalog = columnPickerCatalog();
    const group = catalog.find((candidate) => candidate.group === column.source);
    if (!group || column.field === "" || group.fields.some((field) => field.field === column.field)) {
        return catalog;
    }
    const key = column.source + "." + column.field;
    const added = {field: column.field, label: getDefaultLabel(key), key};
    return catalog.map((candidate) => candidate === group ? {...group, fields: [...group.fields, added]} : candidate);
}

/**
 * Builds the ComboboxOption list for the format selector.
 * @param {string} columnKey
 * @returns {import('app/combobox').ComboboxOption[]}
 */
function buildFormatOptionArray(columnKey) {
    const opts = formatOptionsForColumn(columnKey);
    return Object.entries(opts).map(([key, label]) => ({
        value: key,
        label: String(label),
    }));
}

/** @param {string} mode */
function updateBuilderModeLabel(mode) {
    const node = document.getElementById("column-builder-mode-label");

    syncBuilderDeleteButton("column", mode);

    if (!(node instanceof HTMLElement)) {
        return;
    }

    if (appState.columnBuilderDirty || _columnBuilderShowsTabDraft) {
        node.textContent = "Unsaved changes";
        node.dataset.dirty = "1";
        node.hidden = false;
    } else if (mode === "create") {
        node.textContent = "New Preset";
        node.dataset.dirty = "";
        node.hidden = false;
    } else {
        node.textContent = "";
        node.dataset.dirty = "";
        node.hidden = true;
    }
}

/**
 * @param {string|null} [presetId]
 * @returns {string|null}
 */
function resolveEditableColumnPresetId(presetId = null) {
    const availableIds = shownPresetsFirst(appState.columnPresets)
        .map((/** @type {Record<string, unknown>} */ preset) => String(preset?.id || ""))
        .filter((id) => id !== "");
    if (availableIds.length === 0) {
        return null;
    }

    const requestedId = String(presetId || "").trim();
    if (requestedId !== "" && !isBuiltInColumnPreset(requestedId) && availableIds.includes(requestedId)) {
        return requestedId;
    }

    const currentId = String(appState.currentColumnPresetId || "").trim();
    if (currentId !== "" && !isBuiltInColumnPreset(currentId) && availableIds.includes(currentId)) {
        return currentId;
    }

    return availableIds[0] || null;
}

/**
 * The open builder's place on the Escape stack. Escape does what Close does, so an unsaved
 * edit is asked about first.
 * @type {import("app/escape-layers").EscapeLayer|null}
 */
let builderEscapeLayer = null;

/** @param {string|null} [presetId] */
async function openColumnBuilder(presetId = null) {
    const panel = document.getElementById("column-builder-panel");
    if (!panel) {
        return;
    }

    // Reset to the default builder view rather than export, import or templates.
    setBuilderView("column", "default");

    appState.columnBuilderDirty = false;

    // Show the modal, or the inline panel when there is no modal.
    const modal = document.getElementById("column-builder-modal");
    if (modal) {
        if (modal.hidden) {
            builderEscapeLayer = pushLayer({element: modal, dismiss: () => void closeColumnBuilder(), returnFocus: focusedOpener()});
        }
        modal.hidden = false;
        document.body.classList.add("column-builder-open");
    } else {
        const inlinePanel = document.getElementById("column-builder-panel");
        if (inlinePanel) {
            /** @type {HTMLElement} */ (inlinePanel).style.display = "";
        }
    }
    if (!await prepareBuilderCatalog("column", loadColumnCatalog)) {
        return;
    }

    const mode = presetId ? "edit" : "create";
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-preset-id"));
    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-name"));

    appState.columnBuilderMode = mode;
    _columnBuilderShowsTabDraft = mode === "edit" && columnDraftHeld(String(presetId));
    clearBuilderStatus("column");

    if (mode === "edit") {
        const preset = appState.columnPresets.find((/** @type {Record<string, unknown>} */ item) => String(item.id) === String(presetId));
        if (preset) {
            appState.columnBuilderColumns = tabColumns(String(presetId)).map((column) => normalizeBuilderColumn(column));
            _columnBuilderOriginalName = String(preset.name || "");
            if (nameInput) {
                nameInput.value = _columnBuilderOriginalName;
            }
            showBuilderDescription("column", presetDescription(preset));
        } else {
            // The bootstrap copies the table's columns as they are, and the labels and formats
            // need the catalog this open loaded.
            appState.columnBuilderColumns = appState.columnBuilderColumns.map((column) => normalizeBuilderColumn(column));
        }
    } else {
        appState.columnBuilderColumns = defaultNewPresetBuilderColumns();
        _columnBuilderOriginalName = "";
        if (nameInput) {
            nameInput.value = "";
        }
        showBuilderDescription("column", "");
    }

    if (presetIdInput) {
        presetIdInput.value = mode === "edit" ? String(presetId) : "";
    }

    updateBuilderModeLabel(mode);

    // Sync the modal's preset selector. A builder opened afresh holds no draft the person
    // started, so its list takes a choice once it lists a preset.
    if (mode === "edit" && presetId) {
        getCombobox("column-builder-preset-combo")?.setValue(String(presetId), true);
    }
    holdBuilderDraft("column", false);

    renderColumnBuilderRows();
    renderColumnPresetSelect();
    // Save waits for an edit, and the tab's changes are one before the builder hears an event.
    if (modal) {
        refreshCommit(modal);
    }
}

/** @returns {boolean} */
function columnBuilderNameIsDirty() {
    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-name"));
    if (!nameInput) {
        return false;
    }
    return nameInput.value.trim() !== _columnBuilderOriginalName.trim();
}

/**
 * Whether the column builder holds an edit its last load or save does not, this tab's changes
 * from the table's header included. The preset picker, New Preset and Duplicate ask before
 * discarding one.
 * @returns {boolean}
 */
function columnBuilderHasUnsavedEdit() {
    return columnBuilderHasOwnEdit() || _columnBuilderShowsTabDraft;
}

/**
 * Whether the column builder holds an edit made in it, which Close asks about.
 * @returns {boolean}
 */
function columnBuilderHasOwnEdit() {
    return appState.columnBuilderDirty || columnBuilderNameIsDirty() || builderDescriptionIsDirty("column");
}

/** Enables the preset menu's Revert Changes while there is something to revert. */
function syncColumnRevertEntry() {
    const revert = document.getElementById("column-builder-revert");
    if (revert instanceof HTMLButtonElement) {
        revert.disabled = !columnBuilderHasUnsavedEdit();
    }
}

/**
 * Discards this tab's changes the builder opened with, once the person agreed to discard its
 * unsaved changes, and shows the preset as saved.
 */
function discardShownColumnDraft() {
    if (_columnBuilderShowsTabDraft) {
        _columnBuilderShowsTabDraft = false;
        clearColumnDraft();
        fetchTable();
    }
}

/**
 * @param {boolean} [forceClose]
 * @returns {Promise<boolean>}
 */
async function closeColumnBuilder(forceClose = false) {
    const panel = document.getElementById("column-builder-panel");
    if (!panel) {
        return false;
    }

    if (!forceClose && isColumnBuilderOpen() && columnBuilderHasOwnEdit()) {
        const shouldClose = await confirmDialog({
            title: "Discard changes?",
            message: "Closing discards your unsaved column preset changes.",
            variant: "warning",
            okLabel: "Discard",
        });
        if (!shouldClose) {
            return false;
        }
    }

    // Hide the modal, or the inline panel when there is no modal.
    closeColumnPicker();
    const modal = document.getElementById("column-builder-modal");
    builderEscapeLayer?.release();
    builderEscapeLayer = null;
    if (modal) {
        modal.hidden = true;
        document.body.classList.remove("column-builder-open");
    } else {
        const inlinePanel = document.getElementById("column-builder-panel");
        if (inlinePanel) {
            /** @type {HTMLElement} */ (inlinePanel).style.display = "none";
        }
    }
    appState.columnBuilderDirty = false;
    _columnBuilderShowsTabDraft = false;
    updateBuilderModeLabel(appState.columnBuilderMode);
    renderColumnPresetSelect();
    return true;
}

function markColumnBuilderDirty() {
    appState.columnBuilderDirty = true;
    clearBuilderStatus("column");
    updateBuilderModeLabel(appState.columnBuilderMode);
    renderColumnPresetSelect();
}

/**
 * @param {number} fromIndex
 * @param {number} toIndex
 * @returns {boolean}
 */
function reorderColumnBuilderRows(fromIndex, toIndex) {
    if (fromIndex < 0 || toIndex < 0) {
        return false;
    }
    if (fromIndex >= appState.columnBuilderColumns.length || toIndex >= appState.columnBuilderColumns.length) {
        return false;
    }
    if (fromIndex === toIndex) {
        return false;
    }
    if (!canMoveColumnBuilderRowToIndex(fromIndex, toIndex)) {
        return false;
    }

    const [moved] = appState.columnBuilderColumns.splice(fromIndex, 1);
    appState.columnBuilderColumns.splice(toIndex, 0, moved);
    return true;
}

/** @returns {number} */
function getPinnedColumnBuilderCount() {
    let pinnedCount = 0;
    for (const column of appState.columnBuilderColumns) {
        if (!column?.pinned) {
            break;
        }
        pinnedCount += 1;
    }
    return pinnedCount;
}

/**
 * @param {number} fromIndex
 * @param {number} toIndex
 * @returns {boolean}
 */
function canMoveColumnBuilderRowToIndex(fromIndex, toIndex) {
    const total = appState.columnBuilderColumns.length;
    if (fromIndex < 0 || toIndex < 0 || fromIndex >= total || toIndex >= total) {
        return false;
    }

    const fromPinned = Boolean(appState.columnBuilderColumns[fromIndex]?.pinned);
    const pinnedCount = getPinnedColumnBuilderCount();

    if (fromPinned) {
        return toIndex < pinnedCount;
    }

    return toIndex >= pinnedCount;
}

/**
 * @param {number} fromIndex
 * @param {number} hoverIndex
 * @param {string} placement
 * @returns {number}
 */
function getColumnBuilderDropIndex(fromIndex, hoverIndex, placement) {
    const total = appState.columnBuilderColumns.length;
    if (fromIndex < 0 || hoverIndex < 0 || total === 0) {
        return fromIndex;
    }

    let target = placement === "after" ? hoverIndex + 1 : hoverIndex;
    if (fromIndex < target) {
        target -= 1;
    }

    return Math.max(0, Math.min(target, total - 1));
}

/**
 * Returns the active drag's source row index, or -1 when no row drag is running.
 *
 * `appState.columnBuilderDragIndex` is null outside a drag and `Number(null)` is 0, so
 * coercing it inline makes an external drag, such as a file from the desktop or dragged
 * text, look like a drag of row 0 and dropping it on the builder reorders the preset. The
 * filter and style builders guard on `!== null`, and this is the column builder's guard.
 *
 * @returns {number}
 */
function getActiveColumnBuilderDragIndex() {
    const raw = appState.columnBuilderDragIndex;
    return typeof raw === "number" && Number.isInteger(raw) && raw >= 0 ? raw : -1;
}

/**
 * Clears the drop-target markers, leaving `is-dragging` on the row being dragged.
 *
 * This runs on every dragover, so it leaves `is-dragging` alone. Removing it undims the
 * source row the moment the pointer crosses another row and the cue for which row was
 * picked up is lost for the rest of the drag.
 *
 * `data-drop-placement` goes with the classes, because `drop` reads it back off the hovered
 * row and a stale one from an earlier refused drag would be read instead.
 *
 * @param {HTMLElement} container
 */
function clearColumnBuilderDropMarkers(container) {
    container.querySelectorAll(".column-builder-row").forEach((el) => {
        const item = /** @type {HTMLElement} */ (el);
        item.classList.remove("is-drag-over-before", "is-drag-over-after", "is-invalid-drop-target");
        item.removeAttribute("data-drop-placement");
    });
}

/**
 * Clears the drop markers and the source row's `is-dragging`.
 *
 * Only the end of a drag, meaning drop and dragend, calls it.
 *
 * @param {HTMLElement} container
 */
function clearColumnBuilderDragIndicators(container) {
    clearColumnBuilderDropMarkers(container);
    container.querySelectorAll(".column-builder-row").forEach((el) => {
        /** @type {HTMLElement} */ (el).classList.remove("is-dragging");
    });
}

function renderColumnBuilderRows(targetId = "column-builder-rows") {
    const container = document.getElementById(targetId);
    if (!container) {
        return;
    }

    if (!Array.isArray(appState.columnBuilderColumns) || appState.columnBuilderColumns.length === 0) {
        appState.columnBuilderColumns = [normalizeBuilderColumn({key: "file.filename"})];
    }
    updateBuilderSourceWarning("column", appState.columnBuilderGroups, columnBuilderCurrentSources());

    if (!container.dataset.dragDropBound) {
        // Delegated drag and drop, bound once on the stable container, so a rerender that
        // clears innerHTML and rebuilds the rows never leaves the drag wired to a stale
        // element. Only the drag handle carries draggable="true", so a drag starts there
        // alone, selecting text in an input starts no row drag, and no mousedown arming
        // flag is needed. This mirrors track-editor-ordering.js.
        container.addEventListener("dragstart", (event) => {
            const handle = event.target instanceof Element ? event.target.closest(".shared-builder-drag-handle") : null;
            const row = handle instanceof Element ? handle.closest(".column-builder-row") : null;
            if (!(row instanceof HTMLElement)) {
                event.preventDefault();
                return;
            }
            const idx = columnRowIndex(row);
            if (idx < 0) {
                event.preventDefault();
                return;
            }
            appState.columnBuilderDragIndex = idx;
            row.classList.add("is-dragging");
            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = "move";
                event.dataTransfer.setData("text/plain", String(idx));
            }
        });

        container.addEventListener("dragover", (event) => {
            const fromIndex = getActiveColumnBuilderDragIndex();
            if (fromIndex < 0) {
                return;
            }
            const row = event.target instanceof Element ? event.target.closest(".column-builder-row") : null;
            // Empty space inside the container, away from any row, accepts a drop that
            // moves the source to the end. The row markers are cleared too, because the
            // last hovered row's insertion line would point at a landing spot the drop
            // does not use.
            if (!(row instanceof HTMLElement)) {
                clearColumnBuilderDropMarkers(container);
                event.preventDefault();
                if (event.dataTransfer) {
                    event.dataTransfer.dropEffect = "move";
                }
                return;
            }
            const toIndex = columnRowIndex(row);
            if (toIndex < 0 || toIndex === fromIndex) {
                return;
            }
            clearColumnBuilderDropMarkers(container);
            const fromPinned = Boolean(appState.columnBuilderColumns[fromIndex]?.pinned);
            const toPinned = Boolean(appState.columnBuilderColumns[toIndex]?.pinned);
            if (fromPinned !== toPinned) {
                row.removeAttribute("data-drop-placement");
                row.classList.add("is-invalid-drop-target");
                if (event.dataTransfer) {
                    event.dataTransfer.dropEffect = "none";
                }
                return;
            }
            event.preventDefault();
            if (event.dataTransfer) {
                event.dataTransfer.dropEffect = "move";
            }
            const rect = row.getBoundingClientRect();
            const placement = event.clientY >= (rect.top + rect.height / 2) ? "after" : "before";
            row.setAttribute("data-drop-placement", placement);
            markDropLine(row, placement === "after");
        });

        container.addEventListener("dragleave", (event) => {
            const row = event.target instanceof Element ? event.target.closest(".column-builder-row") : null;
            if (row instanceof HTMLElement) {
                row.classList.remove("is-drag-over-before", "is-drag-over-after", "is-invalid-drop-target");
            }
        });

        container.addEventListener("drop", (event) => {
            event.preventDefault();
            const fromIndex = getActiveColumnBuilderDragIndex();
            if (fromIndex < 0) {
                return;
            }
            const row = event.target instanceof Element ? event.target.closest(".column-builder-row") : null;
            if (row instanceof HTMLElement) {
                const hoverIndex = columnRowIndex(row);
                const placement = String(row.getAttribute("data-drop-placement") || "before");
                const toIndex = getColumnBuilderDropIndex(fromIndex, hoverIndex, placement);
                if (canMoveColumnBuilderRowToIndex(fromIndex, toIndex) && reorderColumnBuilderRows(fromIndex, toIndex)) {
                    appState.columnBuilderDragIndex = null;
                    markColumnBuilderDirty();
                    syncColumnBuilderRows();
                    clearColumnBuilderDragIndicators(container);
                    return;
                }
            } else {
                // A drop inside the container but not on a row moves to the end. This
                // matches the dragover branch above, which advertises a valid move for
                // anything that is not a row, so testing `event.target === container` here
                // would refuse a drop the cursor had just accepted.
                const toIndex = appState.columnBuilderColumns.length - 1;
                if (reorderColumnBuilderRows(fromIndex, toIndex)) {
                    appState.columnBuilderDragIndex = null;
                    markColumnBuilderDirty();
                    syncColumnBuilderRows();
                    clearColumnBuilderDragIndicators(container);
                    return;
                }
            }
            clearColumnBuilderDragIndicators(container);
            appState.columnBuilderDragIndex = null;
        });

        container.addEventListener("dragend", () => {
            appState.columnBuilderDragIndex = null;
            clearColumnBuilderDragIndicators(container);
        });

        container.dataset.dragDropBound = "1";
    }

    columnRows.render(container, appState.columnBuilderColumns);
    bindColumnRowEvents(container);
}

/** The rows of the preset the builder edits. @returns {HTMLElement|null} */
const columnRowsContainer = () => document.getElementById("column-builder-rows");

/** The place of a row in the builder. @param {Element} row @returns {number} */
const columnRowIndex = (row) => Array.from(row.parentElement?.querySelectorAll(".column-builder-row") || []).indexOf(row);

/** Says which sources the columns name that are not connected. */
function refreshColumnBuilderNotes() {
    updateBuilderSourceWarning("column", appState.columnBuilderGroups, columnBuilderCurrentSources());
}

/** Brings the rows in step after a column was added, removed, or moved. */
function syncColumnBuilderRows() {
    const container = columnRowsContainer();
    if (!container || appState.columnBuilderColumns.length === 0) {
        renderColumnBuilderRows();
        return;
    }
    refreshColumnBuilderNotes();
    columnRows.sync(container, appState.columnBuilderColumns);
}

/** Draws the rows of these columns again. @param {Set<*>} columns */
function redrawColumnBuilderColumns(columns) {
    const container = columnRowsContainer();
    if (container) {
        refreshColumnBuilderNotes();
        columnRows.redrawWhere(container, appState.columnBuilderColumns, (column) => columns.has(column));
    }
}

/** The comboboxes of each drawn row. @type {WeakMap<Element, import("app/combobox").ComboboxApi[]>} */
const rowComboboxes = new WeakMap();

/** The id each column's row keeps while the column moves. @type {WeakMap<object, string>} */
const columnIds = new WeakMap();
let lastColumnId = 0;

/** @param {object} column @returns {string} */
function columnId(column) {
    const id = columnIds.get(column) || "column-" + (++lastColumnId);
    columnIds.set(column, id);
    return id;
}

const columnRows = createBuilderRows({
    rowClass: "column-builder-row shared-builder-row",
    id: (column) => columnId(column),
    html: columnRowHtml,
    mount: (row, column) => row.classList.toggle("is-disabled", column.enabled === false),
    release: (row) => {
        rowComboboxes.get(row)?.forEach((combobox) => combobox.destroy());
        if (row.querySelector('.columns-picker-trigger[aria-expanded="true"]')) {
            closeColumnPicker();
        }
    },
    renumber: (row, index) => {
        const number = row.querySelector(".shared-builder-row-num");
        if (number) {
            number.textContent = String(index + 1);
        }
    },
});

/** The combobox a row shows its format in. @param {ColumnBuilderColumn} column */
const formatComboboxConfig = (column) => ({
    options: buildFormatOptionArray(normalizeColumnKey(column.key)), value: column.format || "auto", className: "column-builder-format", ariaLabel: "Format",
});

/**
 * The combobox a row shows its width in. A width on the list shows its label, and any other width
 * shows as the list writes its widths, such as "80 px".
 *
 * @param {ColumnBuilderColumn} column
 */
const widthComboboxConfig = (column) => {
    const width = column.width || "auto";
    return {
        options: WIDTH_PRESET_OPTIONS, value: widthComboboxValue(width),
        className: "column-builder-width", freeText: true, ariaLabel: "Width",
    };
};

/** @param {ColumnBuilderColumn} columnConfig @param {number} index @returns {string} */
function columnRowHtml(columnConfig, index) {
    const split = splitColumnKey(normalizeColumnKey(columnConfig.key));
    const column = {source: split.group, field: split.column};
    const sourceUnavailable = !sourceIsAvailable(appState.columnBuilderGroups, split.group);
    const isPinned = Boolean(columnConfig.pinned);
    const sortButton = columnSortButtonState(columnConfig);
    return `<div class="column-builder-row shared-builder-row${isPinned ? " is-pinned" : ""}${sourceUnavailable ? " is-source-unavailable" : ""}" data-rule-id="${columnId(columnConfig)}">
            <div class="shared-builder-row-ctl">
                <label class="shared-builder-enabled-label" data-tooltip="Enable/disable column">
                    <input class="shared-builder-enabled-check" type="checkbox" data-action="toggle-enabled"${columnConfig.enabled !== false ? " checked" : ""}>
                </label>
                <button class="shared-builder-drag-handle" data-tooltip="Drag to reorder" aria-label="Drag to reorder" type="button" tabindex="-1" draggable="true">⣿</button>
                <span class="shared-builder-row-num">${index + 1}</span>
            </div>
            <div class="column-builder-column" data-role="column">${columnTriggerHtml(columnPickerCatalogFor(column), isWholeColumn(column) ? [column] : [], {
                attributes: 'data-action="open-column"', empty: "Choose Column", title: "Choose the column this row shows",
            })}</div>
            <div class="column-builder-format-combobox shared-builder-labeled" data-role="format-combo">${cellLabelHtml("Format")}${restingComboboxHtml(formatComboboxConfig(columnConfig))}</div>
            <div class="column-builder-width-combobox shared-builder-labeled" data-role="width-combo">${cellLabelHtml("Width")}${restingComboboxHtml(widthComboboxConfig(columnConfig))}</div>
            <input class="column-builder-label" data-role="label" type="text" value="${escapeHtml(columnConfig.label || "")}" placeholder="Custom column name" aria-label="Name">
            <button class="btn btn--icon column-builder-icon-button${isPinned ? " btn--active" : ""}" data-tooltip="${isPinned ? "Unpins this column and all columns below." : "Pins this column and all columns above."}" aria-label="${isPinned ? "Unpin column" : "Pin column"}" type="button" data-action="toggle-pin"><i class="${iconClasses("pin")}"></i></button>
            <button class="btn btn--icon column-builder-icon-button${columnConfig.highlight ? " btn--active" : ""}" data-tooltip="${columnConfig.highlight ? "Remove highlight" : "Highlight column"}" aria-label="${columnConfig.highlight ? "Remove highlight" : "Highlight column"}" type="button" data-action="toggle-highlight"><i class="${iconClasses("highlight-column")}"></i></button>
            <button class="btn btn--icon column-builder-icon-button${sortButton.active ? " btn--active" : ""}" data-tooltip="${escapeHtml(sortButton.tooltip)}" aria-label="${escapeHtml(sortButton.label)}" type="button" data-action="cycle-sort"${sortButton.disabled ? " disabled" : ""}><i class="${iconClasses(sortButton.icon)}"></i></button>
            <div class="shared-builder-row-actions">
                <button class="shared-builder-row-action shared-builder-row-remove" data-tooltip="Remove" aria-label="Remove" type="button" data-action="remove">−</button>
                <button class="shared-builder-row-action shared-builder-row-duplicate" data-tooltip="Duplicate row" aria-label="Duplicate row" type="button" data-action="duplicate">◻</button>
                <button class="shared-builder-row-action shared-builder-row-add" data-tooltip="Add row below" aria-label="Add row below" type="button" data-action="insert-after">+</button>
            </div>
        </div>`;
}

/** The column a control's row edits. @param {EventTarget|null} target @returns {ColumnBuilderColumn|null} */
function columnOfControl(target) {
    const row = target instanceof Element ? target.closest(".column-builder-row") : null;
    const id = row?.getAttribute("data-rule-id") || "";
    return appState.columnBuilderColumns.find((column) => columnIds.get(column) === id) || null;
}

/**
 * Binds the rows' events once, on the container that outlives them.
 *
 * @param {HTMLElement} container
 */
function bindColumnRowEvents(container) {
    bindRestingComboboxes(container, buildRowCombobox);
    if (container.dataset.columnEventsBound === "1") {
        return;
    }
    container.dataset.columnEventsBound = "1";
    container.addEventListener("click", (event) => {
        const button = event.target instanceof Element ? event.target.closest("button[data-action]") : null;
        const column = columnOfControl(button);
        if (!(button instanceof HTMLElement) || !column) {
            return;
        }
        const action = String(button.dataset.action || "");
        if (action === "open-column") {
            openColumnOfRow(column, button);
            return;
        }
        mutateColumnBuilder(action, appState.columnBuilderColumns.indexOf(column));
    });
    container.addEventListener("input", (event) => {
        const input = event.target instanceof HTMLInputElement && event.target.dataset.role === "label" ? event.target : null;
        const column = columnOfControl(input);
        if (input && column) {
            column.label = input.value.trim();
            markColumnBuilderDirty();
        }
    });
    container.addEventListener("change", (event) => {
        const checkbox = event.target instanceof HTMLInputElement && event.target.dataset.action === "toggle-enabled" ? event.target : null;
        const column = columnOfControl(checkbox);
        if (!checkbox || !column) {
            return;
        }
        column.enabled = checkbox.checked;
        markColumnBuilderDirty();
        // A preset sorts by a column it shows, so hiding the column drops its sort, as the
        // server's normalizer would on save. The redraw also shows the sort button's new state.
        if (!column.enabled) {
            column.sort = "";
        }
        redrawColumnBuilderColumns(new Set([column]));
    });
}

/** Opens the column picker under a row's Column cell. @param {ColumnBuilderColumn} column @param {HTMLElement} button */
function openColumnOfRow(column, button) {
    const split = splitColumnKey(normalizeColumnKey(column.key));
    const current = {source: split.group, field: split.column};
    toggleColumnPicker(button, {
        groups: sourceGroupsForReferences(columnPickerCatalogFor(current), columnBuilderCurrentSources()),
        columns: isWholeColumn(current) ? [current] : [],
        onChange: ([picked]) => {
            applyBuilderColumnSelection(appState.columnBuilderColumns.indexOf(column), picked.source, picked.field);
            markColumnBuilderDirty();
        },
        onClose: (restoreFocus) => {
            redrawColumnBuilderColumns(new Set([column]));
            if (restoreFocus) {
                const container = columnRowsContainer();
                const row = container ? columnRows.rowOf(container, columnId(column)) : null;
                /** @type {HTMLElement|null} */ (row?.querySelector('[data-action="open-column"]'))?.focus();
            }
        },
    });
}

/**
 * Builds the format or width combobox of a row.
 *
 * @param {HTMLElement} host
 * @returns {import("app/combobox").ComboboxApi|null}
 */
function buildRowCombobox(host) {
    const row = host.closest(".column-builder-row");
    const column = columnOfControl(host);
    if (!row || !column) {
        return null;
    }
    const combobox = host.dataset.role === "width-combo" ? buildWidthCombobox(host, column) : buildFormatCombobox(host, column);
    rowComboboxes.set(row, [...(rowComboboxes.get(row) || []), combobox]);
    return combobox;
}

/** @param {HTMLElement} host @param {ColumnBuilderColumn} column */
function buildFormatCombobox(host, column) {
    const {options, value, className, ariaLabel} = formatComboboxConfig(column);
    return createComboBox({
        container: host,
        ariaLabel,
        options,
        selectedValue: value,
        placeholder: "",
        onChange: (next) => {
            column.format = next;
            markColumnBuilderDirty();
        },
        className,
    });
}

/** Builds the width combobox, whose free text takes any pixel width. @param {HTMLElement} host @param {ColumnBuilderColumn} column */
function buildWidthCombobox(host, column) {
    const {options, value, className, ariaLabel} = widthComboboxConfig(column);
    const combobox = createComboBox({
        container: host,
        ariaLabel,
        options,
        selectedValue: value,
        placeholder: "Width",
        allowFreeText: true,
        onChange: (next) => {
            // "custom" is not normalized, because a value is about to be typed. The
            // existing width stays until that value is committed.
            if (next === "custom") {
                const input = /** @type {HTMLInputElement | null} */ (host.querySelector(".combobox-input"));
                if (input) {
                    input.value = "";
                    // Restores the original once, when the field blurs with nothing typed.
                    const restoreOnEmptyBlur = () => {
                        if (input.value.trim() === "") {
                            combobox.setValue(value, true);
                        }
                        input.removeEventListener("blur", restoreOnEmptyBlur);
                    };
                    input.addEventListener("blur", restoreOnEmptyBlur, {once: true});
                    input.focus();
                    input.setSelectionRange(0, 0);
                }
                return;
            }
            const normalized = normalizeWidthInput(next || "auto");
            // A typed value shows as the list writes widths, so "abc" becomes Auto and
            // "120px" becomes "120 px".
            const shown = widthComboboxValue(normalized);
            if (shown !== next) {
                combobox.setValue(shown, true);
            }
            column.width = normalized;
            markColumnBuilderDirty();
        },
        className,
    });
    return combobox;
}

/**
 * What a row's sort button draws: its icon, its name, its tooltip, whether it is lit, and
 * whether the column can sort at all. A hidden column, or one whose metadata has no sort key,
 * cannot. The name says the state, and the tooltip says what the sort does, while the help over
 * the column of sort buttons says what a sort does in Folder View, which no hover holds.
 *
 * @param {ColumnBuilderColumn} column
 * @returns {{icon: string, label: string, tooltip: string, active: boolean, disabled: boolean}}
 */
function columnSortButtonState(column) {
    const sortable = column.enabled !== false && String(getColumnMeta(column.key)?.sort_key || "") !== "";
    if (!sortable) {
        return {icon: "column-sort-none", label: "Cannot sort by this column", tooltip: "Tabularr cannot sort the files by this column.", active: false, disabled: true};
    }
    if (column.sort === "asc") {
        return {icon: "column-sort-asc", label: "Sorted ascending", tooltip: "Sorts the files in ascending order.", active: true, disabled: false};
    }
    if (column.sort === "desc") {
        return {icon: "column-sort-desc", label: "Sorted descending", tooltip: "Sorts the files in descending order.", active: true, disabled: false};
    }
    return {icon: "column-sort-none", label: "Sort files by this column", tooltip: "Sorts the files by this column.", active: false, disabled: false};
}

/**
 * Steps one row's sort from none to ascending to descending and back to none. A preset
 * sorts by one column, so giving this row a direction clears every other row's.
 *
 * @param {number} index
 */
function cycleColumnBuilderSort(index) {
    const column = /** @type {ColumnBuilderColumn | undefined} */ (appState.columnBuilderColumns[index]);
    if (!column || columnSortButtonState(column).disabled) {
        return;
    }
    /** @type {Record<ColumnSortDirection, ColumnSortDirection>} */
    const next = {"": "asc", asc: "desc", desc: ""};
    const nextSort = next[normalizeColumnSortDirection(column.sort)];
    /** @type {ColumnBuilderColumn[]} */ (appState.columnBuilderColumns).forEach((other) => {
        other.sort = "";
    });
    column.sort = nextSort;
}

/**
 * The sort a column preset declares, as its column's sort key and a direction, or null
 * when it declares none. It mirrors MediaColumnReferenceCatalog::presetSort(): the first
 * enabled column that names a direction and whose metadata has a sort key.
 *
 * @param {unknown} columns
 * @param {Record<string, string>} sortKeys
 * @returns {{sort: string, dir: "asc" | "desc"} | null}
 */
function columnPresetSort(columns, sortKeys) {
    if (!Array.isArray(columns)) {
        return null;
    }
    for (const column of columns) {
        const dir = normalizeColumnSortDirection(column?.sort);
        if (dir === "" || column?.enabled === false) {
            continue;
        }
        const key = normalizeColumnKey(String(column?.key || ""));
        const sortKey = String(Object.hasOwn(sortKeys, key) ? sortKeys[key] : "");
        if (sortKey !== "") {
            return {sort: sortKey, dir};
        }
    }
    return null;
}

/**
 * Points the table's sort at the one a column preset declares, or at the saved default
 * when it declares none. Picking a preset states a sort, so this replaces a header click.
 * The next table fetch sends it.
 *
 * @param {string} presetId
 */
function applyColumnPresetSort(presetId) {
    // The Posters view has a sort of its own, and the server takes the preset's where none is named.
    if (showsTitles()) {
        const postersSort = document.getElementById("filter-posters-sort");
        if (postersSort instanceof HTMLInputElement) {
            postersSort.value = "";
        }
        return;
    }
    const preset = appState.columnPresets.find((item) => String(item?.id || "") === presetId);
    const sort = columnPresetSort(preset?.columns, appState.columnSortKeys) ?? appState.defaultSort;
    if (!sort) {
        return;
    }
    const sortInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-sort"));
    const dirInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-dir"));
    if (sortInput) {
        sortInput.value = sort.sort;
    }
    if (dirInput) {
        dirInput.value = sort.dir;
    }
}

/**
 * @param {string} action
 * @param {number} index
 */
function mutateColumnBuilder(action, index) {
    if (action === "insert-after") {
        addColumnBuilderRow(index + 1);
        return;
    }

    if (action === "duplicate") {
        duplicateColumnBuilderRow(index);
        return;
    }

    if (action === "remove") {
        const removed = appState.columnBuilderColumns[index];
        appState.columnBuilderColumns.splice(index, 1);
        // eslint-disable-next-line no-console
        console.debug("[ColumnPresetSave] remove idx=" + index + " key=" + JSON.stringify(removed?.key));
    }

    const before = appState.columnBuilderColumns.map((column) => [column, column.pinned, column.sort]);
    if (action === "cycle-sort") {
        cycleColumnBuilderSort(index);
    }

    if (action === "toggle-highlight" && appState.columnBuilderColumns[index]) {
        appState.columnBuilderColumns[index].highlight = !appState.columnBuilderColumns[index].highlight;
    }

    if (action === "toggle-pin") {
        const currentlyPinned = Boolean(appState.columnBuilderColumns[index]?.pinned);
        // eslint-disable-next-line no-console
        console.debug("[ColumnPresetSave] toggle-pin idx=" + index + " prev=" + currentlyPinned + " key=" + JSON.stringify(appState.columnBuilderColumns[index]?.key));
        if (currentlyPinned) {
            // Unpin this column and every column after it.
            for (let i = index; i < appState.columnBuilderColumns.length; i++) {
                appState.columnBuilderColumns[i].pinned = false;
            }
        } else {
            // Pin this column and every column before it, so the pinned block stays
            // contiguous from the left.
            for (let i = 0; i <= index; i++) {
                appState.columnBuilderColumns[i].pinned = true;
            }
        }
    }

    markColumnBuilderDirty();
    if (action === "remove") {
        syncColumnBuilderRows();
        return;
    }
    const changed = new Set(before.filter(([column, pinned, sort]) => column.pinned !== pinned || column.sort !== sort).map(([column]) => column));
    redrawColumnBuilderColumns(changed.add(appState.columnBuilderColumns[index]));
}

/**
 * @param {number} insertIndex
 * @returns {boolean}
 */
function shouldPinInsertedBuilderColumn(insertIndex) {
    for (let i = insertIndex; i < appState.columnBuilderColumns.length; i++) {
        if (appState.columnBuilderColumns[i]?.pinned) {
            return true;
        }
    }

    return false;
}

/**
 * Flashes the column builder row at the given DOM index.
 * @param {number} rowIndex
 */
function flashColumnBuilderRowByIndex(rowIndex) {
    const rows = document.querySelectorAll(".column-builder-row");
    const row = rows[rowIndex];
    if (row instanceof HTMLElement) {
        flashBuilderRow(row);
    }
}

/** @param {number|null} [insertIndex] */
function addColumnBuilderRow(insertIndex = null) {
    const nextColumn = createBlankBuilderColumn();
    let targetIndex = appState.columnBuilderColumns.length;
    if (Number.isInteger(insertIndex)) {
        targetIndex = Math.max(0, Math.min(Number(insertIndex), appState.columnBuilderColumns.length));
    }

    // Keep the pinned columns contiguous when inserting inside an existing pinned block.
    nextColumn.pinned = shouldPinInsertedBuilderColumn(targetIndex);
    appState.columnBuilderColumns.splice(targetIndex, 0, nextColumn);
    markColumnBuilderDirty();
    syncColumnBuilderRows();
    flashColumnBuilderRowByIndex(targetIndex);
}

/**
 * Duplicates the column builder row at the given index and inserts the copy after it.
 * @param {number} index
 */
function duplicateColumnBuilderRow(index) {
    const source = appState.columnBuilderColumns[index];
    if (!source) {
        return;
    }
    // Every field is copied, meaning the key, the label, the format, the width, wrap,
    // enabled and pinned, so the new row mirrors the source. Blanking the key and the label
    // leaves an empty row that reads as an added row rather than a duplicate. The filter and
    // style builders duplicate the whole rule, and this matches them.
    const clone = /** @type {ColumnBuilderColumn} */ (JSON.parse(JSON.stringify(source)));
    // A preset sorts by one column, so the sort stays on the source row.
    clone.sort = "";
    appState.columnBuilderColumns.splice(index + 1, 0, clone);
    markColumnBuilderDirty();
    syncColumnBuilderRows();
    flashColumnBuilderRowByIndex(index + 1);
}

/**
 * @param {string} url
 * @param {Record<string, string|string[]>} body
 * @returns {Promise<Record<string, unknown>>}
 */
async function postForm(url, body) {
    const result = await requestJson(url, {
        form: new URLSearchParams(/** @type {Record<string, string>} */ (body)),
        headers: {"HX-Request": "true"},
    });
    return result.ok ? result.data : {ok: false, error: result.message};
}

/**
 * Rings the name field with the danger accent and pops a warning toast beside it, for a
 * save with an empty preset name.
 *
 * The ring clears on the first keystroke.
 * @param {HTMLInputElement | null} nameInput
 */
function flagPresetNameRequired(nameInput) {
    if (nameInput) {
        nameInput.classList.add("is-invalid");
        // Focus first, because focusing scrolls the field into view and the toast's anchor
        // is measured after that scroll settles. Measured before it, the toast lands where
        // the input used to be.
        nameInput.focus();
        const clear = function () {
            nameInput.classList.remove("is-invalid");
            nameInput.removeEventListener("input", clear);
        };
        nameInput.addEventListener("input", clear);
    }

    toast.warning("Preset name is required.", nameInput ? {anchor: nameInput} : undefined);
}

/**
 * Says whether a preset save changed the `pinned` and `highlight` flags alone, leaving the
 * columns, their order, their label, format, wrap, enabled state and sort, and their widths as
 * they were.
 *
 * Both are applied to the existing `<th>`s as attributes and a layout pass,
 * so the full table reload, which is a `GET /media` that rerenders every row, is skipped and
 * a Save clicked right after opening the builder does not queue behind the field-population
 * fetches.
 *
 * The test is conservative. Anything that changes cell content or column structure, meaning
 * the order, the count, a key, a label, a format, wrap or enabled, is not layout only,
 * because the rows are server-rendered HTML and the client cannot render a cell. A width
 * change forces a reload too: the server resolves `auto` to each column's metadata
 * `default_width` and emits `data-width-mode` attributes in media-table.php, while the one
 * client entry point, `setTemporaryColumnWidth`, writes to the drag-resize preview store.
 * Neither reproduces the server semantics, so a client-applied width would drift from what a
 * reload renders.
 *
 * @param {ColumnBuilderColumn[] | undefined} before the preset's columns as they stood
 *   before this save, or undefined when there is no comparable prior state, such as a new
 *   preset or a different preset id.
 * @param {{key: string, label: string, format: string, width: string, pinned: boolean, wrap: boolean, enabled: boolean, highlight?: boolean, sort?: string}[]} after
 *   the column payload just posted to the server.
 * @returns {boolean}
 */
export function isLayoutOnlyChange(before, after) {
    if (!Array.isArray(before) || before.length !== after.length) {
        return false;
    }
    for (let i = 0; i < after.length; i++) {
        const prev = normalizeBuilderColumn(before[i]);
        const next = after[i];
        // The ordered key sequence has to match, because a reorder changes the order of the
        // server-rendered <td>s.
        if (String(prev.key) !== String(next.key)) {
            return false;
        }
        // Anything that changes cell content or structure forces a full reload.
        if (String(prev.label || "") !== String(next.label || "")) { return false; }
        if (String(prev.format || "auto") !== String(next.format || "auto")) { return false; }
        if (Boolean(prev.wrap ?? false) !== Boolean(next.wrap ?? false)) { return false; }
        if (Boolean(prev.enabled ?? true) !== Boolean(next.enabled ?? true)) { return false; }
        // A sort change reorders the rows, which only the server can do.
        if (prev.sort !== normalizeColumnSortDirection(next.sort)) { return false; }
        // Width is resolved on the server, where `auto` becomes `default_width` and
        // `data-width-mode`, so a change reloads.
        if (String(prev.width || "auto") !== String(next.width || "auto")) { return false; }
    }
    // Same length, same order, same content fields and same widths, so only pinned and
    // highlight can differ. A save that changed nothing lands here too and is safe.
    return true;
}

/**
 * Applies a change of pins and highlights to the live table without a server round trip.
 *
 * It mirrors the server's `<th>` attribute semantics: `data-pinned="1"` is present only when
 * pinned and is removed rather than set to "0" when unpinning, as partials/media-table.php
 * does. It then reruns `applyPinnedColumnOffsets()` in table-layout.js, which documents this
 * case, and the canvas grid reads the pinned set from the header cells.
 *
 * @param {{key: string, pinned: boolean, highlight?: boolean}[]} columnPayload
 */
function applyLayoutOnlyUpdate(columnPayload) {
    const table = document.querySelector("#media-table-wrapper .media-table");
    if (!table) {
        return;
    }

    const headersByKey = new Map();
    table.querySelectorAll("thead th[data-column-key]").forEach((th) => {
        headersByKey.set(String(th.getAttribute("data-column-key") || ""), th);
    });

    for (const column of columnPayload) {
        const th = headersByKey.get(String(column.key));
        if (th instanceof HTMLElement) {
            // The server emits data-pinned="1" only when pinned and omits it otherwise.
            if (column.pinned) {
                th.setAttribute("data-pinned", "1");
            } else {
                th.removeAttribute("data-pinned");
            }
            if (column.highlight) {
                th.setAttribute("data-highlight", "1");
            } else {
                th.removeAttribute("data-highlight");
            }
        }
    }

    // Sweep the sticky offsets across the table from the fresh data-pinned attributes.
    applyPinnedColumnOffsets();
    redrawCanvasColumns();
}

/**
 * Saves the column preset, with the Save button spinning for the whole round trip, which is
 * the server save, the preset list refresh, and the table relayout or refetch.
 * @returns {Promise<void>}
 */
async function saveColumnPreset() {
    return withBuilderSaveBusy("column", () => saveColumnPresetNow());
}

/**
 * Asks for a name and saves the builder's columns as a new preset, which the table and the
 * builder switch to. The preset the builder was editing keeps its saved columns.
 * @returns {Promise<void>}
 */
async function saveColumnPresetAsNew() {
    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-name"));
    const answer = await confirmAsk({
        title: "Save as New Preset",
        message: "Saves these columns as a new preset and switches the table to it.",
        variant: "primary",
        okLabel: "Save Preset",
        input: {label: "Name", value: uniquePresetDraftName(nameInput?.value.trim() || "New Preset", appState.columnPresets)},
    });
    const name = answer.confirmed ? answer.inputValue.trim() : "";
    if (name !== "") {
        await withBuilderSaveBusy("column", () => saveColumnPresetNow(name));
    }
}

/**
 * Puts the saved columns back in the builder and, where this tab holds unsaved changes, in the
 * table.
 * @returns {Promise<void>}
 */
async function revertColumnPreset() {
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-preset-id"));
    const presetId = String(presetIdInput?.value || "");
    if (!await confirmDialog({
        title: "Revert changes?",
        message: "Every change since the preset was last saved is discarded.",
        variant: "warning",
        okLabel: "Revert",
    })) {
        return;
    }
    const showedBuiltIn = presetId === "" && _columnBuilderShowsTabDraft;
    discardShownColumnDraft();
    if (presetId !== "") {
        await openColumnBuilder(presetId);
    } else if (showedBuiltIn) {
        await closeColumnBuilder(true);
    } else {
        cancelNewColumnPreset();
    }
}

/** @param {string} [newName] the name of a new preset to save the columns as */
async function saveColumnPresetNow(newName = "") {
    // Capture a width edit in progress, even with the field still focused.
    syncColumnBuilderRowsToState();

    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-name"));
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-preset-id"));

    const name = newName || (nameInput ? String(nameInput.value).trim() : "");
    if (name === "") {
        flagPresetNameRequired(nameInput);
        return;
    }

    // Snapshot the preset's columns as they stand before this save, so the diff afterwards
    // can tell a pin-only change from one that changes server-rendered cell content. It is
    // captured before the save response overwrites appState.columnPresets. A deep clone is
    // not needed, because isLayoutOnlyChange reads these fields alone. The applied-preset id
    // is captured too: the save response sets appState.currentColumnPresetId to the saved
    // preset, and the shortcut holds only where the table was already rendering that preset.
    // Saving a different preset from the builder's combo keeps the full reload, which is
    // what switches the table over to it.
    const editingPresetId = newName === "" ? String(presetIdInput?.value || "").trim() : "";
    const appliedPresetIdBeforeSave = String(appState.currentColumnPresetId || "").trim();
    const editingPreset = editingPresetId
        ? appState.columnPresets.find((item) => String(item?.id || "") === editingPresetId)
        : undefined;
    /** @type {Record<string, unknown>[] | undefined} */
    const previousColumns = editingPreset && Array.isArray(editingPreset.columns)
        ? /** @type {Record<string, unknown>[]} */ (editingPreset.columns)
        : undefined;

    const columns = /** @type {ColumnBuilderColumn[]} */ (appState.columnBuilderColumns);
    const columnPayload = columns.map((item) => ({
        key: item.key,
        label: String(item.label || "").trim() || getDefaultLabel(item.key),
        format: item.format || "auto",
        width: normalizeWidthInput(item.width || "auto"),
        pinned: Boolean(item.pinned ?? false),
        wrap: Boolean(item.wrap ?? false),
        enabled: item.enabled !== false,
        ...(item.highlight ? {highlight: true} : {}),
        ...(normalizeColumnSortDirection(item.sort) !== "" ? {sort: normalizeColumnSortDirection(item.sort)} : {}),
        ...(item.shows_for ? {shows_for: item.shows_for} : {}),
    }));

    // eslint-disable-next-line no-console
    console.debug("[ColumnPresetSave] Sending payload:", {
        name, columns: columnPayload, preset_id: String(presetIdInput?.value || ""), columnBuilderMode: appState.columnBuilderMode, columnBuilderDirty: appState.columnBuilderDirty,
    });

    // The builder stays open through the save, so an edit made while it is in flight marks
    // the builder dirty again and is not reported as saved.
    const wasDirty = appState.columnBuilderDirty;
    appState.columnBuilderDirty = false;
    const description = descriptionFields("column");
    const payload = await postForm("/ui/media/column-presets/save", {
        name, columns: columns.map((item) => item.key).join(","), columns_json: JSON.stringify(columnPayload), preset_id: editingPresetId,
        ...presetSourceFields("column", newName !== ""),
        ...description,
    });

    if (!payload.ok) {
        appState.columnBuilderDirty = appState.columnBuilderDirty || wasDirty;
        if (payload?.debug) {
            console.error("[web] column preset CSRF debug", payload.debug);
        }
        toast.error(extractErrorMessage(/** @type {Record<string, unknown>} */ (payload), "Failed to save preset."));
        return;
    }

    const data = /** @type {Record<string, unknown>} */ (payload.data || {});
    markBuilderDescriptionSaved("column", description.description ?? "");
    // The table showed the tab's changes, so the saved columns are not what it drew.
    const draftWasShown = columnDraftHeld();
    _columnBuilderShowsTabDraft = false;
    clearColumnDraft();
    if (newName !== "" && nameInput) {
        nameInput.value = newName;
    }
    if (data.saved_preset_id) {
        appState.currentColumnPresetId = String(data.saved_preset_id);
        // renderColumnPresetSelect() prefers the #column-preset-id hidden input's value
        // over appState, so it is updated here or the select reverts to the preset that was
        // showing before this save.
        const outerPresetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-preset-id"));
        if (outerPresetIdInput) {
            outerPresetIdInput.value = appState.currentColumnPresetId;
        }
    }
    if (Array.isArray(data.presets)) {
        appState.columnPresets = /** @type {Record<string, unknown>[]} */ (data.presets);
    }
    syncColumnPresetsBootstrap(data);
    adoptSavedColumnPreset(String(data.saved_preset_id || editingPresetId), name);
    renderColumnPresetSelect();

    // A save that switches the table to another preset, or changes the applied preset's
    // sort, applies that preset's sort. Any other save keeps a sort the user clicked.
    const savedPresetId = String(appState.currentColumnPresetId || "");
    const sortChanged = JSON.stringify(columnPresetSort(previousColumns, appState.columnSortKeys))
        !== JSON.stringify(columnPresetSort(columnPayload, appState.columnSortKeys));
    if (savedPresetId !== appliedPresetIdBeforeSave || sortChanged) {
        applyColumnPresetSort(savedPresetId);
    }

    // A pin-only change to the preset the table is already rendering is layout on the
    // client, because the cells are unchanged, so the full GET /media reload is skipped and
    // data-pinned is toggled and the layout swept in place. Anything else, meaning a content,
    // structure or width change, a different preset or a new preset, does the full reload.
    const pinOnlySaveOfAppliedPreset = editingPresetId !== ""
        && editingPresetId === appliedPresetIdBeforeSave
        && !draftWasShown
        && isLayoutOnlyChange(previousColumns, columnPayload);
    if (pinOnlySaveOfAppliedPreset) {
        applyLayoutOnlyUpdate(columnPayload);
    } else {
        fetchTable();
    }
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
function adoptSavedColumnPreset(savedId, name) {
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-preset-id"));
    _columnBuilderOriginalName = name;
    if (presetIdInput) {
        presetIdInput.value = savedId;
    }
    appState.columnBuilderPreCreatePresetId = null;
    appState.columnBuilderMode = "edit";

    // renderColumnPresetSelect(), which runs next, fills the builder's combobox from the mode
    // and the id set here, and syncs whether it takes a choice.
    holdBuilderDraft("column", false);
    updateBuilderModeLabel("edit");
    if (!columnBuilderHasUnsavedEdit()) {
        showBuilderSaved("column");
    }
}

/** @returns {string} */
function getActiveColumnBuilderPresetId() {
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-preset-id"));
    const fromBuilder = String(presetIdInput?.value || "").trim();
    if (fromBuilder !== "") {
        return fromBuilder;
    }

    const fromCurrent = String(appState.currentColumnPresetId || "").trim();
    if (fromCurrent !== "" && !isBuiltInColumnPreset(fromCurrent) && fromCurrent !== UNSAVED_COLUMN_PRESET_ID) {
        return fromCurrent;
    }

    return "";
}

/** @param {{value: string} | null} select */
function onColumnPresetChange(select) {
    if (!select) {
        return;
    }

    if (select.value === UNSAVED_COLUMN_PRESET_ID) {
        return;
    }

    appState.currentColumnPresetId = String(select.value || "");
    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-preset-id"));
    if (hiddenInput) {
        hiddenInput.value = appState.currentColumnPresetId;
    }
    if (isColumnBuilderOpen()) {
        void openColumnBuilder(resolveEditableColumnPresetId(appState.currentColumnPresetId));
    }
    applyColumnPresetSort(appState.currentColumnPresetId);

    // A dropdown selection does not persist a new default preset.
    submitFilters();
}

function openColumnBuilderFromSelect() {
    closePresetDropdown("column");
    if (isColumnBuilderOpen()) {
        void closeColumnBuilder();
        return;
    }

    const select = /** @type {HTMLSelectElement | null} */ (document.getElementById("column-preset-id"));
    const selected = String(select?.value || "");
    const editTarget = (selected === UNSAVED_COLUMN_PRESET_ID)
        ? null
        : resolveEditableColumnPresetId(selected || null);
    // The built-in layout is no preset to edit, so this tab's changes to it open as a new one.
    if (isBuiltInColumnPreset(selected) && columnDraftHeld()) {
        void openBuiltInColumnDraft(selected);
        return;
    }
    void openColumnBuilder(editTarget);
}

/**
 * Opens this tab's changes to a built-in layout as a new preset to name and save.
 *
 * @param {string} presetId
 */
async function openBuiltInColumnDraft(presetId) {
    await openColumnBuilder(null);
    if (!isColumnBuilderOpen()) {
        return;
    }
    loadColumnPresetDraft("My Columns", tabColumns(presetId));
    // The tab holds these changes, so closing the builder loses nothing.
    appState.columnBuilderDirty = false;
    _columnBuilderOriginalName = String(/** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-name"))?.value || "").trim();
    _columnBuilderShowsTabDraft = true;
    updateBuilderModeLabel("create");
}

/**
 * Starts a fresh column preset in create mode, resetting the builder to its defaults.
 *
 * It matches the equivalent function in the filter and style builders.
 * @returns {void}
 */
function startNewColumnPreset() {
    // Remember what was selected, so Cancel restores it.
    appState.columnBuilderPreCreatePresetId = getActiveColumnBuilderPresetId() || null;

    appState.columnBuilderColumns = defaultNewPresetBuilderColumns();
    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-name"));
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-preset-id"));
    _columnBuilderOriginalName = "";
    if (nameInput) {
        nameInput.value = "";
    }
    showBuilderDescription("column", "");
    if (presetIdInput) {
        presetIdInput.value = "";
    }
    getCombobox("column-builder-preset-combo")?.setValue("", true);
    holdBuilderDraft("column", true);
    appState.columnBuilderMode = "create";
    appState.columnBuilderDirty = false;
    _columnBuilderShowsTabDraft = false;
    clearBuilderStatus("column");
    updateBuilderModeLabel("create");
    renderColumnBuilderRows();
    if (nameInput) {
        nameInput.focus();
    }
}

/**
 * Loads portable columns as a new draft whose identity and content cannot diverge.
 *
 * @param {string} name
 * @param {Array<*>} columns
 * @param {string[]} [notes] what an import left out
 * @param {string} [description] what the template or the file says the preset does
 */
function loadColumnPresetDraft(name, columns, notes = [], description = "") {
    appState.columnBuilderPreCreatePresetId = getActiveColumnBuilderPresetId() || null;
    appState.columnBuilderColumns = columns.map((column) => normalizeBuilderColumn(column));
    if (appState.columnBuilderColumns.length === 0) {
        appState.columnBuilderColumns = [normalizeBuilderColumn({key: "file.filename"})];
    }

    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-name"));
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-preset-id"));
    _columnBuilderOriginalName = "";
    if (nameInput) {
        nameInput.value = uniquePresetDraftName(name, appState.columnPresets);
    }
    showBuilderDescription("column", description, {saved: false});
    if (presetIdInput) {
        presetIdInput.value = "";
    }
    getCombobox("column-builder-preset-combo")?.setValue("", true);
    holdBuilderDraft("column", true);

    appState.columnBuilderMode = "create";
    appState.columnBuilderDirty = true;
    _columnBuilderShowsTabDraft = false;
    clearBuilderStatus("column");
    updateBuilderModeLabel("create");
    setBuilderView("column", "default");
    renderColumnBuilderRows();
    showPresetNotes("column", notes);
}

/**
 * Cancels "New Preset" mode and restores the preset that was selected before it.
 */
function cancelNewColumnPreset() {
    holdBuilderDraft("column", false);

    const prevId = appState.columnBuilderPreCreatePresetId;
    appState.columnBuilderPreCreatePresetId = null;

    if (prevId) {
        // Reload the preset that was active before "New Preset" was clicked.
        void openColumnBuilder(prevId);
        return;
    }
    // With no previous preset, load the first available one.
    const availableIds = shownPresetsFirst(appState.columnPresets)
        .map(p => String(/** @type {Record<string,unknown>} */ (p).id || ""))
        .filter(id => id !== "");
    if (availableIds.length > 0) {
        void openColumnBuilder(availableIds[0]);
        return;
    }
    // With no preset at all, close the modal.
    void closeColumnBuilder();
}

async function duplicateSelectedColumnPreset() {
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-preset-id"));
    const sourcePresetId = String(presetIdInput?.value || "").trim();
    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-preset-id"));
    if (!sourcePresetId) {
        toast.warning("Save the current preset before duplicating.");
        return;
    }

    const payload = await postForm("/ui/media/column-presets/duplicate", {
        preset_id: sourcePresetId,
    });

    if (!payload.ok) {
        toast.error(extractErrorMessage(/** @type {Record<string, unknown>} */ (payload), "Failed to duplicate preset."));
        return;
    }

    const data = /** @type {Record<string, unknown>} */ (payload.data || payload);
    appState.currentColumnPresetId = String(data?.saved_preset_id || appState.currentColumnPresetId);
    if (hiddenInput) {
        hiddenInput.value = appState.currentColumnPresetId;
    }
    if (Array.isArray(data?.presets)) {
        appState.columnPresets = /** @type {Record<string, unknown>[]} */ (data.presets);
    }
    syncColumnPresetsBootstrap(data);
    if (isColumnBuilderOpen() && appState.currentColumnPresetId) {
        void openColumnBuilder(appState.currentColumnPresetId);
    }
    renderColumnPresetSelect();
    fetchTable();
}

async function deleteSelectedColumnPreset() {
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-preset-id"));
    const presetId = presetIdInput?.value || "";

    // Create mode has nothing to delete, so it cancels.
    if (!presetId) {
        cancelNewColumnPreset();
        return;
    }

    const preset = appState.columnPresets.find((/** @type {Record<string, unknown>} */ p) => String(p.id) === presetId);
    const name = preset ? String(preset.name || "") : presetId;
    if (!await confirmDialog({
        title: "Delete Preset",
        message: `Delete column preset "${isolate(name)}"?`,
        variant: "danger",
        okLabel: "Delete",
        detail: "A tab or tag workspace that uses it goes back to your default columns. This cannot be undone.",
    })) {
        return;
    }

    const result = await postForm("/ui/media/column-presets/delete", {preset_id: presetId});
    if (!result.ok) {
        toast.error(extractErrorMessage(/** @type {Record<string, unknown>} */ (result), "Failed to delete."));
        return;
    }

    const resultData = /** @type {Record<string, unknown>} */ (result.data || result);
    if (Array.isArray(resultData?.presets)) {
        appState.columnPresets = /** @type {Record<string, unknown>[]} */ (resultData.presets);
    }
    if (resultData?.saved_preset_id) {
        appState.currentColumnPresetId = String(resultData.saved_preset_id);
    }
    syncColumnPresetsBootstrap(resultData);
    appState.columnBuilderDirty = false;
    // Load the next available preset before rendering the select, so the combobox sees the
    // right value.
    const nextId = String(resultData?.saved_preset_id || (Array.isArray(resultData?.presets) && resultData.presets.length > 0 ? (shownPresetsFirst(resultData.presets)[0]?.id ?? "") : ""));
    if (nextId) {
        const pageInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-preset-id"));
        if (pageInput) {
            pageInput.value = nextId;
        }
        appState.currentColumnPresetId = nextId;
        void openColumnBuilder(nextId);
    } else {
        startNewColumnPreset();
    }
    renderColumnPresetSelect();

    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-preset-id"));
    if (hiddenInput) {
        hiddenInput.value = appState.currentColumnPresetId;
    }
    fetchTable();
}

/**
 * A column key with surrounding whitespace removed.
 *
 * @param {string} columnKey
 * @returns {string}
 */
function normalizeColumnKey(columnKey) {
    return String(columnKey || "").trim();
}

/**
 * @param {string} columnKey
 * @returns {Record<string, unknown> | null}
 */
function getColumnMeta(columnKey) {
    const key = normalizeColumnKey(columnKey);
    return /** @type {Record<string, unknown>[]} */ (appState.columnMetadata).find((/** @type {Record<string, unknown>} */ item) => String(item.key) === key) || null;
}

/**
 * @param {string} columnKey
 * @returns {string}
 */
function getDefaultLabel(columnKey) {
    return String(getColumnMeta(columnKey)?.label || splitColumnKey(columnKey).column || "Column");
}

/** @type {Array<{value: string, label: string}>} */
const WIDTH_PRESET_OPTIONS = [
    {value: "auto", label: "Auto"},
    {value: "30px", label: "30 px"},
    {value: "90px", label: "90 px"},
    {value: "160px", label: "160 px"},
    {value: "300px", label: "300 px"},
    {value: "600px", label: "600 px"},
    {
        value: "max-content",
        label: "Fit Content",
    },
    {value: "custom", label: "Custom"},
];

/** @type {Record<string, string>} */
const WIDTH_PRESET_LABELS = {};
WIDTH_PRESET_OPTIONS.forEach((option) => {
    WIDTH_PRESET_LABELS[option.value] = option.label;
});

/**
 * Reads a typed width as `auto`, `max-content` or a pixel width. An option's value or its
 * label, such as "Fit Content", picks that option, and a number with or without "px" is a
 * pixel width. Anything else is `auto`.
 *
 * @param {string} value
 * @returns {string}
 */
function normalizeWidthInput(value) {
    const raw = String(value || "").trim().toLowerCase();
    const option = WIDTH_PRESET_OPTIONS.find((candidate) => candidate.value !== "custom"
        && (candidate.value === raw || candidate.label.toLowerCase() === raw));
    if (option) {
        return option.value;
    }
    const pixels = /^(\d+(?:\.\d+)?)\s*(?:px)?$/.exec(raw);

    return pixels ? pixels[1] + "px" : "auto";
}

/**
 * @param {string} value
 * @returns {string}
 */
function widthPresetForValue(value) {
    // The sentinel for "Custom" clicked with no value typed yet.
    if (value === "__custom__") {
        return "custom";
    }
    const normalized = normalizeWidthInput(value);

    return Object.hasOwn(WIDTH_PRESET_LABELS, normalized) ? normalized : "custom";
}

/**
 * The width as the Width box writes it: a width on the list by its label, such as "Auto" or
 * "90 px", and any other pixel width the same way, as "80 px", so one column list spells every
 * width alike. Blank stays blank.
 *
 * @param {string} value
 * @returns {string}
 */
function displayWidthInput(value) {
    if (String(value || "").trim() === "") {
        return "";
    }
    const normalized = normalizeWidthInput(value);
    const preset = widthPresetForValue(normalized);
    if (preset !== "custom") {
        return String(WIDTH_PRESET_LABELS[preset]);
    }
    const pixels = /^(\d+(?:\.\d+)?)px$/.exec(normalized);

    return pixels ? pixels[1] + " px" : normalized;
}

/**
 * The value the width combobox holds for a width: a width on the list by its option, which shows
 * the option's label, and any other width as its text, such as "80 px".
 *
 * @param {string} width
 * @returns {string}
 */
function widthComboboxValue(width) {
    const preset = widthPresetForValue(width);

    return preset === "custom" ? displayWidthInput(width) : preset;
}

function syncColumnBuilderRowsToState() {
    const container = document.getElementById("column-builder-rows");
    if (!container || !Array.isArray(appState.columnBuilderColumns)) {
        return;
    }

    const rows = /** @type {HTMLElement[]} */ (Array.from(container.querySelectorAll(".column-builder-row")));
    rows.forEach((row, idx) => {
        if (!appState.columnBuilderColumns[idx]) {
            return;
        }

        // Read the width from a combobox in use. One at rest holds the stored width.
        const width = wokenComboboxValue(row.querySelector('[data-role="width-combo"]'));
        if (width !== undefined) {
            const col = /** @type {ColumnBuilderColumn} */ (appState.columnBuilderColumns[idx]);
            col.width = normalizeWidthInput(width || col.width || "auto");
        }
    });
}

/**
 * @param {string} column
 * @returns {Record<string, string>}
 */
function formatOptionsForColumn(column) {
    const options = getColumnMeta(column)?.format_options;
    if (options && typeof options === "object") {
        return /** @type {Record<string, string>} */ (options);
    }

    return {auto: "Auto"};
}

// Export / Import.

/**
 * Switches to the export view and fetches the export JSON for the loaded column preset.
 */
async function openColumnExport() {
    // Only the preset the builder holds exports. A new draft has no id of its own, and the
    // table's applied preset is a different preset, so a draft asks to be saved first.
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-preset-id"));
    const presetId = String(presetIdInput?.value || "").trim();
    if (!presetId) {
        toast.warning("Save the current preset before exporting.");
        return;
    }

    setBuilderView("column", "export");
    await loadBuilderExport("column", () => postForm("/ui/media/column-presets/export", {preset_id: presetId}));
}

/** Switches to the import view, clearing any earlier input. */
function openColumnImport() {
    setBuilderView("column", "import");
    resetBuilderImportFile("column");
    resetImportView("column");
}

/** Review…: opens the preset file or the linked preset of the import view in the review. */
async function importColumnPreset() {
    await reviewImportedPreset("column");
}

/**
 * The column header row above a template preview, matching the builder's own headers.
 *
 * @returns {string}
 */
function columnBuilderHeaderHtml() {
    return '<div class="column-builder-headers shared-builder-col-headers">'
        + '<span class="shared-builder-head-cell"></span>'
        + '<span class="shared-builder-head-cell">Column</span>'
        + '<span class="shared-builder-head-cell">Format</span>'
        + '<span class="shared-builder-head-cell">Width</span>'
        + '<span class="shared-builder-head-cell">Name</span>'
        + '<span class="shared-builder-head-cell shared-builder-head-cell-icon"></span>'.repeat(4)
        + "</div>";
}

export {
    addColumnBuilderRow,
    applyBuilderColumnSelection,
    applyColumnPresetSort,
    buildBuilderColumnKey,
    canMoveColumnBuilderRowToIndex,
    clearColumnBuilderDragIndicators,
    closeColumnBuilder,
    columnBuilderHasUnsavedEdit,
    columnPresetSort,
    createBlankBuilderColumn,
    columnSortButtonState,
    cycleColumnBuilderSort,
    defaultNewPresetBuilderColumns,
    deleteSelectedColumnPreset,
    discardShownColumnDraft,
    displayWidthInput,
    duplicateSelectedColumnPreset,
    duplicateColumnBuilderRow,
    formatOptionsForColumn,
    getActiveColumnBuilderPresetId,
    getColumnBuilderDropIndex,
    getColumnMeta,
    getDefaultLabel,
    getPinnedColumnBuilderCount,
    markColumnBuilderDirty,
    mutateColumnBuilder,
    normalizeBuilderColumn,
    normalizeWidthInput,
    onColumnPresetChange,
    openColumnBuilder,
    openColumnBuilderFromSelect,
    postForm,
    renderColumnBuilderRows,
    reorderColumnBuilderRows,
    resolveEditableColumnPresetId,
    revertColumnPreset,
    saveColumnPreset,
    saveColumnPresetAsNew,
    shouldPinInsertedBuilderColumn,
    splitColumnKey,
    startNewColumnPreset,
    syncColumnBuilderRowsToState,
    syncColumnRevertEntry,
    normalizeColumnKey,
    openColumnExport,
    openColumnImport,
    importColumnPreset,
    loadColumnPresetDraft,
    updateBuilderModeLabel,
    widthPresetForValue,
    columnBuilderHeaderHtml,
};
