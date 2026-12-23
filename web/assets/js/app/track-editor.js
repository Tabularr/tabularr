// @ts-nocheck
/**
 * The Edit Tracks modal.
 *
 * It reads the files and tracks the server sent with the dialog, which the list draws only
 * around the part that shows, builds the TrackEditPlan JSON from them, holding the kept tracks
 * in their current order, and posts it to `/partials/ctx-dialog/edit-tracks`, which launches
 * the plan-driven Edit Tracks task. Every check here reads the data of every file, so a file
 * that is not drawn counts the same as one that is.
 *
 * The plan's shape mirrors App\Tasks\Plans\TrackEditPlan, where a track absent from a file's
 * kept list is dropped by the task.
 */
import {appState} from "app/state";
import {queueAffectedRowsForTask} from "app/row-status";
import {setCalloutText} from "app/callout";
import {taskKey as roleKey} from "app/dom";
import {requestJson} from "app/json-request";
import {postForm} from "app/csrf";
import {extractErrorMessage} from "app/core";
import {countText, formatCount} from "app/count-formatter";
import {joinedList} from "app/list-words";
import {registerActions} from "app/actions";
import {replaceIssueCollection, localSafetyIssue, paintIssues, scheduleIssueRefresh, announceIssueTotals, invalidateIssueRefresh} from "app/track-editor-issues";
import {confirmDialog} from "app/confirm";
import {openMenu} from "app/menu-controller";
import {dismissCtxDialog, setCtxDialogDismissGuard} from "app/context-menus";
import {beginDelayedButtonBusy} from "app/ctx-busy";
import {inlineBuilderIsDirty, openTrackPresetBuilder, openUnsavedTrackPreset} from "app/track-preset-builder";
import {
    armEditTracksGesture,
    captureEditTracksUndo,
    commitEditTracksGesture,
    disarmEditTracksGesture,
    editTracksBurstActive,
    endEditTracksGesture,
    initializeEditTracksBaseline,
} from "app/track-editor-history";
import {isBatching, syncOrDefer} from "app/track-editor-batch";
import {
    applyManualOverrides,
    clearPresetBase,
    cycleFlagDecision,
    handEditsFromPlan,
    recordManualOverride,
    releaseHeldChanges,
    restoreManualState,
    restoreSourceBaseline,
    setPresetBase,
    settleReachesTrackList,
    sourceTrack,
    streamIdentity,
    withUntouchedFiles,
} from "app/track-editor-state";
import {CONVERT_LABEL, FACTS_READ, FIELD_CHANGED, FLAG_FIELDS, fileById, fileOfElement, flagChecked, flagUnknown, formatCounts, modelFiles, orderTracks, supportedFiles, trackOfElement} from "app/track-editor-model";
import {drawnFileElement, mountList, reorderDrawnRows, repaintDrawn} from "app/track-editor-view";
import {installTrackOrdering} from "app/track-editor-ordering";
import {syncModifiedTracks, writesNewVideo} from "app/track-editor-modified";
import {collectPlan, installTrackRows} from "app/track-editor-rows";
import {hiddenHandEdits, hiddenHandEditsText, installTrackFileFilter, leftOutFiles, shownFileIds} from "app/track-editor-filter";
import {appliedDraft, isUnsavedKey} from "app/track-editor-drafts";
import {appliedPresets, installPresetOrdering, selectedPresetIds, syncPresetControls} from "app/track-editor-presets";
import {getCombobox} from "app/combobox";

let presetApplyTimer = null;
let presetApplyGeneration = 0;
/**
 * @param {string} message
 * @param {boolean} isError
 */
function paintStatus(status, message, isError) {
    const text = status.querySelector("[data-et-status-text]") || status;
    text.textContent = message;
    status.classList.toggle("is-error", Boolean(isError));
    // The warning triangle signals an error, so it is shown for a real, non-empty error
    // message alone. An empty message hides it, so the status bar shows no bare glyph without
    // text, and an informational message does not borrow it.
    const icon = status.querySelector("[data-et-status-icon]");
    if (icon instanceof HTMLElement) {
        icon.hidden = !(Boolean(isError) && message !== "");
    }
}

function setStatus(message, isError) {
    const status = document.getElementById("edit-tracks-status");
    if (status instanceof HTMLElement) {
        paintStatus(status, message, isError);
    }
}

/** Asks for the presets to be applied. An answer already on its way no longer counts. */
function schedulePresetApply() {
    const root = document.getElementById("edit-tracks-root");
    if (!(root instanceof HTMLElement)) {
        return;
    }
    presetApplyGeneration++;
    root.dataset.previewDirty = "1";
    invalidateIssueRefresh(root);
    replaceIssueCollection(root, "preset", {issues: []});
    syncApplyState();
    if (presetApplyTimer !== null) {
        clearTimeout(presetApplyTimer);
    }
    presetApplyTimer = setTimeout(() => {
        presetApplyTimer = null;
        void previewEditTracksPresets();
    }, 120);
}

const NO_TRACKS_MESSAGE = "Every file must keep at least one track.";
const ALL_SKIPPED_MESSAGE = "The selected presets skip every file, so nothing runs.";
const PREVIEW_FAILED_MESSAGE = "The presets could not be applied. Choose them again.";
const ALL_HIDDEN_MESSAGE = "Every file is hidden. Show the files to change.";

/**
 * Marks the files the preview left out of its plan, such as a file Skip the File applies to,
 * and clears the mark on every other file.
 * @param {HTMLElement} root @param {*} skipped the preview's `skipped` list
 */
function markSkippedFiles(root, skipped) {
    const ids = new Set((Array.isArray(skipped) ? skipped : []).map((item) => String(item?.media_file_id ?? "")));
    supportedFiles().forEach((file) => {
        file.presetSkipped = ids.has(file.id);
    });
    repaintDrawn();
}

/** Whether a file holds a track changed from how the dialog opened it. */
function holdsChange(file) {
    return file.tracks.some((track) => track.view.modifiedFields.length > 0);
}

/** Whether a preset skips a file and no hand edit brings it back into the plan. */
function skippedUntouched(file) {
    return file.presetSkipped && !holdsChange(file);
}

/**
 * The plan of every file, hidden ones too, which the issue checks read. A file the presets
 * skip is left out, so nothing is written to it, unless a track of it was changed by hand.
 */
function wholePlan() {
    const plan = collectPlan();
    const entries = plan.entries.filter((entry) => {
        const file = fileById(String(entry.media_file_id));
        return !(file && skippedUntouched(file));
    });
    return {...plan, entries};
}

/**
 * The plan the launch posts, which holds the shown files alone. A video that only an edit converts
 * is left out while it has none, because the run has nothing to do to it.
 */
function launchPlan() {
    const shown = shownFileIds();
    const plan = wholePlan();
    const planned = plan.entries.filter((entry) => shown.has(String(entry.media_file_id)));
    const entries = planned.filter((entry) => {
        const file = fileById(String(entry.media_file_id));
        return !(file && file.converts && !holdsChange(file));
    });
    return {plan: {...plan, entries}, allSkipped: shown.size > 0 && planned.length === 0};
}

/**
 * Says how many supported files the filters hide, which Apply leaves out. The noun says
 * supported where the line beside the filters counts other files too.
 * @returns {string}
 */
function paintLeftOut() {
    const files = leftOutFiles();
    const edited = hiddenHandEdits();
    const supported = modelFiles().some((file) => !file.supported && file.hidden) ? "supported " : "";
    const text = files.length === 0 ? ""
        : `${countText(files.length, `${supported}file is`, `${supported}files are`)} hidden and left out${edited === 0 ? "" : `, ${formatCount(edited)} edited by hand`}`;
    const note = document.getElementById("et-left-out");
    if (note) {
        note.textContent = text;
        note.hidden = text === "";
    }
    return text;
}

/**
 * Follows a filter change: the presets are applied to the files it showed, and Apply and its
 * counts cover the files that show.
 */
function onShownFilesChanged() {
    const root = document.getElementById("edit-tracks-root");
    if (!(root instanceof HTMLElement)) {
        return;
    }
    const covered = new Set((root.dataset.previewCovered || "").split(" "));
    const uncovered = [...shownFileIds()].some((id) => !covered.has(id));
    if (root.dataset.previewDirty === "1" || (appliedPresets().length > 0 && uncovered)) {
        schedulePresetApply();
    } else {
        syncOrDefer("editor:apply-state", syncApplyState);
    }
}

/**
 * Finds immediate hard refusals while the server evaluates advisories.
 * @param {import("app/track-editor-model").FileRecord} file
 */
function clientIssuesForFile(file) {
    if (skippedUntouched(file)) { return []; }
    const rows = file.tracks;
    const kept = rows.filter((row) => row.keep);
    const id = file.id;
    if (!kept.length) { return [localSafetyIssue(id, "no_tracks", NO_TRACKS_MESSAGE)]; }
    const issues = [];
    ["video", "audio"].forEach((kind) => {
        if (rows.some((row) => row.type === kind) && !kept.some((row) => row.type === kind)) {
            issues.push(localSafetyIssue(id, `last_${kind}_removed`, `A file keeps at least one ${kind} track. To keep only the ${kind === "video" ? "audio" : "video"}, run Extract ${kind === "video" ? "Audio" : "Video"}.`));
        }
    });
    let nonVideo = false;
    for (const row of kept) {
        if (row.type === "video" && nonVideo) {
            issues.push(localSafetyIssue(id, "invalid_plan", "Video tracks must come before audio and subtitles. Drag the video track to the top."));
            break;
        }
        nonVideo ||= row.type !== "video";
    }
    const missing = missingMp4Default(file);
    if (missing !== "" && !convertsUnsupported()) {
        issues.push({...localSafetyIssue(id, "mp4_defaults_cleared", `An MP4 cannot hold this edit, because it needs a Default ${missing} track. Turn on ${CONVERT_LABEL} to edit it.`),
            severity: "warning", blocking: "none"});
    }
    const unheld = movCannotHold(file);
    if (unheld !== "" && !convertsUnsupported()) {
        const named = appState.movTrackLimits.files?.[file.container] || "A MOV file";
        issues.push({...localSafetyIssue(id, "mov_cannot_hold", `${named} cannot hold this edit, because it cannot hold ${unheld}. Turn on ${CONVERT_LABEL} to edit it.`),
            severity: "warning", blocking: "none"});
    }
    return issues;
}

/**
 * What a video of the MP4 family cannot hold of the edit, as "the language Zulu" or "the Original
 * flag", or an empty string when it holds all of it or the file is of no such container, as
 * `MovTrackLimits::unheld()` says on the server. No MP4, M4V, or MOV holds the flags of
 * `familyFlags`, and a MOV also holds a language only by the first part of its tag and none of the
 * flags of `flags`. Only a language or a flag the dialog changes counts.
 * @param {import("app/track-editor-model").FileRecord} file
 * @returns {string}
 */
function movCannotHold(file) {
    const limits = appState.movTrackLimits;
    if (!limits || !(limits.family || []).includes(file.container)) {
        return "";
    }
    const mov = limits.containers.includes(file.container);
    const flags = {...(mov ? limits.flags : {}), ...(limits.familyFlags || {})};
    for (const row of file.tracks.filter((track) => track.keep)) {
        const tag = String(row.language || "").trim().toLowerCase().replace("_", "-");
        const primary = tag.split("-")[0];
        if (mov && row.language !== row.originalLanguage && tag !== "" && tag !== "und" && !limits.held.includes(primary)) {
            return limits.unheld[tag] || limits.unheld[primary] || `the language code "${String(row.language).trim()}"`;
        }
        for (const [flag, name] of Object.entries(flags)) {
            if (row.flags[flag]?.decision === "on" && row.flags[flag].source !== "on") {
                return name;
            }
        }
    }
    return "";
}

/**
 * The kind of track an MP4 would be left with no Default track of, which it cannot hold, or an
 * empty string for every other file.
 * @param {import("app/track-editor-model").FileRecord} file
 * @returns {string}
 */
function missingMp4Default(file) {
    if (!appState.editedByFfmpeg.includes(file.container)) {
        return "";
    }
    const kinds = new Map();
    file.tracks.filter((row) => row.keep).forEach((row) => {
        const value = !row.flags.default || flagUnknown(row, "default") ? null : flagChecked(row, "default");
        kinds.set(row.type, [...(kinds.get(row.type) || []), value]);
    });
    for (const [kind, flags] of kinds) {
        if (!flags.includes(true) && !flags.includes(null)) {
            return kind === "text" ? "subtitle" : kind;
        }
    }
    return "";
}

/** Whether the check that lets Apply convert the videos it cannot edit in place is on. */
function convertsUnsupported() {
    const box = document.getElementById("et-convert-check");
    return box instanceof HTMLInputElement && box.checked;
}

/**
 * The shown files whose edit is made in an MKV: each video Edit Tracks cannot write, and an MP4, an
 * M4V, or a MOV with an edit that does not fit it.
 */
function filesNeedingMkv() {
    const shown = shownFileIds();
    return supportedFiles().filter((file) => shown.has(file.id) && (file.converts || ((missingMp4Default(file) !== "" || movCannotHold(file) !== "") && holdsChange(file))));
}

/** Shows the check while a shown file needs it, with the formats and the number of videos it is for. */
function paintConvertCheck() {
    const row = document.getElementById("et-convert");
    const count = document.getElementById("et-convert-count");
    const files = filesNeedingMkv();
    if (row instanceof HTMLElement) {
        row.hidden = files.length === 0;
    }
    if (count) {
        count.textContent = files.length === 0 ? "" : `For ${formatCounts(files.map((file) => file.container))}`;
    }
}

/** Replaces preset outcomes independently of current output findings. */
function renderPreviewIssues(root, payload) {
    replaceIssueCollection(root, "preset", payload);
    paintIssues(root, supportedFiles().flatMap(clientIssuesForFile));
    syncApplyState();
}

/** @returns {*|null} */
function readPreviewPayload() {
    const fragment = document.getElementById("edit-tracks-preview");
    const element = fragment?.querySelector('script[type="application/json"][data-preview-payload]');
    if (!(element instanceof HTMLScriptElement)) {
        return null;
    }
    try {
        const payload = JSON.parse(element.textContent || "{}");
        return payload && typeof payload === "object" ? payload : null;
    } catch {
        return null;
    }
}

/**
 * Writes the canonical compiled preview into every file's tracks, drawn or not. The writes are
 * silent, because the plan is a whole state and one sync follows it.
 */
function renderCompiledPlan(root, plan) {
    if (!plan || !Array.isArray(plan.entries)) {
        return;
    }
    restoreSourceBaseline();
    plan.entries.forEach((entry) => {
        const file = fileById(String(entry.media_file_id || ""));
        if (!file || !Array.isArray(entry.tracks)) {
            return;
        }
        const planned = new Set(entry.tracks.map((track) => streamIdentity(track)));
        const trackByIdentity = new Map(file.tracks.map((track) => [streamIdentity(sourceTrack(track)), track]));
        const order = [];
        entry.tracks.forEach((planTrack) => {
            const track = trackByIdentity.get(streamIdentity(planTrack));
            if (!track) {
                return;
            }
            track.keep = true;
            if (planTrack.language_edit !== null && planTrack.language_edit !== undefined) {
                track.language = String(planTrack.language_edit);
            }
            if (planTrack.title_edit?.operation === "set") {
                track.title = String(planTrack.title_edit.value || "");
            }
            FLAG_FIELDS.forEach((field) => {
                const decision = String(planTrack.flags?.[field] || "leave");
                if (decision === "on" || decision === "off") {
                    track.flags[field].decision = decision;
                }
            });
            order.push(track.identity);
        });
        // A track the plan leaves out is removed, and it follows the kept ones.
        file.tracks.forEach((track) => {
            if (!planned.has(streamIdentity(sourceTrack(track)))) {
                track.keep = false;
                order.push(track.identity);
            }
        });
        orderTracks(file, order);
    });
    supportedFiles().forEach((file) => reorderDrawnRows(file));
    repaintDrawn();
}

/** Whether a sync is on its way, and whether the files that show changed under it. */
let syncing = false;
let syncAgain = false;

/**
 * Brings Apply, its counts and the issues into step with the shown files. Painting the issues
 * can change which files show while an issue total filters them, and that runs it once more.
 */
function syncApplyState() {
    if (syncing) {
        syncAgain = true;
        return;
    }
    syncing = true;
    try {
        do {
            syncAgain = false;
            paintApplyState();
        } while (syncAgain);
    } finally {
        syncing = false;
    }
}

function paintApplyState() {
    const root = document.getElementById("edit-tracks-root");
    if (!(root instanceof HTMLElement)) {
        return;
    }
    // The labels and the Modified marks follow every edit, with or without the footer.
    const changed = syncModifiedTracks({shownOnly: true});
    const button = document.getElementById("edit-tracks-save");
    if (!(button instanceof HTMLButtonElement)) {
        return;
    }
    const leftOut = paintLeftOut();
    paintConvertCheck();
    const stagedNote = document.getElementById("et-staged-note");
    if (stagedNote) {
        stagedNote.hidden = !writesNewVideo();
    }
    scheduleIssueRefresh(root, wholePlan(), syncApplyState);
    const blocked = validateVisibleSafety(root);
    const dirty = root.dataset.previewDirty === "1";
    const warnings = Number(root.dataset.warningCount || 0);
    const errors = Number(root.dataset.errorCount || 0);
    announceIssueTotals(root, `${countText(changed.files, "changed file", "changed files")}, ${countText(changed.streams, "changed track", "changed tracks")}, ${countText(changed.removed, "removed track", "removed tracks")}, ${countText(errors, "error", "errors")}, ${countText(warnings, "warning", "warnings")}, ${document.getElementById("et-affected-files-count")?.textContent || ""}, ${document.getElementById("et-ignored-count")?.textContent || ""}${leftOut === "" ? "" : `, ${leftOut}`}.`);
    const changedFiles = document.getElementById("et-changed-files-count");
    const changedTracks = document.getElementById("et-changed-tracks-count");
    const warningCount = document.querySelector("#et-warning-count span");
    const errorCount = document.querySelector("#et-error-count span");
    if (changedFiles) {
        changedFiles.textContent = `${countText(changed.files, "changed file", "changed files")}`;
        changedFiles.classList.toggle("badge--accent-highlight", changed.files > 0);
    }
    if (changedTracks) {
        changedTracks.textContent = `${countText(changed.streams, "changed track", "changed tracks")}`;
        changedTracks.classList.toggle("badge--accent-highlight", changed.streams > 0);
    }
    const removedTracks = document.getElementById("et-removed-tracks-count");
    if (removedTracks) {
        removedTracks.textContent = countText(changed.removed, "removed track", "removed tracks");
        removedTracks.classList.toggle("badge--danger", changed.removed > 0);
    }
    [["et-changed-files-count", changed.files], ["et-changed-tracks-count", changed.streams], ["et-removed-tracks-count", changed.removed], ["et-warning-count", warnings], ["et-error-count", errors]]
        .forEach(([id, count]) => document.getElementById(id)?.classList.toggle("is-zero", count === 0));
    if (warningCount) {
        warningCount.textContent = `${countText(warnings, "warning", "warnings")}`;
    }
    if (errorCount) {
        errorCount.textContent = `${countText(errors, "error", "errors")}`;
    }
    const warningChip = document.getElementById("et-warning-count");
    if (warningChip) {
        warningChip.classList.toggle("badge--warning", warnings > 0);
    }
    const errorChip = document.getElementById("et-error-count");
    if (errorChip) {
        errorChip.classList.toggle("badge--danger", errors > 0);
    }
    button.disabled = blocked || dirty || changed.streams === 0;
    if (leftOut !== "" && shownFileIds().size === 0) {
        button.dataset.tooltip = ALL_HIDDEN_MESSAGE;
    } else if (root.dataset.emptyFile === "1") {
        button.dataset.tooltip = NO_TRACKS_MESSAGE;
    } else if (blocked) {
        button.dataset.tooltip = "Fix the highlighted problem before applying.";
    } else if (dirty) {
        button.dataset.tooltip = "Waiting for the selected presets to finish applying…";
    } else if (changed.streams === 0) {
        button.dataset.tooltip = "Nothing to apply yet. Change a track first.";
    } else {
        button.dataset.tooltip = "Apply these track edits";
    }
}

/**
 * Shows the first hard refusal in the footer.
 *
 * @param {string[]} errors
 * @param {boolean} blocked
 */
function paintBlocker(errors, blocked) {
    const blocker = document.getElementById("et-blocker");
    const text = blocker instanceof HTMLElement ? blocker.querySelector("[data-et-blocker-text]") : null;
    if (!(blocker instanceof HTMLElement)) {
        return;
    }
    const shown = blocked && errors.length > 0;
    blocker.hidden = !shown;
    blocker.parentElement?.classList.toggle("has-callout", shown);
    if (shown) {
        if (text instanceof HTMLElement) {
            setCalloutText(text, errors[0]);
        }
        const status = document.getElementById("edit-tracks-status");
        if (status instanceof HTMLElement) {
            paintStatus(status, "", false);
            delete status.dataset.validationMessage;
        }
    }
}

/**
 * Counts and displays hard errors from the same store as advisory findings. A hidden file is
 * left out of Apply, so its errors do not block it.
 */
function validateVisibleSafety(root) {
    const safety = supportedFiles().flatMap(clientIssuesForFile);
    const {allSkipped} = launchPlan();
    replaceIssueCollection(root, "selection", {issues: allSkipped ? [{identity: "preset_all_skipped:selection::", code: "preset_all_skipped", media_file_id: null,
        severity: "warning", blocking: "none", message: ALL_SKIPPED_MESSAGE, track_refs: []}] : []});
    const hard = paintIssues(root, safety);
    const shown = shownFileIds();
    const errors = hard.filter((issue) => issue.media_file_id === null || shown.has(String(issue.media_file_id)));
    const emptyFile = errors.some((issue) => issue.code === "no_tracks");
    const blocked = errors.length > 0;
    root.dataset.emptyFile = emptyFile ? "1" : "0";
    root.dataset.validationBlocking = blocked ? "1" : "0";
    paintBlocker(errors.map((issue) => issue.message), blocked);
    return blocked;
}

/**
 * Compiles the applied presets, saved and unsaved, for the files that show, and paints the
 * result under the hand edits. A file shown later takes them then. The change that asked for
 * it has taken its own Undo step.
 */
async function previewEditTracksPresets() {
    const root = document.getElementById("edit-tracks-root");
    if (!(root instanceof HTMLElement)) {
        return;
    }
    if (presetApplyTimer !== null) {
        clearTimeout(presetApplyTimer);
        presetApplyTimer = null;
    }
    const generation = ++presetApplyGeneration;
    invalidateIssueRefresh(root);
    const presets = appliedPresets();
    if (presets.length === 0) {
        replaceIssueCollection(root, "preset", {issues: []});
        markSkippedFiles(root, []);
        clearPresetBase();
        restoreSourceBaseline();
        renderCompiledPlan(root, applyManualOverrides(collectPlan()));
        delete root.dataset.previewReady;
        delete root.dataset.previewCovered;
        root.dataset.previewDirty = "0";
        syncApplyState();
        return;
    }
    const fileIds = [...shownFileIds()].filter((id) => id !== "");
    if (fileIds.length === 0) {
        root.dataset.previewDirty = "0";
        root.dataset.previewCovered = "";
        syncApplyState();
        return;
    }
    root.dataset.previewDirty = "1";
    syncApplyState();
    try {
        const fragmentTarget = document.getElementById("edit-tracks-preview");
        if (!(fragmentTarget instanceof HTMLElement)) {
            throw new Error(PREVIEW_FAILED_MESSAGE);
        }
        // A plain request. HTMX queues a second one while a first is on its way and resolves at
        // once, so the first answer would be read as the second's.
        const html = await postForm("/partials/ctx-dialog/edit-tracks/preview", {preview_request: JSON.stringify({file_ids: fileIds, presets})})
            .then((response) => response.text(), () => "");
        if (generation !== presetApplyGeneration || !root.isConnected || root !== document.getElementById("edit-tracks-root")) {
            return;
        }
        fragmentTarget.innerHTML = html;
        const previewError = fragmentTarget.querySelector("[data-preview-error]")?.getAttribute("data-preview-error");
        if (previewError) {
            throw new Error(previewError);
        }
        const payload = readPreviewPayload();
        if (!payload || !payload.plan) {
            throw new Error(PREVIEW_FAILED_MESSAGE);
        }
        const presetPlan = withUntouchedFiles(payload.plan);
        setPresetBase(presetPlan, presets.length);
        renderCompiledPlan(root, applyManualOverrides(presetPlan));
        markSkippedFiles(root, payload.skipped);
        root.dataset.previewReady = "1";
        root.dataset.previewDirty = "0";
        root.dataset.previewCovered = fileIds.join(" ");
        syncApplyState();
        renderPreviewIssues(root, payload);
        syncApplyState();
        setStatus("", false);
    } catch (error) {
        if (generation !== presetApplyGeneration || !root.isConnected || root !== document.getElementById("edit-tracks-root")) {
            return;
        }
        delete root.dataset.previewReady;
        root.dataset.previewDirty = "1";
        setStatus(error instanceof Error ? error.message : "Unable to apply presets.", true);
        syncApplyState();
    }
}

/**
 * Drops the hand edits that keep the applied presets from changing a file's tracks, as one
 * Undo step, and paints the presets' changes. The focus goes to the file's tracks, because
 * the notice that held the button is gone.
 *
 * @param {import("app/track-editor-model").FileRecord} file
 */
async function letPresetsChange(file) {
    const root = document.getElementById("edit-tracks-root");
    if (!(root instanceof HTMLElement)) {
        return;
    }
    captureEditTracksUndo(root);
    releaseHeldChanges(file);
    await previewEditTracksPresets();
    const keep = drawnFileElement(file)?.querySelector('.et-track [data-field="keep"]');
    if (keep instanceof HTMLElement) {
        keep.focus();
    }
}

/** @type {import("app/menu-controller").MenuHandle|null} */
let presetMenuEscapeLayer = null;

/**
 * Shows the preset menu under its toggle. The menu controller closes any other open menu and
 * closes this one on a click outside it and its toggle. Escape closes the menu and stops
 * there, so the dialog and its unsaved edits stay.
 *
 * @param {HTMLElement} menu
 * @param {HTMLElement} toggle
 */
function openPresetMenu(menu, toggle) {
    menu.hidden = false;
    toggle.setAttribute("aria-expanded", "true");
    presetMenuEscapeLayer = openMenu({element: menu, anchor: toggle, dismiss: closePresetMenu, returnFocus: toggle});
}

/** Hides the preset menu and resets its toggle's expanded state. */
function closePresetMenu() {
    presetMenuEscapeLayer?.release();
    presetMenuEscapeLayer = null;
    const menu = document.getElementById("et-preset-menu");
    const toggle = document.getElementById("et-preset-menu-toggle");
    if (menu instanceof HTMLElement) {
        menu.hidden = true;
    }
    if (toggle instanceof HTMLElement) {
        toggle.setAttribute("aria-expanded", "false");
    }
}

/**
 * Says whether Edit Tracks may close, asking first when a track edit or the inline Tracks
 * Preset Builder holds something unsaved. Back to Tracks keeps the builder's edit, so a
 * builder out of sight still counts.
 * @returns {Promise<boolean>}
 */
function discardEditsBeforeClose() {
    const tracksEdited = syncModifiedTracks().streams > 0;
    const presetEdited = inlineBuilderIsDirty();
    if (!tracksEdited && !presetEdited) {
        return Promise.resolve(true);
    }
    const hiddenEdits = hiddenHandEditsText();
    if (!presetEdited) {
        return confirmDialog({
            title: "Discard changes?",
            message: "You have unsaved track edits. Close and discard them?",
            variant: "warning",
            okLabel: "Discard",
            detail: ["Your unsaved edits will be lost.", hiddenEdits].filter((text) => text !== "").join(" "),
        });
    }
    return confirmDialog({
        title: "Discard changes?",
        message: tracksEdited
            ? "Closing discards your unsaved track edits and tracks preset changes."
            : "Closing discards your unsaved tracks preset changes.",
        ...(hiddenEdits === "" ? {} : {detail: hiddenEdits}),
        variant: "warning",
        okLabel: "Discard",
    });
}

/**
 * Opens a dialog that Open in Edit Tracks opened on an output waiting in Staged Files with the
 * presets of the run that staged it, and lays the run's plan for the video over them as hand
 * edits, so the tracks show the edit the output holds. It runs once per dialog, after the
 * baseline is taken, so Reset still returns to the video as it is.
 *
 * @param {HTMLElement} root
 */
async function openOnStagedOutput(root) {
    const script = root.querySelector("script[data-et-opening]");
    if (!(script instanceof HTMLScriptElement) || root.dataset.openingApplied === "1") {
        return;
    }
    root.dataset.openingApplied = "1";
    /** @type {*} */
    let opening = null;
    try {
        opening = JSON.parse(script.textContent || "null");
    } catch {
        return;
    }
    const ids = Array.isArray(opening?.preset_ids) ? opening.preset_ids.map(String) : [];
    if (ids.length > 0) {
        getCombobox("et-preset-combo")?.setValue(ids, true);
        syncPresetControls();
    }
    await previewEditTracksPresets();
    if (opening?.plan_entry && Array.isArray(opening.plan_entry.tracks)) {
        restoreManualState(handEditsFromPlan(opening.plan_entry));
        await previewEditTracksPresets();
    }
    if (typeof opening?.notice === "string" && opening.notice !== "") {
        setStatus(opening.notice, false);
    }
}

function installPresetPreview() {
    const initialize = () => {
        const root = document.getElementById("edit-tracks-root");
        if (root instanceof HTMLElement) {
            mountList(root);
            // Reset returns to this snapshot. It is taken once per dialog, before any edit, and
            // a later settle keeps it.
            initializeEditTracksBaseline(root);
            void openOnStagedOutput(root);
            syncApplyState();
            const backdrop = root.closest(".modal-backdrop");
            if (backdrop instanceof HTMLElement) {
                setCtxDialogDismissGuard(backdrop, () => discardEditsBeforeClose());
            }
        }
    };
    initialize();
    document.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const input = target?.closest('#edit-tracks-root .et-track input[type="checkbox"][data-field]');
        const track = input ? trackOfElement(input) : null;
        if (!(input instanceof HTMLInputElement) || !track || !FLAG_FIELDS.includes(input.dataset.field || "")) {
            return;
        }
        // The click takes the flag's next decision, and the row is painted from it, which
        // replaces the check mark the browser has just toggled.
        cycleFlagDecision(track, input.dataset.field || "");
    });
    document.body.addEventListener("click", (event) => {
        const menuToggle = event.target instanceof Element ? event.target.closest("#et-preset-menu-toggle") : null;
        if (menuToggle instanceof HTMLElement) {
            const menu = document.getElementById("et-preset-menu");
            if (menu instanceof HTMLElement && menu.hidden) {
                openPresetMenu(menu, menuToggle);
            } else {
                closePresetMenu();
            }
            return;
        }
        const heldApply = event.target instanceof Element ? event.target.closest("[data-held-apply]") : null;
        const heldFile = heldApply ? fileOfElement(heldApply) : null;
        if (heldFile) {
            void letPresetsChange(heldFile);
            return;
        }
        const actionButton = event.target instanceof Element ? event.target.closest("[data-preset-action]") : null;
        if (actionButton instanceof HTMLButtonElement && !actionButton.disabled) {
            const action = actionButton.getAttribute("data-preset-action") || "";
            const ids = selectedPresetIds();
            closePresetMenu();
            if (action === "new") {
                void openTrackPresetBuilder();
            } else if (action === "edit" && ids.length === 1 && isUnsavedKey(ids[0])) {
                void openUnsavedTrackPreset(ids[0], appliedDraft(ids[0]));
            } else if (action === "edit" && ids.length === 1) {
                void openTrackPresetBuilder(Number(ids[0]));
            } else if (action === "duplicate" && ids.length === 1) {
                void openTrackPresetBuilder(Number(ids[0]), "duplicate");
            } else if (action === "manage") {
                void openTrackPresetBuilder(Number(ids.find((id) => !isUnsavedKey(id)) || 0));
            }
            return;
        }
    });
    // Undo for a hand edit.
    //
    // The action bar and the preset apply snapshot themselves before they write. A hand edit
    // has no such moment, so it arms a step on the gesture about to move a control and commits
    // it below once a change lands.
    //
    // Arming takes a snapshot of every file, so it is scoped to the controls that can change
    // something and skipped while a typing burst is open, because a folder selection holds
    // thousands of tracks. The list below is the controls a pointer or a drag can move.
    // beforeinput needs no list, because it fires only when a value is about to change.
    const MANUAL_STEP_CONTROLS = ".et-keep, .track-flag, .shared-builder-drag-handle, .lang-field-opt";
    let manualStepTarget = null;
    const armManualStep = (event) => {
        // A sweep driven from code, which is a bulk apply, an undo or a reset, drives the
        // same controls and has recorded its own step.
        if (isBatching()) {
            return;
        }
        const target = event.target instanceof Element ? event.target : null;
        if (!target || (event.type !== "beforeinput" && !target.closest(MANUAL_STEP_CONTROLS))) {
            return;
        }
        // The language picker is a popover on `<body>`, outside the editor, and it writes into
        // the row input it was opened from.
        const root = target.closest("#edit-tracks-root")
            || (target.closest(".lang-field-menu") ? document.getElementById("edit-tracks-root") : null);
        if (!(root instanceof HTMLElement)) {
            return;
        }
        // This is still inside the burst the control opened, which is one step per field and
        // no snapshot of every file per keystroke.
        if (editTracksBurstActive() && manualStepTarget === target) {
            return;
        }
        // Reaching for a different control ends any open burst.
        endEditTracksGesture();
        manualStepTarget = target;
        armEditTracksGesture(root);
    };
    document.addEventListener("beforeinput", armManualStep, true);
    document.addEventListener("pointerdown", armManualStep, true);
    document.addEventListener("keydown", (event) => {
        if (event.key === " " && !event.repeat && event.target instanceof Element
            && event.target.matches('.track-flag input[type="checkbox"]')) {
            armManualStep(event);
        }
    }, true);
    document.addEventListener("dragstart", armManualStep, true);
    // The title format popovers live on `<body>`, and a pick there may come from the keyboard,
    // so the track it edits announces the edit and that arms the step.
    document.addEventListener("edit-tracks:before-edit", () => {
        const root = document.getElementById("edit-tracks-root");
        if (!(root instanceof HTMLElement) || isBatching()) {
            return;
        }
        endEditTracksGesture();
        manualStepTarget = null;
        armEditTracksGesture(root);
    });

    // A bulk apply writes every affected track and announces each write, so these fire once
    // per track. syncApplyState reads every file, so it is routed through syncOrDefer, which
    // runs it at once for a lone hand edit and collapses it to one run per batch for a sweep
    // driven from code.
    //
    // Only typing coalesces, and only into the step its own first keystroke opened. A toggle,
    // a combobox pick, which announces itself on a hidden input, and a drop are each a step of
    // their own, so none is folded into an open burst.
    /** @param {HTMLElement} root @param {"input"|"change"} kind @param {boolean} isText */
    const settleStep = (root, kind, isText) => {
        if (!isBatching()) {
            if (kind === "change" && isText) {
                // The blur that closes a typing burst. Its step was taken on the first
                // keystroke, and it does not disarm, because a pointerdown on the control
                // being moved to has armed that one.
                endEditTracksGesture();
            } else {
                commitEditTracksGesture(root, kind === "input" && isText);
            }
        }
        syncOrDefer("editor:apply-state", syncApplyState);
    };
    document.addEventListener(FIELD_CHANGED, (event) => {
        const {track, field, kind} = /** @type {CustomEvent} */ (event).detail || {};
        const root = document.getElementById("edit-tracks-root");
        if (!track || !(root instanceof HTMLElement)) {
            return;
        }
        recordManualOverride(track, field);
        settleStep(root, kind, field === "language" || field === "title");
    });
    // A track's own fields arrive above. The preset picker announces itself on a hidden
    // input outside the list.
    const onControlActivity = (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target || target.closest(".et-track")) {
            return;
        }
        const root = target.closest("#edit-tracks-root") || (target.closest("#et-preset-combo") ? document.getElementById("edit-tracks-root") : null);
        if (root instanceof HTMLElement) {
            settleStep(root, event.type === "input" ? "input" : "change", target instanceof HTMLInputElement && target.type === "text");
        }
    };
    document.body.addEventListener("input", onControlActivity);
    document.body.addEventListener("change", onControlActivity);
    document.addEventListener("htmx:afterSettle", (event) => {
        if (settleReachesTrackList(event)) {
            setTimeout(initialize, 0);
        }
    });
    // A preset picks its tracks by the values a read just changed, so it is applied again. The checks
    // read them too, and the plan alone does not say that they changed.
    document.addEventListener(FACTS_READ, () => {
        const root = document.getElementById("edit-tracks-root");
        if (!(root instanceof HTMLElement)) {
            return;
        }
        if (appliedPresets().length > 0) {
            schedulePresetApply();
        } else {
            invalidateIssueRefresh(root);
            syncApplyState();
        }
    });
    document.addEventListener("edit-tracks:issues-changed", syncApplyState);
    document.addEventListener("edit-tracks:shown-files-changed", onShownFilesChanged);
    document.addEventListener("edit-tracks:state-restored", () => {
        const root = document.getElementById("edit-tracks-root");
        if (root instanceof HTMLElement) {
            presetApplyGeneration++;
            if (presetApplyTimer !== null) {
                clearTimeout(presetApplyTimer);
                presetApplyTimer = null;
            }
            invalidateIssueRefresh(root);
            const payload = readPreviewPayload();
            replaceIssueCollection(root, "preset", payload || {issues: []});
            markSkippedFiles(root, payload?.skipped || []);
            syncPresetControls();
            syncApplyState();
            // A step taken while a preview was on its way, or while a filter hid files, holds
            // presets the rows do not show yet.
            onShownFilesChanged();
        }
    });
    document.addEventListener("edit-tracks:order-changed", (event) => {
        const root = document.getElementById("edit-tracks-root");
        const moved = !(event instanceof CustomEvent) || event.detail?.moved !== false;
        if (root instanceof HTMLElement && !isBatching()) {
            if (moved) {
                commitEditTracksGesture(root, false);
            } else {
                disarmEditTracksGesture();
            }
        }
        syncApplyState();
    });
    installPresetOrdering(schedulePresetApply);
    syncApplyState();
}

/** @param {HTMLButtonElement} button */
/**
 * The footer's checkbox that skips a file still being written. It defaults to true where the
 * checkbox is missing, so the safety option fails on rather than off.
 *
 * @returns {boolean}
 */
function checkFileUseChecked() {
    const box = document.getElementById("edit-tracks-check-file-use");
    return box instanceof HTMLInputElement ? box.checked : true;
}

/**
 * The footer's Ask Connections to Rescan checkbox. It is `null` where the checkbox
 * is absent, which an unsupported selection produces, so the server rides its own default and
 * an absent checkbox is never read as an opt-out.
 *
 * @returns {boolean|null}
 */
function askConnectionsChecked() {
    const box = document.querySelector('.et-modal .modal-footer input[name="ask_connections_to_rescan"]');
    if (!(box instanceof HTMLInputElement)) {
        return null;
    }
    // A disabled toggle, which an unsupported path produces, sends no opt-in.
    return box.disabled ? null : box.checked;
}

/**
 * The footer's checkbox that renames the changed files to the names Sonarr or Radarr suggests.
 * It is `null` where the box is absent or not live, so the server rides its own default.
 *
 * @returns {boolean|null}
 */
function renameInMediaManagerChecked() {
    const box = document.querySelector('.et-modal .modal-footer input[name="rename_in_media_manager"]');
    if (!(box instanceof HTMLInputElement)) {
        return null;
    }
    return box.disabled ? null : box.checked;
}

/** What a removed track of each type is called in the question. */
const REMOVED_NOUNS = {video: ["video track", "video tracks"], audio: ["audio track", "audio tracks"], text: ["subtitle", "subtitles"]};

/**
 * The tracks a plan leaves out, counted per type, and the files that lose one.
 *
 * @param {HTMLElement} root @param {{entries: Array<{media_file_id: number|string}>}} plan
 * @returns {{tracks: number, files: number, kinds: Record<string, number>}}
 */
export function plannedRemovals(root, plan) {
    const removals = {tracks: 0, files: 0, kinds: /** @type {Record<string, number>} */ ({})};
    plan.entries.forEach((entry) => {
        const rows = (fileById(String(entry.media_file_id))?.tracks ?? []).filter((row) => !row.keep);
        removals.tracks += rows.length;
        removals.files += rows.length > 0 ? 1 : 0;
        rows.forEach((row) => {
            const kind = row.type || "";
            removals.kinds[kind] = (removals.kinds[kind] || 0) + 1;
        });
    });
    return removals;
}

/**
 * Asks before edits that remove tracks: how many, of how many files, which kinds, and what
 * cannot be undone. Edits that remove none ask nothing.
 *
 * @param {HTMLElement} root @param {{entries: Array<{media_file_id: number|string}>}} plan
 * @returns {Promise<boolean>}
 */
async function mayRemoveTracks(root, plan) {
    const removals = plannedRemovals(root, plan);
    if (removals.tracks === 0) {
        return true;
    }
    const kinds = joinedList(Object.entries(REMOVED_NOUNS)
        .filter(([kind]) => removals.kinds[kind] > 0)
        .map(([kind, [one, many]]) => countText(removals.kinds[kind], one, many)));
    return confirmDialog({
        title: "Remove Tracks",
        message: `This removes ${countText(removals.tracks, "track", "tracks")} of ${countText(removals.files, "file", "files")}: ${kinds}.`,
        detail: "The old files can be restored from the trash until they are deleted from it. After that, the removed tracks cannot be brought back.",
        variant: "danger",
        okVariant: "danger",
        okLabel: "Remove Tracks",
        initialFocus: "cancel",
    });
}

/**
 * Asks before Apply closes the dialog over edits by hand in hidden files, and names those files as
 * Reset does.
 *
 * @returns {Promise<boolean>}
 */
function mayDropHiddenEdits() {
    const hiddenEdits = hiddenHandEditsText();
    return hiddenEdits === "" ? Promise.resolve(true) : confirmDialog({
        title: "Apply without hidden files?",
        message: `${hiddenEdits} Apply Edits drops them and changes only the files you can see.`,
        variant: "warning",
        okLabel: "Apply Edits",
    });
}

/**
 * The entries of a plan whose edit is made in an MKV.
 * @template {{media_file_id: number|string}} Entry
 * @param {{entries: Entry[]}} plan @returns {Entry[]}
 */
function entriesNeedingMkv(plan) {
    const needing = new Set(filesNeedingMkv().map((file) => file.id));
    return plan.entries.filter((entry) => needing.has(String(entry.media_file_id)));
}

/**
 * Asks before Apply converts a video while the check is off. Converting turns the check on, and
 * leaving these videos out gives the plan of the other files. Going back gives no plan, and every
 * edit stays.
 *
 * @template {{entries: Array<{media_file_id: number|string}>}} Plan
 * @param {Plan} plan
 * @returns {Promise<Plan|null>}
 */
async function planAfterConversionQuestion(plan) {
    const converting = entriesNeedingMkv(plan);
    const others = plan.entries.filter((entry) => !converting.includes(entry));
    const changedOthers = others.some((entry) => {
        const file = fileById(String(entry.media_file_id));
        return file && holdsChange(file);
    });
    const {askToConvert} = await import("app/convert-to-mkv");
    const answer = await askToConvert({
        containers: converting.map((entry) => fileById(String(entry.media_file_id))?.container || ""),
        cannot: ["cannot hold these edits", "cannot hold these edits"],
        staged: document.getElementById("et-staged-note") !== null,
        others: changedOthers ? "Edit Only the Other Files" : "",
    });
    if (answer === "others") {
        return {...plan, entries: others};
    }
    const box = document.getElementById("et-convert-check");
    if (answer === "convert" && box instanceof HTMLInputElement) {
        box.checked = true;
        syncApplyState();
        return plan;
    }
    return null;
}

/**
 * The plan after every question Apply asks, or null when an answer stops it.
 *
 * @template {{entries: Array<{media_file_id: number|string}>}} Plan
 * @param {HTMLElement} root @param {Plan} wanted
 * @returns {Promise<Plan|null>}
 */
async function answeredPlan(root, wanted) {
    if (!await mayDropHiddenEdits()) {
        return null;
    }
    const plan = convertsUnsupported() || entriesNeedingMkv(wanted).length === 0 ? wanted : await planAfterConversionQuestion(wanted);
    return plan !== null && await mayRemoveTracks(root, plan) ? plan : null;
}

/** Whether a question of Apply is up, so a second press asks nothing. */
let askingBeforeApply = false;

async function submitEditTracks(button) {
    if (askingBeforeApply) {
        return;
    }
    const root = document.getElementById("edit-tracks-root");
    if (!root) {
        return;
    }
    const {plan: wanted, allSkipped} = launchPlan();
    if (leftOutFiles().length > 0 && shownFileIds().size === 0) {
        setStatus(ALL_HIDDEN_MESSAGE, true);
        return;
    }
    if (root.dataset.previewDirty === "1") {
        setStatus("Wait for the selected presets to finish applying.", true);
        return;
    }
    if (allSkipped) {
        setStatus(ALL_SKIPPED_MESSAGE, true);
        return;
    }
    if (wanted.entries.length === 0 || wanted.entries.some((entry) => entry.tracks.length === 0)) {
        setStatus(NO_TRACKS_MESSAGE, true);
        return;
    }

    if (validateVisibleSafety(root)) {
        document.querySelector('.et-modal [data-issue-severity="error"]')?.closest(".issue-region")?.focus();
        return;
    }
    askingBeforeApply = true;
    const plan = await answeredPlan(root, wanted).finally(() => {
        askingBeforeApply = false;
    });
    if (plan === null) {
        return;
    }
    const endBusy = button instanceof HTMLButtonElement ? beginDelayedButtonBusy(button) : () => {};
    setStatus("Launching…", false);

    const askConnections = askConnectionsChecked();
    const renameInMediaManager = renameInMediaManagerChecked();
    const replaces = Number(root.dataset.replacesStaged || 0);
    const resp = await requestJson("/partials/ctx-dialog/edit-tracks", {json: {
            plan: plan,
            presets: appliedPresets(),
            // Opened from an output waiting in Staged Files, the run replaces it.
            ...(replaces > 0 ? {replaces_staged: replaces} : {}),
            convert_to_mkv: convertsUnsupported(),
            // An absent element reads as true, because the server's default skips a file
            // being written and a markup change does not disarm it without a word.
            check_file_use: checkFileUseChecked(),
            // An absent or disabled element is omitted, so the task's own default keeps
            // the rescan rather than opting out without a word.
            ...(askConnections === null ? {} : {ask_connections_to_rescan: askConnections}),
            ...(renameInMediaManager === null ? {} : {rename_in_media_manager: renameInMediaManager}),
        }});
    try {
        const data = resp.data;
        if (!resp.ok || !data?.ok) {
            setStatus(extractErrorMessage(data, "Edit Tracks could not be started."), true);
            return;
        }
        queueAffectedRowsForTask(roleKey("editTracks"), plan.entries.map((entry) => entry.media_file_id), [], String(data.job?.job_id || ""));
        dismissCtxDialog(true);
    } catch {
        setStatus("Edit Tracks could not be started. Check the connection to the server and try again.", true);
    } finally {
        endBusy();
    }
}

installTrackOrdering();
installTrackRows();
installTrackFileFilter();
installPresetPreview();

// The Apply Edits button of the Edit Tracks dialog, which is handed its own element because it
// disables itself for the length of the request, and the button beside the notice of a fast read,
// whose module is loaded when it is pressed.
registerActions({
    "track-editor.submit": (element) => void submitEditTracks(element),
    "track-editor.read-detailed": (element) => void import("app/track-editor-fast-read").then((reads) => reads.readDetailedOfShownFiles(/** @type {HTMLElement} */ (element))),
});

export {
    applyManualOverrides,
    collectPlan,
    launchPlan,
    previewEditTracksPresets,
    renderCompiledPlan,
    renderPreviewIssues,
    submitEditTracks,
};
