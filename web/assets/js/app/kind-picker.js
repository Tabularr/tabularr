/**
 * The kind picker's pages: a page of kind cards, then the chosen kind's service tiles, then
 * the dialog's own form. `partials/kind-picker.php` renders the markup.
 *
 * A click on a card opens its kind's page, and a click on a tile hands the service to the
 * dialog and hides the picker. A kind with one service skips its page. Back undoes the last
 * choice and returns focus to the card or tile that was chosen, so the keyboard lands where
 * it left. The dialog owns its title, footer and form, and follows the pages through
 * `onPage`.
 *
 * A picker drawn with rows also has a search on its kinds page. Typing swaps the cards for
 * the rows of every kind that match, and a row chosen there is undone back to the same
 * results.
 */

import {countText} from "app/count-formatter";

/** A service's button, a tile or a row. */
const SERVICE = ".service-tile, .service-row";

/**
 * @typedef {object} KindPickerChoice
 * @property {string} service the tile's `data-service`
 * @property {string} label the service's name
 * @property {string} kind the kind's key
 * @property {string} kindLabel the kind's singular name, such as "Media manager"
 * @property {HTMLElement} tile the chosen tile or row
 */

/**
 * @typedef {object} KindPickerPage
 * @property {"kinds"|"services"|"done"} page which page shows, "done" once a service is chosen
 * @property {string} title the kind page's title, or "" on the kinds page and the form
 * @property {string} kind the kind page's key, or ""
 * @property {string} kindLabel the kind page's singular name, or ""
 * @property {number} count how many services the kind page lists, or 0
 */

/**
 * @typedef {object} KindPicker
 * @property {() => void} open shows the kinds page with nothing chosen
 * @property {() => boolean} back undoes the last choice, false when there is none
 * @property {() => void} close hides the picker, for a dialog that opens on its form
 * @property {(service: string) => KindPickerChoice|null} choiceFor the choice a service's tile makes, without making it
 * @property {(service: string) => boolean} select makes the choice a service's tile makes, as a click on it would, false when no tile is the service's
 */

/**
 * @param {HTMLElement} root the `[data-kind-picker]` element
 * @param {{onChoose: (choice: KindPickerChoice) => void, onPage?: (page: KindPickerPage) => void}} handlers
 * @returns {KindPicker}
 */
export function createKindPicker(root, handlers) {
    /** @type {"kinds"|"services"|"done"|"closed"} */
    let page = "closed";
    let kind = "";
    let service = "";
    /** Whether the choice came from the search results rather than a kind's page. */
    let viaSearch = false;

    const search = /** @type {HTMLInputElement|null} */ (root.querySelector("[data-kind-picker-search]"));
    const results = /** @type {HTMLElement|null} */ (root.querySelector("[data-kind-picker-results]"));
    const cards = /** @type {HTMLElement|null} */ (root.querySelector(".kind-picker__cards"));

    /** @param {string} key the kind's key, or "" for the kinds page */
    function pageFor(key) {
        return /** @type {HTMLElement[]} */ (Array.from(root.querySelectorAll("[data-kind-picker-page]")))
            .find(element => element.dataset.kindPickerPage === key) || null;
    }

    /** @param {string} key */
    function cardFor(key) {
        return /** @type {HTMLElement[]} */ (Array.from(root.querySelectorAll(".kind-card")))
            .find(card => card.dataset.kind === key) || null;
    }

    /** @param {string} key */
    function tilesOf(key) {
        const kindPage = key === "" ? null : pageFor(key);
        return kindPage ? /** @type {HTMLElement[]} */ (Array.from(kindPage.querySelectorAll(SERVICE))) : [];
    }

    /** @returns {HTMLElement[]} the search's rows, every service once */
    function resultRows() {
        return results ? /** @type {HTMLElement[]} */ (Array.from(results.querySelectorAll(".service-row"))) : [];
    }

    /**
     * Shows the rows whose text holds `query` in place of the cards, or the cards alone while
     * it is blank, and counts what it found.
     *
     * @param {string} query
     */
    function filter(query) {
        if (!results || !cards) {
            return;
        }
        const needle = query.trim().toLowerCase();
        cards.hidden = needle !== "";
        results.hidden = needle === "";
        let found = 0;
        resultRows().forEach(row => {
            row.hidden = needle === "" || !String(row.dataset.search || "").includes(needle);
            found += row.hidden ? 0 : 1;
        });
        const line = results.querySelector("[data-kind-picker-found]");
        if (line) {
            const one = String(results.dataset.nounOne || "service");
            line.textContent = found === 0
                ? `No ${one} matches “${query.trim()}”.`
                : countText(found, one, String(results.dataset.nounMany || "services"));
        }
    }

    /**
     * Shows one page, hides the rest, focuses `focus` and tells the dialog.
     *
     * @param {string} key the kind's key, or "" for the kinds page
     * @param {HTMLElement|null} focus
     */
    function show(key, focus) {
        root.hidden = false;
        root.querySelectorAll("[data-kind-picker-page]").forEach(element => {
            /** @type {HTMLElement} */ (element).hidden = /** @type {HTMLElement} */ (element).dataset.kindPickerPage !== key;
        });
        page = key === "" ? "kinds" : "services";
        focus?.focus();
        const kindPage = key === "" ? null : pageFor(key);
        handlers.onPage?.({
            page,
            title: String(kindPage?.dataset.kindTitle || ""),
            kind: key,
            kindLabel: String(kindPage?.dataset.kindLabel || ""),
            count: tilesOf(key).length,
        });
    }

    /** @param {HTMLElement} tile */
    function choiceOf(tile) {
        const key = tile.dataset.kind || String(/** @type {HTMLElement|null} */ (tile.closest("[data-kind-picker-page]"))?.dataset.kindPickerPage || "");
        return {
            service: String(tile.dataset.service || ""),
            label: String(tile.dataset.serviceLabel || ""),
            kind: key,
            kindLabel: String(pageFor(key)?.dataset.kindLabel || ""),
            tile,
        };
    }

    /** @param {HTMLElement} tile */
    function choose(tile) {
        const choice = choiceOf(tile);
        kind = choice.kind;
        service = choice.service;
        viaSearch = results !== null && results.contains(tile);
        root.hidden = true;
        page = "done";
        handlers.onPage?.({page, title: "", kind: "", kindLabel: "", count: 0});
        handlers.onChoose(choice);
    }

    /**
     * @param {string} wanted
     * @returns {HTMLElement|null} the service's tile on its kind's page
     */
    function tileOf(wanted) {
        return /** @type {HTMLElement[]} */ (Array.from(root.querySelectorAll(`[data-kind-picker-page]:not([data-kind-picker-page=""]) :is(${SERVICE})`)))
            .find(element => element.dataset.service === wanted) || null;
    }

    /** @param {string} key */
    function openKind(key) {
        kind = key;
        const tiles = tilesOf(key);
        if (tiles.length === 1) {
            choose(tiles[0]);
            return;
        }
        show(key, tiles[0] || null);
    }

    root.addEventListener("click", event => {
        const target = /** @type {HTMLElement} */ (event.target);
        const tile = /** @type {HTMLElement|null} */ (target.closest(SERVICE));
        if (tile) {
            choose(tile);
            return;
        }
        const card = /** @type {HTMLElement|null} */ (target.closest(".kind-card"));
        if (card) {
            openKind(String(card.dataset.kind || ""));
        }
    });

    search?.addEventListener("input", () => filter(search.value));
    // Down from the search moves to the first row it found, as it would in a list.
    search?.addEventListener("keydown", event => {
        if (event.key === "ArrowDown") {
            const first = resultRows().find(row => !row.hidden);
            if (first) {
                event.preventDefault();
                first.focus();
            }
        }
    });

    return {
        open() {
            kind = "";
            service = "";
            viaSearch = false;
            if (search) {
                search.value = "";
                filter("");
            }
            show("", search || /** @type {HTMLElement|null} */ (root.querySelector(".kind-card")));
        },
        back() {
            if (page === "done" && viaSearch) {
                show("", resultRows().find(row => row.dataset.service === service) || search);
                return true;
            }
            if (page === "done") {
                const tiles = tilesOf(kind);
                if (tiles.length === 1) {
                    show("", cardFor(kind));
                } else {
                    show(kind, tiles.find(tile => tile.dataset.service === service) || tiles[0] || null);
                }
                return true;
            }
            if (page === "services") {
                show("", cardFor(kind));
                return true;
            }
            return false;
        },
        close() {
            root.hidden = true;
            page = "closed";
        },
        choiceFor(wanted) {
            const tile = tileOf(wanted);
            return tile ? choiceOf(tile) : null;
        },
        select(wanted) {
            const tile = tileOf(wanted);
            if (tile) {
                choose(tile);
            }
            return tile !== null;
        },
    };
}
