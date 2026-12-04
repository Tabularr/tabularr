/**
 * The token field's suggestion menu: its rows and groups, the checkbox at its foot with the
 * state each surface keeps, and the requests for the catalog and for a host's own library.
 *
 * `app/token-field` builds one per field through `createTokenFieldMenu(context)` and drives it
 * from the field's keys. The menu listens to the text's focus and input itself, and a row is
 * taken through the context's `pick`. STYLE_GUIDELINES "Token field" has the markup.
 */

import {badgeHtml} from "app/badge";
import {openMenu} from "app/menu-controller";
import {pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";
import {libraryGroups, matchRank, memberGroups, prefetchValueCatalogs, suggestionGroups} from "app/value-catalogs";

/**
 * @typedef {import("app/value-catalogs").MenuItem} MenuItem
 * @typedef {import("app/value-catalogs").LibraryResult} LibraryResult
 * @typedef {import("app/value-catalogs").Catalog} Catalog
 * @typedef {import("app/value-catalogs").CatalogEntry} CatalogEntry
 * @typedef {import("app/token-field").TokenFieldOptions} TokenFieldOptions
 * @typedef {import("app/token-field").LeadItem} LeadItem
 */

/**
 * What the menu reads from its field. The field owns the values and adds a picked one.
 * @typedef {Object} TokenFieldMenuContext
 * @property {HTMLElement} host
 * @property {HTMLInputElement} text
 * @property {string} uid           the prefix of the ids the menu gives its list and rows
 * @property {TokenFieldOptions} options
 * @property {LeadItem[]} leadItems
 * @property {(value: string) => string} clean  what a value becomes as a token
 * @property {() => string[]} values
 * @property {() => Catalog | null} catalog
 * @property {(value: string) => CatalogEntry | LeadItem | null} entryFor
 * @property {boolean} namesOnly        whether the values are ids, which a query never names
 * @property {(value: string) => void} pick
 */

/**
 * @typedef {Object} TokenFieldMenu
 * @property {HTMLElement} element
 * @property {boolean} enabled       false for a plain field, whose menu never opens
 * @property {() => boolean} isOpen
 * @property {() => void} open       fetches the catalog first when it has not landed
 * @property {() => void} render     redraws the open menu, or opens it, for the current text
 * @property {() => void} close
 * @property {(step: number) => void} move   moves the highlight, from the first or last row when none is highlighted
 * @property {() => string | null} highlightedValue
 * @property {() => void} focusTextQuietly   focuses the text without opening the menu
 * @property {() => void} destroy
 */

/** The localStorage key of the checkbox, followed by the surface. */
const SHOW_OUTSIDE_KEY = "mediaUi.tokenField.showOutside.";

const PIN_OPTIONS = {zIndex: "260", maxHeight: 320, minWidth: true};

/** How long typing waits before the host's library is asked again. */
const LIBRARY_DELAY_MS = 200;

/** The checkbox's state per surface when storage refused to keep it, which then lasts for the page. */
const pageChoices = new Map();

/**
 * Whether the menus on this surface show the values not in the library: the stored choice,
 * or the page's when storage refused it, else the surface's default. Every menu reads it
 * as it draws, so a change in one field reaches every field on the surface.
 * @param {string} surface
 * @returns {boolean}
 */
export function readShowOutside(surface) {
    if (pageChoices.has(surface)) {
        return pageChoices.get(surface) === true;
    }
    try {
        const stored = window.localStorage.getItem(SHOW_OUTSIDE_KEY + surface);
        if (stored === "1" || stored === "0") {
            return stored === "1";
        }
    } catch { /* storage disabled: the surface's default applies */
    }
    return surface !== "builders";
}

/** @param {string} surface @param {boolean} show */
function writeShowOutside(surface, show) {
    try {
        window.localStorage.setItem(SHOW_OUTSIDE_KEY + surface, show ? "1" : "0");
    } catch { /* storage disabled: the choice lasts until the page reloads */
        pageChoices.set(surface, show);
    }
}

/** Forgets the checkbox states kept for the page. Tests call it between cases. */
export function clearTokenFieldChoices() {
    pageChoices.clear();
}

/**
 * Builds the menu of one token field. The field appends `element` to its host.
 * @param {TokenFieldMenuContext} context
 * @returns {TokenFieldMenu}
 */
export function createTokenFieldMenu(context) {
    const {host, text, uid, options, leadItems} = context;
    const surface = options.surface || "task-options";
    const catalogId = options.catalog || null;
    const enabled = catalogId !== null || (options.source || null) !== null || typeof options.library === "function";

    /** @type {MenuItem[]} */
    let rows = [];
    let highlighted = -1;
    /** @type {(() => void) | null} */
    let untrack = null;
    /** Set while focus returns to the text from the closed menu, which keeps it closed. */
    let quietFocus = false;
    /** @type {LibraryResult | null} the host library's answer for `libraryQuery` */
    let libraryResult = null;
    let libraryQuery = "";
    let libraryRequest = 0;
    /** @type {ReturnType<typeof setTimeout> | undefined} */
    let libraryTimer;
    /** Set once the field is destroyed, so a catalog that lands later draws nothing. */
    let destroyed = false;

    const menu = document.createElement("div");
    menu.className = "menu menu--sm token-field-menu";
    menu.hidden = true;
    const list = document.createElement("div");
    list.className = "menu-scroll";
    list.id = `${uid}-list`;
    list.setAttribute("role", "listbox");
    if (options.label) {
        list.setAttribute("aria-label", options.label);
    }
    const foot = document.createElement("label");
    foot.className = "token-field-menu-foot";
    const checkbox = document.createElement("input");
    checkbox.type = "checkbox";
    checkbox.className = "token-field-show-outside";
    foot.append(checkbox, document.createTextNode("Show values not in the library"));
    menu.append(list, foot);

    if (enabled) {
        text.setAttribute("role", "combobox");
        text.setAttribute("aria-autocomplete", "list");
        text.setAttribute("aria-expanded", "false");
        text.setAttribute("aria-controls", list.id);
    }

    /** @param {number} index */
    const highlight = (index) => {
        const optionRows = [...list.querySelectorAll("[role='option']")];
        highlighted = index >= 0 && index < optionRows.length ? index : -1;
        optionRows.forEach((row, position) => {
            row.classList.toggle("is-highlighted", position === highlighted);
            row.setAttribute("aria-selected", position === highlighted ? "true" : "false");
        });
        const active = optionRows[highlighted];
        if (active) {
            text.setAttribute("aria-activedescendant", active.id);
            active.scrollIntoView?.({block: "nearest"});
        } else {
            text.removeAttribute("aria-activedescendant");
        }
    };

    /** @type {import("app/menu-controller").MenuHandle|null} */
    let escapeLayer = null;

    const close = () => {
        if (menu.hidden) {
            return;
        }
        escapeLayer?.release();
        escapeLayer = null;
        menu.hidden = true;
        list.replaceChildren();
        rows = [];
        highlighted = -1;
        unpinPopover(menu);
        untrack?.();
        untrack = null;
        text.setAttribute("aria-expanded", "false");
        text.removeAttribute("aria-activedescendant");
    };

    /** Asks the host's library for the typed text, at once the first time and after a pause while typing. */
    const requestLibrary = () => {
        const query = text.value.trim();
        if (!options.library || (libraryResult !== null && query === libraryQuery)) {
            return;
        }
        libraryQuery = query;
        clearTimeout(libraryTimer);
        const ask = () => {
            const request = ++libraryRequest;
            void Promise.resolve()
                .then(() => options.library?.(query))
                .catch(() => null)
                .then((result) => {
                    if (request !== libraryRequest) {
                        return;
                    }
                    libraryResult = result && Array.isArray(result.items) ? result : {items: []};
                    render();
                });
        };
        if (libraryResult === null) {
            ask();
        } else {
            libraryTimer = setTimeout(ask, LIBRARY_DELAY_MS);
        }
    };

    /**
     * The lead rows for a query: those not chosen whose name holds the query or whose value
     * equals it.
     * @param {string} query
     * @returns {MenuItem[]}
     */
    const leadRows = (query) => {
        const q = query.trim().toLowerCase();
        const values = context.values();
        return leadItems
            .filter((item) => !values.some((value) => value.toLowerCase() === item.value.toLowerCase()))
            .filter((item) => q === "" || item.label.toLowerCase().includes(q) || item.value.toLowerCase() === q)
            .map((item) => ({value: item.value, label: item.label, code: "", tooltip: item.tooltip}));
    };

    const render = () => {
        const current = context.catalog();
        const values = context.values();
        const focused = document.activeElement !== null && host.contains(document.activeElement);
        if (focused) {
            requestLibrary();
        }
        if (!(options.library ? libraryResult : current) || !focused) {
            close();
            return;
        }
        // The menu searches what the text becomes as a token, so `.M2` finds `m2ts`.
        const query = options.normalize ? context.clean(text.value) : text.value;
        const showOutside = readShowOutside(surface);
        const groups = options.library
            ? libraryGroups(current, /** @type {LibraryResult} */ (libraryResult), values, query, showOutside, options.catalogValue, context.namesOnly)
            : suggestionGroups(/** @type {Catalog} */ (current), values, query, showOutside, context.namesOnly);
        groups.unshift(...memberGroups(current, values, query));
        const lead = leadRows(query);
        if (lead.length > 0) {
            groups.unshift({heading: "", items: lead});
        }
        const hasCheckbox = options.library ? current !== null : current?.library !== null;
        rows = groups.flatMap((group) => group.items);
        if (rows.length === 0 && !hasCheckbox) {
            close();
            return;
        }
        list.replaceChildren();
        let index = 0;
        groups.forEach((group, groupIndex) => {
            if (groupIndex > 0) {
                const sep = document.createElement("div");
                sep.className = "menu-sep";
                sep.setAttribute("role", "presentation");
                list.appendChild(sep);
            }
            const wrap = document.createElement("div");
            wrap.setAttribute("role", "group");
            if (group.heading !== "") {
                const heading = document.createElement("div");
                heading.className = "menu-heading";
                heading.id = `${uid}-group-${groupIndex}`;
                heading.textContent = group.heading;
                wrap.setAttribute("aria-labelledby", heading.id);
                wrap.appendChild(heading);
            }
            for (const item of group.items) {
                const row = document.createElement("div");
                row.className = "menu-item token-field-option";
                row.id = `${uid}-option-${index++}`;
                row.setAttribute("role", "option");
                row.setAttribute("aria-selected", "false");
                row.dataset.value = item.value;
                if (item.tooltip) {
                    row.dataset.tooltip = item.tooltip;
                }
                const label = document.createElement("span");
                label.className = "menu-item-label";
                label.textContent = item.label;
                row.appendChild(label);
                if (item.code !== "") {
                    const code = document.createElement("span");
                    code.className = "menu-item-meta";
                    code.textContent = item.code;
                    row.appendChild(code);
                }
                if (item.badge) {
                    row.insertAdjacentHTML("beforeend", badgeHtml(item.badge, {small: true, tone: "warning"}));
                }
                options.decorateRow?.(row, item);
                wrap.appendChild(row);
            }
            list.appendChild(wrap);
        });
        if (rows.length === 0) {
            const note = document.createElement("div");
            note.className = "menu-note";
            note.textContent = query.trim() === "" ? "The library holds none of these values." : "No value matches the text.";
            list.appendChild(note);
        }
        foot.hidden = !hasCheckbox;
        checkbox.checked = showOutside;
        if (menu.hidden) {
            menu.hidden = false;
            untrack?.();
            untrack = trackAnchor(host, menu, PIN_OPTIONS);
            // The menu controller closes any other open menu and closes this one on a click
            // outside it and its field. Escape closes the menu and leaves the caret in the
            // text, without reopening it.
            escapeLayer = openMenu({
                element: menu,
                anchor: host,
                dismiss: () => {
                    close();
                    focusTextQuietly();
                },
                close,
            });
        }
        pinPopoverToAnchor(host, menu, PIN_OPTIONS);
        text.setAttribute("aria-expanded", "true");
        // The row the text names best is highlighted, so Enter takes it: an exact value or
        // alias in any group before a name that starts with the text. With neither, Enter
        // adds the text as typed.
        const q = query.trim().toLowerCase();
        const ranks = rows.map((row) => matchRank(context.entryFor(row.value) || row, q, context.namesOnly));
        const best = Math.min(2, ...ranks);
        highlight(best < 2 ? ranks.indexOf(best) : -1);
    };

    const open = () => {
        if (!enabled || quietFocus) {
            return;
        }
        if (!catalogId || context.catalog()) {
            render();
            return;
        }
        void prefetchValueCatalogs([String(catalogId)]).then(() => {
            if (!destroyed) {
                render();
            }
        });
    };

    const focusTextQuietly = () => {
        quietFocus = true;
        text.focus();
        quietFocus = false;
    };

    const onCheckboxChange = () => {
        writeShowOutside(surface, checkbox.checked);
        render();
    };

    /** @param {MouseEvent} event */
    const onFootClick = (event) => {
        if (event.detail === 0) {
            return;
        }
        // A click on the label focuses the checkbox after this handler, so typing resumes in
        // the text once that has happened.
        setTimeout(() => {
            if (host.contains(document.activeElement) && document.activeElement !== text) {
                focusTextQuietly();
            }
        }, 0);
    };

    /** @param {MouseEvent} event */
    const onMenuMousedown = (event) => {
        // Focus stays in the text input, so its blur cannot add the half-typed text.
        event.preventDefault();
        const row = event.target instanceof Element ? event.target.closest("[role='option']") : null;
        if (row instanceof HTMLElement) {
            context.pick(row.dataset.value || "");
        }
    };

    // Typing opens the menu, and fetches the catalog first in a field whose focus did not.
    const onInput = () => (catalogId && !context.catalog() ? open() : render());
    text.addEventListener("input", onInput);
    if (options.menuOnFocus !== false) {
        text.addEventListener("focus", open);
    }
    checkbox.addEventListener("change", onCheckboxChange);
    foot.addEventListener("click", onFootClick);
    menu.addEventListener("mousedown", onMenuMousedown);

    return {
        element: menu,
        enabled,
        isOpen: () => !menu.hidden,
        open,
        render,
        close,
        move: (step) => {
            const count = rows.length;
            if (count > 0) {
                highlight(highlighted < 0 ? (step > 0 ? 0 : count - 1) : Math.max(0, Math.min(count - 1, highlighted + step)));
            }
        },
        highlightedValue: () => (highlighted >= 0 && rows[highlighted] ? rows[highlighted].value : null),
        focusTextQuietly,
        destroy: () => {
            destroyed = true;
            clearTimeout(libraryTimer);
            libraryRequest++;
            close();
            text.removeEventListener("input", onInput);
            text.removeEventListener("focus", open);
        },
    };
}
