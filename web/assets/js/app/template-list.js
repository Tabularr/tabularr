/**
 * The list of a Templates view, which every preset builder shows: its search, its categories,
 * and its rows. What a template previews and becomes belongs to the builder.
 */
import {escapeHtml, isolate} from "app/core";

const CATEGORIES_STORAGE_KEY = "media_ui_template_categories";

/** @typedef {{id: string, name: string, category: string, description: string, keywords: string[]}} ListedTemplate */

/** Whether the lists group by category, which every builder shares. @returns {boolean} */
export function storedTemplateCategories() {
    try {
        return localStorage.getItem(CATEGORIES_STORAGE_KEY) !== "off";
    } catch {
        // The default also works when browser storage is unavailable.
        return true;
    }
}

/** @param {boolean} enabled */
export function storeTemplateCategories(enabled) {
    try {
        localStorage.setItem(CATEGORIES_STORAGE_KEY, enabled ? "on" : "off");
    } catch {
        // The choice still applies to every builder on this page.
    }
}

/**
 * The templates whose name, description, or keywords hold every word, in displayed order.
 *
 * @template {ListedTemplate} T
 * @param {T[]} templates
 * @param {string} query
 * @param {boolean} categories
 * @returns {T[]}
 */
export function matchTemplates(templates, query, categories) {
    const words = query.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean);
    const matching = templates.filter((template) => {
        const text = [template.name, template.description, ...(template.keywords || [])].join(" ").toLocaleLowerCase();
        return words.every((word) => text.includes(word));
    });
    return matching.sort((a, b) => {
        const categoryOrder = categories
            ? String(a.category || "").localeCompare(String(b.category || ""), undefined, {sensitivity: "base"}) : 0;
        return categoryOrder || a.name.localeCompare(b.name, undefined, {numeric: true, sensitivity: "base"});
    });
}

/**
 * The rows of a list, with a heading per category. A row's button and its checkbox carry the
 * builder's action attributes.
 *
 * @param {ListedTemplate[]} templates in displayed order
 * @param {{categories: boolean, selectedId: string|null, checkedIds: string[], multiple: boolean, busy: boolean,
 *     previewActionHtml: string, selectActionHtml: string, stacked?: boolean, badgeHtml?: (template: ListedTemplate) => string}} options
 *     `stacked` puts a row's badge on a line of its own
 * @returns {string}
 */
export function templateRowsHtml(templates, options) {
    let category = /** @type {string|null} */ (null);
    return templates.map((template) => {
        const id = escapeHtml(String(template.id));
        const name = escapeHtml(String(template.name));
        let categoryHtml = "";
        if (options.categories && template.category !== category) {
            category = template.category;
            categoryHtml = `<h3 class="shared-builder-templates-category">${escapeHtml(String(category || "Other"))}</h3>`;
        }
        const selected = template.id === options.selectedId;
        const checked = options.checkedIds.includes(template.id) ? " checked" : "";
        const checkHtml = options.multiple
            ? `<label class="checkbox-hit-area"><input type="checkbox" data-template-id="${id}" ${options.selectActionHtml}`
                + ` aria-label="Import ${isolate(name)}"${escapeHtml(checked)}${options.busy ? " disabled" : ""}><span class="checkbox-hit-area__ring"></span></label>`
            : "";
        const modeClass = (options.multiple ? " shared-builder-templates-choice--multiple" : "") + (selected ? " is-selected" : "");
        const selectedClass = (selected ? " shared-builder-templates-item--selected" : "") + (options.stacked ? " shared-builder-templates-item--stacked" : "");
        const currentHtml = selected ? ' aria-current="true"' : "";
        const badgeHtml = options.badgeHtml?.(template) ?? "";
        return `${categoryHtml}<div class="shared-builder-templates-choice${escapeHtml(modeClass)}">${checkHtml}`
            + `<button class="shared-builder-templates-item${escapeHtml(selectedClass)}" type="button" data-template-id="${id}"`
            + ` ${options.previewActionHtml} data-tooltip="${name}"${currentHtml}>`
            + `<span class="shared-builder-templates-item-name">${name}</span>${badgeHtml}</button></div>`;
    }).join("");
}

/**
 * Draws a list's rows again. The row that has the focus keeps it, so a choice made with a key does
 * not lose its place.
 *
 * @param {HTMLElement} list
 * @param {string} html
 */
export function replaceTemplateRows(list, html) {
    const scrollTop = list.scrollTop;
    const active = document.activeElement;
    const focusedId = active instanceof HTMLElement && list.contains(active) && active.matches(".shared-builder-templates-item")
        ? active.dataset.templateId : undefined;
    list.innerHTML = html;
    list.scrollTop = scrollTop;
    if (focusedId !== undefined) {
        listedRows(list).find((row) => row.dataset.templateId === focusedId)?.focus({preventScroll: true});
    }
}

/** @param {HTMLElement} list @returns {HTMLElement[]} */
function listedRows(list) {
    return /** @type {HTMLElement[]} */ ([...list.querySelectorAll(".shared-builder-templates-item")]);
}

/**
 * Moves the focus through a list's rows with the arrow keys, Home, and End. It chooses nothing, so a
 * key that moves asks for nothing. Enter and Space click the row, as on any button.
 *
 * @param {HTMLElement} list
 */
export function wireTemplateListKeys(list) {
    if (list.dataset.rowKeys === "1") {
        return;
    }
    list.dataset.rowKeys = "1";
    list.addEventListener("keydown", (event) => {
        const rows = listedRows(list);
        const at = rows.findIndex((row) => row === event.target);
        const step = {ArrowDown: at + 1, ArrowUp: at - 1, Home: 0, End: rows.length - 1}[event.key];
        if (at < 0 || step === undefined || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
            return;
        }
        event.preventDefault();
        rows[Math.min(Math.max(step, 0), rows.length - 1)].focus();
    });
}
