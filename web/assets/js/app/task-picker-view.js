import {appState} from "app/state";
import {countText} from "app/count-formatter";
import {collectFilterParams} from "app/presets";

/**
 * The media table view as Run Task's target, for a task whose definition carries
 * `targets_table_view`, such as Export Table View as CSV.
 *
 * The launch carries the table's own query string, which the server reads the way the grid's
 * row fetch does. The target lines read the same controls the page shows, so the reader sees
 * the filter, sort and columns the file will hold.
 */

/** The value the filter and column preset controls hold while none is chosen. */
const NO_PRESET = "__none__";

/**
 * The table's query string, without the grid's paging.
 * @returns {string}
 */
export function tableViewQuery() {
    const params = collectFilterParams();
    params.delete("page");
    params.delete("known_total_rows");
    return params.toString();
}

/**
 * Reads a hidden control's value.
 * @param {string} id
 * @returns {string}
 */
function controlValue(id) {
    const input = document.getElementById(id);
    return input instanceof HTMLInputElement ? input.value : "";
}

/**
 * The view's filter in words: the filter preset's name and the temporary rules, or "None".
 * @returns {string}
 */
function filterText() {
    const parts = [];
    const presetId = controlValue("preset-id");
    if (presetId !== "" && presetId !== NO_PRESET) {
        const preset = appState.filterPresets.find((/** @type {*} */ item) => String(item?.id ?? "") === presetId);
        parts.push(String((/** @type {*} */ (preset))?.name || "Filter preset"));
    }
    let temporary = 0;
    try {
        const rules = JSON.parse(controlValue("filter-temp-filters") || "[]");
        temporary = Array.isArray(rules) ? rules.length : 0;
    } catch {
        temporary = 0;
    }
    if (temporary > 0) {
        parts.push(countText(temporary, "temporary rule", "temporary rules"));
    }
    const search = controlValue("filter-q");
    if (search.trim() !== "") {
        parts.push(`search "${search.trim()}"`);
    }
    return parts.length > 0 ? parts.join(", ") : "None";
}

/**
 * The view's visible column labels, in table order.
 * @returns {string[]}
 */
function columnLabels() {
    return Array.from(document.querySelectorAll("th.media-table-header-cell[data-column-label]"))
        .map((cell) => String(cell.getAttribute("data-column-label") || ""))
        .filter((label) => label !== "");
}

/**
 * The view's sort in words, such as "Size, descending".
 * @returns {string}
 */
function sortText() {
    const key = controlValue("filter-sort");
    const direction = controlValue("filter-dir") === "asc" ? "ascending" : "descending";
    const header = Array.from(document.querySelectorAll("th.media-table-header-cell[data-sort-key]"))
        .find((cell) => cell.getAttribute("data-sort-key") === key);
    const label = header?.getAttribute("data-column-label") || key;
    return label === "" ? "Default" : `${label}, ${direction}`;
}

/**
 * The file count the table's footer shows, or "" before it has one.
 * @returns {string}
 */
function fileCountText() {
    return String(document.querySelector('#media-table-meta-summary [data-footer-files="total"]')?.textContent || "").trim();
}

/**
 * What the view holds, for the target chip and its lines.
 * @returns {{files: string, filter: string, sort: string, columns: string[]}}
 */
export function tableViewSummary() {
    return {files: fileCountText(), filter: filterText(), sort: sortText(), columns: columnLabels()};
}

/**
 * The view's filter, sort, and columns as the target's lines say them, in one text the launch
 * carries, so the Task Monitor shows the run's Table View in the same words rather than as the
 * table's query string.
 * @returns {string}
 */
export function tableViewWords() {
    const view = tableViewSummary();
    const columns = view.columns.length > 0 ? view.columns.join(", ") : "None";
    return `Filter: ${view.filter}. Sort: ${view.sort}. Columns: ${columns}.`;
}
