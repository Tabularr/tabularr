/**
 * The modified state of the Edit Tracks dialog.
 *
 * It compares every track with how the dialog opened it. That comparison is the one authority
 * for the row and control accents, the labels, the footer counts, and whether an edit that only
 * reorders enables Apply. It reads and writes the records of app/track-editor-model, so it
 * covers every file, drawn or not, and the drawn rows are painted from what it writes.
 */
import {formatCount} from "app/count-formatter";
import {appState} from "app/state";
import {trackLabel, trackLabelTooltip} from "app/track-editor-ordering";
import {FLAG_FIELDS, modelFiles} from "app/track-editor-model";
import {titleFormatSummary} from "app/track-editor-title-format";
import {repaintDrawn} from "app/track-editor-view";

/**
 * Where a track lands in the file the task writes: its place among all kept tracks, and its
 * 1-based place among the kept tracks of its type.
 *
 * @typedef {{overall: number, place: number}} OutputPosition
 */

/** @typedef {import("app/track-editor-model").TrackRecord} TrackRecord */

/**
 * A decision that sets a flag to its source state changes nothing, so a preset that confirms
 * a file's flags leaves the track unmodified. A decision on an unknown flag is a change.
 *
 * @param {TrackRecord} track @param {string} field @returns {boolean}
 */
function flagIsModified(track, field) {
    const flag = track.flags[field];
    return flag.decision !== "leave" && flag.decision !== flag.source;
}

/**
 * Positions each kept track in the output, skipping the dropped ones, so the numbering
 * describes the file the task will write.
 *
 * @param {Array<TrackRecord|undefined>} ordered the tracks, in the order they will be written
 * @returns {Map<string, OutputPosition>}
 */
function outputPositions(ordered) {
    const positions = new Map();
    /** @type {Record<string, number>} */
    const places = {};
    let overall = 0;
    ordered.forEach((track) => {
        if (track && track.keep) {
            places[track.type] = (places[track.type] || 0) + 1;
            positions.set(track.identity, {overall: overall++, place: places[track.type]});
        }
    });
    return positions;
}

/**
 * Names a track by its label in the file the task will write, and says whether it was moved.
 *
 * Both positions count the tracks that survive into the output alone, so dropping a track
 * renumbers its type below it and a dropped track carries no label. A track whose place among
 * its type changed reads A2 → A1. A track that only passed a track of another type keeps its
 * label and takes the modified color.
 *
 * @param {TrackRecord} track
 * @param {OutputPosition|undefined} original undefined where the track was not kept
 * @param {OutputPosition|undefined} current undefined where the track is not kept
 * @returns {boolean} whether this track was reordered
 */
function deriveLabel(track, original, current) {
    const view = track.view;
    const moved = original !== undefined && current !== undefined && original.overall !== current.overall;
    view.labelMoved = moved;
    if (current === undefined) {
        view.place = null;
        view.labelText = "";
        view.labelTooltip = "";
        return false;
    }
    const now = trackLabel(track.type, current.place);
    view.place = current.place;
    if (!moved || original === undefined) {
        view.labelText = now;
        view.labelTooltip = trackLabelTooltip(track.type, current.place);
        return false;
    }
    if (original.place === current.place) {
        view.labelText = now;
        view.labelTooltip = "Moved past a track of another type";
        return true;
    }
    const was = trackLabel(track.type, original.place);
    view.labelText = `${was} → ${now}`;
    view.labelTooltip = `Moved from ${was} to ${now}`;
    return true;
}

/**
 * Works out what changed on one track and writes it to the track's view.
 *
 * @param {TrackRecord} track
 * @param {OutputPosition|undefined} original
 * @param {OutputPosition|undefined} current
 * @returns {string[]} the changed fields, in the order the badge names them
 */
function deriveTrack(track, original, current) {
    const view = track.view;
    const fields = [];
    view.keepModified = track.keep !== true;
    if (view.keepModified) {
        fields.push("keep");
    }
    view.languageModified = track.language.trim() !== track.originalLanguage.trim();
    if (view.languageModified) {
        fields.push("language");
    }
    view.titleModified = track.title !== track.originalTitle;
    if (view.titleModified) {
        fields.push("title");
    }
    view.titleFormatModified = track.titlePolicy !== track.originalTitlePolicy || track.titleFormat !== track.originalTitleFormat;
    const now = titleFormatSummary(track.titlePolicy, track.titleFormat);
    view.titleFormatLabel = now === "" ? "Title format" : `Title format: ${now}`;
    const was = titleFormatSummary(track.originalTitlePolicy, track.originalTitleFormat) || "none";
    view.titleFormatTooltip = view.titleFormatModified ? `${view.titleFormatLabel}. Was: ${was}` : view.titleFormatLabel;
    if (view.titleFormatModified) {
        fields.push("title format");
    }
    view.flagModified = {};
    FLAG_FIELDS.forEach((field) => {
        const modified = flagIsModified(track, field);
        view.flagModified[field] = modified;
        if (modified) {
            fields.push(field.replaceAll("_", " "));
        }
    });
    if (deriveLabel(track, original, current)) {
        fields.push("order");
    }
    view.modifiedFields = fields;
    return fields;
}

/**
 * Brings every track's modified marks and label into step, repaints the drawn rows, and
 * returns the totals. A file that holds a changed track shows the highlight dot in its heading.
 * `shownOnly` leaves the files the filters hide out of the totals, as Apply leaves them out.
 *
 * @param {{shownOnly?: boolean}} [options]
 * @returns {{files: number, streams: number, removed: number}}
 */
export function syncModifiedTracks({shownOnly = false} = {}) {
    let files = 0;
    let streams = 0;
    let removed = 0;
    modelFiles().forEach((file) => {
        if (!file.supported) {
            return;
        }
        const byIdentity = new Map(file.tracks.map((track) => [track.identity, track]));
        const currentPositions = outputPositions(file.tracks);
        // Reordering is measured against the source order with the currently dropped tracks
        // taken out of it. Measuring against the untouched source order marks every track
        // below a dropped one as moved, where dropping it only renumbered them.
        const originalPositions = outputPositions(file.sourceOrder
            .filter((identity) => currentPositions.has(identity))
            .map((identity) => byIdentity.get(identity)));
        const counted = !(shownOnly && file.hidden);
        let fileModified = false;
        file.tracks.forEach((track) => {
            const fields = deriveTrack(track, originalPositions.get(track.identity), currentPositions.get(track.identity));
            if (fields.length > 0) {
                streams += counted ? 1 : 0;
                fileModified = true;
            }
            removed += counted && !track.keep ? 1 : 0;
        });
        file.changed = fileModified;
        files += fileModified && counted ? 1 : 0;
    });
    repaintDrawn();
    return {files, streams, removed};
}

/**
 * Whether a file's kept tracks are in an order other than how the dialog opened.
 * @param {import("app/track-editor-model").FileRecord} file
 */
export function isReordered(file) {
    return file.sourceOrder.join("\n") !== file.tracks.map((track) => track.identity).join("\n");
}

/**
 * How many of the shown files with an edit are written as a new video, and how many are MKVs that
 * the edit is written into where they stand. A video Edit Tracks writes with ffmpeg, as the page
 * states them, is rewritten by any edit, so is a video that is converted to MKV, and an MKV is by a
 * removed or moved track. Every other MKV edit is made in place. It reads the marks of
 * `syncModifiedTracks()`.
 *
 * @returns {{newVideos: number, atOnce: number}}
 */
export function editedFileCounts() {
    let newVideos = 0;
    let atOnce = 0;
    modelFiles().forEach((file) => {
        if (!file.supported || file.hidden || !file.tracks.some((track) => track.view.modifiedFields.length > 0)) {
            return;
        }
        if (file.converts || appState.editedByFfmpeg.includes(file.container) || isReordered(file) || file.tracks.some((track) => !track.keep)) {
            newVideos++;
        } else {
            atOnce++;
        }
    });
    return {newVideos, atOnce};
}

/**
 * Paints the note beside Apply Edits: what waits in Staged Files, and what is written into an MKV
 * at once although Finished Output is Always Wait.
 *
 * `StagedOutputNote::forms()` writes every form of the note, so its words stand in one place, and
 * this shows the form that fits the edits and writes the numbers into it. The page holds no note
 * while nothing waits, and only the form about the replaced output when the dialog was opened from
 * Staged Files.
 *
 * @param {{newVideos: number, atOnce: number}} counts from `editedFileCounts()`
 */
export function paintStagedNote({newVideos, atOnce}) {
    const note = document.getElementById("et-staged-note");
    if (!note) {
        return;
    }
    const several = (/** @type {number} */ count) => (count === 1 ? "one" : "many");
    let name = newVideos > 0 ? "waits" : "at-once";
    if (newVideos > 0 && atOnce > 0 && note.querySelector('[data-staged-form="at-once"]')) {
        name = `waits-${several(newVideos)}-at-once-${several(atOnce)}`;
    }
    let shown = false;
    note.querySelectorAll("[data-staged-form]").forEach((form) => {
        if (!(form instanceof HTMLElement)) {
            return;
        }
        form.hidden = newVideos + atOnce === 0 || form.dataset.stagedForm !== name;
        shown = shown || !form.hidden;
        form.querySelectorAll('[data-staged-count="waits"]').forEach((number) => { number.textContent = formatCount(newVideos); });
        form.querySelectorAll('[data-staged-count="at-once"]').forEach((number) => { number.textContent = formatCount(atOnce); });
    });
    note.hidden = !shown;
}
