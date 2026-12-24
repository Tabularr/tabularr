/**
 * The data of the Edit Tracks dialog: every file and every track it opened on, with each
 * track's current edits.
 *
 * The server sends the files as JSON in the dialog's `script[data-et-files]` element, and the
 * dialog draws only the files near the screen (app/track-editor-view). Everything that acts on
 * the tracks, which is the selection, the bulk selector, the filters, the checks, the presets,
 * Undo, and Apply, reads and writes these records, so it covers every file whether or not its
 * rows are drawn. A drawn row is a picture of its record, and an edit made in a row is written
 * here first.
 *
 * A write announces itself with `edit-tracks:field-changed` on the document, whose detail names
 * the track, the field, and whether it was a typing step (`input`) or a finished change
 * (`change`), so the parts of the dialog that follow an edit keep listening to one event.
 */
import {formatCount} from "app/count-formatter";
import {joinedList} from "app/list-words";

/** The flags a track carries, in the order a plan lists them. */
export const FLAG_FIELDS = ["default", "forced", "enabled", "hearing_impaired", "visual_impaired", "commentary", "original"];

/** The event a write announces on the document. */
export const FIELD_CHANGED = "edit-tracks:field-changed";

/** The event on the document that says detailed reads changed what tracks are, and no edit. */
export const FACTS_READ = "edit-tracks:facts-read";

/**
 * One flag of a track: its state in the file, and the decision the edits take on it.
 * @typedef {{source: "on"|"off"|"unknown", decision: "leave"|"on"|"off"}} FlagRecord
 */

/**
 * What the modified sync derives for a track, which its drawn row shows.
 * @typedef {{modifiedFields: string[], keepModified: boolean, languageModified: boolean,
 *     titleModified: boolean, titleFormatModified: boolean, flagModified: Record<string, boolean>,
 *     place: number|null, labelText: string, labelTooltip: string, labelMoved: boolean,
 *     titleFormatLabel: string, titleFormatTooltip: string}} TrackView
 */

/**
 * One track of a file.
 * @typedef {{rowId: string, file: FileRecord, fileId: string, id: string, uid: string, identity: string,
 *     type: string, codec: string, codecRaw: string, spec: string[], specTitles: Record<string, string>,
 *     tokens: Record<string, string>, originalLanguage: string, originalTitle: string,
 *     originalTitlePolicy: string, originalTitleFormat: string, sourcePlace: number,
 *     keep: boolean, language: string, title: string, titlePolicy: string, titleFormat: string,
 *     flags: Record<string, FlagRecord>, view: TrackView, issue: {severity: string, tooltip: string}}} TrackRecord
 */

/**
 * One file of the dialog.
 * @typedef {{id: string, path: string, filename: string, container: string, iconHtml: string,
 *     supported: boolean, converts: boolean, reason: string, fastRead: boolean, readNote: string, analysis: Array<Record<string, unknown>>, analysisHtml: string,
 *     tracks: TrackRecord[], sourceOrder: string[], counts: Record<string, number>, hidden: boolean,
 *     presetSkipped: boolean, changed: boolean, issueErrors: number, issueWarnings: number}} FileRecord
 */

/**
 * The dialog's files.
 * @typedef {{root: HTMLElement, files: FileRecord[], byId: Map<string, FileRecord>, byRow: Map<string, TrackRecord>}} EditTracksModel
 */

/** @type {EditTracksModel|null} */
let current = null;
let nextRowId = 0;

/** @param {string} kind @returns {string} */
export function kindLabel(kind) {
    return kind === "video" ? "Video" : kind === "audio" ? "Audio" : kind === "text" ? "Text" : kind;
}

/**
 * Names a track by a letter for its type and its place among that type's tracks, as A2.
 *
 * @param {string} kind @param {number} place  1-based
 * @returns {string}
 */
export function trackLabel(kind, place) {
    const letter = kind === "video" ? "V" : kind === "audio" ? "A" : kind === "text" ? "S" : kind.charAt(0).toUpperCase();
    return `${letter}${place}`;
}

/** @param {string} kind @param {number} place @returns {string} */
export function trackLabelTooltip(kind, place) {
    const name = kind === "text" ? "Subtitle" : kindLabel(kind);
    return `${name} track ${place}`;
}

/** @param {unknown} value @returns {string} */
function text(value) {
    return value === null || value === undefined ? "" : String(value);
}

/**
 * What a track is, as MediaInfo read it, which no edit changes.
 * @param {Record<string, any>} view
 * @returns {Pick<TrackRecord, "codec"|"codecRaw"|"spec"|"specTitles"|"tokens">}
 */
function trackFacts(view) {
    const tokens = view.title_tokens && typeof view.title_tokens === "object" ? view.title_tokens : {};
    return {
        codec: text(view.codec),
        codecRaw: text(view.codec_raw),
        spec: Array.isArray(view.spec) ? view.spec.map(text) : [],
        specTitles: view.spec_titles && typeof view.spec_titles === "object" ? view.spec_titles : {},
        tokens: {
            codecDisplay: text(tokens.codec_display),
            codecFull: text(tokens.codec_full),
            channels: text(tokens.channels),
            channelMode: text(tokens.channel_mode),
            channelLayout: text(tokens.channel_layout),
            bitrate: text(tokens.bitrate),
            sampleRate: text(tokens.sample_rate),
            bitDepth: text(tokens.bit_depth),
            resolution: text(tokens.resolution),
            hdr: text(tokens.hdr),
        },
    };
}

/**
 * A track's record, from the server's view of it.
 * @param {FileRecord} file @param {Record<string, any>} view @param {number} sourcePlace
 * @returns {TrackRecord}
 */
function trackRecord(file, view, sourcePlace) {
    const states = view.flag_states && typeof view.flag_states === "object" ? view.flag_states : {};
    /** @type {Record<string, FlagRecord>} */
    const flags = {};
    FLAG_FIELDS.forEach((field) => {
        const source = text(states[field]);
        flags[field] = {source: source === "on" || source === "off" ? source : "unknown", decision: "leave"};
    });
    const id = text(view.id ?? 0);
    const uid = text(view.uid);
    const language = text(view.language);
    const title = text(view.title);
    const type = text(view.type) || "audio";
    return {
        rowId: "r" + nextRowId++,
        file,
        fileId: file.id,
        id,
        uid,
        identity: uid !== "" ? uid : id,
        type,
        ...trackFacts(view),
        originalLanguage: language,
        originalTitle: title,
        originalTitlePolicy: "leave",
        originalTitleFormat: "",
        sourcePlace,
        keep: true,
        language,
        title,
        titlePolicy: "leave",
        titleFormat: "",
        flags,
        view: {modifiedFields: [], keepModified: false, languageModified: false, titleModified: false, titleFormatModified: false,
            flagModified: {}, place: sourcePlace, labelText: trackLabel(type, sourcePlace), labelTooltip: trackLabelTooltip(type, sourcePlace),
            labelMoved: false, titleFormatLabel: "Title format", titleFormatTooltip: "Title format"},
        issue: {severity: "", tooltip: ""},
    };
}

/**
 * A file's record, from the server's view of it.
 * @param {Record<string, any>} view @returns {FileRecord}
 */
function fileRecord(view) {
    /** @type {FileRecord} */
    const file = {
        id: text(view.mediaFileId ?? 0),
        path: text(view.path),
        filename: text(view.filename),
        container: text(view.container),
        iconHtml: text(view.iconHtml),
        supported: Boolean(view.supported),
        converts: Boolean(view.converts),
        reason: text(view.reason),
        fastRead: Boolean(view.fastRead),
        readNote: "",
        analysis: Array.isArray(view.analysis) ? view.analysis : [],
        analysisHtml: text(view.analysisHtml),
        tracks: [],
        sourceOrder: [],
        counts: {video: 0, audio: 0, text: 0},
        hidden: false,
        presetSkipped: false,
        changed: false,
        issueErrors: 0,
        issueWarnings: 0,
    };
    /** @type {Record<string, number>} */
    const places = {};
    (Array.isArray(view.tracks) ? view.tracks : []).forEach((track) => {
        const type = text(track?.type) || "audio";
        places[type] = (places[type] || 0) + 1;
        if (type in file.counts) {
            file.counts[type]++;
        }
        file.tracks.push(trackRecord(file, track ?? {}, places[type]));
    });
    file.sourceOrder = file.tracks.map((track) => track.identity);
    return file;
}

/**
 * Takes in what a detailed read of a file says its tracks are, and leaves every edit, the order of the
 * tracks, and what is removed as they are. A view that lists other tracks than the file opened with is
 * of a file that changed since, so it is not taken in.
 *
 * @param {FileRecord} file @param {Record<string, any>} view the file as the server describes it now
 * @returns {boolean} whether the view was taken in
 */
export function takeTrackFacts(file, view) {
    /** @type {Array<Record<string, any>>} */
    const tracks = Array.isArray(view.tracks) ? view.tracks : [];
    const byIdentity = new Map(tracks.map((track) => [text(track.uid) !== "" ? text(track.uid) : text(track.id ?? 0), track]));
    if (tracks.length !== file.tracks.length || file.tracks.some((track) => byIdentity.get(track.identity)?.type !== track.type)) {
        return false;
    }
    file.tracks.forEach((track) => Object.assign(track, trackFacts(byIdentity.get(track.identity) ?? {})));
    file.fastRead = false;
    return true;
}

/**
 * Builds the model of a dialog from the files the server sent with it.
 *
 * @param {HTMLElement} root the dialog's `#edit-tracks-root`
 * @param {Array<Record<string, any>>} views the files as the server describes them
 * @returns {EditTracksModel}
 */
export function buildModel(root, views) {
    const files = views.map(fileRecord);
    current = {
        root,
        files,
        byId: new Map(files.map((file) => [file.id, file])),
        byRow: new Map(files.flatMap((file) => file.tracks.map((track) => [track.rowId, track]))),
    };
    return current;
}

/**
 * Reads the files of a dialog from its `script[data-et-files]` element.
 *
 * @param {HTMLElement} root @returns {Array<Record<string, any>>}
 */
export function readFileViews(root) {
    const element = root.closest(".et-modal")?.querySelector("script[data-et-files]") ?? root.querySelector("script[data-et-files]");
    try {
        const parsed = JSON.parse(element?.textContent || "[]");
        return Array.isArray(parsed) ? parsed : [];
    } catch {
        return [];
    }
}

/**
 * The model of the open dialog, built from its files the first time any part asks, or null
 * while no dialog is open.
 *
 * @returns {EditTracksModel|null}
 */
export function editTracksModel() {
    const root = document.getElementById("edit-tracks-root");
    if (!(root instanceof HTMLElement)) {
        return null;
    }
    return current && root === current.root ? current : buildModel(root, readFileViews(root));
}

/** Every file of the open dialog, in its order. @returns {FileRecord[]} */
export function modelFiles() {
    return editTracksModel()?.files ?? [];
}

/** The files whose tracks the dialog edits. @returns {FileRecord[]} */
export function supportedFiles() {
    return modelFiles().filter((file) => file.supported);
}

/** The files whose tracks the dialog edits and the filters show. @returns {FileRecord[]} */
export function shownSupportedFiles() {
    return modelFiles().filter((file) => file.supported && !file.hidden);
}

/** @param {string|number} id @returns {FileRecord|null} */
export function fileById(id) {
    return editTracksModel()?.byId.get(String(id)) ?? null;
}

/** @param {string} rowId @returns {TrackRecord|null} */
export function trackByRowId(rowId) {
    return editTracksModel()?.byRow.get(rowId) ?? null;
}

/** The track a drawn row's element belongs to. @param {Element|null|undefined} element @returns {TrackRecord|null} */
export function trackOfElement(element) {
    const row = element?.closest(".et-track");
    return row instanceof HTMLElement ? trackByRowId(row.dataset.rowId || "") : null;
}

/** The file a drawn element belongs to. @param {Element|null|undefined} element @returns {FileRecord|null} */
export function fileOfElement(element) {
    const file = element?.closest(".et-file");
    return file instanceof HTMLElement ? fileById(file.dataset.mediaFileId || "") : null;
}

// Flags.

/** Whether a flag shows checked. @param {TrackRecord} track @param {string} field */
export function flagChecked(track, field) {
    const flag = track.flags[field];
    return flag ? flag.decision === "on" || (flag.decision === "leave" && flag.source === "on") : false;
}

/** Whether a flag shows neither checked nor clear, because its state is unknown and left alone. @param {TrackRecord} track @param {string} field */
export function flagUnknown(track, field) {
    const flag = track.flags[field];
    return flag ? flag.decision === "leave" && flag.source === "unknown" : false;
}

/** A flag's state as the selection reads it. @param {TrackRecord} track @param {string} field @returns {"on"|"off"|"unknown"} */
export function flagState(track, field) {
    if (flagUnknown(track, field)) {
        return "unknown";
    }
    return flagChecked(track, field) ? "on" : "off";
}

// Writes.

/**
 * Announces a write.
 * @param {TrackRecord} track @param {string} field @param {"input"|"change"} kind
 */
export function announceField(track, field, kind) {
    document.dispatchEvent(new CustomEvent(FIELD_CHANGED, {detail: {track, field, kind}}));
}

/** @param {TrackRecord} track @param {boolean} keep */
export function writeKeep(track, keep) {
    if (track.keep !== keep) {
        track.keep = keep;
        announceField(track, "keep", "change");
    }
}

/** @param {TrackRecord} track @param {string} value @param {"input"|"change"} [kind] */
export function writeLanguage(track, value, kind = "input") {
    if (track.language !== value) {
        track.language = value;
        announceField(track, "language", kind);
    }
}

/** @param {TrackRecord} track @param {string} value @param {"input"|"change"} [kind] */
export function writeTitle(track, value, kind = "input") {
    if (track.title !== value) {
        track.title = value;
        announceField(track, "title", kind);
    }
}

/**
 * Sets a flag's decision. A decision that moves nothing announces nothing.
 * @param {TrackRecord} track @param {string} field @param {"leave"|"on"|"off"} decision
 */
export function writeFlag(track, field, decision) {
    const flag = track.flags[field];
    if (flag && flag.decision !== decision) {
        flag.decision = decision;
        announceField(track, field, "change");
    }
}

/**
 * Puts a file's tracks in a new order, named by their identities. A track the order leaves
 * out keeps its place after the named ones.
 *
 * @param {FileRecord} file @param {string[]} identities
 */
export function orderTracks(file, identities) {
    const positions = new Map(identities.map((identity, index) => [identity, index]));
    file.tracks = [...file.tracks].sort((left, right) =>
        (positions.get(left.identity) ?? Number.MAX_SAFE_INTEGER) - (positions.get(right.identity) ?? Number.MAX_SAFE_INTEGER));
}

/** The name of the option in the Edit Tracks dialog and in the task, as TrackEditConversion::LABEL. */
export const CONVERT_LABEL = "Convert Unsupported Videos to MKV";

/** A format as a person knows it, such as "AVI" and "WebM". @param {string} container */
export function formatName(container) {
    return container.toLowerCase() === "webm" ? "WebM" : container.toUpperCase();
}

/**
 * The videos counted by format, as "1 AVI and 2 MOV", in the order the formats first appear.
 *
 * @param {string[]} containers the extension of each video
 * @returns {string}
 */
export function formatCounts(containers) {
    /** @type {Map<string, number>} */
    const counts = new Map();
    containers.forEach((container) => {
        const format = formatName(container);
        counts.set(format, (counts.get(format) || 0) + 1);
    });
    return joinedList([...counts].map(([format, count]) => `${formatCount(count)} ${format}`));
}

/** Forgets the dialog, as closing it does. */
export function forgetModel() {
    current = null;
}
