import {escapeHtml} from "app/core";

/**
 * A service's or a site's logo, the browser's twin of `App\Web\Presenters\Logo`.
 *
 * It is a `<span class="logo" data-logo="plex">`, which logo.css draws from
 * `web/assets/img/logos` in the file for the theme's ground, or as the one-color silhouette
 * with `mono`. The class of the place it sits in sizes it.
 */

/**
 * @typedef {{label?: string, className?: string, mono?: boolean, title?: string}} LogoOptions
 */

/**
 * @param {string} key the logo's key, such as `plex`
 * @param {LogoOptions} [options] `label` names it for a screen reader, or it is hidden from one
 * @returns {string} its markup, or "" for no key
 */
export function logoHtml(key, options = {}) {
    if (!key) {
        return "";
    }
    const {label = "", className = "", mono = false, title = ""} = options;
    const classes = "logo" + (mono ? " logo--mono" : "") + (className ? " " + className : "");
    const name = label ? `role="img" aria-label="${escapeHtml(label)}"` : 'aria-hidden="true"';

    return `<span class="${escapeHtml(classes)}" data-logo="${escapeHtml(key)}" ${name}${title ? ` data-tooltip="${escapeHtml(title)}"` : ""}></span>`;
}

/**
 * The same logo as an element, for a builder that appends nodes.
 *
 * @param {string} key
 * @param {LogoOptions} [options]
 * @returns {HTMLElement}
 */
export function logoElement(key, options = {}) {
    const template = document.createElement("template");
    template.innerHTML = logoHtml(key, options);

    return /** @type {HTMLElement} */ (template.content.firstElementChild || document.createElement("span"));
}
