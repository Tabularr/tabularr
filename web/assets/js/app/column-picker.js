/**
 * The column picker of the column, filter, and style preset builders. The sources are on the
 * left, and the chosen source's columns are on the right.
 *
 * A style checks several columns, which the sources count. Any other cell picks one column, and
 * the pick closes the picker. One picker serves every row, and a list is drawn only when it is
 * shown, because the catalog holds hundreds of columns.
 */

import {badgeHtml} from "app/badge";
import {COLUMN_SEPARATOR, columnCategoryHeadingHtml, columnKey, columnLabel, columnNames, columnOfKey, sourceEntries} from "app/builder-columns";
import {buildFieldOptions} from "app/condition-catalog";
import {escapeHtml} from "app/core";
import {countText, formatCount} from "app/count-formatter";
import {emptyLineHtml} from "app/empty-state";
import {ensureGroupFieldPopulation} from "app/field-population";
import {openMenu} from "app/menu-controller";
import {searchFieldHtml} from "app/search-field";

/** The left list's first entry, which lists every checked column. */
const SELECTED = "";

/** The least height the picker keeps, in pixels, whatever room its cell leaves. */
const MIN_HEIGHT = 200;

/** A column of the list that the cell names. */
const PICKED = 'input:checked, [aria-current="true"]';

/** @typedef {import("app/builder-columns").BuilderColumn} BuilderColumn */

/** @type {{element: HTMLElement, close: (restoreFocus: boolean) => void}|null} */
let open = null;

/**
 * The button of a column cell: the first column by name, a count of the rest, and a chevron.
 *
 * @param {Array<*>} catalog
 * @param {BuilderColumn[]} columns
 * @param {{attributes: string, empty: string, title: string, wrap?: boolean}} options `attributes` is the
 *     cell's own markup, `empty` is the label and `title` the tooltip of a cell with no column, and
 *     `wrap` lets a narrow cell, such as a condition row's Column, wrap the whole name onto more
 *     lines rather than cut it.
 * @returns {string}
 */
export function columnTriggerHtml(catalog, columns, {attributes, empty, title, wrap = false}) {
    const names = columns.map((column) => columnLabel(catalog, column));
    const first = columns.length > 0 ? columnNames(catalog, columns[0]) : null;
    const label = first === null ? escapeHtml(empty)
        : `<span class="columns-picker-trigger-source">${escapeHtml(first.source + COLUMN_SEPARATOR)}</span>`
            + `<span class="columns-picker-trigger-field"><bdi>${escapeHtml(first.field)}</bdi></span>`;
    const more = columns.length > 1 ? badgeHtml("+" + formatCount(columns.length - 1), {tone: "accent", small: true}) : "";
    return `<button class="columns-picker-trigger${wrap ? " columns-picker-trigger--wrap" : ""}${columns.length === 0 ? " is-empty" : ""}" type="button" ${attributes}
        aria-haspopup="dialog" aria-expanded="false" data-tooltip="${escapeHtml(names.join("\n") || title)}">`
        + `<span class="columns-picker-trigger-label">${label}</span>${more}<i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>`;
}

/**
 * Opens the picker under a column cell.
 *
 * @param {{
 *   anchor: HTMLElement,
 *   groups: Array<*>,
 *   columns: BuilderColumn[],
 *   multiple?: boolean,
 *   order?: (columns: BuilderColumn[]) => BuilderColumn[],
 *   refusal?: (column: BuilderColumn, columns: BuilderColumn[]) => string,
 *   loadPopulation?: boolean,
 *   onChange: (columns: BuilderColumn[]) => void,
 *   onClose: (restoreFocus: boolean) => void,
 * }} config `groups` is the catalog with the sources the cell may use, `order` sorts the picked
 *     columns, and `refusal` says why a column cannot join them, or "".
 */
export function openColumnPicker({
    anchor, groups, columns, multiple = false, order = (list) => list, refusal = () => "", loadPopulation = true, onChange, onClose,
}) {
    closeColumnPicker();
    let picked = order(columns);
    const sources = sourceEntries(groups);
    const entryOf = new Map(sources.map((entry) => [entry.source, entry]));
    let source = picked.length === 1 ? picked[0].source : (picked.length > 1 ? SELECTED : sources[0]?.source || SELECTED);
    let query = "";

    const element = document.createElement("div");
    element.className = "popover popover--flush popover--fixed columns-picker";
    element.setAttribute("role", "dialog");
    element.setAttribute("aria-label", multiple ? "Choose columns" : "Choose a column");
    element.innerHTML = '<div class="columns-picker-search">'
        + searchFieldHtml({fill: true, small: true, attributes: {
            placeholder: "Search all columns", "aria-label": "Search all columns", autocomplete: "off", spellcheck: "false",
        }})
        + '</div><div class="columns-picker-body">'
        + '<div class="columns-picker-sources" role="group" aria-label="Sources"></div>'
        + '<div class="columns-picker-fields" role="group" aria-label="Columns"></div>'
        + "</div>" + (multiple ? '<div class="columns-picker-footer"><span class="columns-picker-count" aria-live="polite"></span>'
            + '<button type="button" class="btn btn--ghost btn--sm" data-columns-clear>Clear</button></div>' : "");
    document.body.appendChild(element);
    const search = /** @type {HTMLInputElement} */ (element.querySelector(".search-field-input"));
    const body = /** @type {HTMLElement} */ (element.querySelector(".columns-picker-body"));
    const sourceList = /** @type {HTMLElement} */ (element.querySelector(".columns-picker-sources"));
    const fieldList = /** @type {HTMLElement} */ (element.querySelector(".columns-picker-fields"));

    /** @param {string} key */
    const isPicked = (key) => picked.some((column) => columnKey(column) === key);

    /** @param {BuilderColumn[]} next */
    const pick = (next) => {
        picked = order(next);
        onChange(picked);
    };

    /** @param {string} value @param {string} label @param {number} count @param {{title?: string}} [options] */
    const sourceButton = (value, label, count, {title = ""} = {}) => '<button type="button" class="columns-picker-source'
        + (value === source ? " is-active" : "") + '" data-columns-source="' + escapeHtml(value) + '"'
        + ' aria-pressed="' + (value === source) + '"' + (title !== "" ? ` data-tooltip="${escapeHtml(title)}"` : "") + ">"
        + '<span class="columns-picker-source-label">' + escapeHtml(label) + "</span>"
        + (count > 0 ? badgeHtml(formatCount(count), {tone: "accent", small: true}) : "") + "</button>";

    const drawSources = () => {
        let family = "";
        sourceList.innerHTML = (multiple ? sourceButton(SELECTED, "Selected", picked.length) : "") + sources.map((entry) => {
            const heading = entry.family !== family && entry.family !== ""
                ? columnCategoryHeadingHtml(entry.family) : "";
            family = entry.family;
            const count = multiple ? picked.filter((column) => column.source === entry.source).length : 0;
            return heading + sourceButton(entry.source, entry.label, count, {title: entry.title});
        }).join("");
    };

    /** Why a column cannot be picked, or "". A picked one can always be taken off. @param {string} key */
    const refusalOf = (key) => {
        const column = columnOfKey(key);
        if (isPicked(key)) {
            return "";
        }
        const entry = entryOf.get(column.source);
        return entry?.disabled ? entry.title : refusal(column, picked);
    };

    /** @param {string} key @param {string} label @param {{optClass?: string, title?: string}} option @returns {string} */
    const fieldHtml = (key, label, option) => {
        const checked = isPicked(key);
        const refused = refusalOf(key);
        const title = refused || option.title || "";
        const attributes = 'data-columns-field="' + escapeHtml(key) + '"' + (refused === "" ? "" : " disabled");
        const row = '<div class="columns-picker-field' + (refused === "" ? "" : " is-disabled") + (option.optClass ? " " + escapeHtml(option.optClass) : "") + '"'
            + (title !== "" ? ` data-tooltip="${escapeHtml(title)}"` : "") + ">";
        if (!multiple) {
            return row + `<button type="button" class="columns-picker-choice${checked ? " is-active" : ""}" ${attributes}${checked ? ' aria-current="true"' : ""}>`
                + escapeHtml(label) + "</button></div>";
        }
        return row + `<label><input type="checkbox" ${attributes}${checked ? " checked" : ""}><span>` + escapeHtml(label) + "</span></label>"
            + '<button type="button" class="columns-picker-only" tabindex="-1" data-columns-only="' + escapeHtml(key) + '">Only</button></div>';
    };

    /** @param {string} value @param {(field: *) => boolean} keep @returns {Array<{key: string, label: string, option: *}>} */
    const fieldsOfSource = (value, keep) => {
        const current = picked.filter((column) => column.source === value).map((column) => column.field);
        return buildFieldOptions(groups, value, current[0] || "", () => {}, false)
            .filter((option) => option.value !== "" && keep(option))
            .map((option) => ({key: value + "." + option.value, label: option.label, option}));
    };

    const drawFields = () => {
        if (loadPopulation && query === "" && source !== SELECTED) {
            ensureGroupFieldPopulation(source, () => {
                if (open?.element === element) {
                    drawFields();
                }
            });
        }
        const focused = document.activeElement instanceof HTMLElement ? document.activeElement.dataset.columnsField : undefined;
        body.classList.toggle("columns-picker-body--search", query !== "");
        /** @type {Array<{label: string, fields: Array<{key: string, label: string, option: *}>}>} */
        let groupsShown = [];
        if (query !== "") {
            const terms = query.split(/\s+/);
            groupsShown = sources.map((entry) => ({
                label: entry.label,
                fields: fieldsOfSource(entry.source, (option) => {
                    const text = [entry.family, entry.label, option.label].join(" ").toLowerCase();
                    return terms.every((term) => text.includes(term));
                }),
            }));
        } else if (source === SELECTED) {
            groupsShown = sources.map((entry) => ({
                label: entry.label,
                fields: fieldsOfSource(entry.source, (option) => isPicked(entry.source + "." + option.value)),
            }));
        } else {
            groupsShown = [{label: "", fields: fieldsOfSource(source, () => true)}];
        }
        groupsShown = groupsShown.filter((group) => group.fields.length > 0);
        fieldList.innerHTML = groupsShown.map((group) => (group.label !== "" ? columnCategoryHeadingHtml(group.label) : "")
            + group.fields.map((field) => fieldHtml(field.key, field.label, field.option)).join("")).join("")
            || emptyLineHtml(query !== "" ? "No columns found." : "No columns selected. Pick a source on the left.");
        if (focused) {
            /** @type {HTMLElement|null} */ (fieldList.querySelector(`[data-columns-field="${CSS.escape(focused)}"]`))?.focus({preventScroll: true});
        }
        if (!multiple) {
            return;
        }
        const shown = groupsShown.reduce((total, group) => total + group.fields.length, 0);
        const selectedText = countText(picked.length, "column", "columns");
        /** @type {HTMLElement} */ (element.querySelector(".columns-picker-count")).textContent = query !== ""
            ? countText(shown, "match", "matches") + ", " + selectedText + " selected"
            : selectedText;
        /** @type {HTMLButtonElement} */ (element.querySelector("[data-columns-clear]")).disabled = picked.length === 0;
    };

    /** @param {string} value */
    const showSource = (value) => {
        source = value;
        query = "";
        search.value = "";
        drawSources();
        drawFields();
        revealPicked();
    };

    /** Scrolls the first checked column of a source, and the source itself, into view. */
    const revealPicked = () => {
        sourceList.querySelector(".is-active")?.scrollIntoView?.({block: "nearest"});
        fieldList.scrollTop = 0;
        const first = fieldList.querySelector(PICKED);
        if (first && source !== SELECTED) {
            first.closest(".columns-picker-field")?.scrollIntoView?.({block: "center"});
        }
    };

    /** @param {boolean} restoreFocus */
    const close = (restoreFocus) => {
        if (open?.element !== element) {
            return;
        }
        open = null;
        menu.release();
        window.removeEventListener("resize", position);
        window.removeEventListener("scroll", position, true);
        element.remove();
        onClose(restoreFocus);
    };

    /** The side of its field the picker opened on, which it keeps while its list fits there. */
    let side = /** @type {"under" | "over" | ""} */ ("");
    const position = () => {
        const rect = anchor.getBoundingClientRect();
        element.style.maxHeight = "";
        const full = element.offsetHeight || 420;
        const below = window.innerHeight - rect.bottom - 12;
        const above = rect.top - 12;
        // A search that narrows the list, or a scroll, keeps the picker on the side it opened on
        // while the list fits there, so it never jumps across its field while a person types.
        const need = Math.min(full, MIN_HEIGHT);
        const under = side === "under" && below >= need ? true
            : side === "over" && above >= need ? false
                : below >= full || below >= above;
        side = under ? "under" : "over";
        // A short window leaves a shorter list, so the picker never lies over its own cell.
        const height = Math.min(full, Math.max(MIN_HEIGHT, under ? below : above));
        element.style.maxHeight = height + "px";
        const top = under ? rect.bottom + 4 : rect.top - height - 4;
        element.style.left = Math.floor(Math.max(8, Math.min(rect.left, window.innerWidth - element.offsetWidth - 8))) + "px";
        element.style.top = Math.floor(Math.max(8, Math.min(top, window.innerHeight - height - 8))) + "px";
    };

    element.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const choice = target?.closest(".columns-picker-choice");
        if (choice instanceof HTMLElement) {
            pickOnly(String(choice.dataset.columnsField));
            return;
        }
        const sourceChoice = target?.closest("[data-columns-source]");
        if (sourceChoice instanceof HTMLElement) {
            const value = sourceChoice.dataset.columnsSource || SELECTED;
            showSource(value);
            /** @type {HTMLElement|null} */ (sourceList.querySelector(".is-active"))?.focus({preventScroll: true});
            return;
        }
        const only = target?.closest("[data-columns-only]");
        if (only instanceof HTMLElement) {
            pickOnly(String(only.dataset.columnsOnly));
            return;
        }
        if (target?.closest("[data-columns-clear]")) {
            pick([]);
            drawSources();
            drawFields();
            search.focus();
        }
    });

    /** @param {string} key */
    const pickOnly = (key) => {
        // The column a cell already names is no change.
        if (multiple || !isPicked(key)) {
            pick([columnOfKey(key)]);
        }
        close(true);
    };

    element.addEventListener("change", (event) => {
        const box = event.target instanceof HTMLInputElement ? event.target : null;
        const key = box?.dataset.columnsField;
        if (!box || !key) {
            return;
        }
        pick(box.checked ? [...picked, columnOfKey(key)] : picked.filter((column) => columnKey(column) !== key));
        drawSources();
        // The Selected list keeps a column that was just unchecked until the list is drawn
        // again, so a misplaced click is undone with another.
        if (source !== SELECTED || query !== "") {
            drawFields();
        }
    });

    search.addEventListener("input", () => {
        query = search.value.trim().toLowerCase();
        drawFields();
        fieldList.scrollTop = 0;
        // The list is shorter or longer now, so the picker is placed again and ends against its
        // field on the side it opened on.
        position();
    });

    element.addEventListener("keydown", (event) => onKeydown(event));

    /** @param {KeyboardEvent} event */
    const onKeydown = (event) => {
        const target = /** @type {HTMLElement} */ (event.target);
        const boxes = /** @type {HTMLElement[]} */ ([...fieldList.querySelectorAll("[data-columns-field]:not(:disabled)")]);
        const buttons = /** @type {HTMLElement[]} */ ([...sourceList.querySelectorAll("[data-columns-source]")]);
        const box = boxes.indexOf(target);
        const button = buttons.indexOf(target);
        const step = event.key === "ArrowDown" ? 1 : (event.key === "ArrowUp" ? -1 : 0);
        if (target === search) {
            if (step !== 0) {
                event.preventDefault();
                (boxes.find((candidate) => candidate.matches(PICKED)) || boxes[0])?.focus();
            } else if (event.key === "Enter" && !multiple && query !== "" && boxes[0]) {
                // A picker of one column takes the first match from the search box.
                event.preventDefault();
                pickOnly(String(boxes[0].dataset.columnsField));
            }
            return;
        }
        if (step !== 0 && (box >= 0 || button >= 0)) {
            event.preventDefault();
            const list = box >= 0 ? boxes : buttons;
            const next = list[(box >= 0 ? box : button) + step];
            if (!next) {
                if (step < 0) {
                    search.focus();
                }
                return;
            }
            if (button >= 0) {
                showSource(next.dataset.columnsSource || SELECTED);
                /** @type {HTMLElement|null} */ (sourceList.querySelector(".is-active"))?.focus();
                return;
            }
            next.focus();
            next.closest(".columns-picker-field")?.scrollIntoView?.({block: "nearest"});
        } else if (event.key === "ArrowLeft" && box >= 0 && query === "") {
            event.preventDefault();
            /** @type {HTMLElement|null} */ (sourceList.querySelector(".is-active"))?.focus();
        } else if (event.key === "ArrowRight" && button >= 0) {
            event.preventDefault();
            boxes[0]?.focus();
        } else if (event.key === "Enter" && box >= 0) {
            event.preventDefault();
            pickOnly(String(target.dataset.columnsField));
        } else if (event.key.length === 1 && event.key !== " " && !event.ctrlKey && !event.altKey && !event.metaKey) {
            event.preventDefault();
            search.value += event.key;
            search.focus();
            search.dispatchEvent(new Event("input", {bubbles: true}));
        }
    };

    drawSources();
    drawFields();
    const menu = openMenu({element, anchor, dismiss: () => close(true), close: () => close(false)});
    open = {element, close};
    position();
    revealPicked();
    window.addEventListener("resize", position);
    window.addEventListener("scroll", position, true);
    search.focus({preventScroll: true});
}

/** Closes the open picker, if there is one. */
export function closeColumnPicker() {
    open?.close(false);
}

/**
 * Opens the picker of a cell's button, or closes it when that button opened it.
 *
 * @param {HTMLElement} button
 * @param {Omit<Parameters<typeof openColumnPicker>[0], "anchor">} config
 */
export function toggleColumnPicker(button, config) {
    if (button.getAttribute("aria-expanded") === "true") {
        closeColumnPicker();
        return;
    }
    button.setAttribute("aria-expanded", "true");
    openColumnPicker({
        ...config,
        anchor: button,
        onClose: (restoreFocus) => {
            button.setAttribute("aria-expanded", "false");
            config.onClose(restoreFocus);
        },
    });
}
