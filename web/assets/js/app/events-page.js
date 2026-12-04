/**
 * The Events settings page: its live Mercure refresh and its expandable detail rows.
 */

import {registerPageInit} from "app/page-init";

/**
 * @param {HTMLElement} filters
 * @param {string} name
 * @returns {string}
 */
function fieldValue(filters, name) {
    const field = filters.querySelector(`[name="${name}"]`);
    if (field instanceof HTMLInputElement || field instanceof HTMLSelectElement) {
        return field.value;
    }
    return "";
}

/**
 * The filters live in `#events-filters`, which is the card holding the toolbar and the
 * table rather than a form, because the card sits inside the page's settings form and a
 * form inside a form is dropped by the parser.
 */
function filtersAreDefault() {
    const filters = document.getElementById("events-filters");
    if (!(filters instanceof HTMLElement)) {
        return false;
    }
    return fieldValue(filters, "level") === "info"
        && fieldValue(filters, "domain") === ""
        && fieldValue(filters, "q") === ""
        && (fieldValue(filters, "per_page") === "50" || fieldValue(filters, "per_page") === "");
}

function isPageOne() {
    const pager = document.getElementById("events-pagination");
    if (!(pager instanceof HTMLElement)) {
        return true;
    }
    return pager.dataset.page === "1";
}

function bindDetailToggles(root) {
    root.querySelectorAll("[data-event-toggle]").forEach((button) => {
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }
        if (button.dataset.eventToggleBound === "1") {
            return;
        }
        button.dataset.eventToggleBound = "1";
        button.addEventListener("click", () => {
            const id = button.getAttribute("aria-controls");
            if (!id) {
                return;
            }
            const detail = document.getElementById(id);
            if (!(detail instanceof HTMLElement)) {
                return;
            }
            const open = detail.hasAttribute("hidden");
            if (open) {
                detail.removeAttribute("hidden");
            } else {
                detail.setAttribute("hidden", "");
            }
            root.querySelectorAll("[data-event-toggle]").forEach((control) => {
                if (control.getAttribute("aria-controls") !== id) {
                    return;
                }
                control.setAttribute("aria-expanded", open ? "true" : "false");
                if (control instanceof HTMLElement && control.dataset.eventToggle === "chevron") {
                    control.setAttribute("aria-label", open ? "Hide event details" : "Show event details");
                }
            });
        });
    });
}

/**
 * @param {Event} event
 */
function onEventsFlushed(event) {
    const table = document.getElementById("events-table");
    if (!(table instanceof HTMLElement) || !(event instanceof CustomEvent)) {
        return;
    }
    const payload = event.detail;
    if (!payload) {
        return;
    }
    const refresh = document.getElementById("events-refresh");
    if (filtersAreDefault() && isPageOne()) {
        if (window.htmx) {
            window.htmx.trigger(table, "htmx:abort");
            window.htmx.trigger(table, "refresh");
        }
        return;
    }
    if (refresh instanceof HTMLElement) {
        refresh.hidden = false;
        const rows = Array.isArray(payload.rows) ? payload.rows.length : 0;
        refresh.textContent = rows > 0 ? rows + " New Events" : "New Events";
    }
}

function initEventsPage() {
    const table = document.getElementById("events-table");
    if (!(table instanceof HTMLElement)) {
        return;
    }
    bindDetailToggles(table);
    table.addEventListener("htmx:afterSwap", () => bindDetailToggles(table));

    window.addEventListener("events-flushed-event", onEventsFlushed);
}

registerPageInit("events", initEventsPage);

export {initEventsPage, onEventsFlushed};
