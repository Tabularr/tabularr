/**
 * The search field a script builds.
 *
 * The twin of App\Web\Presenters\SearchField, so a field built here has the same markup as
 * one a view renders: a `.search-field` box holding the magnifier and an
 * `input.search-field-input`.
 */
import {escapeHtml} from "app/core";
import {iconClasses} from "app/icons";

/**
 * A search field. An attribute whose value is `true` is written bare, and a `class`
 * attribute adds hooks to the input's own class.
 *
 * @param {{attributes?: Record<string, string|true>, small?: boolean, fill?: boolean, box?: Record<string, string|true>}} [options]
 *     The input's attributes, the 28px size, whether it takes the width of its row, and the
 *     box's own attributes.
 * @returns {string}
 */
export function searchFieldHtml({attributes = {}, small = false, fill = false, box = {}} = {}) {
    const {class: hooks = "", ...rest} = attributes;
    const inputClass = "search-field-input" + (hooks === "" || hooks === true ? "" : " " + hooks);
    return `<div class="search-field${small ? " search-field--sm" : ""}${fill ? " search-field--fill" : ""}"${attributesHtml(box)}>`
        + `<i class="${iconClasses("search")} search-field-icon" aria-hidden="true"></i>`
        + `<input type="search" class="${escapeHtml(inputClass)}"${attributesHtml(rest)}>`
        + "</div>";
}

/**
 * @param {Record<string, string|true>} attributes
 * @returns {string}
 */
function attributesHtml(attributes) {
    return Object.entries(attributes)
        .map(([name, value]) => " " + escapeHtml(name) + (value === true ? "" : `="${escapeHtml(value)}"`))
        .join("");
}
