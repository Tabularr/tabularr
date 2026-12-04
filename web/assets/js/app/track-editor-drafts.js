// @ts-check
/**
 * The unsaved presets applied in Edit Tracks.
 *
 * Apply to These Tracks runs a preset as its form holds it and saves nothing. The recipe it
 * ran is a draft, held under the preset's id, or under `unsaved:<n>` for a preset that has
 * never been saved. Every preview sends the drafts with the chosen presets, so choosing,
 * removing, or reordering another preset keeps the version the tracks show. A draft goes away
 * when the preset is saved, when its chip is removed, and when the dialog opens anew.
 *
 * Every change dispatches `edit-tracks:drafts-changed` on the document.
 */

import {optionRemovesTracks, withRemovesTracks} from "app/removes-tracks";

/** Dispatched on the document after any change to the drafts. */
export const DRAFTS_CHANGED = "edit-tracks:drafts-changed";

/** The label of a preset that has never been saved. */
export const UNSAVED_PRESET_LABEL = "Unsaved Preset";

const UNSAVED_PREFIX = "unsaved:";

/** The mark of a preset applied in a version that is not saved. */
const MODIFIED = "Modified";

/** @typedef {{recipe: Record<string, unknown>, removesTracks: boolean}} Draft */

/** @type {Map<string, Draft>} */
let drafts = new Map();

/** Whether the saved version of each listed preset removes tracks. @type {Map<string, boolean>} */
const savedRemovals = new Map();

let unsavedCount = 0;

function announce() {
    document.dispatchEvent(new CustomEvent(DRAFTS_CHANGED));
}

/** The key of one more preset that has never been saved. @returns {string} */
export function newUnsavedKey() {
    unsavedCount += 1;
    return UNSAVED_PREFIX + String(unsavedCount);
}

/** Whether a key names a preset that has never been saved. @param {string} key */
export function isUnsavedKey(key) {
    return key.startsWith(UNSAVED_PREFIX);
}

/** The recipe applied under a key, or null when its saved version is. @param {string} key */
export function appliedDraft(key) {
    return drafts.get(key)?.recipe ?? null;
}

/** Whether the version applied under a key removes tracks, or null when its saved version is. @param {string} key */
export function draftRemovesTracks(key) {
    return drafts.get(key)?.removesTracks ?? null;
}

/** The keys of the applied drafts, in the order they were first applied. @returns {string[]} */
export function draftKeys() {
    return [...drafts.keys()];
}

/** Whether a saved preset is applied in a version that is not saved. @param {string} key */
export function isModifiedPreset(key) {
    return drafts.has(key) && !isUnsavedKey(key);
}

/**
 * A preset picker's option with the Modified mark, or without it. While an unsaved version is
 * applied, the Removes Tracks badge is that version's.
 *
 * @param {import("app/combobox").ComboboxOption} option
 * @returns {import("app/combobox").ComboboxOption}
 */
export function markedOption(option) {
    const plain = {...option};
    delete plain.mark;
    // The saved version's badge stays with the option, so it comes back with the saved version.
    const saved = savedRemovals.get(option.value) ?? optionRemovesTracks(option);
    savedRemovals.set(option.value, saved);
    const marked = withRemovesTracks(plain, draftRemovesTracks(option.value) ?? saved);
    return isModifiedPreset(option.value) ? {...marked, mark: MODIFIED} : marked;
}

/**
 * Takes in what the saved presets of a picker do, as the server lists them when Edit Tracks opens.
 * @param {import("app/combobox").ComboboxOption[]} options
 */
export function readSavedRemovals(options) {
    savedRemovals.clear();
    options.forEach((option) => savedRemovals.set(option.value, optionRemovesTracks(option)));
}

/**
 * Takes in what the saved version of a preset does, from a save or a picker's own options.
 * @param {string} key @param {boolean} removes
 */
export function rememberRemoval(key, removes) {
    savedRemovals.set(key, removes);
}

/** Whether the applied version of a preset, saved or not, removes tracks. @param {string} key */
export function presetRemovesTracks(key) {
    return draftRemovesTracks(key) ?? savedRemovals.get(key) ?? false;
}

/** @param {string} key @param {Record<string, unknown>} recipe @param {boolean} [removesTracks] */
export function holdDraft(key, recipe, removesTracks = false) {
    drafts = new Map(drafts).set(key, {recipe, removesTracks});
    announce();
}

/** Drops the drafts a test names. @param {(key: string) => boolean} drops */
export function dropDrafts(drops) {
    const kept = new Map([...drafts].filter(([key]) => !drops(key)));
    if (kept.size === drafts.size) {
        return;
    }
    drafts = kept;
    announce();
}

/** The drafts as they stand, for an Undo step. @returns {Map<string, Draft>} */
export function snapshotDrafts() {
    return drafts;
}

/** Puts back the drafts of an Undo step. @param {Map<string, Draft>|undefined} snapshot */
export function restoreDrafts(snapshot) {
    drafts = snapshot ?? new Map();
    // A draft from before a reload keeps its key, so the next one counts on from it.
    drafts.forEach((draft, key) => {
        unsavedCount = Math.max(unsavedCount, isUnsavedKey(key) ? Number(key.slice(UNSAVED_PREFIX.length)) || 0 : 0);
    });
    announce();
}
