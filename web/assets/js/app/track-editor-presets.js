// @ts-nocheck
/**
 * The presets applied in Edit Tracks: the picker, the chips in the order they apply, and the
 * preset menu.
 *
 * A chosen preset is a saved one, or an unsaved version of one, which app/track-editor-drafts
 * holds. A preset that has never been saved is an option of the picker while it is applied.
 * Every change to what is applied takes one Undo step before it.
 */
import {isolate} from "app/core";
import {badgeHtml} from "app/badge";
import {getCombobox, upsertComboboxOption} from "app/combobox";
import {
    DRAFTS_CHANGED,
    UNSAVED_PRESET_LABEL,
    appliedDraft,
    draftKeys,
    dropDrafts,
    draftRemovesTracks,
    holdDraft,
    isModifiedPreset,
    isUnsavedKey,
    markedOption,
    presetRemovesTracks,
    readSavedRemovals,
    rememberRemoval,
} from "app/track-editor-drafts";
import {removesTracksBadgeHtml, withRemovesTracks} from "app/removes-tracks";
import {captureEditTracksUndo as captureUndo, renamePresetInHistory} from "app/track-editor-history";
import {withDescription} from "app/track-preset-builder";

let draggedPresetId = "";

/** Captures one Undo step before the preset selection changes. @param {string[]} presetIds the selection before it */
function captureEditTracksUndo(presetIds) {
    captureUndo(document.getElementById("edit-tracks-root"), presetIds);
}

let previousPresetIds = [];
let dirtyCallback = () => {};
let installed = false;

function selectedPresetIds() {
    const value = getCombobox("et-preset-combo")?.getValue() ?? [];
    const values = Array.isArray(value) ? value : [String(value || "")];
    return values.filter((id) => id !== "" && id !== "0");
}

/**
 * Both actions on the selected preset need exactly one preset picked. A disabled button with
 * no explanation is a dead end, so each says which way it is wrong: nothing picked, or more
 * than one.
 */
function syncPresetMenuState() {
    const ids = selectedPresetIds();
    const reason = ids.length === 0
        ? "Select a preset above first."
        : "Select exactly one preset. This acts on a single preset.";
    document.querySelectorAll("[data-preset-action='edit'], [data-preset-action='duplicate']").forEach((button) => {
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }
        const unsavedCopy = ids.length === 1 && isUnsavedKey(ids[0]) && button.dataset.presetAction === "duplicate";
        button.disabled = ids.length !== 1 || unsavedCopy;
        if (button.disabled) {
            button.dataset.tooltip = unsavedCopy ? "Save the preset before duplicating it." : reason;
        } else {
            delete button.dataset.tooltip;
        }
    });
}

/** Each chip's id against its name, as the server rendered them when the dialog opened. */
function presetLabels() {
    const list = document.getElementById("et-active-presets");
    if (!(list instanceof HTMLElement)) {
        return {};
    }
    try {
        const decoded = JSON.parse(list.dataset.presetLabels || "{}");
        return decoded && typeof decoded === "object" ? decoded : {};
    } catch {
        return {};
    }
}

/**
 * Takes in a preset the builder saved while this dialog stayed open.
 *
 * The builder is a view of this same modal, so returning from it shows what was saved without
 * a reopen. Both the picker's options and the chips' name map were rendered before the preset
 * existed. A rename lands here too, because the event fires for one and the upsert relabels
 * rather than duplicating. A description of null is not known, as after a rename, so the option
 * keeps its own, and an empty one is a description the save cleared.
 */
function adoptSavedPreset(id, name, removesTracks, description = null) {
    if (id === "" || id === "0" || name === "") {
        return;
    }
    const combo = getCombobox("et-preset-combo");
    // A rename says nothing of the settings, so what is known of them stays.
    if (removesTracks !== null) {
        rememberRemoval(id, removesTracks);
    }
    const held = combo?.getOptions().find((option) => option.value === id);
    upsertComboboxOption(
        combo,
        markedOption(withRemovesTracks(withDescription({...held, value: id, label: name}, description), presetRemovesTracks(id))),
        // It does not select, because saving a preset is not applying it and this list holds
        // a chosen ordering. The empty entry stays pinned on top.
        {pinnedLeading: 1},
    );
    // The chips read their names from here rather than from the combo, so without this a
    // saved preset applied straight away shows up as a bare id.
    const list = document.getElementById("et-active-presets");
    if (list instanceof HTMLElement) {
        list.dataset.presetLabels = JSON.stringify({...presetLabels(), [id]: name});
    }
    syncActivePresetList();
}

/** A chip's label. @param {string} id */
function presetLabel(id) {
    return isUnsavedKey(id) ? UNSAVED_PRESET_LABEL : String(presetLabels()[id] || id);
}

/**
 * Keeps the picker's options in step with the drafts: Modified on a preset applied in a
 * version that is not saved, and an option for each applied preset that has never been saved.
 */
function syncDraftOptions() {
    const combo = getCombobox("et-preset-combo");
    if (!combo) {
        return;
    }
    const unsaved = draftKeys().filter(isUnsavedKey);
    const options = combo.getOptions()
        .filter((option) => !isUnsavedKey(option.value) || unsaved.includes(option.value))
        .map(markedOption);
    const listed = new Set(options.map((option) => option.value));
    const added = unsaved.filter((key) => !listed.has(key))
        .map((key) => withRemovesTracks({value: key, label: UNSAVED_PRESET_LABEL}, draftRemovesTracks(key) === true));
    // The empty entry stays first.
    const next = [...options.slice(0, 1), ...added, ...options.slice(1)];
    if (JSON.stringify(next) !== JSON.stringify(combo.getOptions())) {
        combo.setOptions(next);
    }
    syncActivePresetList();
}

/** The presets to apply, in order, with the recipe of each applied draft. */
function appliedPresets() {
    return selectedPresetIds().map((id) => {
        const recipe = appliedDraft(id);
        return {id: isUnsavedKey(id) ? 0 : Number(id), ...(recipe ? {recipe} : {})};
    });
}

/** Chooses presets without a step of its own, for a caller that has taken one. */
function choosePresets(ids) {
    getCombobox("et-preset-combo")?.setValue(ids, true);
    previousPresetIds = [...ids];
    dropDrafts((key) => !ids.includes(key));
    syncActivePresetList();
    syncPresetMenuState();
}

/**
 * Applies the form of the builder: in place of the saved preset, or after the chosen presets
 * when it is not among them. A form that matches the saved preset is no draft.
 *
 * @param {string} key the preset's id, or the key of one that has never been saved
 * @param {Record<string, unknown>} recipe
 * @param {boolean} matchesSaved
 * @param {boolean} removesTracks
 */
function applyPresetDraft(key, recipe, matchesSaved, removesTracks) {
    const ids = selectedPresetIds();
    captureEditTracksUndo(ids);
    if (matchesSaved) {
        dropDrafts((held) => held === key);
    } else {
        holdDraft(key, recipe, removesTracks);
    }
    choosePresets(ids.includes(key) ? ids : [...ids, key]);
    dirtyCallback();
}

/**
 * Takes in a save from the builder. A saved preset that is applied is applied as saved, and
 * the chip of one that was never saved becomes its chip.
 *
 * @param {string} id @param {string} draftKey the key it was applied under before its first save
 */
function applySavedPreset(id, draftKey) {
    const ids = selectedPresetIds();
    const wasUnsaved = draftKey !== "" && ids.includes(draftKey);
    if (!ids.includes(id) && !wasUnsaved) {
        return;
    }
    captureEditTracksUndo(ids);
    if (wasUnsaved) {
        renamePresetInHistory(draftKey, id);
    }
    dropDrafts((key) => key === id || key === draftKey);
    choosePresets([...new Set(ids.map((key) => (key === draftKey ? id : key)))]);
    dirtyCallback();
}

/** Takes a deleted preset out of the picker and the chips. @param {string} id */
function forgetPreset(id) {
    const combo = getCombobox("et-preset-combo");
    if (!combo || !combo.getOptions().some((option) => option.value === id)) {
        return;
    }
    const ids = selectedPresetIds();
    const applied = ids.includes(id);
    if (applied) {
        captureEditTracksUndo(ids);
    }
    renamePresetInHistory(id, "");
    combo.setOptions(combo.getOptions().filter((option) => option.value !== id));
    if (applied) {
        choosePresets(ids.filter((key) => key !== id));
        dirtyCallback();
    }
}

function syncActivePresetList() {
    const list = document.getElementById("et-active-presets");
    if (!(list instanceof HTMLElement)) {
        return;
    }
    list.innerHTML = "";
    selectedPresetIds().forEach((id) => {
        const item = document.createElement("div");
        item.setAttribute("role", "listitem");
        // It is styled as a token field token, with a visible drag handle and a
        // remove control of its own.
        item.className = "token-field-token et-active-presets__item";
        item.draggable = true;
        item.dataset.presetId = id;
        item.dataset.tooltip = "Drag to change preset precedence";
        const handle = document.createElement("span");
        handle.className = "et-active-presets__handle";
        handle.setAttribute("aria-hidden", "true");
        handle.textContent = "⠇";
        const name = presetLabel(id);
        const label = document.createElement("span");
        label.className = "et-active-presets__name";
        label.textContent = name;
        const remove = document.createElement("button");
        remove.type = "button";
        remove.className = "token-field-remove";
        remove.dataset.removePresetId = id;
        remove.setAttribute("aria-label", `Remove ${isolate(name)}`);
        remove.textContent = "×";
        item.append(handle, label, remove);
        if (isModifiedPreset(id)) {
            label.insertAdjacentHTML("afterend", badgeHtml("Modified", {small: true, tone: "accent-highlight", extra: "et-active-presets__mark", attributes: {title: "The tracks use a version of this preset that is not saved"}}));
        }
        if (presetRemovesTracks(id)) {
            remove.insertAdjacentHTML("beforebegin", removesTracksBadgeHtml("et-active-presets__mark"));
        }
        list.appendChild(item);
    });
    list.hidden = list.childElementCount === 0;
}

function syncPresetControls() {
    previousPresetIds = selectedPresetIds();
    syncDraftOptions();
    syncActivePresetList();
    syncPresetMenuState();
}

function wirePresetCombo() {
    const combo = getCombobox("et-preset-combo");
    const container = document.getElementById("et-preset-combo");
    if (combo && container instanceof HTMLElement && container.dataset.orderWired !== "1") {
        container.dataset.orderWired = "1";
        readSavedRemovals(combo.getOptions());
        combo.subscribe(() => {
            const next = selectedPresetIds();
            if (JSON.stringify(next) !== JSON.stringify(previousPresetIds)) {
                captureEditTracksUndo(previousPresetIds);
                previousPresetIds = [...next];
                dropDrafts((key) => !next.includes(key));
            }
            syncActivePresetList();
            syncPresetMenuState();
            dirtyCallback();
        });
    }
    syncPresetControls();
}

function removePreset(id) {
    const combo = getCombobox("et-preset-combo");
    const ids = selectedPresetIds();
    if (!combo || !ids.includes(id)) {
        return;
    }
    captureEditTracksUndo(ids);
    choosePresets(ids.filter((key) => key !== id));
    dirtyCallback();
}

function reorderPreset(draggedId, targetId) {
    const combo = getCombobox("et-preset-combo");
    if (!combo || draggedId === targetId) {
        return;
    }
    const ids = selectedPresetIds();
    const from = ids.indexOf(draggedId);
    const to = ids.indexOf(targetId);
    if (from < 0 || to < 0) {
        return;
    }
    captureEditTracksUndo(ids);
    ids.splice(from, 1);
    ids.splice(to, 0, draggedId);
    choosePresets(ids);
    dirtyCallback();
}

function installPresetOrdering(onDirty) {
    dirtyCallback = typeof onDirty === "function" ? onDirty : () => {};
    if (!installed) {
        installed = true;
        document.addEventListener("track-preset-saved", (event) => {
            const detail = event instanceof CustomEvent ? event.detail || {} : {};
            const id = String(detail.preset_id || "");
            adoptSavedPreset(id, String(detail.preset_name || ""), typeof detail.removes_tracks === "boolean" ? detail.removes_tracks : null, typeof detail.description === "string" ? detail.description : null);
            // A rename stores no settings, so it changes nothing the tracks show.
            if (detail.settings_saved === true) {
                applySavedPreset(id, String(detail.draft_key || ""));
            }
        });
        document.addEventListener("track-preset-deleted", (event) => {
            forgetPreset(event instanceof CustomEvent ? String(event.detail?.preset_id || "") : "");
        });
        document.addEventListener("track-preset-apply-draft", (event) => {
            const detail = event instanceof CustomEvent ? event.detail || {} : {};
            const key = Number(detail.presetId || 0) > 0 ? String(detail.presetId) : String(detail.draftKey || "");
            if (key !== "" && detail.recipe && typeof detail.recipe === "object" && getCombobox("et-preset-combo")) {
                applyPresetDraft(key, detail.recipe, detail.matchesSaved === true, detail.removesTracks === true);
            }
        });
        document.addEventListener(DRAFTS_CHANGED, syncDraftOptions);
        document.body.addEventListener("click", (event) => {
            const remove = event.target instanceof Element ? event.target.closest("[data-remove-preset-id]") : null;
            if (remove instanceof HTMLElement) {
                event.preventDefault();
                removePreset(remove.dataset.removePresetId || "");
            }
        });
        document.body.addEventListener("dragstart", (event) => {
            const target = event.target instanceof Element ? event.target.closest(".et-active-presets__item") : null;
            if (target instanceof HTMLElement) {
                // A press on the remove control arms nothing, because that click removes the
                // chip.
                if (event.target instanceof Element && event.target.closest("[data-remove-preset-id]")) {
                    event.preventDefault();
                    return;
                }
                draggedPresetId = target.dataset.presetId || "";
                target.classList.add("is-dragging");
                if (event.dataTransfer) {
                    event.dataTransfer.effectAllowed = "move";
                }
            }
        });
        document.body.addEventListener("dragend", () => {
            document.querySelectorAll(".et-active-presets__item.is-dragging").forEach((item) => item.classList.remove("is-dragging"));
            draggedPresetId = "";
        });
        document.body.addEventListener("dragover", (event) => {
            const target = event.target instanceof Element ? event.target.closest(".et-active-presets__item") : null;
            if (draggedPresetId !== "" && target instanceof HTMLElement) {
                event.preventDefault();
            }
        });
        document.body.addEventListener("drop", (event) => {
            const target = event.target instanceof Element ? event.target.closest(".et-active-presets__item") : null;
            if (draggedPresetId !== "" && target instanceof HTMLElement) {
                event.preventDefault();
                reorderPreset(draggedPresetId, target.dataset.presetId || "");
            }
        });
        document.addEventListener("htmx:afterSettle", () => setTimeout(wirePresetCombo, 0));
        document.addEventListener("edit-tracks:state-restored", syncPresetControls);
    }
    wirePresetCombo();
}

export {appliedPresets, installPresetOrdering, selectedPresetIds, syncPresetControls};
