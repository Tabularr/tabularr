/**
 * Metadata Matches' Details: what each candidate was scored on, opened for the whole page by the
 * toolbar switch, for one title by its Details button, or for one candidate by the double
 * chevron at the right edge of its summary. None asks the server, because every candidate's
 * Details is drawn with the page and only hidden.
 *
 * The switch's choice is remembered in this browser for each view alone, whichever kind or page
 * it shows, and kept on the page's box with the view it is for, so it outlasts a swap of the kind
 * or the page. The page draws each view with its own default, on for a Matched view and off for
 * every other, so the script applies only a remembered choice that differs and a view never opens
 * a moment after it shows. A title's own choice is kept on its row and holds until the switch is
 * used again, and a candidate's own choice is kept on the candidate and holds until its title's
 * button or the switch is used again.
 *
 * On a Matched view, Details opens a title's comparison with each provider's record, and Rematch
 * opens what a person needs to choose another match, which stays closed below it until then,
 * because the title is matched already. Rematch moves the focus to its search field.
 */
import {registerActions} from "app/actions";

const STORAGE_PREFIX = "review_matches_details:";

/** The one choice every view shared before each view kept its own, which nothing reads. */
const SHARED_KEY = "review_matches_details";

try {
    localStorage.removeItem(SHARED_KEY);
} catch {
    // A browser that refuses storage holds nothing to remove.
}

/**
 * @param {string} view
 * @returns {boolean|null} Whether this browser last turned Details on for the view, or null when it never chose.
 */
export function rememberedDetails(view) {
    try {
        const held = localStorage.getItem(STORAGE_PREFIX + view);
        return held === "1" || held === "0" ? held === "1" : null;
    } catch {
        return null;
    }
}

/**
 * @param {string} view
 * @param {boolean} on
 */
function rememberDetails(view, on) {
    try {
        localStorage.setItem(STORAGE_PREFIX + view, on ? "1" : "0");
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
 * The choice a swapped-in kind or page of a view draws with: the one the page's box holds for the
 * view from this visit, else the one this browser remembered for it, else the view's default. The
 * box answers first because a browser that refuses storage remembers nothing, and Details would
 * go back to the default on every swap.
 *
 * @param {HTMLElement|null} scope
 * @param {string} view
 * @param {boolean} fallback The view's default, which the page drew.
 * @returns {boolean}
 */
export function pageDetails(scope, view, fallback) {
    const held = scope?.dataset.details;
    if (scope?.dataset.detailsView === view && (held === "on" || held === "off")) {
        return held === "on";
    }
    return rememberedDetails(view) ?? fallback;
}

/**
 * @param {HTMLElement} input
 * @returns {{view: string, fallback: boolean}} The view the switch is for and its default.
 */
function switchView(input) {
    return {view: input.dataset.detailsView ?? "", fallback: input.dataset.detailsDefault === "on"};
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
        const {view} = switchView(input);
        rememberDetails(view, on);
        const scope = scopeOf(input);
        if (scope) {
            scope.dataset.detailsView = view;
            setPageDetails(scope, on);
        }
    },
    "review-matches.details-mount": (input) => {
        const scope = scopeOf(input);
        const {view, fallback} = switchView(input);
        const on = pageDetails(scope, view, fallback);
        if (!scope) {
            return;
        }
        scope.dataset.detailsView = view;
        if (on === fallback) {
            // The page drew the view's default, so nothing moves.
            scope.dataset.details = on ? "on" : "off";
            return;
        }
        if (input instanceof HTMLInputElement) {
            input.checked = on;
        }
        setPageDetails(scope, on);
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
