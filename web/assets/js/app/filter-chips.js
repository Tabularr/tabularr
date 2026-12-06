import {iconHtml} from "app/icons";
import {getTempFilterRules, describeTempFilterRule} from "app/temp-filter";
import {valueTitleHtml} from "app/value-title";
import {nameHtml} from "app/core";

/**
 * The one renderer for the active-filter chips, whose markup is `.path-nav-chip--filter`.
 *
 * Two surfaces show the same chips: the path-nav breadcrumb bar in path-nav.js and the
 * no-matches table overlay in table-layout.js. The chip HTML and the temporary filter's chip
 * descriptor live here, so the two cannot drift apart.
 *
 * A chip is `{key, value, clearAction, editAction?}`, where `key` is the muted part naming
 * the filter, such as "Library: ", and `value` the accent-colored part naming the choice,
 * such as "Movies". The document-level delegation in path-nav.js dispatches both actions
 * through `data-action`.
 */

/**
 * `alwaysShow` marks a filter whose chip is its only indicator, so hiding it would leave an
 * active filter with nothing on screen to explain or undo it. Such a chip ignores the
 * `path_nav.show_filter_chips` preference, while the search, preset and library chips honor
 * it, because each of those filters is also visible in its own control.
 *
 * @typedef {{key: string, value: string, clearAction: string, editAction?: string, alwaysShow?: boolean}} FilterChip
 */

const TEMP_FILTER_CLEAR_ACTION = "path-nav-clear-temp-filter";
const TEMP_FILTER_EDIT_ACTION = "path-nav-edit-temp-filter";
const TASK_RESULTS_CLEAR_ACTION = "path-nav-clear-task-results";
const ADDITIONAL_FILES_CLEAR_ACTION = "path-nav-clear-additional-files";

/**
 * @param {string} s
 * @returns {string}
 */
function esc(s) {
    return String(s).replace(/&/g, "&amp;").replace(/"/g, "&quot;").replace(/</g, "&lt;");
}

/**
 * Renders one filter chip.
 *
 * The chip is a <div> with an inert body and one <button> per action. Clearing happens
 * through the close button on every chip and the body only reads, so identical-looking chip
 * text carries one meaning rather than three, one of them destructive.
 *
 * @param {FilterChip} chip
 * @returns {string}
 */
export function buildFilterChipHtml(chip) {
    const key = String(chip.key || "");
    const value = String(chip.value || "");
    // The tail of a long value sits under the revealed actions, so the full text survives
    // somewhere the pointer can reach.
    const full = (key + value).trim();
    const label = `<span class="path-nav-chip-label path-nav-chip-label--no-nav"${valueTitleHtml(full)}>`
        + (key !== "" ? `<span class="path-nav-chip-filter-key">${esc(key)}</span>` : "")
        + `<span class="path-nav-chip-filter-val">${nameHtml(value)}</span>`
        + "</span>";

    const editable = Boolean(chip.editAction);
    return `<div class="path-nav-chip path-nav-chip--filter${editable ? " path-nav-chip--filter-editable" : ""}">`
        + label
        + (editable
            ? `<button type="button" class="path-nav-chip-edit-filter" data-action="${esc(String(chip.editAction))}"`
              + ` data-tooltip="Edit filter" aria-label="Edit filter ${esc(full)}">${iconHtml("edit-item")}</button>`
            : "")
        + `<button type="button" class="path-nav-chip-clear-filter" data-action="${esc(chip.clearAction)}"`
        + ` data-tooltip="Clear filter" aria-label="Clear filter ${esc(full)}">${iconHtml("remove-item")}</button>`
        + "</div>";
}

/**
 * Returns the media table's task-results view as a chip.
 *
 * The view scopes the table to one job's output, which makes it a filter and gives it a chip
 * rather than a pill of its own in the path-nav button cluster, whose variable width moved
 * the four icon buttons by up to 510 px.
 *
 * The job's display name sits on the hidden control as `data-task-label`, written when the
 * view is entered. On a page load restored from the URL there is no name yet, so the chip
 * falls back to the job number.
 *
 * @returns {FilterChip[]} empty when the table is not in a task-results view.
 */
export function taskResultsChips() {
    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("task-result-job-id"));
    const jobId = String(input?.value || "").trim();
    if (jobId === "") {
        return [];
    }
    const name = String(input?.dataset.taskLabel || "").trim();
    return [{
        key: "Results: ",
        value: name !== "" ? `${name} #${jobId}` : `Job #${jobId}`,
        clearAction: TASK_RESULTS_CLEAR_ACTION,
        alwaysShow: true,
    }];
}

/**
 * Returns the active temporary filter as chips, one per rule, so a temporary filter with
 * several rules, as the `und` language link sends, reads as separate chips rather than one
 * run-on label.
 *
 * @returns {FilterChip[]} empty when no temporary filter is active.
 */
export function tempFilterChips() {
    return getTempFilterRules()
        .map((rule) => describeTempFilterRule(rule))
        .filter((d) => d.value !== "")
        .map((d) => ({
            key: d.key,
            value: d.value,
            clearAction: TEMP_FILTER_CLEAR_ACTION,
            editAction: TEMP_FILTER_EDIT_ACTION,
            alwaysShow: true,
        }));
}

/**
 * Names the additional files shown alongside matches, using the Also Show menu labels.
 * @type {Record<string, string>}
 */
const ADDITIONAL_FILES_NAMES = {folder: "Files in the Same Folder", title: "Files for the Same Title"};

/**
 * Returns the Also Show mode as a chip while it shows files around the matches.
 *
 * The menu that sets it is an icon, so the chip is where the mode is named. It shows only
 * while a filter narrows the table, which the server writes on the table shell, because the
 * mode changes nothing without one. The empty table overlay leaves it out, because a mode
 * only adds files around matches and cannot be why nothing matched.
 *
 * @returns {FilterChip[]} empty in Matching files and while no filter narrows the table.
 */
export function additionalFilesChips() {
    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("additional-files"));
    const name = ADDITIONAL_FILES_NAMES[String(input?.value || "")];
    const shell = document.querySelector("#media-table-wrapper .virtual-table-shell");
    if (!name || !(shell instanceof HTMLElement) || shell.dataset.filterNarrows !== "1") {
        return [];
    }
    return [{key: "Also Show: ", value: name, clearAction: ADDITIONAL_FILES_CLEAR_ACTION, alwaysShow: true}];
}

export {ADDITIONAL_FILES_CLEAR_ACTION, TASK_RESULTS_CLEAR_ACTION, TEMP_FILTER_CLEAR_ACTION, TEMP_FILTER_EDIT_ACTION};
