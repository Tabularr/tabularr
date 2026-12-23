/**
 * The audio track menu of Edit Subtitles' two players, the preview column's and step 2's, which
 * Basic Sync, Cover and the other steps share.
 *
 * A person syncs a subtitle against the sound of its own language, which is not always the
 * video's default audio, so the menu starts on the audio track whose language matches the
 * subtitle's and on the default otherwise. A track the person picks holds for that video while
 * the dialog stays open, so moving between the video's subtitles and steps keeps it, and a new
 * dialog starts over. The menu names each track as the Media page's player does, and only a
 * video with more than one audio track draws it. A switch resumes where the video was playing.
 *
 * The menu stands on a row of its own below the video, outside the video's black box, in the colors
 * of the page's theme and the size of the small buttons below it.
 */

import {createComboBox} from "app/combobox";
import {iconClasses} from "app/icons";
import {previewTrackLabel} from "app/track-label";

/** @type {Map<number, number>} the audio stream a person picked for each video while the dialog is open */
const picked = new Map();

/** Forgets every pick, for a new Edit Subtitles dialog. */
export function forgetAudioPicks() {
    picked.clear();
}

/**
 * Keeps the pick for the video that took the place of the one it was made for.
 *
 * @param {number} was
 * @param {number} now
 */
export function keepAudioPick(was, now) {
    const stream = picked.get(was);
    if (stream !== undefined) {
        picked.set(now, stream);
    }
}

/**
 * Whether the person picked an audio stream for this video in the menu while the dialog is open.
 *
 * @param {number} videoId
 * @returns {boolean}
 */
export function audioPicked(videoId) {
    return picked.has(videoId);
}

/**
 * The language of a subtitle as its row in the dialog's tree says it, the first one of a file with
 * several, or "" when the row is not there or names no language. A received file, which is not saved
 * yet, has the language of its row in the Upload step, where a person may have chosen another.
 *
 * @param {string} sourceKey the subtitle's source key
 * @returns {string}
 */
export function subtitleLanguage(sourceKey) {
    if (sourceKey === "") {
        return "";
    }
    const key = CSS.escape(sourceKey);
    const row = document.querySelector(`#subtitle-manager .sm-row[data-key="${key}"], #subtitle-manager tr[data-step-row="${key}"][data-language]`);
    const code = row instanceof HTMLElement ? String(row.dataset.language || "").split(" ")[0] : "";
    return code === "??" ? "" : code;
}

/**
 * The audio stream a player starts with: the one the person picked for this video, else the
 * track a check against the audio listened to, so Sync to Audio plays the speech its lines were
 * lined up with, else the default track among those in the subtitle's language, else the first
 * in that language, else the stream playback would choose.
 *
 * @param {number} videoId
 * @param {Array<*>} tracks the `audio_tracks` of `/ui/files/{id}/mediainfo`
 * @param {string} language the subtitle's language code, or ""
 * @param {number} fallback the stream playback would choose, the default or the first
 * @param {number | null} [listened] the track a check against the audio listened to, by its place among the audio tracks
 * @returns {number}
 */
export function startingAudio(videoId, tracks, language, fallback, listened = null) {
    const indexes = tracks.map((track) => Number(track.index));
    const kept = picked.get(videoId);
    if (kept !== undefined && indexes.includes(kept)) {
        return kept;
    }
    if (listened !== null && indexes.includes(listened)) {
        return listened;
    }
    const code = language.trim().toLowerCase();
    if (code !== "") {
        const same = tracks.filter((track) => String(track.language || "").trim().toLowerCase() === code);
        const match = same.find((track) => track.is_default === true) ?? same[0];
        if (match !== undefined && Number.isFinite(Number(match.index))) {
            return Number(match.index);
        }
    }
    return fallback;
}

/**
 * Draws the menu into `bar` for a video with more than one audio track, starting on `selected`,
 * and hides the bar otherwise. A pick switches the player's audio and is kept for the video. The
 * tooltip shows a track's whole name where its label shortens the title or the closed menu cuts it.
 *
 * @param {HTMLElement} bar
 * @param {number} videoId
 * @param {Array<*>} tracks the `audio_tracks` of `/ui/files/{id}/mediainfo`
 * @param {number} selected the stream the player started with
 * @param {{setAudio: (index: number) => Promise<void>}} player
 * @param {(index: number) => void} [onPick] told the stream a pick switched to
 */
export function drawAudioMenu(bar, videoId, tracks, selected, player, onPick = () => {}) {
    if (tracks.length < 2) {
        bar.hidden = true;
        bar.replaceChildren();
        return;
    }
    bar.hidden = false;
    bar.innerHTML = `<span class="sm-audio-label" aria-hidden="true"><i class="${iconClasses("music")}" aria-hidden="true"></i> Audio</span><div class="sm-audio-combo"></div>`;
    const container = /** @type {HTMLElement} */ (bar.querySelector(".sm-audio-combo"));
    createComboBox({
        container,
        options: tracks.map((track) => {
            const label = previewTrackLabel(track, "audio");
            const whole = previewTrackLabel(track, "audio", 1, true);
            return {value: String(track.index), label, ...(whole === label ? {} : {title: whole})};
        }),
        selectedValue: String(selected),
        className: "combobox--xs",
        ariaLabel: "Audio",
        clippedTooltip: true,
        onChange: (/** @type {string} */ value) => {
            const index = Number(value);
            if (!Number.isFinite(index)) {
                return;
            }
            picked.set(videoId, index);
            onPick(index);
            void player.setAudio(index);
        },
    });
}

/**
 * The bar the menu is drawn in, made once a player host and kept after its player, so the
 * menu stands below the video and comes between the player and the buttons for the Tab key.
 *
 * @param {HTMLElement} host
 * @returns {HTMLElement}
 */
export function audioBar(host) {
    const existing = host.querySelector(":scope > .sm-audio");
    if (existing instanceof HTMLElement) {
        return existing;
    }
    const bar = document.createElement("div");
    bar.className = "sm-audio";
    bar.hidden = true;
    host.append(bar);
    return bar;
}
