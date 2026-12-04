/**
 * The Edit Tracks state the dialog's parts share.
 *
 * It owns the writes to a track that every part makes the same way, restoring the source
 * baseline, and the overlay of hand edits that is applied after a preset preview. It works on
 * the records of app/track-editor-model, so it covers every file whether or not its rows are
 * drawn, and it is separate from the dialog's wiring, which makes the identity and three-state
 * rules testable without the event handlers.
 */
import {
    FLAG_FIELDS,
    fileById,
    modelFiles,
    orderTracks,
    writeFlag,
    writeKeep,
    writeLanguage,
    writeTitle,
} from "app/track-editor-model";

/** @typedef {import("app/track-editor-model").TrackRecord} TrackRecord */
/** @typedef {import("app/track-editor-model").FileRecord} FileRecord */

/** @type {Map<string, Record<string, any>>} */
const manualOverrides = new Map();
/** @type {Map<string, string[]>} */
const manualOrders = new Map();

/**
 * Whether an HTMX lifecycle event can have changed the Edit Tracks dialog's track list.
 *
 * A swap outside an open dialog cannot, and neither can one inside the inline preset
 * builder, which never touches the rows. On a 194-file dialog each such settle cost 250 to
 * 330 ms, and one builder edit settles six times. Every other settle reaches the list: one
 * with no dialog open, one that holds or replaces the dialog, one elsewhere inside it, such
 * as the preset preview, and one whose target has left the page.
 *
 * @param {Event} event
 * @returns {boolean}
 */
function settleReachesTrackList(event) {
    const modal = document.querySelector(".modal-content.et-modal");
    const target = event.target;
    if (!modal || !(target instanceof Node) || !target.isConnected) {
        return true;
    }
    if (!target.contains(modal) && !modal.contains(target)) {
        return false;
    }
    if (target instanceof Element && (target.closest(".issue-region, .et-file-callouts, [data-analysis-region], [data-issue-preview-host]") || target.id === "edit-tracks-issue-response")) {
        return false;
    }
    const builder = document.getElementById("et-builder-view");
    return !(builder && builder.contains(target));
}

/** Clears hand edits when a new dialog starts. */
function clearManualState() {
    manualOverrides.clear();
    manualOrders.clear();
}

/** Whether a track is kept. @param {TrackRecord|null|undefined} track */
function isKept(track) {
    return !track || track.keep;
}

/**
 * A text field's value as the plan and the selection read it, trimmed.
 * @param {TrackRecord} track @param {"language"|"title"} field @returns {string}
 */
function readField(track, field) {
    return String(field === "language" ? track.language : track.title).trim();
}

/**
 * Sets the keep box or a flag to a value. A flag takes the decision that shows that value.
 *
 * @param {TrackRecord} track @param {string} field @param {boolean} value
 */
function setCheckbox(track, field, value) {
    if (field === "keep") {
        writeKeep(track, value);
    } else if (FLAG_FIELDS.includes(field)) {
        writeFlag(track, field, value ? "on" : "off");
    }
}

/** @param {TrackRecord} track @param {string} value */
function setLanguage(track, value) {
    writeLanguage(track, value);
}

/** @param {TrackRecord} track @param {string} value */
function setTitle(track, value) {
    writeTitle(track, value);
}

/** A flag's decision. @param {TrackRecord} track @param {string} field @returns {"leave"|"on"|"off"} */
function flagDecision(track, field) {
    return track.flags[field]?.decision ?? "leave";
}

/**
 * The next decision a click on a flag takes. An unknown flag cycles through on, off, and
 * leave. A known flag goes to its other state and back to leave.
 *
 * @param {TrackRecord} track @param {string} field @returns {"leave"|"on"|"off"}
 */
function nextFlagDecision(track, field) {
    const flag = track.flags[field];
    const current = flag.decision;
    if (flag.source === "unknown") {
        return current === "leave" ? "on" : current === "on" ? "off" : "leave";
    }
    if (current === "leave") {
        return flag.source === "on" ? "off" : "on";
    }
    return "leave";
}

/** Takes the next decision a click on a flag takes. @param {TrackRecord} track @param {string} field */
function cycleFlagDecision(track, field) {
    writeFlag(track, field, nextFlagDecision(track, field));
}

/** @param {*} track */
function streamIdentity(track) {
    if (track && track.uid !== null && track.uid !== undefined && String(track.uid) !== "") {
        return String(track.uid);
    }
    return track && track.source_stream_order !== null && track.source_stream_order !== undefined
        ? String(track.source_stream_order)
        : "";
}

/**
 * A track as a plan holds it before any edit. The track may show a preset's edits, so none of
 * its current values is read.
 *
 * @param {TrackRecord} track
 */
function sourceTrack(track) {
    return {
        source_stream_order: Number(track.id || 0),
        uid: track.uid || null,
        stream_kind: track.type === "subtitle" ? "text" : track.type,
        language_edit: null,
        title_edit: {operation: "leave", value: null},
        flags: Object.fromEntries(FLAG_FIELDS.map((field) => [field, "leave"])),
    };
}

/**
 * The plan with an untouched entry for every file it leaves out, such as a file a preset
 * skips, so a hand edit on that file is laid over it too.
 *
 * @param {*} plan
 */
function withUntouchedFiles(plan) {
    if (!plan || !Array.isArray(plan.entries)) {
        return plan;
    }
    const planned = new Set(plan.entries.map((/** @type {*} */ entry) => String(entry?.media_file_id || "")));
    const untouched = modelFiles()
        .filter((file) => file.supported && !planned.has(file.id))
        .map((file) => {
            const byIdentity = new Map(file.tracks.map((track) => [track.identity, track]));
            return {
                media_file_id: Number(file.id),
                path: file.path,
                container: file.container,
                tracks: file.sourceOrder.map((identity) => byIdentity.get(identity)).filter((track) => track !== undefined).map(sourceTrack),
            };
        });
    return {...plan, entries: [...plan.entries, ...untouched]};
}

/**
 * Puts every track back the way the dialog opened it, without announcing each write, because
 * a preset preview paints its plan over it at once.
 */
function restoreSourceBaseline() {
    modelFiles().forEach((file) => {
        if (!file.supported) {
            return;
        }
        orderTracks(file, file.sourceOrder);
        file.tracks.forEach((track) => {
            track.keep = true;
            track.language = track.originalLanguage;
            track.title = track.originalTitle;
            FLAG_FIELDS.forEach((field) => {
                track.flags[field].decision = "leave";
            });
        });
    });
}

/**
 * The hand edits as they stand, for an Undo step.
 *
 * @returns {{overrides: Map<string, object>, orders: Map<string, string[]>}}
 */
function snapshotManualState() {
    return {overrides: new Map(structuredClone([...manualOverrides])), orders: new Map(structuredClone([...manualOrders]))};
}

/**
 * Puts back the hand edits of an Undo step.
 *
 * @param {{overrides: Map<string, object>, orders: Map<string, string[]>}|undefined} snapshot
 */
function restoreManualState(snapshot) {
    clearManualState();
    new Map(structuredClone([...(snapshot?.overrides ?? [])])).forEach((override, key) => manualOverrides.set(key, override));
    new Map(structuredClone([...(snapshot?.orders ?? [])])).forEach((order, key) => manualOrders.set(key, order));
}

/**
 * Records a write to a track as a hand edit, so a preset preview paints its plan under it.
 *
 * @param {TrackRecord} track @param {string} field
 */
function recordManualOverride(track, field) {
    if (!(["keep", "language", "title", ...FLAG_FIELDS]).includes(field) || track.fileId === "" || track.identity === "") {
        return;
    }
    const key = track.fileId + ":" + track.identity;
    const current = manualOverrides.get(key) || {};
    if (field === "keep") {
        current.keep = track.keep;
    } else if (field === "language") {
        current.language = {value: track.language.trim(), original: track.originalLanguage};
    } else if (field === "title") {
        current.title = {value: track.title, original: track.originalTitle};
    } else {
        current.flags = {...(current.flags || {}), [field]: flagDecision(track, field)};
    }
    manualOverrides.set(key, current);
}

/** Whether a hand edit of the file is kept. @param {string} fileId */
function isHandEdited(fileId) {
    return manualOrders.has(fileId) || [...manualOverrides.keys()].some((key) => key.startsWith(fileId + ":"));
}

/**
 * Records the order of the files whose tracks were moved by hand. A file nobody reordered
 * keeps the order its presets give it.
 *
 * @param {Iterable<FileRecord>} files
 */
function recordManualOrder(files) {
    for (const file of files) {
        manualOrders.set(file.id, file.tracks.map((track) => track.identity));
    }
}

/** @param {*} plan */
function applyManualOverrides(plan) {
    if (!plan || typeof plan !== "object" || !Array.isArray(plan.entries)) {
        return plan;
    }
    return {
        ...plan,
        entries: plan.entries.map((/** @type {*} */ entry) => {
            const fileId = String(entry?.media_file_id || "");
            const file = fileById(fileId);
            const byIdentity = new Map((file?.tracks ?? []).map((track) => [track.identity, track]));
            /** @param {*} track @param {*} override */
            const overridden = (track, override) => {
                const identity = streamIdentity(track);
                const record = byIdentity.get(identity);
                const next = {...track, flags: {...(track.flags || {})}};
                if (override.language) {
                    next.language_edit = override.language.value === (record?.originalLanguage || override.language.original) ? null : (override.language.value || null);
                }
                if (override.title) {
                    next.title_edit = override.title.value === (record?.originalTitle || override.title.original) ? {operation: "leave", value: null} : {operation: "set", value: override.title.value};
                }
                if (override.flags) {
                    next.flags = {...next.flags, ...override.flags};
                }
                return next;
            };
            const tracks = Array.isArray(entry?.tracks) ? entry.tracks.map((/** @type {*} */ track) => {
                const override = manualOverrides.get(fileId + ":" + streamIdentity(track));
                if (!override) {
                    return track;
                }
                if (override.keep === false) {
                    return null;
                }
                return overridden(track, override);
            }).filter(Boolean) : [];
            const present = new Set(tracks.map((/** @type {*} */ track) => streamIdentity(track)));
            (file?.tracks ?? []).forEach((record) => {
                const source = sourceTrack(record);
                const identity = streamIdentity(source);
                const override = manualOverrides.get(fileId + ":" + identity);
                if (!override || override.keep !== true || present.has(identity)) {
                    return;
                }
                tracks.push(overridden(source, override));
                present.add(identity);
            });
            const order = manualOrders.get(fileId);
            if (order) {
                const positions = new Map(order.map((identity, index) => [identity, index]));
                tracks.sort((/** @type {*} */ left, /** @type {*} */ right) => (positions.get(streamIdentity(left)) ?? Number.MAX_SAFE_INTEGER) - (positions.get(streamIdentity(right)) ?? Number.MAX_SAFE_INTEGER));
            }
            return {...entry, tracks};
        }),
    };
}

export {
    FLAG_FIELDS,
    applyManualOverrides,
    clearManualState,
    cycleFlagDecision,
    flagDecision,
    isHandEdited,
    isKept,
    nextFlagDecision,
    readField,
    recordManualOrder,
    recordManualOverride,
    restoreManualState,
    restoreSourceBaseline,
    setCheckbox,
    setLanguage,
    setTitle,
    settleReachesTrackList,
    snapshotManualState,
    sourceTrack,
    streamIdentity,
    withUntouchedFiles,
};
