/**
 * The hidden line: how many rows a list's filters hide, why, and Show All beside it. The
 * markup comes from `App\Web\Presenters\HiddenLine`, and every dialog whose filters hide rows
 * words and shows its line here, so they all read alike.
 *
 * A list whose rows are all hidden says so in their place as well, with the same sentence.
 */

import {countText} from "app/count-formatter";
import {escapeHtml} from "app/core";
import {joinedList} from "app/list-words";

/** A control's name inside a reason. @param {string} text @returns {string} markup */
export function controlName(text) {
    return `<span class="option-name">${escapeHtml(text)}</span>`;
}

/** The reason a switched-off control gives. @param {string} name @returns {string} markup */
export function offReason(name) {
    return `${controlName(name)} is off`;
}

/** The reason a switched-on control gives. @param {string} name @returns {string} markup */
export function onReason(name) {
    return `${controlName(name)} is on`;
}

/**
 * The reason a search gives.
 *
 * @param {string} text
 * @param {string} [noun] what the dialog calls the field
 * @returns {string} markup
 */
export function searchReason(text, noun = "search") {
    return `the ${noun} is “${escapeHtml(text.trim())}”`;
}

/**
 * What is hidden and why, as in "6 subtitles are hidden: Image-based is off."
 *
 * @param {number} count
 * @param {string} one the noun for one row
 * @param {string} many the noun for several rows
 * @param {string[]} reasons markup, in the order of the bar
 * @param {string} [also] what else is true of the hidden rows, as in "and left out"
 * @returns {string} markup, empty when nothing is hidden
 */
export function hiddenSentence(count, one, many, reasons, also = "") {
    if (count === 0) {
        return "";
    }
    return `${countText(count, `${one} is`, `${many} are`)} hidden${also === "" ? "" : ` ${also}`}: ${joinedList(reasons)}.`;
}

/**
 * Shows a line with its sentence, or hides it when there is none. An unchanged sentence is
 * not written again, because the line is a live region.
 *
 * @param {Element|null|undefined} line
 * @param {string} html
 */
export function paintHiddenLine(line, html) {
    const text = line?.querySelector("[data-hidden-text]");
    if (!(line instanceof HTMLElement) || !text) {
        return;
    }
    if (text.innerHTML !== html) {
        text.innerHTML = html;
    }
    const held = html === "" && line.contains(document.activeElement);
    line.hidden = html === "";
    if (held) {
        focusBefore(line);
    }
}

/**
 * Moves the focus of a line that just went away to the control before it in the dialog, as Show
 * All leaves with its line.
 *
 * @param {HTMLElement} line
 */
function focusBefore(line) {
    const scope = line.closest('[role="dialog"]') ?? document.body;
    const controls = /** @type {HTMLElement[]} */ (Array.from(scope.querySelectorAll("button, input, select, textarea, a[href], [tabindex='0']")))
        .filter((control) => !line.contains(control) && (line.compareDocumentPosition(control) & Node.DOCUMENT_POSITION_PRECEDING) !== 0);
    // A control that does not show or is off takes no focus, so the one before it is asked.
    controls.reverse().some((control) => {
        control.focus({preventScroll: true});
        return document.activeElement === control;
    });
}

/**
 * The sentence in place of a list's rows while every one of them is hidden.
 *
 * @param {Element|null|undefined} host the element that holds the rows
 * @param {string} html empty to remove it
 * @param {{extra?: string, after?: Element|null}} [place] a class the feature places it with,
 *     and the child it follows rather than leading the rows
 */
export function paintHiddenNote(host, html, {extra = "", after = null} = {}) {
    let note = host?.querySelector(":scope > .hidden-line--place") ?? null;
    if (html === "" || !host) {
        note?.remove();
        return;
    }
    if (!note) {
        note = document.createElement("div");
        note.className = "hidden-line hidden-line--place" + (extra === "" ? "" : ` ${extra}`);
        host.insertBefore(note, after ? after.nextSibling : host.firstChild);
    }
    if (note.innerHTML !== html) {
        note.innerHTML = html;
    }
}
