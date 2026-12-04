/**
 * The switch a script builds.
 *
 * The twin of App\Web\Presenters\ToggleSwitch, so a switch built here has the same markup as
 * one a view renders: a `label.switch` around a checkbox with `role="switch"`, the track, and
 * an optional caption after it.
 */
import {escapeHtml} from "app/core";

/**
 * A switch. An attribute whose value is `true` is written bare.
 *
 * @param {{checked?: boolean, attributes?: Record<string, string|true>, caption?: string, small?: boolean, label?: Record<string, string|true>}} [options]
 *     Whether it is on, the checkbox's attributes, words after the track, the 36 by 20 size,
 *     and the label's own attributes such as a tooltip.
 * @returns {string}
 */
export function toggleSwitchHtml({checked = false, attributes = {}, caption = "", small = false, label = {}} = {}) {
    return `<label class="switch${small ? " switch--sm" : ""}"${attributesHtml(label)}>`
        + `<input type="checkbox" role="switch"${attributesHtml(attributes)}${checked ? " checked" : ""}>`
        + "<span class=\"switch-track\" aria-hidden=\"true\"><span class=\"switch-thumb\"></span></span>"
        + (caption === "" ? "" : `<span class="switch-label">${escapeHtml(caption)}</span>`)
        + "</label>";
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
