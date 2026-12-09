/**
 * Tabularr's own date and time field, which stands in for an `<input>` of type `date`, `time`, or
 * `datetime-local`, whose picker the browser or the operating system draws.
 *
 * The field is a text box a person types into, in the combobox's frame, with a button at its end
 * that opens a calendar for a date, a list of times for a time, and both side by side for a date
 * and a time. The text box holds the value as its placeholder shows it: `2026-12-31` for a date,
 * `15:30` for a time, and `2026-12-31 15:30` for a date and a time, with seconds only when the step
 * is under a minute. A date or a time is what a native field posts, so its text box carries the
 * field's `name`. A date and a time posts the native form, `2026-12-31T15:30`, from a hidden input
 * beside the text box that carries the name, and code reads that form with `dateFieldValue()`. A
 * typed value is written in its form when the field loses the focus, and a value that is no date,
 * or that `data-min` or `data-max` leaves out, marks the field invalid with a sentence that says
 * what it takes, so the form refuses to submit it as it refused the native field's.
 *
 * `dateFieldHtml()` draws the field, as `App\Web\Presenters\DateField` draws it on the server.
 * The listeners sit on the document, so a field the page draws later works with nothing to bind.
 * A pick, and a typed value written in its form, fire `input` and `change` on the text box, as a
 * native field does. The calendar opens under the field, above it when there is no room below,
 * and toward the side the window has room on. Arrow Down opens it from the keyboard, the arrow
 * keys move between days or times, Page Up and Page Down move a month, Enter picks, and Escape
 * closes it and returns to the text box.
 */

import {escapeHtml} from "app/core";
import {iconHtml} from "app/icons";
import {openMenu} from "app/menu-controller";
import {opensTowardStart, trackAnchor, unpinPopover} from "app/popover-anchor";

/** @typedef {"date" | "time" | "datetime"} DateFieldKind */

/** The months, for the calendar's heading. */
const MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];

/** The days of the week from Sunday, as the calendar's columns name them, short and whole. */
const WEEKDAYS = [["Su", "Sunday"], ["Mo", "Monday"], ["Tu", "Tuesday"], ["We", "Wednesday"], ["Th", "Thursday"], ["Fr", "Friday"], ["Sa", "Saturday"]];

/** The minutes between two times of the list, unless the field's step asks for more. */
const LIST_MINUTES = 30;

/** What each kind takes, as the sentence of a field that holds something else. */
const TAKES = {
    date: "Type a date as 2026-12-31.",
    time: "Type a time as 15:30, or as 3:30 PM.",
    datetime: "Type a date and a time as 2026-12-31 15:30.",
};

/** @param {number} number @param {number} [width] */
const pad = (number, width = 2) => String(number).padStart(width, "0");

/**
 * The day a text names, as `2026-12-31`, `2026/12/31`, or `12/31/2026`, or null.
 *
 * @param {string} text
 * @returns {{year: number, month: number, day: number} | null} the month counts from 1
 */
export function parseDate(text) {
    const value = text.trim();
    let match = /^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})$/.exec(value);
    let parts = match ? [Number(match[1]), Number(match[2]), Number(match[3])] : null;
    if (!parts) {
        match = /^(\d{1,2})\/(\d{1,2})\/(\d{4})$/.exec(value);
        parts = match ? [Number(match[3]), Number(match[1]), Number(match[2])] : null;
    }
    if (!parts) {
        return null;
    }
    const [year, month, day] = parts;
    if (month < 1 || month > 12 || day < 1 || day > daysIn(year, month)) {
        return null;
    }
    return {year, month, day};
}

/**
 * The time of day a text names, as `15:30`, `15:30:05`, `3:30 PM`, `3pm`, or `1530`, or null.
 *
 * @param {string} text
 * @returns {{hour: number, minute: number, second: number} | null}
 */
export function parseTime(text) {
    const value = text.trim().toLowerCase().replace(/\s+/g, " ");
    const match = /^(\d{1,2})(?::?(\d{2}))?(?::(\d{2}))? ?([ap])?\.?(?:m\.?)?$/.exec(value);
    if (!match) {
        return null;
    }
    let hour = Number(match[1]);
    const minute = match[2] === undefined ? 0 : Number(match[2]);
    const second = match[3] === undefined ? 0 : Number(match[3]);
    const half = match[4];
    if (half !== undefined) {
        if (hour < 1 || hour > 12) {
            return null;
        }
        hour = (hour % 12) + (half === "p" ? 12 : 0);
    }
    if (hour > 23 || minute > 59 || second > 59) {
        return null;
    }
    return {hour, minute, second};
}

/**
 * The value a native field of this kind posts for what a person typed: "" for nothing, null for
 * text that names no date or time.
 *
 * @param {DateFieldKind} kind
 * @param {string} text
 * @param {number} [step] the field's step in seconds, which below a minute writes the seconds
 * @returns {string | null}
 */
export function normalizeValue(kind, text, step = 60) {
    const value = text.trim();
    if (value === "") {
        return "";
    }
    const seconds = step > 0 && step < 60;
    /** @param {{hour: number, minute: number, second: number}} time */
    const timeText = (time) => `${pad(time.hour)}:${pad(time.minute)}` + (seconds ? `:${pad(time.second)}` : "");
    if (kind === "date") {
        const date = parseDate(value);
        return date ? dateText(date) : null;
    }
    if (kind === "time") {
        const time = parseTime(value);
        return time ? timeText(time) : null;
    }
    const split = /^(\S+?)(?:[T ]|\s+)(.+)$/i.exec(value);
    const date = parseDate(split ? split[1] : value);
    const time = split ? parseTime(split[2]) : {hour: 0, minute: 0, second: 0};
    return date && time ? `${dateText(date)}T${timeText(time)}` : null;
}

/** @param {{year: number, month: number, day: number}} date */
function dateText(date) {
    return `${pad(date.year, 4)}-${pad(date.month)}-${pad(date.day)}`;
}

/** @param {number} year @param {number} month counting from 1 */
function daysIn(year, month) {
    return new Date(Date.UTC(year, month, 0)).getUTCDate();
}

/**
 * The sentence a field shows for what it holds, or "" when the value is one it takes.
 *
 * @param {DateFieldKind} kind
 * @param {string | null} value the value in its posted form, or null for text that is none
 * @param {{min?: string, max?: string, required?: boolean}} limits
 * @returns {string}
 */
export function validityMessage(kind, value, limits) {
    if (value === null) {
        return TAKES[kind];
    }
    if (value === "") {
        return limits.required ? TAKES[kind] : "";
    }
    const noun = kind === "time" ? "time" : "date";
    if (limits.min && value < limits.min) {
        return `Pick a ${noun} from ${shown(limits.min)} on.`;
    }
    if (limits.max && value > limits.max) {
        return `Pick a ${noun} up to ${shown(limits.max)}.`;
    }
    return "";
}

/** @param {string} value a posted value, which reads with a space before its time */
function shown(value) {
    return value.replace("T", " ");
}

/**
 * The value a field's text box holds, in the native form a form posts: `2026-12-31T15:30` for a
 * date and a time, which the text box shows as `2026-12-31 15:30`. It is "" for an empty field and
 * for text that names no date or time.
 *
 * @param {HTMLInputElement} input the field's text box
 * @returns {string}
 */
export function dateFieldValue(input) {
    const field = fieldOf(input);
    if (!field) {
        return input.value;
    }
    return normalizeValue(field.kind, input.value, stepOf(field.frame)) ?? "";
}

/**
 * Gives a field the value `value`, in its native form or as a person writes it, and fires what a
 * native field fires when its value changes.
 *
 * @param {HTMLInputElement} input the field's text box
 * @param {string} value
 * @returns {void}
 */
export function setDateFieldValue(input, value) {
    input.value = value;
    settleDateInput(input);
}

/**
 * The field's markup, which matches `App\Web\Presenters\DateField`.
 *
 * @param {{
 *   kind: DateFieldKind,
 *   value?: string,
 *   name?: string,
 *   id?: string,
 *   ariaLabel?: string,
 *   min?: string,
 *   max?: string,
 *   step?: number,
 *   small?: boolean,
 *   className?: string,
 *   inputClass?: string,
 *   attributes?: Record<string, string>,
 * }} field `className` goes on the frame, and `inputClass` and `attributes` on the text box
 * @returns {string}
 */
export function dateFieldHtml(field) {
    // A date and a time posts its native form from a hidden input, because its text box shows a space.
    const posts = field.kind === "datetime" && field.name;
    const attributes = {
        ...(field.name && !posts ? {name: field.name} : {}),
        ...(field.id ? {id: field.id} : {}),
        ...(field.ariaLabel ? {"aria-label": field.ariaLabel} : {}),
        ...(field.attributes ?? {}),
    };
    const extra = Object.entries(attributes).map(([name, value]) => ` ${escapeHtml(name)}="${escapeHtml(value)}"`).join("");
    const limits = (field.min ? ` data-min="${escapeHtml(field.min)}"` : "")
        + (field.max ? ` data-max="${escapeHtml(field.max)}"` : "")
        + (field.step ? ` data-step="${escapeHtml(String(field.step))}"` : "");
    const classes = ["combobox", "date-field", field.small ? "combobox--sm" : "", field.className ?? ""].filter(Boolean).join(" ");
    return `<div class="${escapeHtml(classes)}" data-date-field="${escapeHtml(field.kind)}"${limits}>`
        + `<input type="text" class="${escapeHtml(["combobox-input", "date-field__input", field.inputClass ?? ""].filter(Boolean).join(" "))}" value="${escapeHtml(field.kind === "datetime" ? shown(field.value ?? "") : (field.value ?? ""))}" inputmode="numeric" autocomplete="off" spellcheck="false"`
        + ` placeholder="${escapeHtml(placeholderOf(field.kind))}" aria-haspopup="dialog" aria-expanded="false"${extra}>`
        + `<button type="button" class="combobox-toggle date-field__toggle" tabindex="-1" aria-label="${escapeHtml(toggleLabel(field.kind))}">`
        + iconHtml(field.kind === "time" ? "time" : "date-picker") + "</button>"
        + (posts ? `<input type="hidden" class="date-field__value" name="${escapeHtml(String(field.name))}" value="${escapeHtml(field.value ?? "")}">` : "")
        + "</div>";
}

/** @param {DateFieldKind} kind */
function placeholderOf(kind) {
    return {date: "YYYY-MM-DD", time: "HH:MM", datetime: "YYYY-MM-DD HH:MM"}[kind];
}

/** @param {DateFieldKind} kind */
function toggleLabel(kind) {
    return {date: "Show the Calendar", time: "Show the Times", datetime: "Show the Calendar and the Times"}[kind];
}

/**
 * The field a node belongs to.
 *
 * @param {EventTarget | null} node
 * @returns {{frame: HTMLElement, input: HTMLInputElement, kind: DateFieldKind} | null}
 */
function fieldOf(node) {
    const frame = node instanceof Element ? node.closest("[data-date-field]") : null;
    const input = frame?.querySelector(".date-field__input");
    if (!(frame instanceof HTMLElement) || !(input instanceof HTMLInputElement)) {
        return null;
    }
    const kind = /** @type {DateFieldKind} */ (frame.dataset.dateField === "time" || frame.dataset.dateField === "datetime" ? frame.dataset.dateField : "date");
    return {frame, input, kind};
}

/** @param {HTMLElement} frame */
function stepOf(frame) {
    const step = Number(frame.dataset.step || "");
    return Number.isFinite(step) && step > 0 ? step : 60;
}

/**
 * Writes what a field holds in its posted form, marks it invalid when it holds no value it takes,
 * and says so to its listeners when the text changed.
 *
 * @param {{frame: HTMLElement, input: HTMLInputElement, kind: DateFieldKind}} field
 * @returns {void}
 */
export function settleDateField(field) {
    const {frame, input, kind} = field;
    const value = normalizeValue(kind, input.value, stepOf(frame));
    const message = validityMessage(kind, value, {min: frame.dataset.min, max: frame.dataset.max, required: input.required});
    const posted = frame.querySelector(".date-field__value");
    if (posted instanceof HTMLInputElement && value !== null) {
        posted.value = value;
    }
    const written = value === null ? null : shown(value);
    if (written !== null && written !== input.value) {
        input.value = written;
        announce(input);
    }
    input.setCustomValidity(message);
    input.toggleAttribute("aria-invalid", message !== "");
    frame.classList.toggle("is-invalid", message !== "");
}

/**
 * Writes what a field's text box holds in its posted form, as leaving it does, for code that
 * reads the value while the text box still has the focus, such as on Enter.
 *
 * @param {HTMLInputElement} input
 * @returns {void}
 */
export function settleDateInput(input) {
    const field = fieldOf(input);
    if (field) {
        settleDateField(field);
    }
}

/** Fires what a native field fires when its value changes. @param {HTMLInputElement} input */
function announce(input) {
    input.dispatchEvent(new Event("input", {bubbles: true}));
    input.dispatchEvent(new Event("change", {bubbles: true}));
}

/**
 * The open picker: its field, its layer, the month its calendar shows, and how to put it away.
 *
 * @type {{
 *   field: {frame: HTMLElement, input: HTMLInputElement, kind: DateFieldKind},
 *   menu: HTMLElement,
 *   year: number,
 *   month: number,
 *   handle: import("app/menu-controller").MenuHandle,
 *   untrack: () => void,
 * } | null}
 */
let open = null;

/** Today, in the field's own form. */
function today() {
    const now = new Date();
    return {year: now.getFullYear(), month: now.getMonth() + 1, day: now.getDate()};
}

/**
 * The day and the time a field holds, read as far as it can be.
 *
 * @param {{frame: HTMLElement, input: HTMLInputElement, kind: DateFieldKind}} field
 */
function heldParts(field) {
    const value = normalizeValue(field.kind, field.input.value, 1) ?? "";
    const [datePart, timePart] = field.kind === "time" ? ["", value] : value.split("T");
    return {date: datePart ? parseDate(datePart) : null, time: timePart ? parseTime(timePart) : null};
}

/**
 * Whether the picker lines its right edge up with the field's, which it does only where it would
 * run past the window's right edge from the field's left edge and has more room the other way, so
 * a field near the right of the window opens its picker toward the left.
 *
 * @param {HTMLElement} frame
 * @param {HTMLElement} menu
 * @returns {boolean}
 */
function endsAtTheField(frame, menu) {
    const rect = frame.getBoundingClientRect();

    return rect.left + menu.getBoundingClientRect().width > window.innerWidth - 8 && opensTowardStart(frame);
}

/**
 * Opens a field's picker on the month it holds, or on this month.
 *
 * @param {{frame: HTMLElement, input: HTMLInputElement, kind: DateFieldKind}} field
 * @param {boolean} focusInside whether the focus moves into the picker, as a key does
 * @returns {void}
 */
export function openDateField(field, focusInside) {
    closeDateField(false);
    const held = heldParts(field).date ?? today();
    const menu = document.createElement("div");
    menu.className = "menu date-field-menu";
    menu.setAttribute("role", "dialog");
    menu.setAttribute("aria-label", toggleLabel(field.kind).replace("Show the ", "Pick from the "));
    menu.setAttribute("data-tooltip", "");
    menu.setAttribute("popover", "manual");
    field.frame.append(menu);
    menu.showPopover?.();
    open = {
        field,
        menu,
        year: held.year,
        month: held.month,
        handle: openMenu({
            element: menu,
            anchor: field.frame,
            dismiss: () => closeDateField(true),
            close: () => closeDateField(false),
            returnFocus: () => field.input,
        }),
        untrack: () => {},
    };
    draw();
    open.untrack = trackAnchor(field.frame, menu, {end: endsAtTheField(field.frame, menu), minWidth: field.kind === "time"});
    field.input.setAttribute("aria-expanded", "true");
    if (focusInside) {
        focusChoice();
    }
}

/**
 * Closes the open picker.
 *
 * @param {boolean} refocus whether the focus goes back to the text box, as after Escape or a pick
 * @returns {void}
 */
export function closeDateField(refocus) {
    if (!open) {
        return;
    }
    const {field, menu, handle, untrack} = open;
    open = null;
    untrack();
    handle.release();
    unpinPopover(menu);
    menu.remove();
    field.input.setAttribute("aria-expanded", "false");
    if (refocus) {
        field.input.focus();
    }
}

/** Draws the open picker's calendar, its times, or both. */
function draw() {
    if (!open) {
        return;
    }
    const {field, menu} = open;
    const held = heldParts(field);
    const parts = [];
    if (field.kind !== "time") {
        parts.push(calendarHtml(open.year, open.month, held.date, field.frame));
    }
    if (field.kind !== "date") {
        parts.push(timesHtml(held.time, field.frame));
    }
    const bodyHtml = parts.join("");
    menu.innerHTML = `<div class="date-field-menu__body">${bodyHtml}</div>`;
    menu.querySelector(".date-field-time.is-selected")?.scrollIntoView?.({block: "nearest"});
}

/**
 * The calendar of one month, in weeks from Sunday, with the days of the months beside it.
 *
 * @param {number} year @param {number} month counting from 1
 * @param {{year: number, month: number, day: number} | null} held
 * @param {HTMLElement} frame
 * @returns {string}
 */
function calendarHtml(year, month, held, frame) {
    const first = new Date(year, month - 1, 1).getDay();
    const now = dateText(today());
    const chosen = held ? dateText(held) : "";
    const focusDay = chosen.startsWith(`${pad(year, 4)}-${pad(month)}-`) ? chosen : (now.startsWith(`${pad(year, 4)}-${pad(month)}-`) ? now : `${pad(year, 4)}-${pad(month)}-01`);
    const min = (frame.dataset.min ?? "").slice(0, 10);
    const max = (frame.dataset.max ?? "").slice(0, 10);
    const weeks = [];
    for (let week = 0; week < 6; week++) {
        const cells = [];
        for (let weekday = 0; weekday < 7; weekday++) {
            const date = new Date(year, month - 1, 1 + week * 7 + weekday - first);
            const day = dateText({year: date.getFullYear(), month: date.getMonth() + 1, day: date.getDate()});
            const outside = date.getMonth() !== month - 1;
            const off = (min !== "" && day < min) || (max !== "" && day > max);
            const classes = ["date-field-day", outside ? "is-outside" : "", day === now ? "is-today" : "", day === chosen ? "is-selected" : ""].filter(Boolean).join(" ");
            cells.push(`<td role="gridcell"><button type="button" class="${classes}" data-day="${day}" tabindex="${day === focusDay ? "0" : "-1"}"`
                + ` aria-label="${escapeHtml(`${WEEKDAYS[weekday][1]}, ${MONTHS[date.getMonth()]} ${date.getDate()}, ${date.getFullYear()}`)}"`
                + `${day === chosen ? ' aria-selected="true"' : ""}${day === now ? ' aria-current="date"' : ""}${off ? " disabled" : ""}>${date.getDate()}</button></td>`);
        }
        weeks.push(`<tr>${cells.join("")}</tr>`);
    }
    const heading = `${MONTHS[month - 1]} ${year}`;
    return "<div class=\"date-field-calendar\">"
        + "<div class=\"date-field-calendar__head\">"
        + `<button type="button" class="btn btn--icon btn--sm date-field-calendar__step" data-date-step="-1" aria-label="Previous Month">${iconHtml("previous-month")}</button>`
        + `<span class="date-field-calendar__month" aria-live="polite">${heading}</span>`
        + `<button type="button" class="btn btn--icon btn--sm date-field-calendar__step" data-date-step="1" aria-label="Next Month">${iconHtml("next-month")}</button></div>`
        + `<table class="date-field-calendar__grid" role="grid" aria-label="${heading}"><thead><tr>`
        + WEEKDAYS.map(([short, whole]) => `<th scope="col" abbr="${whole}">${short}</th>`).join("")
        + `</tr></thead><tbody>${weeks.join("")}</tbody></table>`
        + "<div class=\"date-field-calendar__foot\"><button type=\"button\" class=\"btn btn--sm btn--ghost\" data-date-today>Today</button></div></div>";
}

/**
 * The list of times, every half hour or every step of the field when that is longer.
 *
 * @param {{hour: number, minute: number, second: number} | null} held
 * @param {HTMLElement} frame
 * @returns {string}
 */
function timesHtml(held, frame) {
    const every = Math.max(LIST_MINUTES, Math.round(stepOf(frame) / 60));
    const heldMinutes = held ? held.hour * 60 + held.minute : -1;
    const options = [];
    let closest = "";
    for (let minutes = 0; minutes < 24 * 60; minutes += every) {
        const time = `${pad(Math.floor(minutes / 60))}:${pad(minutes % 60)}`;
        if (closest === "" || (heldMinutes >= minutes)) {
            closest = time;
        }
        options.push(time);
    }
    const chosen = held && held.second === 0 && heldMinutes % every === 0 ? `${pad(held.hour)}:${pad(held.minute)}` : "";
    const focusTime = chosen || (held ? closest : "09:00");
    return "<div class=\"menu-scroll date-field-times\" role=\"listbox\" aria-label=\"Times\">"
        + options.map((time) => `<button type="button" class="menu-item date-field-time${time === chosen ? " is-selected" : ""}" role="option" data-time="${time}"`
            + ` tabindex="${time === focusTime ? "0" : "-1"}" aria-selected="${time === chosen ? "true" : "false"}">${time}</button>`).join("")
        + "</div>";
}

/** Moves the focus to the day or the time the picker shows as the field's. */
function focusChoice() {
    const target = open?.menu.querySelector('.date-field-day[tabindex="0"], .date-field-time[tabindex="0"]');
    if (target instanceof HTMLElement) {
        target.focus();
        target.scrollIntoView?.({block: "nearest"});
    }
}

/**
 * Writes a picked day or time into the open field, keeping the other part, and closes the picker.
 *
 * @param {{day?: string, time?: string}} pick
 */
function choose(pick) {
    if (!open) {
        return;
    }
    const field = open.field;
    const held = heldParts(field);
    const seconds = stepOf(field.frame) < 60;
    const date = pick.day ?? (held.date ? dateText(held.date) : dateText(today()));
    const time = pick.time ? pick.time + (seconds ? ":00" : "") : held.time
        ? `${pad(held.time.hour)}:${pad(held.time.minute)}` + (seconds ? `:${pad(held.time.second)}` : "")
        : (seconds ? "00:00:00" : "00:00");
    field.input.value = field.kind === "date" ? date : field.kind === "time" ? time : `${date} ${time}`;
    // A pick in a field of a date and a time keeps the picker open for its other half.
    const keepOpen = field.kind === "datetime" && pick.day !== undefined;
    settleDateField(field);
    announce(field.input);
    if (keepOpen) {
        draw();
        focusChoice();
        return;
    }
    closeDateField(true);
}

/**
 * Shows another month and keeps the focus on the same day of the week in it.
 *
 * @param {number} months
 * @param {number} [day] the day of the month to focus, which the month's length caps
 */
function showMonth(months, day) {
    if (!open) {
        return;
    }
    const shifted = new Date(open.year, open.month - 1 + months, 1);
    open.year = shifted.getFullYear();
    open.month = shifted.getMonth() + 1;
    draw();
    if (day !== undefined) {
        moveFocusTo(`${pad(open.year, 4)}-${pad(open.month)}-${pad(Math.min(day, daysIn(open.year, open.month)))}`);
    }
}

/** @param {string} day */
function moveFocusTo(day) {
    const menu = open?.menu;
    const button = menu?.querySelector(`.date-field-day[data-day="${day}"]`);
    if (!menu || !(button instanceof HTMLElement)) {
        return;
    }
    menu.querySelectorAll('.date-field-day[tabindex="0"]').forEach((node) => node.setAttribute("tabindex", "-1"));
    button.setAttribute("tabindex", "0");
    button.focus();
}

/**
 * Moves the focus in the calendar as the arrow keys, Home, End, Page Up, and Page Down do.
 *
 * @param {KeyboardEvent} event
 * @param {HTMLElement} button the day that has the focus
 * @returns {boolean} whether the key moved it
 */
function moveInCalendar(event, button) {
    const parts = parseDate(String(button.dataset.day || ""));
    if (!open || !parts) {
        return false;
    }
    const date = new Date(parts.year, parts.month - 1, parts.day);
    const weekday = date.getDay();
    const by = {ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7, Home: -weekday, End: 6 - weekday}[event.key];
    if (by !== undefined) {
        date.setDate(date.getDate() + by);
    } else if (event.key === "PageUp" || event.key === "PageDown") {
        showMonth((event.key === "PageUp" ? -1 : 1) * (event.shiftKey ? 12 : 1), parts.day);
        return true;
    } else {
        return false;
    }
    const day = dateText({year: date.getFullYear(), month: date.getMonth() + 1, day: date.getDate()});
    if (date.getFullYear() !== open.year || date.getMonth() + 1 !== open.month) {
        open.year = date.getFullYear();
        open.month = date.getMonth() + 1;
        draw();
    }
    moveFocusTo(day);
    return true;
}

/**
 * Moves the focus in the list of times as the arrow keys, Home, and End do.
 *
 * @param {KeyboardEvent} event
 * @param {HTMLElement} option
 * @returns {boolean}
 */
function moveInTimes(event, option) {
    const options = Array.from(option.parentElement?.querySelectorAll(".date-field-time") ?? []);
    const at = options.indexOf(option);
    const to = {ArrowUp: at - 1, ArrowDown: at + 1, Home: 0, End: options.length - 1}[event.key];
    const next = to === undefined ? null : options[Math.max(0, Math.min(options.length - 1, to))];
    if (!(next instanceof HTMLElement)) {
        return false;
    }
    options.forEach((each) => each.setAttribute("tabindex", "-1"));
    next.setAttribute("tabindex", "0");
    next.focus();
    next.scrollIntoView?.({block: "nearest"});
    return true;
}

/** @param {MouseEvent} event */
function onClick(event) {
    const target = event.target instanceof Element ? event.target : null;
    const toggle = target?.closest(".date-field__toggle");
    if (toggle) {
        const field = fieldOf(toggle);
        if (!field || field.input.disabled || field.input.readOnly) {
            return;
        }
        if (open?.field.frame === field.frame) {
            closeDateField(true);
        } else {
            openDateField(field, false);
            field.input.focus();
        }
        return;
    }
    if (!open || !target || !open.menu.contains(target)) {
        return;
    }
    const day = target.closest(".date-field-day");
    const time = target.closest(".date-field-time");
    const step = target.closest("[data-date-step]");
    if (day instanceof HTMLButtonElement && !day.disabled) {
        choose({day: String(day.dataset.day)});
    } else if (time instanceof HTMLElement) {
        choose({time: String(time.dataset.time)});
    } else if (step instanceof HTMLElement) {
        showMonth(Number(step.dataset.dateStep));
    } else if (target.closest("[data-date-today]")) {
        choose({day: dateText(today())});
    }
}

/** @param {KeyboardEvent} event */
function onKeydown(event) {
    const target = event.target instanceof HTMLElement ? event.target : null;
    if (!target) {
        return;
    }
    if (target.matches(".date-field__input")) {
        const field = fieldOf(target);
        if (!field || target.matches(":disabled, [readonly]")) {
            return;
        }
        if (event.key === "ArrowDown" || (event.key === "ArrowUp" && open?.field.frame === field.frame)) {
            event.preventDefault();
            if (open?.field.frame !== field.frame) {
                settleDateField(field);
                openDateField(field, true);
            } else {
                focusChoice();
            }
        } else if (event.key === "Enter") {
            settleDateField(field);
            closeDateField(false);
        }
        return;
    }
    if (!open || !open.menu.contains(target)) {
        return;
    }
    const moved = target.matches(".date-field-day") ? moveInCalendar(event, target)
        : target.matches(".date-field-time") ? moveInTimes(event, target) : false;
    if (moved) {
        event.preventDefault();
    }
}

/** @param {FocusEvent} event */
function onFocusout(event) {
    const target = event.target instanceof HTMLElement ? event.target : null;
    const field = fieldOf(target);
    if (!field) {
        return;
    }
    const to = event.relatedTarget instanceof Node ? event.relatedTarget : null;
    if (to && field.frame.contains(to)) {
        return;
    }
    if (target?.matches(".date-field__input")) {
        settleDateField(field);
    }
    if (open?.field.frame === field.frame && to !== null) {
        closeDateField(false);
    }
}

/** @param {Event} event */
function onInput(event) {
    const target = event.target instanceof HTMLElement ? event.target : null;
    if (open && target?.matches(".date-field__input") && open.field.input === target) {
        // The calendar follows a date as it is typed.
        const held = heldParts(open.field).date;
        if (held && (held.year !== open.year || held.month !== open.month)) {
            open.year = held.year;
            open.month = held.month;
        }
        draw();
    }
}

let installed = false;

/** Installs the document's listeners once, from main.js. */
export function installDateFields() {
    if (installed || typeof document === "undefined") {
        return;
    }
    installed = true;
    document.addEventListener("click", onClick);
    document.addEventListener("keydown", onKeydown);
    document.addEventListener("focusout", onFocusout);
    document.addEventListener("input", onInput);
}
