/**
 * The Events settings page: its live Mercure refresh and its expandable detail rows.
 *
 * `#events-table` carries `data-live-morph`, so a refresh patches only the rows that changed,
 * and the focus, the scroll, and the open details stay as the person left them.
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

/**
 * Shows or hides one event's detail row and keeps both of its toggles in step.
 *
 * @param {HTMLElement} root the table
 * @param {string} id the detail row's id
 * @param {boolean} open
 */
function setDetailOpen(root, id, open) {
    const detail = document.getElementById(id);
    if (!(detail instanceof HTMLElement)) {
        return;
    }
    detail.hidden = !open;
    root.querySelectorAll("[data-event-toggle]").forEach((control) => {
        if (control.getAttribute("aria-controls") !== id) {
            return;
        }
        control.setAttribute("aria-expanded", open ? "true" : "false");
        if (control instanceof HTMLElement && control.dataset.eventToggle === "chevron") {
            control.setAttribute("aria-label", open ? "Hide event details" : "Show event details");
        }
    });
}

/**
 * Answers every detail toggle in the table with one listener, and keeps the open details open
 * across a refresh.
 *
 * The table is patched in place by `data-live-morph`, which draws each row as the server
 * renders it, closed. The details the person opened are held here by id and opened again after
 * each swap, so a live refresh leaves them as they were. A detail whose event left the page
 * leaves the set.
 *
 * @param {HTMLElement} root the table
 */
function bindDetailToggles(root) {
    /** @type {Set<string>} */
    const open = new Set();
    root.addEventListener("click", (event) => {
        const button = event.target instanceof Element ? event.target.closest("[data-event-toggle]") : null;
        const id = button?.getAttribute("aria-controls") || "";
        if (id === "") {
            return;
        }
        const detail = document.getElementById(id);
        if (!(detail instanceof HTMLElement)) {
            return;
        }
        const opening = detail.hidden;
        if (opening) {
            open.add(id);
        } else {
            open.delete(id);
        }
        setDetailOpen(root, id, opening);
    });
    root.addEventListener("htmx:afterSwap", () => {
        for (const id of Array.from(open)) {
            if (document.getElementById(id) === null) {
                open.delete(id);
                continue;
            }
            setDetailOpen(root, id, true);
        }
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
        if (rows === 1) {
            refresh.textContent = "1 New Event";
        } else {
            refresh.textContent = rows > 0 ? rows + " New Events" : "New Events";
        }
    }
}

function initEventsPage() {
    const table = document.getElementById("events-table");
    if (!(table instanceof HTMLElement)) {
        return;
    }
    bindDetailToggles(table);

    window.addEventListener("events-flushed-event", onEventsFlushed);
}

registerPageInit("events", initEventsPage);

export {initEventsPage, onEventsFlushed};
