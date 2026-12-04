/**
 * This tab's unsaved change to the columns of the column preset the table shows.
 *
 * Adding, removing, moving, or highlighting a column from the table's header changes the draft
 * and never the preset, so other tabs keep the preset as saved. Every table request carries the
 * draft through the `column_draft` control, and App\MediaTable\Presets\ColumnDraft applies it
 * on the server. The browser keeps it in session storage, so a reload of the tab keeps it.
 *
 * A draft belongs to one preset, and the Posters view's preset and the other views' can have one
 * each. One that returns the columns to what the preset holds is no draft. Saving in the column
 * builder, Revert Changes, and switching presets end it.
 */

import {isBuiltInColumnPreset, SIMPLE_COLUMN_PRESET_ID} from "app/core";
import {getDescriptor, parkShownColumnPreset, readControlValue, writeControlValue} from "app/control-registry";
import {appState} from "app/state";

/**
 * A preset's column as the draft reads it. The builder's columns carry the other settings.
 *
 * @typedef {{key: string, pinned?: boolean, enabled?: boolean, highlight?: boolean, [setting: string]: unknown}} DraftColumn
 */

const STORAGE_KEY = "media_table.column_draft";

/** The drafts by preset id. @type {Map<string, string>} */
let held = new Map();

/**
 * The columns as the `column_draft` control carries them: keys in order, each led by `^` when
 * pinned, `-` when hidden, and `*` when highlighted.
 *
 * @param {DraftColumn[]} columns
 * @returns {string}
 */
export function encodeColumnDraft(columns) {
    return columns.map((column) => (column.pinned ? "^" : "")
        + (column.enabled === false ? "-" : "")
        + (column.highlight ? "*" : "")
        + column.key).join(",");
}

/**
 * The preset's columns with a draft applied. A key the preset does not hold has only the
 * draft's facts, and its other settings are the catalog's defaults.
 *
 * @param {DraftColumn[]} saved
 * @param {string} draft
 * @returns {DraftColumn[]}
 */
export function applyColumnDraft(saved, draft) {
    const byKey = new Map(saved.map((column) => [column.key, column]));
    return draft.split(",").flatMap((token) => {
        const match = /^([\^\-*]*)([^\^\-*].*)$/.exec(token.trim());
        if (!match) {
            return [];
        }
        const [, flags, key] = match;
        const enabled = !flags.includes("-");
        /** @type {DraftColumn} */
        const column = {
            ...(byKey.get(key) ?? {key}),
            pinned: flags.includes("^"),
            enabled,
            highlight: flags.includes("*"),
        };
        // A preset sorts by a column it shows.
        if (!enabled) {
            delete column.sort;
        }
        return [column];
    });
}

/**
 * The columns a preset holds as saved, hidden ones included.
 *
 * @param {string} presetId
 * @returns {DraftColumn[] | null} null for a preset that is gone
 */
export function savedPresetColumns(presetId) {
    if (isBuiltInColumnPreset(presetId)) {
        return /** @type {DraftColumn[]} */ (window.mediaUiBootstrap?.builtInColumns?.[presetId] ?? []);
    }
    const preset = appState.columnPresets.find((item) => String(item?.id || "") === presetId);
    return preset && Array.isArray(preset.columns) ? /** @type {DraftColumn[]} */ (preset.columns) : null;
}

/** @returns {string} the preset the table shows */
function shownPresetId() {
    return String(appState.currentColumnPresetId || SIMPLE_COLUMN_PRESET_ID);
}

/**
 * Whether this tab holds a draft of a preset, which is the one the table shows by default.
 *
 * @param {string} [presetId]
 * @returns {boolean}
 */
export function columnDraftHeld(presetId = shownPresetId()) {
    return held.has(presetId);
}

/**
 * The columns the tab shows for a preset: the saved ones with the tab's draft applied.
 *
 * @param {string} [presetId]
 * @returns {DraftColumn[]}
 */
export function tabColumns(presetId = shownPresetId()) {
    const saved = savedPresetColumns(presetId) ?? [];
    const draft = held.get(presetId);
    return draft !== undefined
        ? applyColumnDraft(saved, draft)
        : saved.map((column) => ({...column}));
}

/**
 * Makes these the tab's columns for the preset the table shows. The table is not fetched.
 *
 * @param {DraftColumn[]} columns
 */
export function setTabColumns(columns) {
    const presetId = shownPresetId();
    const draft = encodeColumnDraft(columns);
    const unchanged = draft === encodeColumnDraft(savedPresetColumns(presetId) ?? []);
    const next = new Map(held);
    if (unchanged) {
        next.delete(presetId);
    } else {
        next.set(presetId, draft);
    }
    hold(next);
}

/** Ends the draft of the preset the table shows, so the tab shows it as saved at its next fetch. */
export function clearColumnDraft() {
    const next = new Map(held);
    next.delete(shownPresetId());
    hold(next);
}

/** Ends a draft of a preset neither the Posters view nor the other views show. Every table fetch asks first. */
export function dropForeignColumnDraft() {
    parkShownColumnPreset();
    const shown = new Set([shownPresetId(), ...["column_preset", "posters_column_preset"].map((key) => {
        const descriptor = getDescriptor(key);
        return descriptor ? readControlValue(descriptor) : "";
    })]);
    if ([...held.keys()].some((id) => !shown.has(id))) {
        hold(new Map([...held].filter(([id]) => shown.has(id))));
    }
}

/**
 * Takes up the drafts the tab held before it was reloaded. A draft of a preset that is gone, or
 * one that no longer differs from its preset, is dropped. So is a draft of another preset than
 * the one the address names.
 *
 * @returns {string | null} the draft's preset when the table has to be fetched for it
 */
export function restoreColumnDraft() {
    const named = new URLSearchParams(window.location.search).get("column_preset_id");
    const kept = [...readStored()].filter(([presetId, draft]) => {
        const saved = savedPresetColumns(presetId);
        return saved !== null && draft !== encodeColumnDraft(saved) && (named === null || named === presetId);
    });
    if (kept.length === 0) {
        hold(new Map());
        return null;
    }
    hold(new Map(kept));
    return held.has(shownPresetId()) ? shownPresetId() : kept.find(([presetId]) => !isParkedPreset(presetId))?.[0] ?? null;
}

/**
 * Whether a preset is the one the table does not show now, of the Posters view's and the other
 * views'.
 *
 * @param {string} presetId
 * @returns {boolean}
 */
function isParkedPreset(presetId) {
    parkShownColumnPreset();
    return presetId !== shownPresetId() && ["column_preset", "posters_column_preset"].some((key) => {
        const descriptor = getDescriptor(key);
        return descriptor !== undefined && readControlValue(descriptor) === presetId;
    });
}

/** @param {Map<string, string>} next */
function hold(next) {
    held = next;
    const descriptor = getDescriptor("column_draft");
    if (descriptor) {
        writeControlValue(descriptor, [...next].map(([presetId, draft]) => `${presetId}:${draft}`).join(";"));
    }
    try {
        if (next.size === 0) {
            window.sessionStorage.removeItem(STORAGE_KEY);
        } else {
            window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(Object.fromEntries(next)));
        }
    } catch {
        // A browser that refuses storage keeps the drafts until the tab is reloaded.
    }
}

/** @returns {Map<string, string>} */
function readStored() {
    try {
        /** @type {unknown} */
        const stored = JSON.parse(window.sessionStorage.getItem(STORAGE_KEY) || "null");
        if (stored === null || typeof stored !== "object") {
            return new Map();
        }
        return new Map(Object.entries(stored).filter(([, draft]) => typeof draft === "string" && draft !== ""));
    } catch {
        return new Map();
    }
}

// Changing the columns. Each returns a new list, or null for a change that does nothing.

/**
 * Keeps the pinned columns one block at the start, as the server does.
 *
 * @param {DraftColumn[]} columns
 * @param {number} index of a column just placed, whose pin follows the place
 */
function pinByPlace(columns, index) {
    columns[index] = {...columns[index], pinned: columns.slice(index + 1).some((column) => column.pinned)};
}

/**
 * Shows a column right of another, or at the start when `afterKey` names none. A column the
 * list holds hidden is shown again with the settings it has.
 *
 * @param {DraftColumn[]} columns
 * @param {string} key
 * @param {string} afterKey
 * @returns {DraftColumn[] | null}
 */
export function withColumnAdded(columns, key, afterKey) {
    const existing = columns.find((column) => column.key === key);
    if (existing && existing.enabled !== false) {
        return null;
    }
    const next = columns.filter((column) => column.key !== key);
    const index = next.findIndex((column) => column.key === afterKey) + 1;
    next.splice(index, 0, {...(existing ?? {key}), enabled: true});
    pinByPlace(next, index);
    return next;
}

/**
 * Hides a column, which stays in the list. The last shown column stays shown.
 *
 * @param {DraftColumn[]} columns
 * @param {string} key
 * @returns {DraftColumn[] | null}
 */
export function withColumnHidden(columns, key) {
    const shown = columns.filter((column) => column.enabled !== false);
    if (shown.length < 2 || !shown.some((column) => column.key === key)) {
        return null;
    }
    return columns.map((column) => {
        if (column.key !== key) {
            return column;
        }
        // A preset sorts by a column it shows.
        const {sort: _sort, ...rest} = column;
        return {...rest, enabled: false};
    });
}

/**
 * Turns a column's highlight on or off.
 *
 * @param {DraftColumn[]} columns
 * @param {string} key
 * @returns {DraftColumn[]}
 */
export function withHighlightToggled(columns, key) {
    return columns.map((column) => column.key === key ? {...column, highlight: !column.highlight} : column);
}

/**
 * Whether a column may be moved beside another. A pinned column moves among the pinned and an
 * unpinned one among the unpinned, unless the table draws no column pinned.
 *
 * @param {DraftColumn[]} columns
 * @param {string} key
 * @param {string} targetKey
 * @param {boolean} pinsDrawn
 * @returns {boolean}
 */
export function columnMayMoveBeside(columns, key, targetKey, pinsDrawn) {
    const moved = columns.find((column) => column.key === key);
    const target = columns.find((column) => column.key === targetKey);
    return Boolean(moved && target) && key !== targetKey
        && (!pinsDrawn || Boolean(moved?.pinned) === Boolean(target?.pinned));
}

/**
 * Moves a column beside another.
 *
 * @param {DraftColumn[]} columns
 * @param {string} key
 * @param {string} targetKey
 * @param {boolean} after the column lands after the target rather than before it
 * @param {boolean} pinsDrawn
 * @returns {DraftColumn[] | null}
 */
export function withColumnMoved(columns, key, targetKey, after, pinsDrawn) {
    const moved = columns.find((column) => column.key === key);
    if (!moved || !columnMayMoveBeside(columns, key, targetKey, pinsDrawn)) {
        return null;
    }
    const next = columns.filter((column) => column.key !== key);
    const index = next.findIndex((column) => column.key === targetKey) + (after ? 1 : 0);
    next.splice(index, 0, moved);
    if (!pinsDrawn) {
        pinByPlace(next, index);
    }
    const order = (/** @type {DraftColumn[]} */ list) => list.filter((column) => column.enabled !== false).map((column) => column.key).join();
    return order(next) === order(columns) ? null : next;
}
