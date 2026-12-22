/**
 * How a player names an audio or subtitle track in its menus, which the Media page's player and
 * Edit Subtitles' players share, so a track reads the same in both.
 */

/**
 * Formats a preview track with its title first and other details in brackets.
 * @param {*} track
 * @param {"audio" | "subtitle"} kind
 * @param {number} [number]
 * @param {boolean} [whole] whether a long title is given whole, as a tooltip shows it, rather than shortened for a menu
 * @returns {string}
 */
export function previewTrackLabel(track, kind, number = 1, whole = false) {
    const title = String(track.title || "").trim();
    const maxTitleLength = kind === "audio" ? 25 : 20;
    const shortTitle = !whole && title.length > maxTitleLength ? `${title.slice(0, maxTitleLength)}…` : title;
    const language = String(track.language_name || "").trim();
    const fallback = String(track.label || "").trim();
    const base = shortTitle || language || fallback || `Track ${number}`;
    const details = [];
    if (title && language && title.toLowerCase() !== language.toLowerCase()) {
        details.push(language);
    }
    const format = String(track.display_format || track.format || "").trim();
    if (format) {
        details.push(track.isExternal ? `External ${format}` : format);
    }
    if (kind === "audio" && track.channels !== null && track.channels !== undefined) {
        details.push(`${track.channels}ch`);
    }
    if (kind === "subtitle" && track.forced && !base.includes("[Forced]")) {
        details.push("Forced");
    }
    return [base, ...details.map((detail) => `[${detail}]`)].join(" ");
}
