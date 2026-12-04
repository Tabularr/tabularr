/**
 * The task types of the schedule and New Preset dialogs, drawn as `partials/kind-picker.php`
 * draws a picker with rows, and the schedule dialog around them.
 */

import {TASK_KEYS} from "./task-keys-fixture.js";

/**
 * @typedef {object} FixtureKind
 * @property {string} key
 * @property {string} name
 * @property {string} icon
 * @property {Array<{key: string, label: string, icon: string}>} tasks
 */

/** Two types of two tasks and one of a single task. @type {FixtureKind[]} */
export const TASK_KINDS = [
    {key: "convert", name: "Convert", icon: "fa-solid fa-rotate", tasks: [
        {key: "convert", label: "Convert", icon: "fa-solid fa-file-video"},
        {key: "remux", label: "Remux", icon: "fa-solid fa-shuffle"},
    ]},
    {key: "edit", name: "Edit", icon: "fa-solid fa-sliders", tasks: [
        {key: TASK_KEYS.editTracks, label: "Edit Tracks", icon: "fa-solid fa-sliders"},
    ]},
    {key: "system", name: "System", icon: "fa-solid fa-server", tasks: [
        {key: "scan", label: "Scan & Update", icon: "fa-solid fa-bolt"},
        {key: "backup", label: "Back Up Database", icon: "fa-solid fa-database"},
    ]},
];

/**
 * @param {{key: string, label: string, icon: string}} task
 * @param {string} kind the type the row names in the search results, or "" on its type's page
 */
function rowHtml(task, kind = "") {
    const found = kind === "" ? "" : ` data-kind="${kind}" data-search="${task.label.toLowerCase()} ${kind}" hidden`;
    return `<button type="button" class="service-row" data-service="${task.key}" data-service-label="${task.label}" data-service-icon="${task.icon}"${found}>${task.label}</button>`;
}

/**
 * The picker's markup.
 * @param {string} id @param {string} title the dialog title every type's page keeps
 * @param {FixtureKind[]} [kinds]
 */
export function taskPickerHtml(id, title, kinds = TASK_KINDS) {
    return `<div class="kind-picker kind-picker--rows" id="${id}" data-kind-picker hidden>
        <div class="kind-picker__page" data-kind-picker-page="">
            <input type="search" data-kind-picker-search>
            <div class="kind-picker__cards">${kinds.map((kind) => `<button type="button" class="kind-card" data-kind="${kind.key}">
                <span class="kind-picker-logo kind-picker-logo--head kind-picker-logo--icon"><i class="${kind.icon}"></i></span>${kind.name}</button>`).join("")}</div>
            <div class="kind-picker__results" data-kind-picker-results data-noun-one="task" data-noun-many="tasks" hidden>
                <p data-kind-picker-found></p>
                ${kinds.flatMap((kind) => kind.tasks.map((task) => rowHtml(task, kind.key))).join("")}
            </div>
        </div>
        ${kinds.map((kind) => `<div class="kind-picker__page" data-kind-picker-page="${kind.key}" data-kind-title="${title}" data-kind-label="${kind.name}" hidden>
            ${kind.tasks.map((task) => rowHtml(task)).join("")}</div>`).join("")}
    </div>`;
}

/**
 * The schedule dialog with its picker, as `partials/settings/schedules/schedule-modal.php`
 * draws it, and the add button of the Schedules page.
 * @param {Array<Record<string, unknown>>} presetOptions the preset field's published options
 */
export function scheduleDialogHtml(presetOptions) {
    return `<button id="add-schedule-btn"></button>
        <div id="schedules-list"></div>
        <div id="schedule-modal" hidden><div class="modal-content">
            <div id="schedule-modal-mark"><span class="modal-title-icon"><i class="fa-solid fa-clock"></i></span></div>
            <h2 id="schedule-modal-title">Add Schedule</h2>
            <p id="schedule-modal-subtitle" hidden></p>
            <button id="close-schedule-modal"></button>
            ${taskPickerHtml("schedule-kind-picker", "Add Schedule")}
            <form id="schedule-form">
                <input type="hidden" id="schedule-edit-id" name="id" value="0">
                <input type="hidden" id="schedule-task-key" name="task_key" value="">
                <div class="field"><input type="text" id="schedule-name" name="schedule_name"></div>
                <div class="field"><div id="schedule-preset-combo" data-combo='${JSON.stringify({options: presetOptions})}'></div></div>
                <ol id="schedule-preset-order"></ol>
                <button type="button" id="schedule-preset-new" disabled></button>
                <button type="button" id="schedule-preset-edit" disabled></button>
                <div class="field"><textarea id="schedule-target-paths"></textarea></div>
                <input type="number" id="schedule-interval-value" value="1">
                <div id="schedule-unit-combo"></div>
                <input type="time" id="schedule-anchor-time" value="03:00">
                <input type="checkbox" id="schedule-enabled"><input type="hidden" id="schedule-enabled-hidden">
            </form>
            <button id="schedule-back" hidden></button>
            <button id="schedule-change-task" hidden></button>
            <span id="schedule-modal-message"></span>
            <button id="cancel-schedule-modal"></button>
            <button id="save-schedule-btn" type="submit" form="schedule-form"></button>
        </div></div>`;
}

/**
 * Chooses a task the way a reader does: its type's card, then its row. A type of one task
 * goes straight to the form.
 * @param {string} pickerId @param {string} taskKey
 */
export function pickTask(pickerId, taskKey) {
    const kind = TASK_KINDS.find((candidate) => candidate.tasks.some((task) => task.key === taskKey));
    /** @type {HTMLElement} */ (document.querySelector(`#${pickerId} .kind-card[data-kind="${kind?.key}"]`)).click();
    const row = /** @type {HTMLElement|null} */ (document.querySelector(`#${pickerId} [data-kind-picker-page="${kind?.key}"] [data-service="${taskKey}"]`));
    if (row && !document.getElementById(pickerId)?.hidden) {
        row.click();
    }
}
