/**
 * The empty state a script builds.
 *
 * The twin of App\Web\Presenters\EmptyState, so an empty state built here has the same
 * markup as one a view renders. A script that builds the element itself takes its classes
 * from `emptyLineClass()`.
 */
import {escapeHtml} from "app/core";
import {iconHtml} from "app/icons";
import {spinnerHtml} from "app/spinner";

/**
 * A boxed empty section, or a whole empty panel.
 *
 * @param {string} title The line that says what is missing.
 * @param {{hint?: string, icon?: string, large?: boolean, plain?: boolean, error?: boolean}} [options]
 *     The line under it, an icon key for the icon over it, the whole-panel size, no box, and
 *     the tone of content that failed to load.
 * @returns {string}
 */
export function emptyStateHtml(title, {hint = "", icon = "", large = false, plain = false, error = false} = {}) {
    const classes = "empty-state" + (large ? " empty-state--lg" : "") + (plain ? " empty-state--plain" : "")
        + (error ? " empty-state--error" : "");
    return `<div class="${classes}">`
        + (icon === "" ? "" : iconHtml(icon, "empty-state__icon"))
        + emptyStateTextHtml(title, hint)
        + "</div>";
}

/**
 * The heading and the line under it, as one group. The box spaces its groups apart by one gap,
 * and the line keeps only its own small space under the heading it explains.
 *
 * @param {string} title The line that says what is missing.
 * @param {string} [hint] The line under it that says what to do.
 * @param {{busy?: boolean, markup?: boolean}} [options] The heading of a busy panel, with the
 *     large spinner beside it, and whether the heading and the line are markup the caller built
 *     and escaped.
 * @returns {string}
 */
export function emptyStateTextHtml(title, hint = "", {busy = false, markup = false} = {}) {
    const heading = busy ? busyTitleHtml(title) : `<p class="empty-state__title">${markup ? title : escapeHtml(title)}</p>`;
    return '<div class="empty-state__text">' + heading
        + (hint === "" ? "" : `<p class="empty-state__hint">${markup ? hint : escapeHtml(hint)}</p>`)
        + "</div>";
}

/**
 * One line where a list would be, with an optional icon before it.
 *
 * @param {string} text The line, as text, or as markup the caller built and escaped.
 * @param {{icon?: string, error?: boolean, fill?: boolean, extra?: string, markup?: boolean}} [options]
 *     An icon key, the tone of content that failed to load, whether the line fills its flex
 *     parent, further classes such as a hook, and whether the line is markup.
 * @returns {string}
 */
export function emptyLineHtml(text, {icon = "", error = false, fill = false, extra = "", markup = false} = {}) {
    return `<div class="${emptyLineClass({error, fill, extra})}">`
        + (icon === "" ? "" : iconHtml(icon, "empty-state__icon"))
        + `<span>${markup ? text : escapeHtml(text)}</span></div>`;
}

/**
 * The loading state, a spinner and the line that says what is loading, announced as a
 * status.
 *
 * @param {string} [text] What is loading.
 * @param {{fill?: boolean, extra?: string}} [options] Whether the line fills its flex
 *     parent, and further classes such as a hook.
 * @returns {string}
 */
export function loadingStateHtml(text = "Loading…", {fill = false, extra = ""} = {}) {
    return `<div class="${emptyLineClass({fill, extra})}" role="status">${spinnerHtml()}<span>${escapeHtml(text)}</span></div>`;
}

/**
 * The title of a whole panel that is busy, the logo's grid with the line beside it.
 *
 * @param {string} title What is happening, as "Scanning…".
 * @returns {string}
 */
export function busyTitleHtml(title) {
    return `<span class="empty-state__busy">${spinnerHtml({large: true})}<span class="empty-state__title">${escapeHtml(title)}</span></span>`;
}

/**
 * The class list of a line where a list would be, for a script that builds the element
 * itself.
 *
 * @param {{error?: boolean, fill?: boolean, extra?: string}} [options] The tone of content
 *     that failed to load, whether the line fills its flex parent, and further classes such
 *     as a hook.
 * @returns {string}
 */
export function emptyLineClass({error = false, fill = false, extra = ""} = {}) {
    return "empty-state empty-state--sm" + (error ? " empty-state--error" : "") + (fill ? " empty-state--fill" : "")
        + (extra === "" ? "" : " " + extra);
}
