/**
 * The button beside the notice of a file whose MediaInfo comes from a fast read, in Edit Tracks.
 *
 * It reads the Detailed MediaInfo of every shown file that waits for it, a few files a request, and
 * writes what each read says of the codec, the channels, and the HDR format into the file's tracks and
 * its drawn rows. Every edit, the order of the tracks, the selection, and the scroll position stay.
 * Applied presets are applied again at the end, because a preset picks its tracks by these values.
 */
import {registerActions} from "app/actions";
import {countText, formatCount} from "app/count-formatter";
import {requestJson} from "app/json-request";
import {toast} from "app/toast";
import {FACTS_READ, fileById, shownSupportedFiles, takeTrackFacts} from "app/track-editor-model";
import {drawnFileElement, paintFacts, paintFastRead, repaintDrawn} from "app/track-editor-view";
import {recompute} from "app/track-editor-title-format";

/** How many files one request reads, as TrackDetailedReads::FILES_AT_A_TIME. */
export const FILES_AT_A_TIME = 8;

/** Whether the dialog's list is still the one the reads were started for. @param {HTMLElement} root */
function isOpen(root) {
    return root.isConnected && root === document.getElementById("edit-tracks-root");
}

/**
 * Reads the Detailed MediaInfo of every shown file that waits for it.
 * @param {HTMLElement} pressed the button a person pressed
 */
export async function readDetailedOfShownFiles(pressed) {
    const root = document.getElementById("edit-tracks-root");
    const files = shownSupportedFiles().filter((file) => file.fastRead && file.readNote === "");
    if (!(root instanceof HTMLElement) || files.length === 0) {
        return;
    }
    const pressedFile = fileById(pressed.closest(".et-file") instanceof HTMLElement
        ? /** @type {HTMLElement} */ (pressed.closest(".et-file")).dataset.mediaFileId || "" : "");
    const say = (/** @type {number} */ done) => {
        files.filter((file) => file.fastRead).forEach((file) => {
            file.readNote = files.length === 1 ? "Reading…" : `Reading ${formatCount(done)} of ${formatCount(files.length)}…`;
            paintFastRead(file, drawnFileElement(file));
        });
    };
    say(0);
    let wasRead = false;
    for (let from = 0; from < files.length; from += FILES_AT_A_TIME) {
        const batch = files.slice(from, from + FILES_AT_A_TIME);
        const answer = await requestJson("/partials/ctx-dialog/edit-tracks/read-detailed", {form: {file_ids: JSON.stringify(batch.map((file) => Number(file.id)))}});
        if (!isOpen(root)) {
            return;
        }
        (answer.ok && Array.isArray(answer.data?.files) ? answer.data.files : []).forEach((/** @type {Record<string, any>} */ view) => {
            const file = fileById(String(view.mediaFileId ?? ""));
            if (!file || view.fastRead !== false || !takeTrackFacts(file, view)) {
                return;
            }
            wasRead = true;
            paintFacts(file);
            paintFastRead(file, drawnFileElement(file));
            // A title made from a format names the codec or the channels as the file has them.
            file.tracks.filter((track) => track.titleFormat !== "").forEach((track) => recompute(track));
        });
        say(Math.min(files.length, from + batch.length));
    }
    const left = files.filter((file) => file.fastRead);
    files.forEach((file) => {
        file.readNote = "";
        paintFastRead(file, drawnFileElement(file));
    });
    repaintDrawn();
    if (wasRead) {
        document.dispatchEvent(new CustomEvent(FACTS_READ));
    }
    if (left.length > 0) {
        toast.error(`The Detailed MediaInfo of ${countText(left.length, "file", "files")} could not be read, so ${left.length === 1 ? "its notice stays" : "their notices stay"}.`);
    }
    // The button that was pressed is gone with its notice, so the focus goes to the file's tracks.
    if (pressedFile && !pressedFile.fastRead && (document.activeElement === document.body || document.activeElement === null)) {
        const first = drawnFileElement(pressedFile)?.querySelector('.et-track [data-field="keep"]');
        if (first instanceof HTMLElement) {
            first.focus();
        }
    }
}

registerActions({
    "track-editor.read-detailed": (element) => void readDetailedOfShownFiles(/** @type {HTMLElement} */ (element)),
});
