/**
 * The Schedules and System Schedules settings pages: the modal's lifecycle and the per-row kebab actions. It
 * exports `initSchedulesPage`, which the page-init registry calls for both pages.
 *
 * Each schedule row carries a kebab, `.sched-actions-combo`, which is the shared combobox
 * collapsed to an icon, holding Edit, Enable or Disable, Run Now and Delete. Edit opens the
 * add and edit modal, reading `data-sched-*` off the row. Toggle, run and delete post through
 * `htmx.ajax` and swap the re-rendered `#schedules-list` partial back in, and HTMX saves
 * through the modal form's `hx-post`. The modal reads the server-rendered data off the row
 * every time, so no client-side mirror of it can go stale.
 *
 * The Run Interval picks minutes, hours, days, Weekly, or Monthly, and `syncCadenceFields`
 * shows the rows that go with it: the number beside the first three, the weekdays beside
 * Weekly, the day of the month beside Monthly, and the start date beside days.
 * `fillCadenceFields` fills them from a row's `data-sched-*`, which the Backups page's copy
 * of the dialog uses as well.
 *
 * A system schedule can be retimed and no more. Its name, preset and target paths are
 * disabled and hidden while it is edited, and its task cannot change, which matches the
 * controller's `updateSystemCadence` branch.
 *
 * A new schedule opens on the kind picker of `app/kind-picker`, which asks for the task type
 * and then the task, and the form follows with the task in a hidden `task_key`. An edit opens
 * on the form, where Change Task reopens the types and Back there keeps the task.
 *
 * "Add Schedule" is bound by delegation, so it can live outside the list it adds to.
 *
 * Schedules and System Schedules share this module. Each posts which list it shows, so a row
 * action is answered with that list.
 *
 * New Preset and Edit Preset under the preset field open the shared preset editor of
 * `app/task-preset-dialog`. The saved preset joins the field's published option list and is
 * selected, so the dialog never has to reload.
 */

import {setParts} from "app/core";
import {csrfToken} from "app/csrf";
import {closeModal, openModal, setModalMessageEl, wireModalBackdropClose} from "app/settings-editor-core";
import {createComboBox, getCombobox} from "app/combobox";
import {countText} from "app/count-formatter";
import {createKindPicker} from "app/kind-picker";
import {taskKey as roleKey} from "app/dom";
import {confirmDialog} from "app/confirm";
import {gateFormCommit} from "app/dialog-commit";
import {isOwnHtmxRequest} from "app/htmx-origin";
import {registerActions} from "app/actions";
import {requestJson} from "app/json-request";
import {openTaskPresetDialog} from "app/task-preset-dialog";
import {processInside} from "app/live-morph";
import {removesTracksBadgeHtml, syncRemovesTracksNote} from "app/removes-tracks";
import {presetMenuOption} from "app/task-preset-menu";
import {toast} from "app/toast";

registerActions({
    "schedules.new-preset": () => void newSchedulePreset(),
    "schedules.edit-preset": () => void editSchedulePreset(),
});

const elements = {
    modal: /** @type {HTMLElement} */ (document.getElementById("schedule-modal")),
};

/** @type {import('app/kind-picker').KindPicker|null} */
let kindPicker = null;

/** The dialog's state between its pages. */
const dialog = {
    /** The title the dialog keeps on every page, "Add Schedule" or an edit's. */
    title: "Add Schedule",
    /** @type {boolean} */ editing: false,
    /** @type {boolean} */ system: false,
    /** @type {""|"kinds"|"services"} */ picking: "",
    /** The task an edit had when Change Task opened the types, or "". */
    changingFrom: "",
    /** The name the dialog wrote from the last chosen task, which the next choice may replace. */
    prefilledName: "",
    /**
     * An edit's task as its row names it, which the header shows when the picker no longer
     * offers that task, as for a schedule of a task that can no longer run on one.
     */
    rowTaskLabel: "",
};

/** How many times the dialog has opened, which tells a waiting save its dialog is gone. */
let dialogOpens = 0;

/**
 * The dialog's save that has no answer yet: HTMX's own object for the request, and the
 * opening of the dialog that sent it.
 *
 * @type {{request: object, opening: number}|null}
 */
let waitingSave = null;

/**
 * When the page asked for a refresh that has not been sent yet, in ms, or 0 for none. One that
 * old is taken as lost, so a refresh that never leaves the queue cannot stop every later one.
 */
let refreshAskedAt = 0;
const REFRESH_WAIT_LIMIT = 10000;

/** The header's clock as the view renders it, put back on the task types. */
let scheduleMarkHtml = "";

// Opening and populating the modal.

/**
 * Opens the dialog: a new schedule on the task types, and an edit on its form.
 * @param {HTMLElement|null} cardEl  the .sched-row element, or null for a new schedule
 */
export function openScheduleModal(cardEl) {
    const isEdit = cardEl !== null;
    const isSystem = isEdit && /** @type {string} */ (cardEl?.dataset?.schedIsSystem) === "1";
    const ds = cardEl ? cardEl.dataset : {};

    dialogOpens++;
    dialog.title = isEdit ? (isSystem ? "Edit System Schedule" : "Edit Schedule") : "Add Schedule";
    dialog.editing = isEdit;
    dialog.system = isSystem;
    dialog.changingFrom = "";
    dialog.prefilledName = "";
    dialog.rowTaskLabel = ds.schedTaskLabel || "";

    // An id of 0 tells the server to create a user schedule.
    /** @type {HTMLInputElement} */ (document.getElementById("schedule-edit-id")).value = isEdit ? (ds.schedId || "0") : "0";
    /** @type {HTMLInputElement} */ (document.getElementById("schedule-name")).value = ds.schedName || "";
    /** @type {HTMLInputElement} */ (document.getElementById("schedule-target-paths")).value = ds.schedTargetPaths || "";

    taskKeyInput().value = ds.schedTaskKey || "";
    setCombo("schedule-preset-combo", (ds.schedPresetIds || "").split(",").filter((value) => value !== ""));
    setPresetComboMode(ds.schedTaskKey || "", (ds.schedPresetIds || "").split(",").filter((value) => value !== ""));
    fillCadenceFields(ds, {value: "1", time: "03:00"});

    const modeField = document.getElementById("schedule-interval-mode-field");
    const eligible = ds.schedAutomaticEligible === "1";
    if (modeField) { modeField.hidden = !eligible; }
    automaticValue = ds.schedAutomaticValue || ds.schedIntervalValue || "1";
    fixedValue = ds.schedIntervalValue || "1";
    fixedUnit = ds.schedIntervalUnit || "days";
    const derivation = document.getElementById("schedule-automatic-derivation");
    if (derivation) { derivation.textContent = ds.schedAutomaticDerivation || ""; }
    const mode = eligible ? (ds.schedIntervalMode || "fixed") : "fixed";
    setCombo("schedule-interval-mode-combo", mode);
    syncIntervalMode(mode);

    const enabled = isEdit ? ds.schedEnabled === "1" : true;
    /** @type {HTMLInputElement} */ (document.getElementById("schedule-enabled")).checked = enabled;
    /** @type {HTMLInputElement} */ (document.getElementById("schedule-enabled-hidden")).value = enabled ? "1" : "0";

    // A system schedule offers its cadence and its enabled state, so the rest is locked.
    toggleFieldsDisabled(isSystem);

    // Clear the modal's message.
    setModalMessageEl(document.getElementById("schedule-modal-message"), "", "");

    openModal(elements.modal);
    gateFormCommit(/** @type {HTMLFormElement|null} */ (document.getElementById("schedule-form")), isEdit);
    if (isEdit || !kindPicker) {
        kindPicker?.close();
        dialog.picking = "";
        showTaskHeader();
        renderScheduleDialogStep();
    } else {
        kindPicker.open();
    }
}

/** @returns {HTMLInputElement} the hidden input the form posts the task in */
function taskKeyInput() {
    return /** @type {HTMLInputElement} */ (document.getElementById("schedule-task-key"));
}

/**
 * Shows the picker or the form, and the footer that goes with it. Back undoes the last
 * choice: the form of a new schedule returns to its task, a type's tasks to the types, and
 * the types an edit reopened to the form. Change Task stands on a user schedule's edit.
 */
function renderScheduleDialogStep() {
    const picking = dialog.picking !== "";
    /** @type {Array<[string, boolean]>} */
    const visibility = [
        ["schedule-form", !picking],
        ["save-schedule-btn", !picking],
        ["schedule-back", picking
            ? dialog.picking === "services" || dialog.changingFrom !== ""
            : !dialog.editing && kindPicker !== null],
        ["schedule-change-task", !picking && dialog.editing && !dialog.system && kindPicker !== null],
    ];
    visibility.forEach(function ([id, shown]) {
        const element = document.getElementById(id);
        if (element) {
            element.hidden = !shown;
        }
    });
}

/**
 * Writes the dialog's title, the line under it and the mark beside it.
 * @param {string|Array<string>} subtitle the line under the title, or its parts, or "" to hide it
 * @param {Node|null} mark the icon to show in the clock's place, or null for the clock
 */
function showScheduleHeader(subtitle, mark) {
    /** @type {HTMLElement} */ (document.getElementById("schedule-modal-title")).textContent = dialog.title;
    const line = document.getElementById("schedule-modal-subtitle");
    if (line) {
        setParts(line, Array.isArray(subtitle) ? subtitle : [subtitle]);
        line.hidden = (Array.isArray(subtitle) ? subtitle.join("") : subtitle) === "";
    }
    const holder = document.getElementById("schedule-modal-mark");
    if (!holder) {
        return;
    }
    if (mark) {
        holder.replaceChildren(mark);
    } else {
        holder.innerHTML = scheduleMarkHtml;
    }
}

/**
 * The chosen task's icon on the accent square, at the header's size.
 * @param {HTMLElement} tile the task's row
 * @returns {HTMLElement}
 */
function taskMark(tile) {
    const mark = document.createElement("span");
    mark.className = "kind-picker-logo kind-picker-logo--head kind-picker-logo--icon";
    mark.setAttribute("aria-hidden", "true");
    const icon = document.createElement("i");
    icon.className = tile.dataset.serviceIcon || "";
    mark.appendChild(icon);
    return mark;
}

/** Writes the header for the form: the task's icon, and the task and its type under the title. */
function showTaskHeader() {
    const choice = kindPicker?.choiceFor(selectedTaskKey()) || null;
    if (!choice) {
        showScheduleHeader(dialog.editing ? dialog.rowTaskLabel : "", null);
        return;
    }
    showScheduleHeader([choice.label, choice.kindLabel], taskMark(choice.tile));
}

/**
 * Follows the kind picker's pages: the clock on the types, and a type's icon, name and count
 * on its tasks. An edit's types say which task Back keeps.
 * @param {import('app/kind-picker').KindPickerPage} page
 */
function followKindPickerPage(page) {
    if (page.page === "done") {
        return;
    }
    dialog.picking = page.page;
    if (page.page === "services") {
        const logo = document.querySelector(`#schedule-kind-picker .kind-card[data-kind="${CSS.escape(page.kind)}"] .kind-picker-logo`);
        showScheduleHeader([page.kindLabel, countText(page.count, "task", "tasks")], logo ? logo.cloneNode(true) : null);
    } else if (dialog.changingFrom !== "") {
        const label = kindPicker?.choiceFor(dialog.changingFrom)?.label || dialog.rowTaskLabel || dialog.changingFrom;
        showScheduleHeader("Choose the new task. Back keeps " + label + ".", null);
    } else {
        showScheduleHeader("", null);
    }
    setModalMessageEl(document.getElementById("schedule-modal-message"), "", "");
    renderScheduleDialogStep();
}

/**
 * Opens the form on the task the kind picker chose. A new schedule's name starts as the
 * task's name unless the user typed one, and is selected so typing replaces it. An edit
 * keeps its name.
 * @param {import('app/kind-picker').KindPickerChoice} choice
 */
function chooseTask(choice) {
    taskKeyInput().value = choice.service;
    dialog.picking = "";
    dialog.changingFrom = "";
    const name = /** @type {HTMLInputElement} */ (document.getElementById("schedule-name"));
    if (!dialog.editing && (name.value.trim() === "" || name.value === dialog.prefilledName)) {
        name.value = choice.label;
        dialog.prefilledName = choice.label;
    }
    setPresetComboMode(choice.service, undefined);
    showTaskHeader();
    renderScheduleDialogStep();
    name.focus();
    if (!dialog.editing) {
        name.select();
    }
}

/** Opens the types on a user schedule's edit, keeping the task until another is chosen. */
function changeTask() {
    dialog.changingFrom = selectedTaskKey();
    kindPicker?.open();
}

/** Back on the footer: the form or a picker page undoes its last choice. */
function scheduleBack() {
    if (dialog.picking === "kinds" && dialog.changingFrom !== "") {
        kindPicker?.close();
        dialog.picking = "";
        dialog.changingFrom = "";
        showTaskHeader();
        renderScheduleDialogStep();
        document.getElementById("schedule-name")?.focus();
        return;
    }
    kindPicker?.back();
}

let automaticValue = "1";
let fixedValue = "1";
let fixedUnit = "days";
let currentIntervalMode = "fixed";

/** Disables the derived cadence while leaving its reference time editable. */
export function syncIntervalMode(mode) {
    const automatic = mode === "automatic";
    const input = /** @type {HTMLInputElement|null} */ (document.getElementById("schedule-interval-value"));
    const unit = getCombobox("schedule-unit-combo");
    if (input && automatic && currentIntervalMode !== "automatic") {
        fixedValue = input.value;
        fixedUnit = String(unit?.getValue() || "days");
    }
    if (input) {
        input.disabled = automatic;
        input.value = automatic ? automaticValue : fixedValue;
    }
    unit?.setValue(automatic ? "days" : fixedUnit, true);
    unit?.setDisabled(automatic);
    const derivation = document.getElementById("schedule-automatic-derivation");
    if (derivation) { derivation.hidden = !automatic; }
    currentIntervalMode = String(mode);
    syncIntervalFloor(automatic ? "days" : fixedUnit);
    syncCadenceFields(automatic ? "days" : fixedUnit);
}

/** The units whose runs fall on named days, which take no number. */
const CALENDAR_UNITS = ["weeks", "months"];

/**
 * Shows the rows that go with the chosen unit: the number for minutes, hours, and days, the
 * weekdays for Weekly, the day of the month for Monthly, and the start date for days.
 *
 * @param {string|string[]} unit the unit currently selected
 */
export function syncCadenceFields(unit) {
    const chosen = String(unit);
    const calendar = CALENDAR_UNITS.includes(chosen);
    const number = document.getElementById("schedule-interval-value");
    if (number) { number.hidden = calendar; }
    /** @type {Array<[string, boolean]>} */
    const rows = [
        ["schedule-weekdays-field", chosen === "weeks"],
        ["schedule-month-day-field", chosen === "months"],
        ["schedule-start-date-field", chosen === "days"],
    ];
    rows.forEach(function ([id, shown]) {
        const row = document.getElementById(id);
        if (row) { row.hidden = !shown; }
    });
}

/**
 * Fills the interval, unit, weekdays, day of the month, start date, and time from a row's
 * `data-sched-*`, with `fallback` for a new schedule. A weekly schedule with no weekday
 * stored, which a new one is, starts on Monday.
 *
 * @param {DOMStringMap|Record<string, string|undefined>} ds the row's dataset
 * @param {{value: string, time: string}} fallback the interval and time of a new schedule
 */
export function fillCadenceFields(ds, fallback) {
    const unit = ds.schedIntervalUnit || "days";
    getCombobox("schedule-unit-combo")?.setValue(unit, true);
    syncIntervalFloor(unit);
    const number = /** @type {HTMLInputElement|null} */ (document.getElementById("schedule-interval-value"));
    if (number) { number.value = ds.schedIntervalValue || fallback.value; }
    const time = /** @type {HTMLInputElement|null} */ (document.getElementById("schedule-anchor-time"));
    if (time) { time.value = ds.schedAnchorTime || fallback.time; }

    // A choice the row does not hold yet starts on the day of its next run, so a Monday
    // schedule switched to a number of days, or to Automatic, keeps running on Mondays.
    const nextDate = ds.schedNextDate || "";
    const runDays = ds.schedRunDays || "";
    const weekdays = unit === "weeks" && runDays !== "" ? runDays.split(",") : [isoWeekday(nextDate)];
    document.querySelectorAll("#schedule-weekdays-field input[name='run_weekdays[]']").forEach(function (box) {
        if (box instanceof HTMLInputElement) { box.checked = weekdays.includes(box.value); }
    });
    getCombobox("schedule-month-day-combo")?.setValue(unit === "months" && runDays !== "" ? runDays : "1", true);

    const start = /** @type {HTMLInputElement|null} */ (document.getElementById("schedule-start-date"));
    if (start) { start.value = ds.schedStartDate || nextDate || start.dataset.today || ""; }
    syncCadenceFields(unit);
}

/**
 * The ISO weekday of a `YYYY-MM-DD` date, from "1" for Monday to "7" for Sunday, or "1" when
 * there is no date. The date is read as a calendar date, so no time zone moves it.
 *
 * @param {string} date
 * @returns {string}
 */
function isoWeekday(date) {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date);
    if (!match) {
        return "1";
    }
    const day = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]))).getUTCDay();
    return String(day === 0 ? 7 : day);
}

/**
 * Hold the interval input's `min` at the configured floor.
 *
 * The floor is a number of minutes, so it bounds a minutes cadence alone. One hour and
 * one day are both above any value the setting accepts. The input carries the floor as
 * `data-minimum-interval-minutes`, written by whichever page rendered the shared modal.
 * This is the field's affordance and not the enforcement, which is ScheduleController's
 * whatever the browser sent. Settings → Backups opens the same modal through
 * settings-database.js, which is what the export serves.
 *
 * @param {string|string[]} unit the unit currently selected
 */
export function syncIntervalFloor(unit) {
    const input = /** @type {HTMLInputElement|null} */ (document.getElementById("schedule-interval-value"));
    if (!input) {
        return;
    }
    let floor = Number(input.dataset.minimumIntervalMinutes || "1");
    if (!Number.isFinite(floor) || floor < 1) {
        floor = 1;
    }
    input.min = String(String(unit) === "minutes" ? floor : 1);
}

/**
 * Sets a combobox's value by its container id, where the instance is ready.
 * @param {string} containerId
 * @param {string|string[]} value
 */
function setCombo(containerId, value) {
    const cb = getCombobox(containerId);
    if (cb) {
        cb.setValue(value, true);
    }
}

/**
 * Rebuilds the preset selector when the selected task changes. Edit Tracks keeps the
 * reader's order, and every other task stays a single select.
 * @param {string} taskKey
 * @param {string[]|undefined} preferredValues
 */
function setPresetComboMode(taskKey, preferredValues) {
    const container = document.getElementById("schedule-preset-combo");
    if (!container) {
        return;
    }
    const current = getCombobox("schedule-preset-combo")?.getValue() ?? [];
    let values = preferredValues ?? (Array.isArray(current) ? current : [String(current || "")]);
    const multiSelect = taskKey !== "" && taskKey === roleKey("editTracks");
    const raw = container.getAttribute("data-combo") || "{}";
    let cfg;
    try {
        cfg = JSON.parse(raw);
    } catch {
        return;
    }
    getCombobox("schedule-preset-combo")?.destroy();
    container.innerHTML = "";
    const filteredOptions = (cfg.options || []).filter(/** @param {*} option */ function (option) {
        return !taskKey || option.value === "0" || String(option.taskKey || "") === taskKey;
    });
    const allowed = new Set(filteredOptions.map(/** @param {*} option */ function (option) { return String(option.value); }));
    values = values.filter(function (value) { return allowed.has(String(value)); });
    const presetCombo = createComboBox({
        container,
        options: filteredOptions,
        selectedValue: multiSelect ? values : (values[0] || ""),
        name: "preset_ids[]",
        multiSelect,
        clearValue: multiSelect ? "0" : "",
        registryId: "schedule-preset-combo",
    });
    presetCombo.subscribe(syncPresetOrder);
    presetCombo.subscribe(syncPresetButtons);
    syncPresetOrder();
    syncPresetButtons();
}

/** The preset ids the field holds, without the Task Defaults entry. @returns {string[]} */
function selectedPresetIds() {
    const value = getCombobox("schedule-preset-combo")?.getValue() ?? [];
    return (Array.isArray(value) ? value : [String(value || "")]).filter((id) => id !== "" && id !== "0");
}

/** The task the dialog schedules, or "" while none is chosen. */
function selectedTaskKey() {
    return taskKeyInput()?.value || "";
}

/** New Preset needs a task, and Edit Preset exactly one selected preset. */
export function syncPresetButtons() {
    const newButton = /** @type {HTMLButtonElement|null} */ (document.getElementById("schedule-preset-new"));
    const editButton = /** @type {HTMLButtonElement|null} */ (document.getElementById("schedule-preset-edit"));
    if (newButton) {
        newButton.disabled = selectedTaskKey() === "";
    }
    if (editButton) {
        editButton.disabled = selectedTaskKey() === "" || selectedPresetIds().length !== 1;
    }
}

/**
 * Writes a saved preset into the field's published option list, named as the server names
 * it, and rebuilds the field with `values` selected.
 * @param {string} taskKey @param {number} presetId @param {string[]} values
 * @returns {Promise<void>}
 */
async function publishSavedPreset(taskKey, presetId, values) {
    const container = document.getElementById("schedule-preset-combo");
    const response = await requestJson("/ui/tasks/presets?task_key=" + encodeURIComponent(taskKey));
    const preset = response.ok && Array.isArray(response.data?.data?.presets)
        ? response.data.data.presets.find((/** @type {{id: number}} */ item) => Number(item.id) === presetId)
        : null;
    if (!container || !preset) {
        toast.error(response.message || "The saved preset could not be shown here. Reload the page to choose it.");
        return;
    }
    let cfg;
    try {
        cfg = JSON.parse(container.getAttribute("data-combo") || "{}");
    } catch {
        cfg = {};
    }
    const taskLabel = kindPicker?.choiceFor(taskKey)?.label || taskKey;
    const option = {...presetMenuOption(preset, `${preset.preset_name} (${taskLabel})`), taskKey};
    const options = Array.isArray(cfg.options) ? cfg.options : [];
    const index = options.findIndex((/** @type {{value: string}} */ item) => String(item.value) === option.value);
    if (index === -1) {
        options.push(option);
    } else {
        options[index] = option;
    }
    container.setAttribute("data-combo", JSON.stringify({...cfg, options}));
    setPresetComboMode(taskKey, values);
}

/** Opens the preset editor for a new preset of the chosen task and selects what it saves. */
export async function newSchedulePreset() {
    const taskKey = selectedTaskKey();
    if (taskKey === "") {
        return;
    }
    const savedId = await openTaskPresetDialog(taskKey);
    if (savedId === undefined) {
        return;
    }
    // Edit Tracks applies several presets in order, so a new one joins the end of the list.
    const values = taskKey === roleKey("editTracks") ? [...selectedPresetIds(), String(savedId)] : [String(savedId)];
    await publishSavedPreset(taskKey, savedId, values);
}

/** Opens the preset editor for the one selected preset and keeps it selected under its new name. */
export async function editSchedulePreset() {
    const taskKey = selectedTaskKey();
    const ids = selectedPresetIds();
    if (taskKey === "" || ids.length !== 1) {
        return;
    }
    const savedId = await openTaskPresetDialog(taskKey, ids[0]);
    if (savedId === undefined) {
        return;
    }
    await publishSavedPreset(taskKey, savedId, ids.map((id) => (id === ids[0] ? String(savedId) : id)));
}

function syncPresetOrder() {
    const list = document.getElementById("schedule-preset-order");
    const combo = getCombobox("schedule-preset-combo");
    if (!list || !combo) {
        return;
    }
    const raw = document.getElementById("schedule-preset-combo")?.getAttribute("data-combo") || "{}";
    let cfg;
    try { cfg = JSON.parse(raw); } catch { cfg = {}; }
    syncRemovesTracksNote(document.getElementById("schedule-removes-tracks"), cfg.options || [], selectedPresetIds());
    const labels = /** @type {Record<string, string>} */ ({});
    const badges = /** @type {Record<string, string>} */ ({});
    (cfg.options || []).forEach(/** @param {*} option */ function (option) { badges[String(option.value)] = String(option.badge || ""); });
    (cfg.options || []).forEach(/** @param {*} option */ function (option) { labels[String(option.value)] = String(option.label || option.value); });
    let values = combo.getValue();
    values = Array.isArray(values) ? values : (values ? [String(values)] : []);
    const listEl2 = /** @type {HTMLElement} */ (list);
    listEl2.replaceChildren();
    // The order is Edit Tracks' precedence, so a single-preset task shows no list.
    listEl2.hidden = values.length === 0 || selectedTaskKey() !== roleKey("editTracks");
    values.forEach(function (value) {
        const item = document.createElement("li");
        item.draggable = true;
        item.dataset.presetId = String(value);
        item.textContent = labels[String(value)] || String(value);
        if (badges[String(value)]) {
            item.insertAdjacentHTML("beforeend", " " + removesTracksBadgeHtml());
        }
        listEl2.appendChild(item);
    });
}

/**
 * Disables and mutes the identity fields a system schedule cannot change.
 * @param {boolean} disabled
 */
function toggleFieldsDisabled(disabled) {
    const ids = ["schedule-name", "schedule-preset-combo", "schedule-target-paths"];
    ids.forEach(function (id) {
        const el = document.getElementById(id);
        if (!el) {
            return;
        }
        if (el.tagName === "INPUT" || el.tagName === "TEXTAREA") {
            /** @type {HTMLInputElement} */ (el).disabled = disabled;
        } else {
            // A combobox container disables its instance where there is one, and otherwise
            // toggles a class.
            const cb = getCombobox(id);
            if (cb) {
                cb.setDisabled(disabled);
            }
            el.classList.toggle("is-locked", disabled);
        }
        const group = el.closest(".field");
        if (group) {
            /** @type {HTMLElement} */ (group).style.display = disabled ? "none" : "";
        }
    });
}

/**
 * Keeps the dialog's save to one request that belongs to the dialog on screen.
 *
 * A save waits in the list's queue behind a refresh, and nothing shows while it waits. Save
 * pressed again then is the same save, so it is dropped, where a second request would add a
 * second schedule. A save still waiting when its dialog closed is withdrawn as HTMX is about
 * to send it, because HTMX reads the form only then, and by then the form may show another
 * schedule. A dialog opened again sends its own save.
 *
 * HTMX names one request by its `etc` object in every event. It fires `htmx:confirm` when a
 * request is asked for, and again when the request leaves the queue. A press is dropped
 * there, before it joins the queue. A waiting save is withdrawn at `htmx:beforeRequest`, the
 * one refusal after which HTMX goes on to the next request in the queue.
 *
 * @param {HTMLFormElement} form
 */
function keepOneSaveOfTheOpenDialog(form) {
    /** @type {WeakSet<object>} The waiting saves of a dialog that closed. */
    const withdrawn = new WeakSet();
    const waitsForThisDialog = () => waitingSave !== null && waitingSave.opening === dialogOpens && !elements.modal.hidden;
    /** @param {Event} event @returns {object|null} the form's own request, or null for another element's */
    const ownRequest = function (event) {
        const request = /** @type {CustomEvent} */ (event).detail?.etc;
        return isOwnHtmxRequest(form, event) && typeof request === "object" && request !== null ? request : null;
    };

    form.addEventListener("htmx:confirm", function (event) {
        const request = ownRequest(event);
        if (request === null || request === waitingSave?.request || withdrawn.has(request)) {
            return;
        }
        if (waitsForThisDialog()) {
            event.preventDefault();
            return;
        }
        if (waitingSave !== null) {
            withdrawn.add(waitingSave.request);
        }
        waitingSave = {request, opening: dialogOpens};
    });
    form.addEventListener("htmx:beforeRequest", function (event) {
        const request = ownRequest(event);
        if (request === null) {
            return;
        }
        if (request === waitingSave?.request && !waitsForThisDialog()) {
            withdrawn.add(request);
            waitingSave = null;
        }
        if (withdrawn.has(request)) {
            event.preventDefault();
        }
    });
    // A save the server refused for a stale token is sent again by app/csrf-recovery, which
    // keeps the refusal from this listener, so the save still counts as waiting.
    ["htmx:afterRequest", "htmx:validation:halted"].forEach(function (type) {
        form.addEventListener(type, function (event) {
            const request = /** @type {CustomEvent} */ (event).detail?.etc;
            if (isOwnHtmxRequest(form, event) && (request === undefined || request === waitingSave?.request)) {
                waitingSave = null;
            }
        });
    });
}

// The row kebab, which is the per-row action menu.

/**
 * Posts a schedule action through `htmx.ajax` and lets the response render
 * `#schedules-list` again, which is the swap every mutation endpoint targets.
 *
 * The list sends it, so its `hx-sync` queues the action behind a refresh already on its way, and
 * that refresh, read before the action, cannot land after the action's own answer.
 * @param {string} endpoint
 * @param {Record<string, string>} values
 * @returns {void}
 */
function postScheduleAction(endpoint, values) {
    const list = document.getElementById("schedules-list");
    if (!list || !window.htmx || typeof window.htmx.ajax !== "function") {
        return;
    }
    /** @type {any} */ (window.htmx).ajax("POST", endpoint, {
        source: list,
        target: list,
        swap: "innerHTML",
        values: Object.assign({_csrf: csrfToken(), list: list.dataset.scheduleList || "user"}, values),
    });
}

/**
 * Maps a kebab option value to its action. Edit opens the modal, toggle and run post to the
 * controller, and delete confirms first with the danger variant.
 * @param {HTMLElement} rowEl  the .sched-row carrying the data-sched-* attributes
 * @param {string} action
 * @param {string} comboId    the registry id of the kebab, reset after each action
 * @returns {Promise<void>}
 */
async function handleSchedAction(rowEl, action, comboId) {
    const id = rowEl.dataset.schedId || "";
    const name = rowEl.dataset.schedName || "";
    const enabled = rowEl.dataset.schedEnabled === "1";

    switch (action) {
        case "edit":
            openScheduleModal(rowEl);
            break;
        case "toggle":
            postScheduleAction("/settings/schedules/toggle", {id: id, enabled: enabled ? "0" : "1"});
            break;
        case "run":
            postScheduleAction("/settings/schedules/run-now", {id: id});
            break;
        case "delete":
            if (!await confirmDialog({
                title: "Delete Schedule",
                message: "This deletes the schedule \u201C" + name + "\u201D. Runs it already started keep their results.",
                variant: "danger",
                okLabel: "Delete",
            })) {
                break;
            }
            postScheduleAction("/settings/schedules/delete", {id: id});
            break;
        default:
            return;
    }

    // Reset the trigger to its icon state, so it shows no selection after firing.
    const cb = getCombobox(comboId);
    if (cb) {
        cb.setValue("", true);
    }
}

/**
 * Creates a combobox inside `root` for every unprocessed `.sched-actions-combo`. It mirrors
 * `initActionMenus` in settings-libraries.js, and the `.combo-initialized` guard stops a
 * second creation after an HTMX re-render.
 * @param {HTMLElement} root
 */
function _initComboboxes(root) {
    root.querySelectorAll(".sched-actions-combo:not(.combo-initialized)").forEach(function (el) {
        el.classList.add("combo-initialized");
        const container = /** @type {HTMLElement} */ (el);

        const raw = container.getAttribute("data-sched-combo") || "{}";
        /** @type {{options?: Array<{value: string, label: string}>, ariaLabel?: string, icon?: string, placeholder?: string, closeOnSelect?: boolean, checkmark?: boolean, separators?: string[]}} */
        let cfg;
        try {
            cfg = JSON.parse(raw);
        } catch {
            return;
        }
        if (!cfg.options) {
            return;
        }

        const rowEl = /** @type {HTMLElement | null} */ (container.closest(".sched-row"));
        if (!rowEl) {
            return;
        }
        createComboBox({
            container: container,
            options: cfg.options || [],
            selectedValue: "",
            icon: cfg.icon || "",
            placeholder: cfg.placeholder || "",
            // The server names the menu after its schedule in the configuration, so a rename
            // changes the configuration and app/live-morph builds the kebab again.
            ariaLabel: cfg.ariaLabel || "Actions",
            closeOnSelect: true,
            checkmark: false,
            className: "combobox--icon-menu combobox--icon-menu-quiet combobox--sm",
            separators: cfg.separators || [],
            registryId: container.id || undefined,
            onChange: function (value) {
                if (!rowEl) { return; }
                void handleSchedAction(rowEl, String(value), container.id || "");
            },
        });
    });
}

// Event wiring.

export function initSchedulesPage() {
    const listEl = document.getElementById("schedules-list");

    scheduleMarkHtml = document.getElementById("schedule-modal-mark")?.innerHTML ?? "";
    const pickerRoot = document.getElementById("schedule-kind-picker");
    kindPicker = pickerRoot ? createKindPicker(pickerRoot, {onChoose: chooseTask, onPage: followKindPickerPage}) : null;
    document.getElementById("schedule-back")?.addEventListener("click", scheduleBack);
    document.getElementById("schedule-change-task")?.addEventListener("click", changeTask);
    getCombobox("schedule-preset-combo")?.subscribe(syncPresetOrder);
    getCombobox("schedule-unit-combo")?.subscribe(syncIntervalFloor);
    getCombobox("schedule-unit-combo")?.subscribe(syncCadenceFields);
    getCombobox("schedule-interval-mode-combo")?.subscribe(syncIntervalMode);
    const presetOrder = document.getElementById("schedule-preset-order");
    presetOrder?.addEventListener("dragover", function (event) { event.preventDefault(); });
    presetOrder?.addEventListener("drop", function (event) {
        event.preventDefault();
        const target = event.target instanceof Element ? event.target.closest("li") : null;
        const id = event.dataTransfer?.getData("text/plain") || "";
        if (!target || !id) { return; }
        let values = Array.from(/** @type {HTMLElement} */ (presetOrder).children).map(/** @param {Element} item */ function (item) { return (/** @type {HTMLElement} */ (item)).dataset.presetId || ""; });
        if (values.indexOf(id) === -1 || values.indexOf((/** @type {HTMLElement} */ (target)).dataset.presetId || "") === -1) { return; }
        values = values.filter(function (value) { return value !== id; });
        const targetIndex = values.indexOf((/** @type {HTMLElement} */ (target)).dataset.presetId || "");
        values.splice(targetIndex < 0 ? values.length : targetIndex, 0, id);
        getCombobox("schedule-preset-combo")?.setValue(values, true);
        syncPresetOrder();
    });
    presetOrder?.addEventListener("dragstart", function (event) {
        const item = event.target instanceof Element ? event.target.closest("li") : null;
        if (item && event.dataTransfer) { event.dataTransfer.setData("text/plain", item.dataset.presetId || ""); }
    });

    // The row kebabs are built once here and again after every HTMX re-render of
    // #schedules-list. The .combo-initialized guard inside _initComboboxes stops a second
    // creation.
    if (listEl) {
        const scheduleList = listEl;
        _initComboboxes(scheduleList);

        /**
         * Initializes the kebabs again after HTMX replaces #schedules-list. The target
         * arrives as event.target, or as event.detail.target or event.detail.elt.
         * @param {Event} event
         */
        function initSchedulesAfterHtmx(event) {
            const htmxEvent = /** @type {{target?: EventTarget|null, detail?: {target?: EventTarget|null, elt?: EventTarget|null}}} */ (/** @type {unknown} */ (event));
            const target = htmxEvent.target || htmxEvent.detail?.target || htmxEvent.detail?.elt;
            if (target !== scheduleList && !(target instanceof Element && scheduleList.contains(target))) {
                return;
            }
            processInside(scheduleList);
            _initComboboxes(scheduleList);
        }

        (/** @type {HTMLElement} */ (document.body)).addEventListener("htmx:afterSwap", initSchedulesAfterHtmx);
        (/** @type {HTMLElement} */ (document.body)).addEventListener("htmx:afterSettle", initSchedulesAfterHtmx);
        (/** @type {HTMLElement} */ (document.body)).addEventListener("htmx:load", initSchedulesAfterHtmx);

        // A kebab open over the schedule list is closed by app/combobox's swap guard when
        // the list holding it is replaced. That guard is scoped to the swap target, so an
        // unrelated live region cannot reach across and shut it.
    }

    (/** @type {HTMLElement} */ (document.body)).addEventListener("click", function (event) {
        const target = event.target instanceof Element ? event.target.closest("#add-schedule-btn") : null;
        if (target) {
            openScheduleModal(null);
        }
    });

    const closeBtn = document.getElementById("close-schedule-modal");
    if (closeBtn) {
        closeBtn.addEventListener("click", function () {
            closeModal(elements.modal);
        });
    }

    const cancelBtn = document.getElementById("cancel-schedule-modal");
    if (cancelBtn) {
        cancelBtn.addEventListener("click", function () {
            closeModal(elements.modal);
        });
    }

    wireModalBackdropClose(elements.modal, function () {
        closeModal(elements.modal);
    });

    const form = document.getElementById("schedule-form");
    if (form instanceof HTMLFormElement && form.getAttribute("hx-sync")) {
        keepOneSaveOfTheOpenDialog(form);
    }

    installScheduleListRefresh();
}

/**
 * The last lifecycle bucket seen per job, which is what refreshes the schedule list.
 *
 * The list refreshes on a lifecycle change rather than on a progress tick. A running task
 * publishes `task-progress-event` several times a second, and a percent does not change a
 * schedule row, while a fired schedule's Last Run and Next Run change around its job's start
 * and end. `app/live-morph` patches each refresh in place, so a refresh that changed no row
 * redraws nothing and an open row menu stays open.
 *
 * The list sends one request at a time and queues the rest. While a refresh waits in that
 * queue, a further job's change asks for no second one, because the waiting refresh reads the
 * list after both changes. A row action would otherwise wait behind one refresh for each job
 * that started or ended.
 *
 * @type {Record<string, string>}
 */
const lastScheduleJobBucket = {};
let scheduleRefreshInstalled = false;

function installScheduleListRefresh() {
    if (scheduleRefreshInstalled) {
        return;
    }
    scheduleRefreshInstalled = true;
    // The waiting refresh goes out. `htmx:beforeRequest` fires as HTMX sends a request, at once
    // for one that did not have to wait.
    document.addEventListener("htmx:beforeRequest", function (event) {
        const sender = /** @type {CustomEvent} */ (event).detail?.elt;
        const verb = String(/** @type {CustomEvent} */ (event).detail?.requestConfig?.verb || "");
        if (sender instanceof Element && sender.id === "schedules-list" && verb === "get") {
            refreshAskedAt = 0;
        }
    });
    window.addEventListener("task-progress-event", function (event) {
        const raw = event instanceof CustomEvent ? event.detail : null;
        let parsed = null;
        if (typeof raw === "string") {
            try {
                parsed = JSON.parse(raw);
            } catch {
                return;
            }
        } else if (raw && typeof raw === "object") {
            parsed = raw;
        }
        if (!parsed) {
            return;
        }
        const jobId = String(parsed.task_job_id || parsed.job_id || "");
        const status = String(parsed.status || "").toLowerCase();
        if (jobId === "" || status === "") {
            return;
        }
        const bucket = scheduleJobBucket(status);
        if (bucket === "") {
            return;
        }
        if (lastScheduleJobBucket[jobId] === bucket) {
            return;
        }
        lastScheduleJobBucket[jobId] = bucket;
        const list = document.getElementById("schedules-list");
        const refreshWaits = refreshAskedAt !== 0 && Date.now() - refreshAskedAt < REFRESH_WAIT_LIMIT;
        if (list && window.htmx && typeof window.htmx.trigger === "function" && !refreshWaits) {
            refreshAskedAt = Date.now();
            window.htmx.trigger(list, "schedule-list-refresh");
        }
    });
    // A run that started or ended while live updates were down sent its update to nobody, so
    // the list is read once more.
    document.body.addEventListener("live-updates-opened", function () {
        const list = document.getElementById("schedules-list");
        const refreshWaits = refreshAskedAt !== 0 && Date.now() - refreshAskedAt < REFRESH_WAIT_LIMIT;
        if (list && window.htmx && typeof window.htmx.trigger === "function" && !refreshWaits) {
            refreshAskedAt = Date.now();
            window.htmx.trigger(list, "schedule-list-refresh");
        }
    });
}

/**
 * @param {string} status
 * @returns {string} "active", the terminal status, or "" for anything that is not a job lifecycle
 */
function scheduleJobBucket(status) {
    if (status === "queued" || status === "starting" || status === "running" || status === "cancel_requested") {
        return "active";
    }
    if (status === "completed" || status === "completed_with_errors" || status === "failed" || status === "canceled") {
        return status;
    }
    return "";
}
