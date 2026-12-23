/**
 * A combobox that is drawn closed and built on its first use. A preset builder shows hundreds of
 * controls, and the person uses a few.
 *
 * `restingComboboxHtml` draws the closed control. `bindRestingComboboxes` builds the real one in
 * its place on a click, an arrow, Enter, Space, or a typed character, and hands that action on,
 * so the first press does what it does on a built combobox. Tab passes a resting one by.
 *
 * A `data-combo` whose config says `rests` is drawn and built this way by `app/combobox`, as each file's
 * list in Reorder Files is. With a `name` the resting control sends its value with a form.
 */

import {getComboboxFromElement} from "app/combobox";
import {escapeHtml} from "app/core";
import {setValueTitle, valueTitleHtml} from "app/value-title";

/** The keys that open a closed combobox. */
const OPENING_KEYS = new Set(["ArrowDown", "ArrowUp", "Enter"]);

/**
 * Whether a key edits the text of a field: a character, a deletion, or a paste.
 *
 * @param {KeyboardEvent} event
 * @returns {boolean}
 */
function editsText(event) {
    const shortcut = event.ctrlKey || event.metaKey;
    return shortcut ? event.key.toLowerCase() === "v" : !event.altKey && (event.key.length === 1 || event.key === "Backspace" || event.key === "Delete");
}

/**
 * The markup of a combobox at rest, which looks as the built one does while it is closed.
 *
 * @param {{
 *   options: import("app/combobox").ComboboxOption[],
 *   value: string,
 *   className: string,
 *   title?: string,
 *   disabled?: boolean,
 *   freeText?: boolean,
 *   ariaLabel?: string,
 *   placeholder?: string,
 *   name?: string,
 * }} config `freeText` shows a value no option names, as a built combobox of free text does.
 * @returns {string}
 */
export function restingComboboxHtml({options, value, className, title = "", disabled = false, freeText = false, ariaLabel = "", placeholder = "", name = ""}) {
    const label = options.find((option) => option.value === value)?.label ?? (freeText ? value : "");
    const off = disabled ? " disabled" : "";
    return `<div class="combobox ${escapeHtml(className)}${disabled ? " combobox--disabled" : ""}${title !== "" ? " has-prefix" : ""}" data-combobox-rest${freeText ? '="text"' : ""}>`
        + (title !== "" ? `<span class="combobox-title">${escapeHtml(title)}</span>` : "")
        + '<input class="combobox-input" type="text" dir="auto" readonly autocomplete="off" spellcheck="false" aria-haspopup="listbox" aria-expanded="false"'
        + ` value="${escapeHtml(label)}"${freeText ? "" : valueTitleHtml(label)}${placeholder !== "" ? ` placeholder="${escapeHtml(placeholder)}"` : ""}${ariaLabel !== "" ? ` aria-label="${escapeHtml(ariaLabel)}"` : ""}${off}>`
        + `<button class="combobox-toggle" type="button" aria-label="Show options"${off}><i class="fa-solid fa-chevron-down"></i></button>`
        + (name !== "" ? `<input type="hidden" name="${escapeHtml(name)}" value="${escapeHtml(value)}">` : "") + "</div>";
}

/**
 * Gives a combobox at rest another value in place, so its field keeps the focus.
 *
 * @param {Element} host
 * @param {string} value
 * @param {string} label the text of the value's option, or "" when no option names it
 * @returns {boolean} false when the host's combobox is not at rest
 */
export function setRestingValue(host, value, label) {
    const rest = host.querySelector(":scope > [data-combobox-rest]");
    const field = rest?.querySelector(".combobox-input");
    if (!(field instanceof HTMLInputElement)) {
        return false;
    }
    field.value = label;
    field.defaultValue = label;
    setValueTitle(field, label);
    const sent = rest?.querySelector('input[type="hidden"]');
    if (sent instanceof HTMLInputElement) {
        sent.value = value;
    }
    return true;
}

/**
 * What a control is, written inside it. A row's layout shows it where no header does.
 *
 * @param {string} label
 * @returns {string}
 */
export const cellLabelHtml = (label) => `<span class="shared-builder-cell-label" aria-hidden="true">${escapeHtml(label)}</span>`;

/**
 * Builds a container's resting comboboxes on their first use. The listeners sit on the container,
 * which outlives its rows, and are bound once.
 *
 * @param {HTMLElement} container
 * @param {(host: HTMLElement) => import("app/combobox").ComboboxApi|null} build builds the
 *     combobox of one `data-role` host, whose resting control is already gone
 */
export function bindRestingComboboxes(container, build) {
    if (container.dataset.restingBound === "1") {
        return;
    }
    container.dataset.restingBound = "1";

    /** @param {EventTarget|null} target @returns {{host: HTMLElement, rest: HTMLElement}|null} */
    const restingAt = (target) => {
        const rest = target instanceof Element ? target.closest("[data-combobox-rest]") : null;
        const host = rest?.parentElement;
        return rest instanceof HTMLElement && host && !rest.classList.contains("combobox--disabled") ? {host, rest} : null;
    };

    /** @param {{host: HTMLElement, rest: HTMLElement}} found */
    const wake = ({host, rest}) => {
        rest.remove();
        const combobox = build(host);
        combobox?.focus();
        return combobox;
    };

    container.addEventListener("click", (event) => {
        const found = restingAt(event.target);
        if (found) {
            wake(found)?.open();
        }
    });

    container.addEventListener("keydown", (event) => {
        const found = restingAt(event.target);
        if (!found || event.target instanceof HTMLButtonElement) {
            return;
        }
        const freeText = found.rest.dataset.comboboxRest === "text";
        const opens = OPENING_KEYS.has(event.key);
        const types = editsText(event) && (freeText || (event.key.length === 1 && !event.ctrlKey && !event.metaKey));
        if (!opens && !types) {
            return;
        }
        const input = wake(found)?.getElement().querySelector(".combobox-input");
        if (!(input instanceof HTMLInputElement)) {
            return;
        }
        if (freeText && !opens) {
            // The browser types the character into the field that has the focus now.
            input.select();
            return;
        }
        event.preventDefault();
        input.dispatchEvent(new KeyboardEvent("keydown", {key: event.key, bubbles: true, cancelable: true}));
    });
}

/**
 * The value of a combobox that may still be at rest, or undefined while it is, when the row's
 * own data holds the value.
 *
 * @param {Element|null} host
 * @returns {string|undefined}
 */
export function wokenComboboxValue(host) {
    return host instanceof HTMLElement && !host.querySelector("[data-combobox-rest]")
        ? /** @type {string|undefined} */ (getComboboxFromElement(host)?.getValue())
        : undefined;
}
