/**
 * The one way a script gives an element a native `title`, which is for a value a reader sees
 * clipped, such as a long file name in a narrow cell or a path cut off at the edge of a panel.
 *
 * Help, meaning the prose that says what a control does, never goes in a native `title`,
 * because the browser shows one late, in its own font, on one unstyled line. Help is a
 * `data-tooltip` or a `data-help` popover from app/tooltip. Every `title` this module sets
 * carries `data-title-value` beside it, which is how the checks tell a value from help: the
 * `tabularr/no-native-title` lint rule refuses every other way of setting a `title`,
 * tests/js/setup.js fails a test whose document ends with an unmarked one, and app/tooltip
 * reports an unmarked one in development mode. docs/STYLE_GUIDELINES.md "Help tooltip" has
 * the rule.
 */

import {escapeHtml} from "app/core";

/** The attribute that marks a `title` as a clipped value rather than help. */
export const VALUE_TITLE_MARK = "data-title-value";

/**
 * Shows a value as the element's native `title`, or takes the title away when the value is
 * empty.
 *
 * @param {Element} element
 * @param {string | null | undefined} value
 */
export function setValueTitle(element, value) {
    const text = value === null || value === undefined ? "" : String(value);
    if (text === "") {
        element.removeAttribute("title");
        element.removeAttribute(VALUE_TITLE_MARK);

        return;
    }
    element.setAttribute("title", text);
    element.setAttribute(VALUE_TITLE_MARK, "");
}

/**
 * Shows a value as the element's native `title` only while the element clips its text, and
 * takes the title away once the whole text fits.
 *
 * @param {HTMLElement} element
 * @param {string} [value] the value to show, which is the element's own text when omitted
 */
export function setValueTitleWhenClipped(element, value) {
    const clipped = element.scrollWidth > element.clientWidth;
    setValueTitle(element, clipped ? (value ?? element.textContent ?? "") : "");
}

/**
 * The attributes that show a value as a native `title`, for markup a script builds as a
 * string, with a leading space, or nothing when the value is empty.
 *
 * @param {string | null | undefined} value
 * @returns {string}
 */
export function valueTitleHtml(value) {
    const text = value === null || value === undefined ? "" : String(value);

    return text === "" ? "" : ` title="${escapeHtml(text)}" ${VALUE_TITLE_MARK}`;
}
