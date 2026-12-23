/**
 * The note beside Apply Edits in Edit Tracks: what waits in Staged Files, and what is written into
 * an MKV at once although Finished Output is Always Wait.
 *
 * `StagedOutputNote::forms()` writes every form of the note, so its words stand in one place, and
 * this module shows the form that fits the edits and writes the numbers into it. The page holds no
 * note while nothing waits, and only the form about the replaced output when the dialog was opened
 * from Staged Files.
 */
import {formatCount} from "app/count-formatter";

/**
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
        form.querySelectorAll("[data-staged-waits]").forEach((number) => { number.textContent = formatCount(newVideos); });
        form.querySelectorAll("[data-staged-at-once]").forEach((number) => { number.textContent = formatCount(atOnce); });
    });
    note.hidden = !shown;
}
