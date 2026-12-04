/**
 * The number `entry.volume_plus_entry` holds for a season or disc and an episode or track, as
 * `App\MediaTable\Fields\EpisodeOrdinal` packs it: 1005 for S01E05 and 1999.001001 for S01E1001.
 */

/** The catalog field that holds the number, matching EpisodeOrdinal::FIELD on the server. */
export const EPISODE_ORDINAL_FIELD = "volume_plus_entry";

const VOLUME_STEP = 1000;
const LAST_WHOLE_ENTRY = 999;
const ENTRY_DIGITS = 6;

/**
 * The number as the cell shows it, `S01E1001` for 1999.001001, or the value itself when it is
 * no such number.
 *
 * @param {string} value
 * @returns {string}
 */
export function episodeOrdinalLabel(value) {
    if (!/^\d+(\.\d+)?$/.test(value)) {
        return value;
    }
    const whole = Math.floor(Number(value));
    const past = Math.round((Number(value) - whole) * 10 ** ENTRY_DIGITS);
    const entry = past > 0 ? past : whole % VOLUME_STEP;
    const pad = (/** @type {number} */ number) => String(number).padStart(2, "0");
    return `S${pad(Math.floor(whole / VOLUME_STEP))}E${pad(entry)}`;
}

/**
 * The number a typed `S01E1001` stands for, or the value itself when it is no such code.
 *
 * @param {string} value
 * @returns {string}
 */
export function episodeOrdinalValue(value) {
    const match = /^s(\d{1,5})e(\d{1,6})$/i.exec(value.trim());
    if (!match) {
        return value;
    }
    const volume = Number(match[1]) * VOLUME_STEP;
    const entry = Number(match[2]);
    return entry > LAST_WHOLE_ENTRY
        ? `${volume + LAST_WHOLE_ENTRY}.${String(entry).padStart(ENTRY_DIGITS, "0").replace(/0+$/, "")}`
        : String(volume + entry);
}
