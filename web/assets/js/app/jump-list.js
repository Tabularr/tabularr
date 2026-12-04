/** Search and keyboard navigation within server-rendered jump lists. */

let initialized = false;

/**
 * Filters one list and notifies its host about the visible rows.
 * @param {HTMLInputElement} input
 */
export function filterJumpList(input) {
    const root = input.closest("[data-jump-list]");
    const body = root?.querySelector("[data-jump-list-body]");
    if (!body) {
        return;
    }
    const needle = input.value.trim().toLowerCase();
    const rows = /** @type {HTMLElement[]} */ (Array.from(body.querySelectorAll("[data-jump-list-search-text]")));
    let visible = 0;
    rows.forEach((row) => {
        const match = needle === "" || (row.dataset.jumpListSearchText || "").toLowerCase().includes(needle);
        row.hidden = !match;
        visible += match ? 1 : 0;
    });
    const noMatch = /** @type {HTMLElement | null} */ (body.querySelector("[data-jump-list-no-match]"));
    if (noMatch) {
        noMatch.hidden = rows.length === 0 || visible > 0;
    }
    root?.dispatchEvent(new CustomEvent("jump-list:filtered", {bubbles: true}));
}

/**
 * Returns the visible row links in document order.
 * @param {Element} panel
 * @returns {HTMLElement[]}
 */
function visibleLinks(panel) {
    return /** @type {HTMLElement[]} */ (Array.from(panel.querySelectorAll("[data-jump-list-link]")))
        .filter((link) => !link.closest("[hidden]"));
}

/**
 * Routes arrows from a search box, row link or row action within its own list.
 * @param {KeyboardEvent} event
 */
function onKeydown(event) {
    const target = event.target instanceof Element ? event.target : null;
    const panel = target?.closest("[data-jump-list]");
    if (!target || !panel || event.isComposing || target.closest("[data-path-list-form]")) {
        return;
    }
    const search = target.closest("[data-jump-list-search]");
    // Enter in the box never reaches a form around the list. In a Move or Copy dialog it
    // would otherwise submit the move when the filter matches nothing.
    if (event.key === "Enter" && search) {
        event.preventDefault();
    }
    const links = visibleLinks(panel);
    if (links.length === 0) {
        return;
    }
    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
        event.preventDefault();
        if (search) {
            links[event.key === "ArrowDown" ? 0 : links.length - 1].focus();
            return;
        }
        const row = target.closest("[data-jump-list-search-text]");
        const link = /** @type {HTMLElement | null} */ (row?.querySelector("[data-jump-list-link]") || null);
        const index = link ? links.indexOf(link) : -1;
        if (index < 0) {
            links[0].focus();
            return;
        }
        const next = index + (event.key === "ArrowDown" ? 1 : -1);
        if (next < 0) {
            /** @type {HTMLInputElement | null} */ (panel.querySelector("[data-jump-list-search]"))?.focus();
            return;
        }
        links[Math.min(next, links.length - 1)].focus();
        return;
    }
    if (event.key === "Enter" && search) {
        links[0].click();
    }
}

/** Installs delegated behavior for lists already present and lists swapped in later. */
export function initJumpLists() {
    if (initialized) {
        return;
    }
    initialized = true;
    document.addEventListener("input", (event) => {
        if (event.target instanceof HTMLInputElement && event.target.matches("[data-jump-list-search]")) {
            filterJumpList(event.target);
        }
    });
    document.addEventListener("keydown", onKeydown);
    document.addEventListener("htmx:afterSwap", (event) => {
        const target = /** @type {CustomEvent} */ (event).detail?.target || event.target;
        if (target instanceof Element) {
            const input = target.matches("[data-jump-list-search]") ? target : target.querySelector("[data-jump-list-search]");
            if (input instanceof HTMLInputElement) {
                input.focus();
            }
        }
    });
}
