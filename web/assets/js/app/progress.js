/**
 * The progress bar a script builds.
 *
 * The twin of App\Web\Presenters\Progress, so a bar built here has the same classes and
 * markup as one a view renders.
 */

/** The modifier class of each tone, written out whole so the class guard can read it. */
const TONE_CLASSES = {
    warning: "progress--warning",
    danger: "progress--danger",
};

/**
 * @typedef {"" | "warning" | "danger"} ProgressToneName
 * @typedef {{small?: boolean, tone?: ProgressToneName, extra?: string}} ProgressOptions
 */

/**
 * The share as a width, clamped to 0 through 100.
 *
 * @param {number} percent
 * @returns {number}
 */
function clamp(percent) {
    const value = Number(percent);
    return Number.isFinite(value) ? Math.max(0, Math.min(100, value)) : 0;
}

/**
 * One bar with one fill.
 *
 * @param {number} percent The share.
 * @param {ProgressOptions} [options] The 4px size for a dense row, the fill's tone, and
 *     further classes on the track such as a hook.
 * @returns {string}
 */
export function progressHtml(percent, {small = false, tone = "", extra = ""} = {}) {
    const toneClass = TONE_CLASSES[tone] || "";
    const classes = "progress" + (small ? " progress--sm" : "") + (toneClass === "" ? "" : " " + toneClass)
        + (extra === "" ? "" : " " + extra);
    return `<div class="${classes}"><div class="progress__fill" style="width: ${clamp(percent)}%"></div></div>`;
}

/**
 * Moves a bar's fill to a new share.
 *
 * @param {Element | null} bar The `.progress` track.
 * @param {number} percent The share.
 */
export function setProgress(bar, percent) {
    const fill = bar?.querySelector(".progress__fill");
    if (fill instanceof HTMLElement) {
        fill.style.width = `${clamp(percent)}%`;
    }
}
