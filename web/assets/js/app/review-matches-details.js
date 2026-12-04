/**
 * Metadata Matches' Details: what each candidate was scored on, opened for the whole page by the
 * toolbar switch, for one title by its Details button, or for one candidate by the double
 * chevron at the right edge of its summary. None asks the server, because every candidate's
 * Details is drawn with the page and only hidden.
 *
 * The page's choice is remembered in this browser and kept on the page's box, whose inside a
 * view, a type or a page replaces, so it outlasts each swap. A title's own choice is kept on its
 * row and holds until the switch is used again, and a candidate's own choice is kept on the
 * candidate and holds until its title's button or the switch is used again.
 *
 * On a Matched view, Details opens a title's comparison with each provider's record, and Rematch
 * opens what a person needs to choose another match, which stays closed below it until then,
 * because the title is matched already. Rematch moves the focus to its search field.
 */
import {registerActions} from "app/actions";

const STORAGE_KEY = "review_matches_details";

/** @returns {boolean} Whether this browser last turned Details on for the page. */
export function rememberedDetails() {
    try {
        return localStorage.getItem(STORAGE_KEY) === "1";
    } catch {
        return false;
    }
}

/** @param {boolean} on */
function rememberDetails(on) {
    try {
        localStorage.setItem(STORAGE_KEY, on ? "1" : "0");
    } catch {
        // A browser that refuses storage still opens Details for this visit.
    }
}

/**
 * Whether a title shows its Details: its own choice, else the page's.
 *
 * @param {HTMLElement} row
 * @returns {boolean}
 */
export function detailsOpen(row) {
    const own = row.dataset.details;
    if (own === "open" || own === "closed") {
        return own === "open";
    }
    const scope = row.closest("[data-details-scope]");
    return scope instanceof HTMLElement && scope.dataset.details === "on";
}

/**
 * Whether a candidate shows its Details: its own choice, else its title's.
 *
 * @param {HTMLElement} candidate
 * @returns {boolean}
 */
export function candidateOpen(candidate) {
    const own = candidate.dataset.details;
    if (own === "open" || own === "closed") {
        return own === "open";
    }
    const row = candidate.closest("[data-match-target]");
    return row instanceof HTMLElement && detailsOpen(row);
}

/** @param {HTMLElement} candidate */
function syncCandidate(candidate) {
    const open = candidateOpen(candidate);
    candidate.classList.toggle("is-details", open);
    candidate.querySelector("[data-action='review-matches.candidate-details']")?.setAttribute("aria-expanded", String(open));
}

/**
 * Draws a title and each of its candidates with the Details they show. `forget` ends each
 * candidate's own choice first, which the title's button and the switch do.
 *
 * @param {HTMLElement} row
 * @param {boolean} [forget]
 */
function syncRow(row, forget = false) {
    const open = detailsOpen(row);
    row.classList.toggle("is-details", open);
    row.querySelector("[data-action='review-matches.title-details']")?.setAttribute("aria-pressed", String(open));
    for (const candidate of row.querySelectorAll(".pm-candidate")) {
        if (candidate instanceof HTMLElement) {
            if (forget) {
                delete candidate.dataset.details;
            }
            syncCandidate(candidate);
        }
    }
}

/**
 * Opens or closes Details for every title in the box, ending each title's own choice.
 *
 * @param {HTMLElement} scope
 * @param {boolean} on
 */
export function setPageDetails(scope, on) {
    scope.dataset.details = on ? "on" : "off";
    for (const row of scope.querySelectorAll("[data-match-target]")) {
        if (row instanceof HTMLElement) {
            delete row.dataset.details;
            syncRow(row, true);
        }
    }
}

/**
 * The page's choice a swapped-in view, type or page draws with: the one the page's box holds
 * from this visit, else the one this browser remembered. The box answers first because a
 * browser that refuses storage remembers nothing, and Details would close on every swap.
 *
 * @param {HTMLElement|null} scope
 * @returns {boolean}
 */
export function pageDetails(scope) {
    const held = scope?.dataset.details;
    return held === "on" || held === "off" ? held === "on" : rememberedDetails();
}

/**
 * @param {HTMLElement} element
 * @returns {HTMLElement|null}
 */
function scopeOf(element) {
    const scope = element.closest("[data-details-scope]");
    return scope instanceof HTMLElement ? scope : null;
}

/**
 * @param {HTMLElement} element
 * @returns {HTMLElement|null}
 */
function rowOf(element) {
    const row = element.closest("[data-match-target]");
    return row instanceof HTMLElement ? row : null;
}

/**
 * Opens or closes a title's Rematch, which the button names with `aria-controls`, and says on the
 * button whether it is open, both to a screen reader and with the look of a pressed button, as the
 * title's Details button has while its comparison is open.
 *
 * @param {HTMLElement} button
 * @returns {boolean} Whether it is open now.
 */
export function toggleRematch(button) {
    const panel = document.getElementById(button.getAttribute("aria-controls") ?? "");
    if (!(panel instanceof HTMLElement)) {
        return false;
    }
    const open = panel.hidden;
    panel.hidden = !open;
    button.setAttribute("aria-expanded", String(open));
    button.classList.toggle("btn--active", open);
    button.closest("[data-match-target]")?.classList.toggle("is-rematch", open);
    if (open) {
        panel.querySelector("input[type='search']")?.focus();
    }
    return open;
}

registerActions({
    "review-matches.rematch": (button) => {
        toggleRematch(button);
    },
    "review-matches.details": (input) => {
        const on = input instanceof HTMLInputElement && input.checked;
        rememberDetails(on);
        const scope = scopeOf(input);
        if (scope) {
            setPageDetails(scope, on);
        }
    },
    "review-matches.details-mount": (input) => {
        const scope = scopeOf(input);
        const on = pageDetails(scope);
        if (input instanceof HTMLInputElement) {
            input.checked = on;
        }
        if (scope) {
            setPageDetails(scope, on);
        }
    },
    "review-matches.title-details": (button) => {
        const row = rowOf(button);
        if (row) {
            row.dataset.details = detailsOpen(row) ? "closed" : "open";
            syncRow(row, true);
        }
    },
    "review-matches.candidate-details": (button) => {
        const candidate = button.closest(".pm-candidate");
        if (candidate instanceof HTMLElement) {
            candidate.dataset.details = candidateOpen(candidate) ? "closed" : "open";
            syncCandidate(candidate);
        }
    },
    "review-matches.candidate-details-mount": (button) => {
        const candidate = button.closest(".pm-candidate");
        if (candidate instanceof HTMLElement) {
            syncCandidate(candidate);
        }
    },
    "review-matches.title-details-mount": (button) => {
        const row = rowOf(button);
        if (row) {
            syncRow(row);
        }
    },
});
