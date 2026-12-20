/**
 * Changing the media table's columns from its header: the right-click menu, the Add Column
 * picker, and dragging a header to move its column.
 *
 * Each change goes to the tab's draft in app/column-draft and the table is fetched with it, so
 * nothing is saved until the column builder saves it. The table keeps its scroll position and
 * the folders open in the tree.
 */

import {loadColumnCatalog} from "app/builder-catalogs";
import {columnCategoryHeadingHtml} from "app/builder-columns";
import {openColumnBuilderFromSelect} from "app/column-builder";
import {
    columnMayMoveBeside,
    restoreColumnDraft,
    setTabColumns,
    tabColumns,
    withColumnAdded,
    withColumnHidden,
    withColumnMoved,
    withHighlightToggled,
} from "app/column-draft";
import {ctxItem, dismissContextMenu, presentContextMenu} from "app/context-menus";
import {showsTitles} from "app/control-registry";
import {escapeHtml, SIMPLE_COLUMN_PRESET_ID} from "app/core";
import {badgeHtml} from "app/badge";
import {markDropLine} from "app/drop-line";
import {pushLayer} from "app/escape-layers";
import {decorateFieldOption, ensureGroupFieldPopulation} from "app/field-population";
import {keepTreeAcrossReload} from "app/grid-tree";
import {formatCount} from "app/count-formatter";
import {iconClasses, iconHtml} from "app/icons";
import {getMediaGrid} from "app/media-grid";
import {registerPageInit} from "app/page-init";
import {fetchTable, renderColumnPresetSelect} from "app/presets";
import {appState} from "app/state";
import {fitColumnToResidentRows, keepTableScroll, pinnedColumnsEnabled, redrawCanvasColumns} from "app/table-layout";
import {openTableOptionsAt} from "app/table-options";

/** How far a pressed header moves before the press is a drag rather than a click. */
const DRAG_THRESHOLD_PX = 4;
/** How near an edge of the table a drag scrolls it, and how far each frame. */
const DRAG_SCROLL_EDGE_PX = 48;
const DRAG_SCROLL_STEP_PX = 14;

/** The groups the picker asks for empty markers, so a short search does not ask for them all. */
const PICKER_POPULATION_GROUPS = 6;

/**
 * The columns whose highlight was toggled, with the newest table request of that moment.
 *
 * @type {Map<string, number>}
 */
const toggledHighlights = new Map();

/**
 * Shows the tab's columns after a change to them.
 *
 * @param {import("app/column-draft").DraftColumn[] | null} columns null for no change
 * @param {{flash?: string}} [options] `flash` names a column whose arrival is pointed out
 */
function showTabColumns(columns, options = {}) {
    if (columns === null) {
        return;
    }
    setTabColumns(columns);
    renderColumnPresetSelect();
    appState.flashColumnKey = options.flash ?? "";
    reloadKeepingPlace();
}

/**
 * Highlights a column or takes its highlight off. The cells stay as they are, so the table is
 * drawn again rather than fetched.
 *
 * @param {HTMLElement} header
 * @param {string} key
 */
function toggleHighlight(header, key) {
    const columns = withHighlightToggled(tabColumns(), key);
    setTabColumns(columns);
    renderColumnPresetSelect();
    toggledHighlights.set(key, appState._tablePerfRequestSeq);
    drawHighlight(header, columns.some((column) => column.key === key && column.highlight));
    redrawCanvasColumns();
}

/** @param {HTMLElement} header @param {boolean} highlighted */
function drawHighlight(header, highlighted) {
    if (highlighted) {
        header.dataset.highlight = "1";
    } else {
        delete header.dataset.highlight;
    }
}

/**
 * Draws the highlights toggled while the table just swapped in was being fetched, whose request
 * left before the toggle. A table fetched after it carries the highlight itself.
 */
export function redrawToggledHighlights() {
    const columns = tabColumns();
    let redraw = false;
    for (const [key, requestSeq] of toggledHighlights) {
        const header = document.querySelector(`#media-table-wrapper thead th[data-column-key="${CSS.escape(key)}"]`);
        if (requestSeq === appState._tablePerfRequestSeq && header instanceof HTMLElement) {
            drawHighlight(header, columns.some((column) => column.key === key && column.highlight));
            redraw = true;
        }
    }
    toggledHighlights.clear();
    if (redraw) {
        redrawCanvasColumns();
    }
}

/**
 * Points out the column an Add Column brought, on the grid of the table fetched for it.
 *
 * @param {import("app/media-grid").MediaGrid | null} grid
 */
export function flashAddedColumn(grid) {
    const key = appState.flashColumnKey;
    appState.flashColumnKey = "";
    if (key !== "") {
        grid?.flashColumn(key);
    }
}

/** Fetches the table again where it stands. */
function reloadKeepingPlace() {
    keepTreeAcrossReload(getMediaGrid());
    keepTableScroll();
    appState._historyReplaceNext = true;
    fetchTable();
}

/**
 * Whether a header is one of the Posters view's fixed columns, which no preset moves or removes.
 *
 * @param {HTMLElement} header
 * @returns {boolean}
 */
function isTitlesFixed(header) {
    return header.dataset.titlesFixed === "1";
}

// The menu.

/**
 * @param {HTMLElement} header
 * @param {number} x
 * @param {number} y
 */
function openHeaderMenu(header, x, y) {
    // Asked for now, so Add Column's list is likely there when it opens.
    void loadColumnCatalog();
    const key = header.dataset.columnKey || "";
    const columns = tabColumns();
    // A fixed column of the Posters view stands in its place whatever the preset holds.
    const column = isTitlesFixed(header) ? null : columns.find((item) => item.key === key && item.enabled !== false) ?? null;
    const label = header.dataset.columnLabel || "Columns";
    const shown = columns.filter((item) => item.enabled !== false).length;
    const separator = '<div class="menu-sep" role="presentation" aria-hidden="true"></div>';

    const rows = [ctxItem("add", `${iconHtml("add-item")} Add Column…`)];
    if (column !== null) {
        rows.push(shown > 1
            ? ctxItem("remove", `${iconHtml("remove-column")} Remove Column`)
            : ctxItem("", `${iconHtml("remove-column")} Remove Column`, " is-disabled", ' data-tooltip="The table shows one column at least"'));
        // The Posters view shows no column's cells, so nothing is highlighted or fitted there.
        if (!showsTitles()) {
            rows.push(column.highlight
                ? ctxItem("highlight", `${iconHtml("highlight-column")} Remove Highlight`)
                : ctxItem("highlight", `${iconHtml("highlight-column")} Highlight Column`));
        }
    }
    if (key !== "" && !showsTitles()) {
        rows.push(separator, ctxItem("fit", `${iconHtml("fit-column")} Fit Column to Content`));
    }
    rows.push(
        separator,
        ctxItem("builder", `${iconHtml("builder-columns")} Column Builder…`),
        ctxItem("options", `${iconHtml("options")} Table Options…`),
    );

    const menu = presentContextMenu(`<div class="menu-heading menu-heading--subject">${escapeHtml(label)}</div>${separator}${rows.join("")}`, x, y);
    menu.addEventListener("click", (event) => {
        const item = event.target instanceof Element ? event.target.closest(".menu-item") : null;
        if (!(item instanceof HTMLElement) || item.classList.contains("is-disabled")) {
            return;
        }
        const action = item.dataset.action || "";
        dismissContextMenu();
        if (action === "add") {
            openColumnPicker(header, x, y);
        } else if (action === "remove") {
            showTabColumns(withColumnHidden(tabColumns(), key));
        } else if (action === "highlight") {
            toggleHighlight(header, key);
        } else if (action === "fit") {
            fitColumnToResidentRows(key);
        } else if (action === "builder") {
            openColumnBuilderFromSelect();
        } else if (action === "options") {
            openTableOptionsAt(x, y);
        }
    });
}

// The picker.

/**
 * A field the picker offers.
 *
 * @typedef {{key: string, label: string, group: string, source: string, detail: string, search: string, help: string, state: "" | "shown" | "hidden"}} PickerField
 */

/**
 * Every field of every source, and whether the tab's columns show or hold it. A column the
 * user renamed goes by that name, and its field's own name stands beside its source.
 *
 * @param {Array<Record<string, any>>} groups
 * @param {import("app/column-draft").DraftColumn[]} columns
 * @returns {PickerField[]}
 */
export function pickerFields(groups, columns) {
    const held = new Map(columns.map((column) => [column.key, column]));
    return groups.filter((group) => group.available !== false).flatMap((group) => {
        const source = String(group.label || group.key);
        return (Array.isArray(group.options) ? group.options : []).map((/** @type {Record<string, any>} */ option) => {
            const key = String(option.column_key || `${group.key}.${option.key}`);
            const name = String(option.label || option.key);
            const column = held.get(key);
            const label = String(column?.label || name);
            return {
                key, label, group: String(group.key), source,
                detail: label === name ? source : `${source}: ${name}`,
                search: `${label} ${name} ${source}`.toLowerCase(),
                help: String(option.help || ""),
                state: /** @type {"" | "shown" | "hidden"} */ (!column ? "" : column.enabled === false ? "hidden" : "shown"),
            };
        });
    });
}

/**
 * The fields that hold every typed word in their name or their source's, best first: a name
 * that starts with the text, then a name that holds it, then the rest, each in catalog order.
 *
 * @param {PickerField[]} fields
 * @param {string} text
 * @returns {PickerField[]}
 */
export function matchPickerFields(fields, text) {
    const typed = text.trim().toLowerCase();
    const words = typed.split(/\s+/).filter(Boolean);
    const rank = (/** @type {PickerField} */ field) => {
        const label = field.label.toLowerCase();
        return label.startsWith(typed) ? 0 : label.includes(typed) ? 1 : 2;
    };
    return fields.filter((field) => words.every((word) => field.search.includes(word)))
        .map((field, index) => ({field, index}))
        .sort((a, b) => rank(a.field) - rank(b.field) || a.index - b.index)
        .map(({field}) => field);
}

/**
 * The column a pick lands right of: the clicked one, or for a header the preset does not hold,
 * such as a task result's, the nearest one before it that it does. "" is the start.
 *
 * @param {HTMLElement} header
 * @returns {string}
 */
function anchorColumnKey(header) {
    const keys = new Set(tabColumns().filter((column) => column.enabled !== false).map((column) => column.key));
    for (let cell = /** @type {Element | null} */ (header); cell; cell = cell.previousElementSibling) {
        const key = cell instanceof HTMLElement ? cell.dataset.columnKey || "" : "";
        if (keys.has(key)) {
            return key;
        }
    }
    return "";
}

/**
 * @param {PickerField} field
 * @returns {string}
 */
function pickerRowHtml(field) {
    const option = decorateFieldOption(/** @type {import("app/combobox").ComboboxOption} */ ({value: field.key, label: field.label, title: field.help}), field.key);
    const shown = field.state === "shown";
    const icon = shown ? iconClasses("selected-check") : typeof option.icon === "string" ? option.icon : "";
    const title = shown ? "Already in the table" : option.title || "";
    return `<button type="button" class="menu-item${shown ? " is-disabled" : ""}${option.optClass ? " " + escapeHtml(option.optClass) : ""}" role="option"`
        + ` data-column-key="${escapeHtml(field.key)}"${shown ? ' aria-disabled="true"' : ""}${title ? ` data-tooltip="${escapeHtml(title)}"` : ""}>`
        + `<i class="${escapeHtml(icon)} menu-item-slot" aria-hidden="true"></i>`
        + `<span class="menu-item-label">${escapeHtml(field.label)}</span>`
        + (field.state === "hidden" ? badgeHtml("Hidden", {small: true}) : "")
        + `<span class="menu-item-meta">${escapeHtml(field.detail)}</span></button>`;
}

/**
 * The picker's rows. With nothing typed, the columns the preset holds hidden come first and the
 * rest stand under their source.
 *
 * @param {PickerField[]} fields
 * @param {string} text
 * @returns {string}
 */
function pickerRowsHtml(fields, text) {
    if (text.trim() !== "") {
        const matches = matchPickerFields(fields, text);
        return matches.length > 0
            ? matches.map(pickerRowHtml).join("")
            : '<div class="menu-note">No field matches.</div>';
    }
    const hidden = fields.filter((field) => field.state === "hidden");
    const parts = hidden.length > 0 ? [columnCategoryHeadingHtml("Hidden Columns"), ...hidden.map(pickerRowHtml)] : [];
    let source = "";
    for (const field of fields) {
        if (field.source !== source) {
            source = field.source;
            parts.push(columnCategoryHeadingHtml(source));
        }
        parts.push(pickerRowHtml(field));
    }
    return parts.join("");
}

/**
 * Opens the Add Column search in the header menu's place. It opens before the list of fields
 * has arrived, so it takes what is typed meanwhile.
 *
 * @param {HTMLElement} header
 * @param {number} x
 * @param {number} y
 */
function openColumnPicker(header, x, y) {
    const afterKey = anchorColumnKey(header);
    const after = document.querySelector(`#media-table-wrapper th[data-column-key="${CSS.escape(afterKey)}"]`);
    const place = after instanceof HTMLElement ? `right of ${after.dataset.columnLabel || afterKey}` : "at the start";
    const menu = presentContextMenu(
        `<div class="menu-heading menu-heading--subject"><span>Add Column</span><span class="menu-item-meta">${escapeHtml(place)}</span></div>`
        + '<div class="menu-search"><div class="search-field search-field--sm search-field--fill">'
        + `<i class="${iconClasses("search")} search-field-icon" aria-hidden="true"></i>`
        + '<input type="search" class="search-field-input" placeholder="Search fields" aria-label="Search fields" autocomplete="off" spellcheck="false">'
        + '</div></div><div class="menu-scroll" role="listbox"></div>',
        x, y,
    );
    menu.classList.add("media-table-column-picker");
    const input = /** @type {HTMLInputElement} */ (menu.querySelector("input"));
    const list = /** @type {HTMLElement} */ (menu.querySelector(".menu-scroll"));
    /** @type {HTMLElement | null} */
    let highlighted = null;
    /** @type {PickerField[]} */
    let fields = [];

    const highlight = (/** @type {HTMLElement | null} */ row) => {
        highlighted?.classList.remove("is-highlighted");
        highlighted = row;
        highlighted?.classList.add("is-highlighted");
        highlighted?.scrollIntoView({block: "nearest"});
    };
    const choices = () => /** @type {HTMLElement[]} */ ([...list.querySelectorAll(".menu-item:not(.is-disabled)")]);
    const render = () => {
        if (fields.length === 0) {
            return;
        }
        const text = input.value;
        list.innerHTML = pickerRowsHtml(fields, text);
        list.scrollTop = 0;
        highlight(text.trim() === "" ? null : choices()[0] ?? null);
        askForEmptyMarkers(text);
    };
    const askForEmptyMarkers = (/** @type {string} */ text) => {
        if (text.trim() === "") {
            return;
        }
        const groups = [...new Set(matchPickerFields(fields, text).map((field) => field.group))];
        if (groups.length <= PICKER_POPULATION_GROUPS) {
            groups.forEach((group) => ensureGroupFieldPopulation(group, () => {
                if (menu.isConnected && input.value === text) {
                    const key = highlighted?.dataset.columnKey;
                    const top = list.scrollTop;
                    list.innerHTML = pickerRowsHtml(fields, text);
                    list.scrollTop = top;
                    highlight(choices().find((row) => row.dataset.columnKey === key) ?? null);
                }
            }));
        }
    };
    const pick = (/** @type {HTMLElement | null} */ row) => {
        const key = row?.dataset.columnKey || "";
        if (key === "" || row?.classList.contains("is-disabled")) {
            return;
        }
        dismissContextMenu();
        showTabColumns(withColumnAdded(tabColumns(), key, afterKey), {flash: key});
    };

    input.addEventListener("input", render);
    input.addEventListener("keydown", (event) => {
        if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            event.preventDefault();
            const rows = choices();
            const at = highlighted ? rows.indexOf(highlighted) : -1;
            const step = event.key === "ArrowDown" ? at + 1 : at - 1;
            highlight(rows[Math.max(0, Math.min(rows.length - 1, step))] ?? null);
        } else if (event.key === "Enter") {
            event.preventDefault();
            pick(highlighted);
        }
    });
    list.addEventListener("click", (event) => {
        const row = event.target instanceof Element ? event.target.closest(".menu-item") : null;
        pick(row instanceof HTMLElement ? row : null);
    });
    list.innerHTML = '<div class="menu-note">Loading fields…</div>';
    input.focus();
    void loadColumnCatalog().then((catalog) => {
        if (!menu.isConnected) {
            return;
        }
        if (!catalog.ok) {
            list.innerHTML = '<div class="menu-note">The fields could not be loaded.</div>';
            return;
        }
        fields = pickerFields(appState.columnBuilderGroups, tabColumns());
        input.placeholder = `Search ${formatCount(fields.length)} fields`;
        render();
    });
}

// Dragging a header.

/**
 * The header cell of the preset's columns under a point, and the side of it the point is on.
 *
 * @param {HTMLElement[]} cells
 * @param {number} clientX
 * @returns {{cell: HTMLElement, after: boolean} | null}
 */
function headerAt(cells, clientX) {
    // A pinned cell is stuck over the ones scrolled under it, so the topmost one answers.
    const under = cells.filter((cell) => {
        const rect = cell.getBoundingClientRect();
        return clientX >= rect.left && clientX < rect.right;
    });
    const cell = under.find((candidate) => candidate.dataset.pinned === "1") ?? under[0];
    if (!cell) {
        return null;
    }
    const rect = cell.getBoundingClientRect();
    return {cell, after: clientX >= rect.left + rect.width / 2};
}

/**
 * Starts a drag from a press on a header once the pointer has moved far enough. A press that
 * does not is the click that sorts.
 *
 * @param {PointerEvent} press
 */
function beginHeaderDrag(press) {
    const target = press.target instanceof Element ? press.target : null;
    const header = target?.closest("#media-table-wrapper thead th[data-column-key]");
    if (press.button !== 0 || !(header instanceof HTMLElement) || target?.closest(".media-table-resize-handle, button:not(.posters-head__sort), input")) {
        return;
    }
    const key = header.dataset.columnKey || "";
    const columns = tabColumns();
    if (isTitlesFixed(header) || !columns.some((column) => column.key === key && column.enabled !== false)) {
        return;
    }
    const shell = /** @type {HTMLElement | null} */ (header.closest("[data-table-scroll]"));
    const cells = /** @type {HTMLElement[]} */ ([...(header.parentElement?.querySelectorAll("th[data-column-key]") ?? [])])
        .filter((cell) => !isTitlesFixed(cell) && columns.some((column) => column.key === cell.dataset.columnKey));
    const pinsDrawn = pinnedColumnsEnabled();
    const stop = new AbortController();
    /** @type {HTMLElement | null} */
    let ghost = null;
    /** @type {HTMLElement | null} */
    let line = null;
    /** @type {import("app/escape-layers").EscapeLayer | null} */
    let layer = null;
    /** @type {{cell: HTMLElement, after: boolean} | null} */
    let drop = null;
    let pointerX = press.clientX;
    let pointerY = press.clientY;
    let scrollFrame = 0;

    const clearMarks = () => cells.forEach((cell) => cell.classList.remove("drop-line", "drop-line--x", "is-drag-over-before", "is-drag-over-after"));
    const end = () => {
        stop.abort();
        window.cancelAnimationFrame(scrollFrame);
        clearMarks();
        ghost?.remove();
        line?.remove();
        layer?.release();
        header.classList.remove("is-dragging");
        document.body.classList.remove("is-column-moving");
    };
    // The click that follows the release would sort by the column. A release over another cell
    // fires none, so the mark lapses on its own.
    const swallowClick = () => {
        header.dataset.justResizedUntil = String(Date.now() + 220);
    };
    const cancel = () => {
        end();
        document.addEventListener("pointerup", swallowClick, {once: true});
    };
    const lift = () => {
        ghost = document.createElement("div");
        ghost.className = "media-table-column-ghost";
        ghost.textContent = header.dataset.columnLabel || key;
        line = document.createElement("div");
        line.className = "media-table-column-line";
        line.hidden = true;
        document.body.append(ghost, line);
        header.classList.add("is-dragging");
        document.body.classList.add("is-column-moving");
        layer = pushLayer({element: ghost, dismiss: cancel});
        scrollFrame = window.requestAnimationFrame(scrollAtEdges);
    };
    const track = () => {
        if (!ghost || !line) {
            return;
        }
        clearMarks();
        ghost.style.transform = `translate(${pointerX + 12}px, ${pointerY + 12}px)`;
        const over = headerAt(cells, pointerX);
        drop = over && columnMayMoveBeside(columns, key, over.cell.dataset.columnKey || "", pinsDrawn) ? over : null;
        ghost.classList.toggle("is-refused", over !== null && over.cell !== header && drop === null);
        line.hidden = drop === null;
        if (drop === null || shell === null) {
            return;
        }
        markDropLine(drop.cell, drop.after, true);
        const cell = drop.cell.getBoundingClientRect();
        const box = shell.getBoundingClientRect();
        line.style.left = (drop.after ? cell.right - 2 : cell.left) + "px";
        line.style.top = cell.bottom + "px";
        line.style.height = Math.max(0, box.top + shell.clientHeight - cell.bottom) + "px";
    };
    const scrollAtEdges = () => {
        if (shell) {
            const box = shell.getBoundingClientRect();
            const step = pointerX < box.left + DRAG_SCROLL_EDGE_PX ? -DRAG_SCROLL_STEP_PX
                : pointerX > box.right - DRAG_SCROLL_EDGE_PX ? DRAG_SCROLL_STEP_PX : 0;
            if (step !== 0) {
                shell.scrollLeft += step;
                track();
            }
        }
        scrollFrame = window.requestAnimationFrame(scrollAtEdges);
    };

    document.addEventListener("pointermove", (event) => {
        pointerX = event.clientX;
        pointerY = event.clientY;
        if (!ghost && Math.abs(event.clientX - press.clientX) < DRAG_THRESHOLD_PX) {
            return;
        }
        if (!ghost) {
            lift();
        }
        track();
    }, {signal: stop.signal});
    document.addEventListener("pointerup", () => {
        const lifted = ghost !== null;
        const landing = drop;
        end();
        if (!lifted) {
            return;
        }
        swallowClick();
        if (landing) {
            showTabColumns(withColumnMoved(tabColumns(), key, landing.cell.dataset.columnKey || "", landing.after, pinsDrawn));
        }
    }, {signal: stop.signal});
    document.addEventListener("pointercancel", end, {signal: stop.signal});
}

/** Shows the draft the tab held before its reload, over the preset the server rendered. */
function showRestoredDraft() {
    const presetId = restoreColumnDraft();
    if (presetId === null) {
        return;
    }
    appState.currentColumnPresetId = presetId;
    if (window.mediaUiBootstrap) {
        window.mediaUiBootstrap.currentColumnPresetId = presetId;
    }
    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-preset-id"));
    if (hiddenInput) {
        hiddenInput.value = presetId || SIMPLE_COLUMN_PRESET_ID;
    }
    renderColumnPresetSelect();
    appState._historyReplaceNext = true;
    fetchTable();
}

registerPageInit("media-table", () => {
    document.addEventListener("contextmenu", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const header = target?.closest("#media-table-wrapper thead th");
        if (header instanceof HTMLElement) {
            event.preventDefault();
            openHeaderMenu(header, event.clientX, event.clientY);
        }
    });
    document.addEventListener("pointerdown", beginHeaderDrag);
    showRestoredDraft();
});
