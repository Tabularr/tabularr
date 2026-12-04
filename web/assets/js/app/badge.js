/**
 * The badge a script builds.
 *
 * The twin of App\Web\Presenters\Badge, so a badge built here has the same classes and
 * markup as one a view renders.
 */
import {escapeHtml} from "app/core";

/** The modifier class of each tone, written out whole so the class guard can read it. */
const TONE_CLASSES = {
    muted: "badge--muted",
    accent: "badge--accent",
    info: "badge--info",
    success: "badge--success",
    warning: "badge--warning",
    danger: "badge--danger",
    "accent-highlight": "badge--accent-highlight",
};

/**
 * @typedef {"" | "muted" | "accent" | "info" | "success" | "warning" | "danger" | "accent-highlight"} BadgeToneName
 * @typedef {{tone?: BadgeToneName, small?: boolean, mono?: boolean, fit?: boolean, extra?: string}} BadgeOptions
 */

/**
 * The class list of a badge, for a script that builds the element itself.
 *
 * @param {BadgeOptions} [options] The tone, the size for a dense row, the code font, whether
 *     it shrinks to the room the row leaves and ends a cut label with an ellipsis, and further
 *     classes such as a hook.
 * @returns {string}
 */
export function badgeClass({tone = "", small = false, mono = false, fit = false, extra = ""} = {}) {
    const toneClass = TONE_CLASSES[tone] || "";
    return "badge" + (small ? " badge--sm" : "") + (toneClass === "" ? "" : " " + toneClass)
        + (mono ? " badge--mono" : "") + (fit ? " badge--fit" : "") + (extra === "" ? "" : " " + extra);
}

/** A color token's name, such as `sonarr`, which is all a dot color may be. */
const COLOR_TOKEN = /^[a-z][a-z0-9-]*$/;

/**
 * One badge. An attribute whose value is `true` is written bare.
 *
 * `dotColor` names a color token, such as `plex`, and puts a dot in that color before the
 * label, as App\Web\Presenters\StateDot draws a data dot. Any other value draws no dot.
 *
 * @param {string} text The label, as text.
 * @param {BadgeOptions & {attributes?: Record<string, string|true>, dotColor?: string}} [options]
 *     The class options, the badge's own attributes such as `hidden`, and the dot's color.
 * @returns {string}
 */
export function badgeHtml(text, options = {}) {
    const attributes = Object.entries(options.attributes ?? {})
        .map(([name, value]) => " " + escapeHtml(name) + (value === true ? "" : `="${escapeHtml(value)}"`))
        .join("");
    const color = options.dotColor ?? "";
    const dot = COLOR_TOKEN.test(color)
        ? `<span class="state-dot state-dot--data" aria-hidden="true" style="--state-dot-color: var(--${color}, var(--accent))"></span>`
        : "";
    return `<span class="${badgeClass(options)}"${attributes}>${dot}${escapeHtml(text)}</span>`;
}
