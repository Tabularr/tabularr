/**
 * The status line a script builds or updates.
 *
 * The twin of App\Web\Presenters\InlineStatus, so a line built here has the same markup as
 * one a view renders: the tone's icon, then the message in `.inline-status__text`.
 */
import {escapeHtml} from "app/core";
import {heldLibrariesRefusalHtml, isHeldLibrariesRefusal} from "app/held-libraries";
import {iconHtml} from "app/icons";
import {spinnerHtml} from "app/spinner";

/** The modifier class of each tone, written out whole so the class guard can read it. */
const TONE_CLASSES = {
    error: "inline-status--error",
    success: "inline-status--success",
    warning: "inline-status--warning",
    info: "inline-status--info",
};

/** The icon key each tone leads with. A neutral line has none. */
const TONE_ICONS = {
    error: "status-error",
    success: "status-success",
    warning: "status-warning",
    info: "status-info",
};

/**
 * @typedef {"" | "error" | "success" | "warning" | "info"} StatusToneName
 * @typedef {{tone?: StatusToneName, icon?: string, busy?: boolean, markup?: boolean}} StatusContentOptions
 */

/**
 * The inside of a line: the icon, then the message.
 *
 * @param {string} message The message, as text, or as markup the caller built and escaped.
 * @param {StatusContentOptions} [options] The tone, an icon key in place of the tone's own,
 *     a spinner in place of any icon, and whether the message is markup.
 * @returns {string}
 */
export function inlineStatusContent(message, {tone = "", icon = "", busy = false, markup = false} = {}) {
    const key = icon !== "" ? icon : (TONE_ICONS[tone] || "");
    const lead = busy ? spinnerHtml({extra: "inline-status__icon"}) : (key === "" ? "" : iconHtml(key, "inline-status__icon"));
    // A refusal while libraries are on hold links the page that settles it, wherever it is shown.
    const text = isHeldLibrariesRefusal(message) ? heldLibrariesRefusalHtml(message) : escapeHtml(message);
    return lead + `<span class="inline-status__text">${markup ? message : text}</span>`;
}

/**
 * One status line. An empty message draws an empty line, which takes no room until a script
 * fills it.
 *
 * @param {string} message
 * @param {StatusContentOptions & {small?: boolean, fade?: boolean, extra?: string, role?: string, tag?: "div" | "p"}} [options]
 *     The content options, the caption size, a fade once read, further classes such as a
 *     hook, the line's role, and the element, `p` among paragraphs.
 * @returns {string}
 */
export function inlineStatusHtml(message, options = {}) {
    const {small = false, fade = false, extra = "", role = "", tag = "div"} = options;
    const empty = message === "";
    const classes = "inline-status" + (small ? " inline-status--sm" : "") + (empty ? "" : toneClass(options.tone || ""))
        + (fade && !empty ? " inline-status--fade" : "") + (extra === "" ? "" : " " + extra);
    return `<${tag} class="${classes}"${role === "" ? "" : ` role="${role}"`}>`
        + (empty ? "" : inlineStatusContent(message, options)) + `</${tag}>`;
}

/**
 * Writes a message into a line in place, keeping its other classes such as a hook. An empty
 * message empties the line, which then takes no room.
 *
 * @param {Element | null} el
 * @param {string} message
 * @param {StatusContentOptions & {fade?: boolean}} [options]
 */
export function setInlineStatus(el, message, options = {}) {
    if (!(el instanceof HTMLElement)) {
        return;
    }
    el.classList.add("inline-status");
    el.classList.remove(...Object.values(TONE_CLASSES), "inline-status--fade");
    const tone = toneClass(options.tone || "").trim();
    if (message !== "" && tone !== "") {
        el.classList.add(tone);
    }
    if (message !== "" && options.fade) {
        el.classList.add("inline-status--fade");
    }
    el.hidden = false;
    el.innerHTML = message === "" ? "" : inlineStatusContent(message, options);
}

/**
 * @param {string} tone
 * @returns {string}
 */
function toneClass(tone) {
    const name = TONE_CLASSES[/** @type {"error"|"success"|"warning"} */ (tone)];
    return name ? " " + name : "";
}
