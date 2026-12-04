/**
 * The history range and the task kind the Task Dashboard opens with, which are the ones last
 * picked in this browser.
 *
 * They live in `localStorage` rather than on the install, because everybody who signs in shares
 * one account, and a setting would let one person's pick change another's page. The dashboard
 * loads in one request after the page, so the remembered choices go into that request and the
 * list is drawn once. The server reads an unknown value as the default.
 *
 * Only a control's own change saves, and each control saves its own choice alone. A live reload
 * sends what the page shows and saves nothing. A link that names runs draws a shell without
 * `data-task-dashboard-remembered`, so it neither reads a choice nor changes one.
 *
 * The Active Now switch in the page head is remembered the same way, and its choice goes into
 * every first request, a link's too, because a hidden Active Now hides no run: the history lists
 * every run either way. The dashboard draws the choice into its `active_now` field, which every
 * later read of a region includes, so the switch writes that field and reads Active Now again.
 */
import {registerActions} from "app/actions";

/** The localStorage key of the Active Now switch, "off" while it is off. */
const ACTIVE_NOW_KEY = "task_dashboard_active_now";

/** The localStorage key of each remembered field. */
const STORAGE_KEYS = new Map([
    ["date_range", "task_dashboard_date_range"],
    ["kind", "task_dashboard_kind"],
]);

/**
 * @param {string} key
 * @returns {string} the remembered value, or "" when there is none
 */
function remembered(key) {
    try {
        return window.localStorage.getItem(key) ?? "";
    } catch {
        return "";
    }
}

/**
 * Adds the remembered choices to the first request of a plain visit.
 *
 * @param {Event} event `htmx:configRequest`
 */
function addRememberedChoices(event) {
    const detail = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail);
    if (!(detail?.elt instanceof HTMLElement)) {
        return;
    }
    if (detail.elt.id === "task-activity-content" && remembered(ACTIVE_NOW_KEY) === "off") {
        detail.parameters.active_now = "off";
    }
    if (!detail.elt.hasAttribute("data-task-dashboard-remembered")) {
        return;
    }
    // HTMX hands over its parameters as a proxy of the form data, so each is set in place.
    STORAGE_KEYS.forEach((key, field) => {
        const value = remembered(key);
        if (value !== "") {
            detail.parameters[field] = value;
        }
    });
}

// Registered as this module loads, which is before htmx processes the page and sends that request.
document.addEventListener("htmx:configRequest", addRememberedChoices);

registerActions({
    "task-dashboard.active-now": (element) => {
        const on = element instanceof HTMLInputElement && element.checked;
        try {
            window.localStorage.setItem(ACTIVE_NOW_KEY, on ? "on" : "off");
        } catch {
            // A browser that refuses storage still shows or hides Active Now for this visit.
        }
        const field = document.querySelector("#task-activity-content input[name='active_now']");
        if (field instanceof HTMLInputElement) {
            field.value = on ? "on" : "off";
        }
        const region = document.getElementById("td-active-results");
        if (region && window.htmx) {
            window.htmx.trigger(region, "refresh");
        }
    },
    "task-dashboard.active-now-mount": (element) => {
        if (element instanceof HTMLInputElement) {
            element.checked = remembered(ACTIVE_NOW_KEY) !== "off";
        }
    },
    "task-dashboard.remember": (element, event) => {
        const input = event.target;
        const key = input instanceof HTMLInputElement ? STORAGE_KEYS.get(input.name) : undefined;
        if (key === undefined) {
            return;
        }
        try {
            window.localStorage.setItem(key, /** @type {HTMLInputElement} */ (input).value);
        } catch {
            // A browser that refuses storage still filters the list for this visit.
        }
    },
});
