/**
 * The Edit Tracks state the dialog's parts share.
 *
 * It owns the writes to a track that every part makes the same way, restoring the source
 * baseline, and the overlay of hand edits that is applied after a preset preview. A hand edit
 * is a value that differs from what the track shows without it: what the applied presets give
 * the track, or how the dialog opened it when no preset applies. A value put back is no hand
 * edit, so the presets change that track again as their preview shows. It works on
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
 * What each track shows under the applied presets alone, by `fileId:identity`, from the last
 * preview. A track it does not name shows how the dialog opened it.
 *
 * @typedef {{keep: boolean, language: string, title: string, flags: Record<string, "leave"|"on"|"off">}} TrackBase
 * @type {Map<string, TrackBase>}
 */
const presetBase = new Map();
/** How many presets the last preview applied. */
let presetCount = 0;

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

/** Forgets the last preview, when a new dialog starts or no preset applies. */
function clearPresetBase() {
    presetBase.clear();
    presetCount = 0;
}

/** How the dialog opened a track. @param {TrackRecord} track @returns {TrackBase} */
function openingBase(track) {
    return {
        keep: true,
        language: track.originalLanguage,
        title: track.originalTitle,
        flags: Object.fromEntries(FLAG_FIELDS.map((field) => [field, "leave"])),
    };
}

/**
 * Remembers what each track shows under the applied presets alone, from their plan before the
 * hand edits are laid over it. A track the plan leaves out of its file is removed.
 *
 * @param {*} plan @param {number} [presets] how many presets the plan applies
 */
function setPresetBase(plan, presets = 1) {
    presetBase.clear();
    presetCount = presets;
    if (!plan || !Array.isArray(plan.entries)) {
        return;
    }
    plan.entries.forEach((/** @type {*} */ entry) => {
        const fileId = String(entry?.media_file_id || "");
        const file = fileById(fileId);
        if (!file || !Array.isArray(entry.tracks)) {
            return;
        }
        const planned = new Map(entry.tracks.map((/** @type {*} */ track) => [streamIdentity(track), track]));
        file.tracks.forEach((track) => {
            const planTrack = planned.get(streamIdentity(sourceTrack(track)));
            const base = openingBase(track);
            if (!planTrack) {
                base.keep = false;
            } else {
                if (planTrack.language_edit !== null && planTrack.language_edit !== undefined) {
                    base.language = String(planTrack.language_edit);
                }
                if (planTrack.title_edit?.operation === "set") {
                    base.title = String(planTrack.title_edit.value || "");
                }
                FLAG_FIELDS.forEach((field) => {
                    const decision = String(planTrack.flags?.[field] || "leave");
                    base.flags[field] = decision === "on" || decision === "off" ? decision : "leave";
                });
            }
            presetBase.set(fileId + ":" + track.identity, base);
        });
    });
}

/** What a track shows without a hand edit. @param {TrackRecord} track @returns {TrackBase} */
function trackBase(track) {
    return presetBase.get(track.fileId + ":" + track.identity) ?? openingBase(track);
}

/**
 * Whether a flag decision shows the same state as another, as a leave decision on a flag that
 * is on shows it on.
 *
 * @param {TrackRecord} track @param {string} field @param {string} left @param {string} right
 */
function sameFlagState(track, field, left, right) {
    const source = track.flags[field]?.source ?? "unknown";
    return (left === "leave" ? source : left) === (right === "leave" ? source : right);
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
 * The hand edits that make a file show what a plan entry holds, over what the applied presets
 * give its tracks, for Open in Edit Tracks on an output that waits in Staged Files: the run's
 * plan holds the edit the output has, whether the presets or a person's hand edits made it. A
 * track the entry leaves out is removed, and the kept tracks take the entry's order, followed by
 * the removed ones.
 *
 * @param {*} entry a TrackEditPlan entry
 * @returns {{overrides: Map<string, Record<string, any>>, orders: Map<string, string[]>}}
 */
function handEditsFromPlan(entry) {
    /** @type {Map<string, Record<string, any>>} */
    const overrides = new Map();
    /** @type {Map<string, string[]>} */
    const orders = new Map();
    const file = fileById(String(entry?.media_file_id || ""));
    if (!file || !Array.isArray(entry.tracks)) {
        return {overrides, orders};
    }
    const planned = new Map(entry.tracks.map((/** @type {*} */ track) => [streamIdentity(track), track]));
    const kept = [];
    const removed = [];
    file.tracks.forEach((track) => {
        const planTrack = planned.get(streamIdentity(sourceTrack(track)));
        const base = trackBase(track);
        /** @type {Record<string, any>} */
        const override = {};
        if (!planTrack) {
            removed.push(track.identity);
            if (base.keep) {
                override.keep = false;
            }
        } else {
            kept.push({identity: track.identity, at: entry.tracks.indexOf(planTrack)});
            if (!base.keep) {
                override.keep = true;
            }
            const language = planTrack.language_edit !== null && planTrack.language_edit !== undefined ? String(planTrack.language_edit) : track.originalLanguage;
            if (language.trim() !== base.language.trim()) {
                override.language = {value: language.trim(), original: track.originalLanguage};
            }
            const title = planTrack.title_edit?.operation === "set" ? String(planTrack.title_edit.value || "") : track.originalTitle;
            if (title !== base.title) {
                override.title = {value: title, original: track.originalTitle};
            }
            /** @type {Record<string, string>} */
            const flags = {};
            FLAG_FIELDS.forEach((field) => {
                const wanted = String(planTrack.flags?.[field] || "leave");
                const decision = wanted === "on" || wanted === "off" ? wanted : "leave";
                if (!sameFlagState(track, field, decision, base.flags[field] ?? "leave")) {
                    flags[field] = decision;
                }
            });
            if (Object.keys(flags).length > 0) {
                override.flags = flags;
            }
        }
        if (Object.keys(override).length > 0) {
            overrides.set(file.id + ":" + track.identity, override);
        }
    });
    kept.sort((left, right) => left.at - right.at);
    orders.set(file.id, [...kept.map((track) => track.identity), ...removed]);
    return {overrides, orders};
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
 * Records a write to a track as a hand edit, so a preset preview paints its plan under it. A
 * value put back to what the track shows without the edit drops that edit.
 *
 * @param {TrackRecord} track @param {string} field
 */
function recordManualOverride(track, field) {
    if (!(["keep", "language", "title", ...FLAG_FIELDS]).includes(field) || track.fileId === "" || track.identity === "") {
        return;
    }
    const key = track.fileId + ":" + track.identity;
    const current = manualOverrides.get(key) || {};
    const base = trackBase(track);
    if (field === "keep") {
        if (track.keep === base.keep) {
            delete current.keep;
        } else {
            current.keep = track.keep;
        }
    } else if (field === "language") {
        const value = track.language.trim();
        if (value === base.language.trim()) {
            delete current.language;
        } else {
            current.language = {value, original: track.originalLanguage};
        }
    } else if (field === "title") {
        if (track.title === base.title) {
            delete current.title;
        } else {
            current.title = {value: track.title, original: track.originalTitle};
        }
    } else {
        const decision = flagDecision(track, field);
        const flags = {...(current.flags || {})};
        if (sameFlagState(track, field, decision, base.flags[field] ?? "leave")) {
            delete flags[field];
        } else {
            flags[field] = decision;
        }
        if (Object.keys(flags).length > 0) {
            current.flags = flags;
        } else {
            delete current.flags;
        }
    }
    if (Object.keys(current).length > 0) {
        manualOverrides.set(key, current);
    } else {
        manualOverrides.delete(key);
    }
}

/**
 * One change the applied presets make to a track that a hand edit holds back: removing the
 * track, or the language, the title, or a flag state they give it.
 *
 * @typedef {{field: string, value: string}} HeldChange
 */

/**
 * The changes the applied presets make to a file's tracks that hand edits hold back, from the
 * last preview, with the tracks they belong to. A track removed by hand holds back nothing,
 * because none of its changes would be written.
 *
 * @param {FileRecord} file
 * @returns {{presets: number, tracks: Array<{track: TrackRecord, changes: HeldChange[]}>}}
 */
function heldPresetChanges(file) {
    /** @type {Array<{track: TrackRecord, changes: HeldChange[]}>} */
    const tracks = [];
    file.tracks.forEach((track) => {
        const key = file.id + ":" + track.identity;
        const override = manualOverrides.get(key);
        const base = presetBase.get(key);
        if (!override || !base || override.keep === false) {
            return;
        }
        const opening = openingBase(track);
        /** @type {HeldChange[]} */
        const changes = [];
        if (override.keep === true && !base.keep) {
            changes.push({field: "keep", value: ""});
        }
        if (override.language && base.language.trim() !== opening.language.trim() && override.language.value !== base.language.trim()) {
            changes.push({field: "language", value: base.language.trim()});
        }
        if (override.title && base.title !== opening.title && override.title.value !== base.title) {
            changes.push({field: "title", value: base.title});
        }
        FLAG_FIELDS.forEach((field) => {
            const decision = override.flags?.[field];
            const preset = base.flags[field] ?? "leave";
            if (decision !== undefined && !sameFlagState(track, field, preset, "leave") && !sameFlagState(track, field, decision, preset)) {
                changes.push({field, value: preset});
            }
        });
        if (changes.length > 0) {
            tracks.push({track, changes});
        }
    });
    return {presets: presetCount, tracks};
}

/**
 * Drops the hand edits that hold back a preset's change to a file's tracks, so the next
 * preview gives those tracks what the presets give them. Every other hand edit stays.
 *
 * @param {FileRecord} file
 */
function releaseHeldChanges(file) {
    heldPresetChanges(file).tracks.forEach(({track, changes}) => {
        const key = file.id + ":" + track.identity;
        const override = manualOverrides.get(key);
        if (!override) {
            return;
        }
        changes.forEach(({field}) => {
            if (field === "keep" || field === "language" || field === "title") {
                delete override[field];
            } else if (override.flags) {
                delete override.flags[field];
                if (Object.keys(override.flags).length === 0) {
                    delete override.flags;
                }
            }
        });
        if (Object.keys(override).length === 0) {
            manualOverrides.delete(key);
        }
    });
}

/**
 * One track's hand edits as the Tracks Preset Builder's result reads them. `order` is the
 * track's place in a file whose tracks were dragged by hand, counted across the file from 0.
 *
 * @typedef {{keep?: boolean, language?: string, title?: string, flags?: Record<string, string>, order?: number}} HandEdit
 */

/**
 * The hand edits as the Tracks Preset Builder's result reads them, by file id and then by each
 * track's stream order: the keep, the language, the title, the flag decisions, and the place
 * of each track in a file reordered by hand, as applyManualOverrides lays them over a plan. A
 * language cleared by hand is sent as the track's own language, because applyManualOverrides
 * then writes no language and the track keeps its own, even where a preset gives it another.
 *
 * @returns {Record<string, Record<string, HandEdit>>}
 */
function handEditsByStreamOrder() {
    /** @type {Record<string, Record<string, HandEdit>>} */
    const edits = {};
    manualOverrides.forEach((override, key) => {
        const split = key.indexOf(":");
        const fileId = key.slice(0, split);
        const track = fileById(fileId)?.tracks.find((record) => record.identity === key.slice(split + 1));
        if (!track) {
            return;
        }
        /** @type {HandEdit} */
        const edit = {};
        if (typeof override.keep === "boolean") {
            edit.keep = override.keep;
        }
        if (override.language) {
            edit.language = override.language.value !== "" ? override.language.value : track.originalLanguage;
        }
        if (override.title) {
            edit.title = override.title.value;
        }
        if (override.flags) {
            edit.flags = {...override.flags};
        }
        (edits[fileId] ??= {})[track.id] = edit;
    });
    manualOrders.forEach((order, fileId) => {
        const byIdentity = new Map((fileById(fileId)?.tracks ?? []).map((track) => [track.identity, track]));
        order.forEach((identity, place) => {
            const track = byIdentity.get(identity);
            if (track) {
                ((edits[fileId] ??= {})[track.id] ??= {}).order = place;
            }
        });
    });
    return edits;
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
    clearPresetBase,
    cycleFlagDecision,
    flagDecision,
    handEditsByStreamOrder,
    handEditsFromPlan,
    heldPresetChanges,
    isHandEdited,
    isKept,
    nextFlagDecision,
    readField,
    recordManualOrder,
    recordManualOverride,
    releaseHeldChanges,
    restoreManualState,
    restoreSourceBaseline,
    setCheckbox,
    setLanguage,
    setTitle,
    setPresetBase,
    settleReachesTrackList,
    snapshotManualState,
    sourceTrack,
    streamIdentity,
    withUntouchedFiles,
};
