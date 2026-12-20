/** The media table's options popover and its setting controls. */

import {registerActions} from "app/actions";
import {postForm, postFormBeacon} from "app/csrf";
import {dom} from "app/dom";
import {createOptionsMenu} from "app/options-menu";
import {expandAllInTree, treeFor} from "app/grid-tree";
import {collapseAllFolders, expandAllFolders} from "app/grid-folders";
import {getMediaGrid} from "app/media-grid";
import {fetchTable} from "app/presets";
import {clearSelection, getUnifiedSelection, selectMatchingFiles, setSelectMode} from "app/row-selection";
import {appState} from "app/state";
import {hideSubmenu, showSubmenu, wireSubmenus} from "app/submenus";
import {fitAllColumnsToContent} from "app/table-layout";
import {toast} from "app/toast";
import {formatCount} from "app/count-formatter";

function syncDepthButtons() {
    const menu = dom.tableOptionsMenu();
    const output = menu?.querySelector("#table-options-depth-value");
    if (!(output instanceof HTMLOutputElement)) {
        return;
    }
    const value = Number(output.textContent);
    const min = Number(output.dataset.min);
    const max = Number(output.dataset.max);
    menu.querySelectorAll('[data-action="table-options.step-depth"]').forEach((button) => {
        if (button instanceof HTMLButtonElement) {
            button.disabled = Number(button.dataset.step) < 0 ? value <= min : value >= max;
        }
    });
}

/** @returns {HTMLOutputElement|null} the Expand All Row Limit's value */
function rowLimitOutput() {
    const output = dom.tableOptionsMenu()?.querySelector("#table-options-rows-value");
    return output instanceof HTMLOutputElement ? output : null;
}

/**
 * The row limits the stepper offers, lowest first, and the one it shows.
 *
 * @param {HTMLOutputElement} output
 * @returns {{steps: number[], value: number}}
 */
function rowLimitState(output) {
    const steps = String(output.dataset.steps || "").split(",").map(Number).filter((step) => step > 0);
    return {steps, value: Number(output.dataset.value)};
}

function syncRowLimitButtons() {
    const output = rowLimitOutput();
    if (output === null) {
        return;
    }
    const {steps, value} = rowLimitState(output);
    const at = steps.indexOf(value);
    dom.tableOptionsMenu()?.querySelectorAll('[data-action="table-options.step-rows"]').forEach((button) => {
        if (button instanceof HTMLButtonElement) {
            button.disabled = Number(button.dataset.step) < 0 ? at <= 0 : at < 0 || at >= steps.length - 1;
        }
    });
}

/**
 * Shows a row limit in the stepper.
 *
 * @param {HTMLOutputElement} output
 * @param {number} value
 */
function showRowLimit(output, value) {
    output.dataset.value = String(value);
    output.textContent = formatCount(value);
    syncRowLimitButtons();
}

/** @returns {HTMLInputElement[]} the menu's saved switches, each with its default */
function savedSwitches() {
    return /** @type {HTMLInputElement[]} */ ([...(dom.tableOptionsMenu()?.querySelectorAll('input[type="checkbox"][data-setting-key][data-default]') ?? [])]);
}

/** @returns {HTMLOutputElement|null} */
function depthOutput() {
    const output = dom.tableOptionsMenu()?.querySelector("#table-options-depth-value");
    return output instanceof HTMLOutputElement ? output : null;
}

/** @returns {HTMLInputElement[]} the Folder Row Style choices, the default one marked */
function rowStyleChoices() {
    return /** @type {HTMLInputElement[]} */ ([...(dom.tableOptionsMenu()?.querySelectorAll('input[name="folder-row-style"]') ?? [])]);
}

/** @returns {HTMLInputElement|null} the Folder Row Style choice that is checked */
function checkedRowStyle() {
    return rowStyleChoices().find((input) => input.checked) ?? null;
}

/** Enables Reset while any option of the menu differs from its default. */
function syncResetButton() {
    const reset = dom.tableOptionsMenu()?.querySelector("#table-options-reset");
    if (!(reset instanceof HTMLButtonElement)) {
        return;
    }
    const output = depthOutput();
    const depthChanged = output !== null && output.dataset.default !== undefined && output.textContent !== output.dataset.default;
    const rows = rowLimitOutput();
    const rowsChanged = rows !== null && rows.dataset.default !== undefined && rows.dataset.value !== rows.dataset.default;
    const menu = dom.tableOptionsMenu();
    const sizeChanged = menu !== null && menu.dataset.postersCardSize !== menu.dataset.postersCardSizeDefault;
    const styleChanged = checkedRowStyle()?.dataset.default === "0";
    reset.disabled = !depthChanged && !rowsChanged && !sizeChanged && !styleChanged && savedSwitches().every((input) => input.checked === (input.dataset.default === "1"));
}

/** @returns {HTMLElement|null} the row that holds the Display submenu */
function displayRow() {
    const row = dom.tableOptionsMenu()?.querySelector("#table-options-display-row");
    return row instanceof HTMLElement ? row : null;
}

/**
 * Closes the Display submenu, and with `focusRow` gives the focus to its row.
 *
 * @param {boolean} focusRow
 */
function closeDisplay(focusRow) {
    const row = displayRow();
    if (row === null) {
        return;
    }
    hideSubmenu(row);
    const opener = row.querySelector("#table-options-display");
    opener?.setAttribute("aria-expanded", "false");
    if (focusRow && opener instanceof HTMLElement) {
        opener.focus();
    }
}

/**
 * Opens the Display submenu beside its row, and with `focusFirst` gives the focus to its first
 * control, as opening it from the keyboard does.
 *
 * @param {boolean} focusFirst
 */
function openDisplay(focusFirst) {
    const menu = dom.tableOptionsMenu();
    const row = displayRow();
    if (!menu || row === null) {
        return;
    }
    const list = showSubmenu(menu, row);
    row.querySelector("#table-options-display")?.setAttribute("aria-expanded", "true");
    if (focusFirst && list) {
        const first = [...list.querySelectorAll("input:not(:disabled)")]
            .find((input) => input instanceof HTMLInputElement && input.closest("[hidden]") === null
                && (input.type !== "radio" || input.checked));
        if (first instanceof HTMLElement) {
            first.focus();
        }
    }
}

/**
 * Wires the Display submenu once. Hover opens it as every submenu does, Right Arrow, Enter, or
 * Space on its row opens it at its first control, Left Arrow in it goes back to the row, and
 * the focus leaving the row and its list closes it. Escape closes the whole menu, as in the
 * other menus.
 */
function wireDisplay() {
    const menu = dom.tableOptionsMenu();
    const row = displayRow();
    if (!menu || row === null || row.dataset.wired === "1") {
        return;
    }
    row.dataset.wired = "1";
    wireSubmenus(menu);
    row.addEventListener("keydown", (event) => {
        if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
            return;
        }
        const target = event.target;
        const onRow = target instanceof HTMLElement && target.id === "table-options-display";
        if (onRow && event.key === "ArrowRight") {
            event.preventDefault();
            openDisplay(true);
        } else if (!onRow && event.key === "ArrowLeft" && !(target instanceof HTMLInputElement && target.type === "radio")) {
            event.preventDefault();
            closeDisplay(true);
        }
    });
    row.addEventListener("focusout", (event) => {
        const next = event.relatedTarget;
        if (next instanceof Node && !row.contains(next)) {
            closeDisplay(false);
        }
    });
}

function syncMenuState() {
    const menu = dom.tableOptionsMenu();
    if (!menu) {
        return;
    }
    wireDisplay();
    closeDisplay(false);
    const mode = dom.tableOptionsSelectMode();
    if (mode instanceof HTMLInputElement) {
        mode.checked = appState.selectMode;
    }
    const clear = menu.querySelector("#table-options-clear-selection");
    if (clear instanceof HTMLButtonElement) {
        clear.disabled = getUnifiedSelection().length === 0;
    }
    const selectAll = menu.querySelector("#table-options-select-all");
    const master = dom.selectAllCb();
    if (selectAll instanceof HTMLButtonElement) {
        selectAll.disabled = !(master instanceof HTMLInputElement) || (master.checked && !master.indeterminate);
    }
    syncResetButton();
    // Select matching files differs from Select All only while an Also Show mode shows files
    // around the matches, which the table shell says.
    const selectMatching = menu.querySelector("#table-options-select-matching");
    if (selectMatching instanceof HTMLButtonElement) {
        const shell = document.querySelector("#media-table-wrapper .virtual-table-shell");
        selectMatching.hidden = !(shell instanceof HTMLElement && Boolean(shell.dataset.additionalFiles));
    }
    // The menu follows what the table shows. Inside a title the Posters view shows rows.
    const shell = document.querySelector("#media-table-wrapper .virtual-table-shell");
    const cards = shell instanceof HTMLElement && shell.dataset.view === "posters";
    const titles = menu.querySelector('[data-table-options-group="posters"]');
    if (titles instanceof HTMLElement) {
        titles.hidden = !cards;
    }
    for (const row of menu.querySelectorAll("[data-table-options-rows]")) {
        if (row instanceof HTMLElement) {
            row.hidden = cards;
        }
    }
    const treeView = dom.viewMode()?.value === "tree";
    for (const row of menu.querySelectorAll('[data-table-options-group="tree"], [data-table-options-tree]')) {
        if (row instanceof HTMLElement) {
            row.hidden = !treeView;
        }
    }
    const folders = menu.querySelector('[data-table-options-group="folder"]');
    if (folders instanceof HTMLElement) {
        folders.hidden = cards || dom.viewMode()?.value !== "folder";
    }
    syncDepthButtons();
    syncRowLimitButtons();
}

// The menu opens below its bar always, because in a short window it would otherwise flip up
// over the page's header, and it scrolls inside itself when it is taller than the room.
const optionsMenu = createOptionsMenu({
    menu: dom.tableOptionsMenu,
    button: dom.tableOptionsBtn,
    syncMenuState,
    below: true,
});

function refreshTable() {
    appState._nextTableFetchReason = "refresh";
    fetchTable();
}

/**
 * Saves a switch whose checkbox already shows the new value, and writes it onto the table
 * wrapper. A failed save puts the checkbox and the wrapper back.
 *
 * @param {HTMLInputElement} input
 * @returns {Promise<boolean>} whether the server stored the value
 */
async function persistFlag(input) {
    const key = input.dataset.settingKey || "";
    const attribute = input.dataset.wrapperAttribute || "";
    const wrapper = dom.tableWrapper();
    if (!key || !attribute || !wrapper) {
        return false;
    }
    const oldAttribute = wrapper.getAttribute(attribute);
    const value = input.checked ? "1" : "0";
    wrapper.setAttribute(attribute, value);
    try {
        const response = await postForm("/settings/save", {key, value});
        if (!response.ok) {
            throw new Error("Save failed");
        }
        return true;
    } catch {
        input.checked = value !== "1";
        if (oldAttribute === null) {
            wrapper.removeAttribute(attribute);
        } else {
            wrapper.setAttribute(attribute, oldAttribute);
        }
        return false;
    }
}

/** @param {HTMLInputElement} input */
async function saveFlag(input) {
    const rowLabel = input.closest("label")?.querySelector("span")?.textContent?.trim() || "setting";
    syncResetButton();
    if (await persistFlag(input)) {
        if (input.dataset.refreshTable === "1") {
            refreshTable();
        }
    } else {
        toast.error(`Could not save ${rowLabel}.`);
    }
    syncResetButton();
}

/** How long a Folder Row Style save that has not answered holds back a newer choice. */
const ROW_STYLE_PATIENCE_MS = 5000;

/**
 * The Folder Row Style saves under way: the style the server holds, the last one chosen, how
 * many choices were made, whether the server ends holding the last, whether the last is sent
 * again because an earlier save answered late, and what wakes a save waiting for a newer
 * choice. Null while none runs.
 *
 * @typedef {{stored: string, wanted: string, choices: number, done: Promise<boolean>, resend: boolean, wake: (() => void)|null}} RowStyleSaves
 * @type {RowStyleSaves|null}
 */
let rowStyleSaves = null;

/**
 * Saves the Folder Row Style a choice names and writes it onto the table wrapper, which the
 * table's CSS and the canvas grid follow. One save runs at a time and the last choice is the
 * one sent last, so a quick second choice wins on screen and on the server. A save that has
 * not answered after a while no longer holds a newer choice back. When the last choice fails,
 * the wrapper and the choices go back to the style the server holds.
 *
 * @param {HTMLInputElement} input the choice now checked
 * @returns {Promise<boolean>} false when this is the last choice and the server did not store it
 */
async function persistRowStyle(input) {
    const wrapper = dom.tableWrapper();
    if (!wrapper) {
        return false;
    }
    const stored = wrapper.dataset.folderRowStyle ?? "";
    wrapper.dataset.folderRowStyle = input.value;
    let saves = rowStyleSaves;
    if (saves === null) {
        saves = startRowStyleSaves(stored, input.value);
    } else {
        saves.wanted = input.value;
        saves.choices++;
        saves.wake?.();
    }
    const choice = saves.choices;
    const saved = await saves.done;

    return saved || choice !== saves.choices;
}

/**
 * Starts sending the chosen style.
 *
 * @param {string} stored the style the server holds
 * @param {string} wanted the style chosen
 * @returns {RowStyleSaves}
 */
function startRowStyleSaves(stored, wanted) {
    /** @type {RowStyleSaves} */
    const saves = {stored, wanted, choices: 1, done: Promise.resolve(true), resend: false, wake: null};
    rowStyleSaves = saves;
    saves.done = sendRowStyles(saves);
    return saves;
}

/**
 * Sends the chosen style until the server holds the last choice or the last choice fails.
 *
 * @param {RowStyleSaves} saves
 * @returns {Promise<boolean>} whether the server holds the last choice
 */
async function sendRowStyles(saves) {
    while (saves.wanted !== saves.stored || saves.resend) {
        saves.resend = false;
        const value = saves.wanted;
        const answer = postForm("/settings/save", {key: "ui.folder_row_style", value})
            .then((response) => response.ok, () => false);
        const sent = await answerOrNewerChoice(answer, saves);
        if (sent === null) {
            // The newer choice goes out now, and this save may still land after it.
            void answer.then((ok) => ok && rowStyleSavedLate(value));
            continue;
        }
        if (sent) {
            saves.stored = value;
        } else if (saves.wanted === value) {
            break;
        }
    }
    rowStyleSaves = null;
    const saved = saves.wanted === saves.stored;
    if (!saved) {
        const wrapper = dom.tableWrapper();
        if (wrapper) {
            wrapper.dataset.folderRowStyle = saves.stored;
        }
        const stored = rowStyleChoices().find((choice) => choice.value === saves.stored);
        if (stored) {
            stored.checked = true;
        }
    }
    return saved;
}

/**
 * Whether a save stored its style, or null once it has gone unanswered for a while and a
 * newer choice is waiting.
 *
 * @param {Promise<boolean>} answer
 * @param {RowStyleSaves} saves
 * @returns {Promise<boolean|null>}
 */
async function answerOrNewerChoice(answer, saves) {
    const value = saves.wanted;
    let timer = 0;
    const patience = new Promise((resolve) => {
        timer = setTimeout(() => resolve(null), ROW_STYLE_PATIENCE_MS);
    });
    const first = await Promise.race([answer, patience]);
    clearTimeout(timer);
    if (first !== null) {
        return first;
    }
    while (saves.wanted === value) {
        const next = await Promise.race([answer, new Promise((resolve) => {
            saves.wake = () => resolve(null);
        })]);
        saves.wake = null;
        if (next !== null) {
            return next;
        }
    }
    return null;
}

/**
 * Sends the shown style again after an earlier save stored its own style late, which the
 * server may have stored after the shown one.
 *
 * @param {string} value the style the late save stored
 */
function rowStyleSavedLate(value) {
    const saves = rowStyleSaves;
    if (saves !== null) {
        saves.stored = value;
        saves.resend = true;
        return;
    }
    const shown = dom.tableWrapper()?.dataset.folderRowStyle ?? "";
    if (shown !== "" && shown !== value) {
        void startRowStyleSaves(value, shown).done.then((saved) => {
            if (!saved) {
                toast.error("Could not save Folder Row Style.");
            }
        });
    }
}

// A choice still being saved as the page goes away is sent by a request that outlives it.
addEventListener("pagehide", () => {
    if (rowStyleSaves !== null) {
        postFormBeacon("/settings/save", {key: "ui.folder_row_style", value: rowStyleSaves.wanted});
    }
});

/** @param {HTMLInputElement} input the choice now checked */
async function saveRowStyle(input) {
    syncResetButton();
    if (!(await persistRowStyle(input))) {
        toast.error("Could not save Folder Row Style.");
    }
    syncResetButton();
}

/**
 * Shows and saves a title folder depth. A failed save shows the previous depth again.
 *
 * @param {number} value
 * @returns {Promise<boolean>} whether the server stored the value
 */
async function persistDepth(value) {
    const output = depthOutput();
    if (output === null) {
        return false;
    }
    const previous = output.textContent;
    output.textContent = String(value);
    syncDepthButtons();
    syncResetButton();
    try {
        const response = await postForm("/settings/save", {key: "ui.tree_title_pre_expand_depth", value});
        if (!response.ok) {
            throw new Error("Save failed");
        }
        return true;
    } catch {
        output.textContent = previous;
        syncDepthButtons();
        return false;
    }
}

/** @param {HTMLButtonElement} button */
async function stepDepth(button) {
    const output = depthOutput();
    if (output === null) {
        return;
    }
    const previous = Number(output.textContent);
    const min = Number(output.dataset.min);
    const max = Number(output.dataset.max);
    const value = Math.max(min, Math.min(max, previous + Number(button.dataset.step)));
    if (value === previous) {
        return;
    }
    if (!(await persistDepth(value))) {
        toast.error("Could not save Title Folder Auto-Expand Depth.");
    }
    syncResetButton();
}

/**
 * Shows and saves an Expand All row limit. A failed save shows the previous limit again.
 *
 * @param {number} value
 * @returns {Promise<boolean>} whether the server stored the value
 */
async function persistRowLimit(value) {
    const output = rowLimitOutput();
    if (output === null) {
        return false;
    }
    const previous = Number(output.dataset.value);
    showRowLimit(output, value);
    syncResetButton();
    try {
        const response = await postForm("/settings/save", {key: "ui.tree_expand_all_rows", value});
        if (!response.ok) {
            throw new Error("Save failed");
        }
        return true;
    } catch {
        showRowLimit(output, previous);
        return false;
    }
}

/** @param {HTMLButtonElement} button */
async function stepRowLimit(button) {
    const output = rowLimitOutput();
    if (output === null) {
        return;
    }
    const {steps, value} = rowLimitState(output);
    const next = steps[steps.indexOf(value) + Math.sign(Number(button.dataset.step))];
    if (next === undefined) {
        return;
    }
    if (!(await persistRowLimit(next))) {
        toast.error("Could not save Expand All Row Limit.");
    }
    syncResetButton();
}

/**
 * Sets every option of the menu that differs from its default back to it. The saves run
 * together, and the table loads again once when any of them changes what it shows.
 */
async function resetOptions() {
    const switches = savedSwitches().filter((input) => input.checked !== (input.dataset.default === "1"));
    const output = depthOutput();
    const depthDefault = output?.dataset.default;
    const saves = switches.map((input) => {
        input.checked = input.dataset.default === "1";
        return persistFlag(input);
    });
    if (output !== null && depthDefault !== undefined && output.textContent !== depthDefault) {
        saves.push(persistDepth(Number(depthDefault)));
    }
    const rows = rowLimitOutput();
    if (rows !== null && rows.dataset.default !== undefined && rows.dataset.value !== rows.dataset.default) {
        saves.push(persistRowLimit(Number(rows.dataset.default)));
    }
    const style = checkedRowStyle();
    const defaultStyle = rowStyleChoices().find((input) => input.dataset.default === "1");
    if (defaultStyle && style !== defaultStyle) {
        defaultStyle.checked = true;
        saves.push(persistRowStyle(defaultStyle));
    }
    const menu = dom.tableOptionsMenu();
    if (menu && menu.dataset.postersCardSize !== menu.dataset.postersCardSizeDefault) {
        // Choosing the size saves it, as a click on it does.
        const size = menu.querySelector(`input[name="posters-card-size"][value="${menu.dataset.postersCardSizeDefault || ""}"]`);
        if (size instanceof HTMLInputElement) {
            size.click();
        }
    }
    if (saves.length === 0) {
        syncResetButton();
        return;
    }
    const saved = await Promise.all(saves);
    if (switches.some((input, index) => saved[index] && input.dataset.refreshTable === "1")) {
        refreshTable();
    }
    if (saved.includes(false)) {
        toast.error("Could not reset every table option.");
    }
    syncResetButton();
}

registerActions({
    "table-options.toggle": (element) => optionsMenu.toggle(element instanceof HTMLElement ? element : null),
    "table-options.expand-all": () => {
        optionsMenu.close();
        void expandAllInTree(getMediaGrid(), null);
    },
    "table-options.collapse-all": () => {
        optionsMenu.close();
        const grid = getMediaGrid();
        (grid ? treeFor(grid) : null)?.collapseAll();
    },
    "table-options.expand-folders": () => {
        optionsMenu.close();
        expandAllFolders(getMediaGrid());
    },
    "table-options.collapse-folders": () => {
        optionsMenu.close();
        void collapseAllFolders(getMediaGrid());
    },
    "table-options.fit-all": () => {
        fitAllColumnsToContent();
        optionsMenu.close();
    },
    "table-options.toggle-select-mode": (element) => {
        if (element instanceof HTMLInputElement) {
            setSelectMode(element.checked);
        }
    },
    "table-options.select-all": () => {
        // The master checkbox owns select-all, including the server fetch for rows virtual
        // scroll has not rendered, and it works while hidden. Clearing it first makes the
        // click check it, also from the indeterminate state.
        const master = dom.selectAllCb();
        if (master instanceof HTMLInputElement && !(master.checked && !master.indeterminate)) {
            master.checked = false;
            master.indeterminate = false;
            master.click();
        }
        syncMenuState();
    },
    "table-options.select-matching": () => {
        void selectMatchingFiles().then(syncMenuState);
    },
    "table-options.clear-selection": () => {
        clearSelection();
        syncMenuState();
    },
    "table-options.save-flag": (element) => {
        if (element instanceof HTMLInputElement) {
            void saveFlag(element);
        }
    },
    "table-options.row-style": (element) => {
        if (element instanceof HTMLInputElement && element.checked) {
            void saveRowStyle(element);
        }
    },
    "table-options.open-display": () => openDisplay(true),
    "table-options.step-depth": (element) => {
        if (element instanceof HTMLButtonElement) {
            void stepDepth(element);
        }
    },
    "table-options.step-rows": (element) => {
        if (element instanceof HTMLButtonElement) {
            void stepRowLimit(element);
        }
    },
    "table-options.reset": () => {
        void resetOptions();
    },
});

/**
 * Opens the menu at a viewport point, for a column header's right-click menu.
 *
 * @param {number} x
 * @param {number} y
 */
export function openTableOptionsAt(x, y) {
    optionsMenu.openAtPointer(x, y);
}
