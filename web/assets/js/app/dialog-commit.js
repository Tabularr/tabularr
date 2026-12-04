/**
 * Keeps a dialog's commit disabled until the dialog holds something to save, as a settings
 * page keeps its Save.
 *
 * A dialog that edits a stored record calls `holdCommitUntilChanged(form)` once its fields
 * show the record, or the server renders the form with `data-commit-when-changed`. The
 * fields as they stand then are the baseline, and the form's submit buttons stay disabled
 * while the fields match it, except one marked `data-commit-ungated`. A dialog that creates a record calls `releaseCommit(form)`
 * instead, because an empty form has nothing to compare against and its commit is what
 * reports a missing field.
 *
 * `gateCommit(scope, buttons, pending)` is the general form, for a dialog whose unsaved
 * state lives outside its fields, such as a preset builder.
 *
 * The gate reads the dialog again one tick after every input, change, click and keyup inside
 * it and after any element is added to it or removed from it, so the handler that made the
 * change has finished. A button marked `aria-busy` belongs to a save in flight and is left
 * to the code that marked it. One dialog holds one gate.
 */

/**
 * @typedef {{buttons: () => HTMLButtonElement[], pending: () => boolean, timer: number}} CommitGate
 */

/** @type {WeakMap<HTMLElement, CommitGate>} */
const gates = new WeakMap();

/**
 * Each gated form's baseline. Null means the form creates a record and its commit is never
 * held.
 *
 * @type {WeakMap<HTMLFormElement, string|null>}
 */
const baselines = new WeakMap();

const EDIT_EVENTS = ["input", "change", "click", "keyup"];

/**
 * Disables `buttons` while `pending` answers false, and reads it again as the dialog changes.
 *
 * A second call on the same scope replaces the buttons and the question rather than adding a
 * second set of listeners.
 *
 * @param {HTMLElement} scope the dialog, whose events and edits trigger a new reading
 * @param {() => HTMLButtonElement[]} buttons
 * @param {() => boolean} pending whether the dialog holds something to save
 */
export function gateCommit(scope, buttons, pending) {
    const existing = gates.get(scope);
    if (existing) {
        existing.buttons = buttons;
        existing.pending = pending;
    } else {
        gates.set(scope, {buttons, pending, timer: 0});
        const schedule = () => scheduleRefresh(scope);
        EDIT_EVENTS.forEach((type) => scope.addEventListener(type, schedule));
        new MutationObserver(schedule).observe(scope, {childList: true, subtree: true});
    }
    refreshCommit(scope);
}

/**
 * Reads the gate on `scope` now. A change the gate cannot see, such as a save that finished,
 * calls this.
 *
 * @param {HTMLElement} scope
 */
export function refreshCommit(scope) {
    const gate = gates.get(scope);
    if (!gate) {
        return;
    }
    const ready = gate.pending();
    gate.buttons().forEach((button) => {
        if (button.getAttribute("aria-busy") !== "true") {
            button.disabled = !ready;
        }
    });
}

/** @param {HTMLElement} scope */
function scheduleRefresh(scope) {
    const gate = gates.get(scope);
    if (!gate || gate.timer !== 0) {
        return;
    }
    gate.timer = window.setTimeout(() => {
        gate.timer = 0;
        refreshCommit(scope);
    }, 0);
}

/**
 * Every value the form would post, in order, as one string.
 *
 * A file contributes its name and size, which is what tells a new choice apart. A field
 * marked `data-commit-json` contributes its JSON without the whitespace, so showing the
 * same JSON indented is not a change.
 *
 * @param {HTMLFormElement} form
 * @returns {string}
 */
export function formSnapshot(form) {
    const jsonNames = new Set(Array.from(form.querySelectorAll("[data-commit-json][name]"))
        .map((field) => String(field.getAttribute("name"))));
    /** @type {string[][]} */
    const entries = [];
    new FormData(form).forEach((value, name) => {
        if (typeof value !== "string") {
            entries.push([name, value.name + ":" + value.size]);
            return;
        }
        entries.push([name, jsonNames.has(name) ? compactJson(value) : value]);
    });
    return JSON.stringify(entries);
}

/**
 * @param {string} value
 * @returns {string} the JSON without its whitespace, or the value itself when it does not parse
 */
function compactJson(value) {
    try {
        return JSON.stringify(JSON.parse(value));
    } catch {
        return value;
    }
}

/**
 * Holds the form's commit until its fields differ from what they show now.
 *
 * Call it once the dialog shows the stored record, after any field filled from a request.
 *
 * @param {HTMLFormElement} form
 */
export function holdCommitUntilChanged(form) {
    baselines.set(form, formSnapshot(form));
    watchForm(form);
}

/**
 * Leaves the form's commit enabled, for a dialog that creates a record. It also undoes a
 * hold the same dialog took while it last edited one.
 *
 * @param {HTMLFormElement} form
 */
export function releaseCommit(form) {
    baselines.set(form, null);
    watchForm(form);
}

/**
 * Holds the commit of a dialog that edits a record and releases the commit of one that
 * creates a record, for a dialog that does both.
 *
 * @param {HTMLFormElement|null} form
 * @param {boolean} editing
 */
export function gateFormCommit(form, editing) {
    if (!(form instanceof HTMLFormElement)) {
        return;
    }
    if (editing) {
        holdCommitUntilChanged(form);
    } else {
        releaseCommit(form);
    }
}

/** @param {HTMLFormElement} form */
function watchForm(form) {
    gateCommit(scopeOf(form), () => commitButtons(form), () => {
        const baseline = baselines.get(form);
        return baseline === null || baseline === undefined || formSnapshot(form) !== baseline;
    });
}

/**
 * The dialog around the form, so a click on a footer outside the form is read as well.
 *
 * @param {HTMLFormElement} form
 * @returns {HTMLElement}
 */
function scopeOf(form) {
    const dialog = form.closest(".modal-content");
    return dialog instanceof HTMLElement ? dialog : form;
}

/**
 * The form's submit buttons, including one outside it that names it with `form="…"`. A button
 * marked `data-commit-ungated` does something even when nothing changed, such as Save and Scan,
 * so the gate leaves it alone.
 *
 * @param {HTMLFormElement} form
 * @returns {HTMLButtonElement[]}
 */
function commitButtons(form) {
    return Array.from(form.elements).filter(
        /** @returns {el is HTMLButtonElement} */ (el) => el instanceof HTMLButtonElement && el.type === "submit"
            && !el.hasAttribute("data-commit-ungated"),
    );
}

/** Holds every marked form on the page that is not held yet. */
function holdMarkedForms() {
    document.querySelectorAll("form[data-commit-when-changed]").forEach((form) => {
        if (form instanceof HTMLFormElement && !baselines.has(form)) {
            holdCommitUntilChanged(form);
        }
    });
}

// A marked form is read one tick after the swap settles, so the widgets its mount action
// builds, such as a combobox or a token picker, already post their values.
document.addEventListener("htmx:afterSettle", () => window.setTimeout(holdMarkedForms, 0));
document.addEventListener("DOMContentLoaded", () => window.setTimeout(holdMarkedForms, 0));
