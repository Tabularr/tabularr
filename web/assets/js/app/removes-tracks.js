/**
 * The Removes Tracks badge of a track preset, and the note a launch shows when a chosen preset
 * removes tracks. The server decides it, through `TrackRecipeRemoval`, and the words are the
 * ones of `App\Web\Services\TrackEditor\TrackPresetLabels`.
 */
import {badgeHtml} from "app/badge";

export const REMOVES_TRACKS = "Removes Tracks";

const REMOVES_TRACKS_TIP = "These settings can remove tracks. The old file stays in the trash until it is deleted from it.";

/**
 * The badge, for a list a script builds.
 * @param {string} [extra] further classes
 * @returns {string}
 */
export function removesTracksBadgeHtml(extra = "") {
    return badgeHtml(REMOVES_TRACKS, {small: true, tone: "warning", extra, attributes: {"data-tooltip": REMOVES_TRACKS_TIP}});
}

/**
 * A preset's menu option with the badge, or without it.
 *
 * @param {import("app/combobox").ComboboxOption} option
 * @param {boolean} removes
 * @returns {import("app/combobox").ComboboxOption}
 */
export function withRemovesTracks(option, removes) {
    const plain = {...option};
    if (plain.badge === REMOVES_TRACKS) {
        delete plain.badge;
        delete plain.badgeTone;
    }
    return removes ? {...plain, badge: REMOVES_TRACKS, badgeTone: "warning"} : plain;
}

/**
 * Whether a menu option, or a token field's entry, is a preset that removes tracks.
 * @param {{badge?: string}|undefined} option
 */
export function optionRemovesTracks(option) {
    return option?.badge === REMOVES_TRACKS;
}

/**
 * Shows or hides the note under a preset field.
 *
 * @param {Element|null|undefined} note
 * @param {Array<{value?: string, badge?: string}>} options the field's options
 * @param {string[]} values the chosen presets
 */
export function syncRemovesTracksNote(note, options, values) {
    if (note instanceof HTMLElement) {
        note.hidden = !options.some((option) => values.includes(String(option.value)) && optionRemovesTracks(option));
    }
}
