/**
 * The plan of the Edit Tracks dialog, built from the records of every supported file.
 *
 * The plan's shape mirrors App\Tasks\Plans\TrackEditPlan, where a track absent from a file's
 * kept list is dropped by the task.
 */
import {FLAG_FIELDS, supportedFiles} from "app/track-editor-model";
import {installLanguageField, languageDisplayName, syncLanguageName} from "app/language-field";

/** @typedef {import("app/track-editor-model").TrackRecord} TrackRecord */

/** A track as the dialog opened on it, whether the plan keeps it or not. @param {TrackRecord} track */
function sourceRef(track) {
    return {
        source_stream_order: Number(track.id || 0),
        uid: track.uid,
        stream_kind: track.type === "subtitle" ? "text" : track.type,
        language: track.originalLanguage,
        title: track.originalTitle,
    };
}

/**
 * The plan of every supported file, hidden ones too, with the kept tracks in their order.
 *
 * @returns {{version: number, entries: Array<{media_file_id: number, path: string, container: string, tracks: Array<Record<string, unknown>>, source: Array<Record<string, unknown>>}>}}
 */
function collectPlan() {
    return {
        version: 2,
        entries: supportedFiles().map((file) => ({
            media_file_id: Number(file.id || 0),
            path: file.path,
            container: file.container,
            tracks: file.tracks.filter((track) => track.keep).map((track) => {
                const titleValue = track.title.trim();
                const languageValue = track.language.trim();
                return {
                    source_stream_order: Number(track.id || 0),
                    uid: track.uid || null,
                    stream_kind: track.type === "subtitle" ? "text" : track.type,
                    language_edit: languageValue !== track.originalLanguage.trim() ? languageValue || null : null,
                    title_edit: {operation: titleValue === track.originalTitle.trim() ? "leave" : "set", value: titleValue},
                    flags: Object.fromEntries(FLAG_FIELDS.map((field) => [field, track.flags[field].decision])),
                };
            }),
            // The worker refuses a file whose tracks are no longer these.
            source: file.tracks.map(sourceRef),
        })),
    };
}

function installTrackRows() {
    installLanguageField();
}

export {collectPlan, installTrackRows, languageDisplayName, syncLanguageName};
