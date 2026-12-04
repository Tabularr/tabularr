/**
 * The starting volume of both preview players, and the one place it is remembered.
 *
 * Reading goes through one function here rather than being spelled out per player, because
 * an absent value has to be recognized before it is coerced. `getItem` returns `null` for a
 * key a browser has never stored and `Number(null)` is 0, which is finite and inside the 0
 * to 1 range, so it is accepted as a stored preference and every first preview opens silent
 * with the slider at the far left, until a drag writes a real value.
 *
 * The default is half rather than full scale. A preview opens on a row click, often while
 * something else is playing and on speakers nobody has thought about, so full scale startles
 * and silence reads as a broken player. {@link serverDefaultVolume} reads
 * `ui.player_default_volume` from the Video Player settings, which the layout publishes as
 * `mediaUiBootstrap.player.defaultVolume`.
 *
 * The remembered level lives in `localStorage` rather than on the install, because it is the
 * one preference here that is about the machine somebody is sitting at.
 */

/** Shared by the audio player and the video preview, so one drag settles both. */
const VOLUME_STORAGE_KEY = "mediaUi.audioVolume";

/** Used when the server published nothing. It is the middle the registry declares. */
const FALLBACK_VOLUME = 0.5;

/**
 * Returns the install's configured starting volume, as a gain from 0 to 1.
 *
 * @returns {number}
 */
export function serverDefaultVolume() {
    const published = window.mediaUiBootstrap?.player?.defaultVolume;
    // `typeof` comes before `Number()`. `Number(null)` is 0, which is finite and in range
    // and would be accepted as configured silence, so a bootstrap object that published
    // nothing for this key reaches the fallback instead.
    if (typeof published !== "number" || !Number.isFinite(published)) {
        return FALLBACK_VOLUME;
    }

    return published >= 0 && published <= 1 ? published : FALLBACK_VOLUME;
}

/**
 * Returns the level a player opens at, which is what this browser last chose, or the
 * install's default when it has chosen nothing.
 *
 * @returns {number}
 */
export function readStoredVolume() {
    try {
        const raw = window.localStorage.getItem(VOLUME_STORAGE_KEY);
        // An absent value is not zero, which the header covers.
        if (raw === null || raw === "") {
            return serverDefaultVolume();
        }

        const stored = Number(raw);
        if (Number.isFinite(stored) && stored >= 0 && stored <= 1) {
            return stored;
        }
    } catch { /* storage disabled — fall through to the default */
    }

    return serverDefaultVolume();
}

/**
 * Remembers a level that was chosen.
 *
 * A value outside 0 to 1 is dropped rather than stored, so a bad write cannot leave
 * {@link readStoredVolume} on the fallback for good.
 *
 * @param {number} level
 */
export function storeVolume(level) {
    if (!Number.isFinite(level) || level < 0 || level > 1) {
        return;
    }

    try {
        window.localStorage.setItem(VOLUME_STORAGE_KEY, String(level));
    } catch { /* storage disabled — volume just does not persist */
    }
}
