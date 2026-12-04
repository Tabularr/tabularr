import {registerActions} from "app/actions";
import {getComboboxFromElement} from "app/combobox";
import {collectTabState} from "app/control-registry";
import {ALL_LIBRARIES_ID, buildCrossPagePathNavUrl, buildCrossPageTitleUrl, isMediaTablePage, isPathInput, SHOW_ALL_FILTER_PRESET_ID} from "app/core";
import {postForm} from "app/csrf";
import {selectSuggestionTitle} from "app/detail-panel";
import {beginJump, cancelFilterAutoApply, queueFilterAutoApply, submitFilters} from "app/filters";
import {pushLayer} from "app/escape-layers";
import {openMenu} from "app/menu-controller";
import {registerPageInit} from "app/page-init";
import {settingsSaveSucceeded} from "app/settings-form";
import {registerShortcut} from "app/shortcuts";
import {appState} from "app/state";
import {applySearchHintFilter} from "app/temp-filter";
import {toast} from "app/toast";
import {isOutsideClick} from "app/outside-click";
import {askPictureAgain} from "app/picture-retry";

/**
 * The top-search suggestion dropdown: its visibility, its keyboard and mouse highlight, and
 * its dismissal.
 *
 * HTMX fetches the suggestions. This module owns the interaction the server partial cannot
 * do, and nothing else.
 */

/**
 * The open list's handle in the menu controller, which hides it on a click outside the search
 * and when another menu opens. Escape hides the list and goes no further, so the panel or
 * dialog behind the search keeps its state.
 * @type {import("app/menu-controller").MenuHandle|null}
 */
let suggestionsEscapeLayer = null;

/**
 * The handle of the field while it is open over the buttons beside it, which Escape closes.
 * @type {import("app/escape-layers").EscapeLayer|null}
 */
let openFieldLayer = null;

// Search, which "/" runs by default, puts the caret in the top search. A settings page
// registers its own handler later, which runs first and opens the settings search instead.
registerShortcut("search.focus", "top-search", {
    run: () => {
        const input = /** @type {HTMLInputElement | null} */ (document.getElementById("top-search"));
        if (!input) {
            return false;
        }
        input.focus();
        input.select();
        return true;
    },
});

/** The parts of the list that answer after the titles, each in a request of its own. */
const LATER_PARTS = ".search-suggestions-files, .search-suggestions-close";

/**
 * Ends the list's requests that have not answered: the titles', the files', and the close
 * matches', which have not even been sent until typing has rested.
 *
 * A new letter and a closed list run it, so the browser has one search at a time. The server
 * drops a request it has not started, and one it has ends within its time limit.
 */
function dropTopSearchRequests() {
    const input = document.getElementById("top-search");
    const parts = document.querySelectorAll("#top-search-suggestions > .htmx-request");
    const asking = [input?.classList.contains("htmx-request") ? input : null, ...parts].filter((element) => element instanceof Element);
    // A part that still waits for its delay is taken out, and htmx sends nothing for it.
    const waiting = document.querySelector("#top-search-suggestions > .search-suggestions-close:empty:not(.htmx-request)");
    if (waiting) {
        waiting.remove();
        appState._lastTopSearchRequestValue = null;
    }
    if (!window.htmx || asking.length === 0) {
        return;
    }
    // The answer never came, so the same text may ask again.
    appState._lastTopSearchRequestValue = null;
    for (const element of asking) {
        window.htmx.trigger(element, "htmx:abort");
    }
}

/**
 * Says on the field whether the list is open, which a screen reader reads with the field.
 *
 * @param {boolean} open
 */
function markTopSearchExpanded(open) {
    const input = document.getElementById("top-search");
    input?.setAttribute("aria-expanded", open ? "true" : "false");
    if (!open) {
        input?.removeAttribute("aria-activedescendant");
    }
}

export function hideTopSearchSuggestions() {
    dropTopSearchRequests();
    suggestionsEscapeLayer?.release();
    suggestionsEscapeLayer = null;
    markTopSearchExpanded(false);
    const suggestions = document.getElementById("top-search-suggestions");
    if (!suggestions) {
        return;
    }

    suggestions.innerHTML = "";
    suggestions.classList.add("is-hidden");
}

export function showTopSearchSuggestionsIfReady() {
    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("top-search"));
    const suggestions = document.getElementById("top-search-suggestions");
    if (!input || !suggestions) {
        return;
    }

    // Offer no suggestion for a value that looks like a path, because a path belongs in
    // path-nav-input.
    if (isPathInput(input.value)) {
        suggestionsEscapeLayer?.release();
        suggestionsEscapeLayer = null;
        suggestions.classList.add("is-hidden");
        markTopSearchExpanded(false);
        return;
    }

    if (document.activeElement === input && String(suggestions.innerHTML || "").trim() !== "") {
        suggestions.classList.remove("is-hidden");
        markTopSearchExpanded(true);
        if (!suggestionsEscapeLayer?.isOpen()) {
            suggestionsEscapeLayer = openMenu({
                element: suggestions,
                anchor: suggestions.closest(".top-search-shell") ?? input,
                dismiss: () => {
                    hideTopSearchSuggestions();
                    closeOpenField();
                },
                close: hideTopSearchSuggestions,
            });
        }
    }
}

/**
 * Gives the room of an open field back, by taking the focus out of it.
 *
 * The typed text stays and is not searched for, because Escape backs out. A field that covers
 * nothing keeps the focus.
 */
function closeOpenField() {
    if (openFieldLayer === null) {
        return;
    }
    if (document.activeElement instanceof HTMLElement) {
        document.activeElement.blur();
    }
    appState._topSearchCommitPending = false;
}

/**
 * Puts the field on the Escape stack while the focus is in it and it is wider than its place
 * in the bar, which a narrow window's is.
 *
 * @param {Element} shell
 */
function followOpenField(shell) {
    shell.addEventListener("focusin", () => {
        const field = shell.querySelector(".search-field");
        const room = /** @type {HTMLElement} */ (shell).clientWidth;
        if (openFieldLayer === null && field instanceof HTMLElement && field.offsetWidth > room) {
            openFieldLayer = pushLayer({background: true, element: shell, dismiss: closeOpenField});
        }
    });
    // A move to the type filter fires focusin next, which puts it back.
    shell.addEventListener("focusout", () => {
        openFieldLayer?.release();
        openFieldLayer = null;
    });
}

/**
 * Whether a search or a person or artist suggestion from the top search first jumps to every
 * library, as docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings" states.
 *
 * It reads `ui.top_search_all_libraries` off the shell, where the layout writes it and the
 * menu toggle keeps it current. A page without the shell jumps, which is the default.
 *
 * @returns {boolean}
 */
export function topSearchAllLibraries() {
    const shell = document.querySelector(".top-search-shell");
    return !(shell instanceof HTMLElement) || shell.dataset.searchAllLibraries !== "0";
}

/**
 * Whether a jump keeps the filter preset, read off the shell so a page other than the Media
 * Table knows it too. A page without the shell keeps it, which is the default.
 *
 * @returns {boolean}
 */
function shellJumpKeepsFilterPreset() {
    const shell = document.querySelector(".top-search-shell");
    return !(shell instanceof HTMLElement) || shell.dataset.jumpKeepsFilterPreset !== "0";
}

/**
 * The query parameters that carry a jump to every library across a page load.
 *
 * The server restores each remembered control a request does not name, so the jump names
 * All libraries and, with Keep Filter Preset off, No Preset. The folder and the temporary
 * filter are never restored.
 *
 * @returns {Record<string, string>}
 */
function crossPageClearParams() {
    if (!topSearchAllLibraries()) {
        return {};
    }
    return shellJumpKeepsFilterPreset()
        ? {library_ids: ALL_LIBRARIES_ID}
        : {filter_preset_id: SHOW_ALL_FILTER_PRESET_ID, library_ids: ALL_LIBRARIES_ID};
}

/**
 * Jumps to every library ahead of a typed search, and keeps the typed text, which is the
 * search's own value.
 *
 * It runs only for a query that has text and while Search Only Current Library and Folder is off. Emptying the
 * box removes the search and leaves every other filter alone.
 *
 * @param {HTMLInputElement} input
 */
function jumpToAllLibrariesForTextSearch(input) {
    const query = String(input.value || "");
    if (query.trim() === "" || !topSearchAllLibraries()) {
        return;
    }
    beginJump("all_libraries");
    input.value = query;
}

/**
 * Runs the typed query as a table search, which Enter and the search row both do.
 *
 * Off the Media Table it opens the Media Table with the query, because the table is not
 * in this page.
 */
export function runTopSearch() {
    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("top-search"));
    if (!input) {
        return;
    }
    hideTopSearchSuggestions();
    if (!isMediaTablePage()) {
        const query = String(input.value || "").trim();
        const params = new URLSearchParams(query === "" ? {} : {q: query, ...crossPageClearParams()});
        window.location.assign("/media" + (params.toString() ? "?" + params.toString() : ""));
        return;
    }
    // A blur stages a commit and a `search` event may have queued one, so both are dropped
    // before this submits, which would otherwise fetch twice.
    input.blur();
    cancelFilterAutoApply();
    jumpToAllLibrariesForTextSearch(input);
    submitFilters();
}

/**
 * Whether opening a title keeps the filter preset, read off the shell so a page other than the
 * Media Table knows it too. A page without the shell drops it, which is the default.
 *
 * @returns {boolean}
 */
function shellTitleKeepsFilterPreset() {
    const shell = document.querySelector(".top-search-shell");
    return shell instanceof HTMLElement && shell.dataset.titleKeepsFilterPreset === "1";
}

/**
 * Opens a hit picked from the suggestions: its title, with an episode, a track, or a file
 * selected inside it. A hit with no title is a jump to its folder.
 *
 * Off the Media Table the URL names the title and what opening it drops. The server gives way
 * on a remembered library that does not hold the title.
 *
 * @param {Element} item the suggestion row, which carries the hit in data attributes
 */
export function openTopSearchTitle(item) {
    const titleId = Number(item.getAttribute("data-title-id") || 0);
    const titlePath = item.getAttribute("data-title-path") || "";
    const titleName = item.getAttribute("data-title-name") || "";
    const fileId = Number(item.getAttribute("data-file-id") || 0);
    const filePath = item.getAttribute("data-file-path") || "";
    hideTopSearchSuggestions();
    if (!isMediaTablePage()) {
        window.location.assign(titleId > 0
            ? buildCrossPageTitleUrl(titleId, titleName, shellTitleKeepsFilterPreset(), fileId)
            : buildCrossPagePathNavUrl(titlePath, shellJumpKeepsFilterPreset()));
        return;
    }
    // Opening a title answers the query, so a table search the box staged on its way out
    // does not land on top of it 260 ms later.
    cancelFilterAutoApply();
    if (titleId > 0 && titlePath === "") {
        // The title's folder is not UTF-8, so only its link names it.
        window.location.assign(item.getAttribute("href") || "/media");
        return;
    }
    selectSuggestionTitle(titleId, titlePath, titleName, {fileId, filePath});
}

/**
 * Opens the Media Table with the selected cross-entity result expressed as temporary filter
 * rules.
 *
 * On the Media Table it applies in place, which is faster than a reload and the only
 * version that can change what is on screen. applySearchHintFilter jumps to every library
 * or keeps the places, as Search Only Current Library and Folder says.
 *
 * @param {Element} item
 */
function openSuggestionFilter(item) {
    let rules;
    try {
        rules = JSON.parse(item.getAttribute("data-filter-rules") || "[]");
    } catch {
        return;
    }
    if (!Array.isArray(rules) || rules.length === 0) {
        return;
    }

    hideTopSearchSuggestions();
    // Picking a row replaces whatever the typed text was going to search for.
    cancelFilterAutoApply();

    if (isMediaTablePage()) {
        applySearchHintFilter(rules, {allLibraries: topSearchAllLibraries()});
        return;
    }

    window.location.assign("/media?" + new URLSearchParams({
        ...crossPageClearParams(),
        temp_filters: JSON.stringify(rules),
    }).toString());
}

/**
 * Fetches the suggestions for the typed query again.
 *
 * Their hrefs carry Search Only Current Library and Folder and Keep Filter Preset, which a middle click
 * follows, so a save of either asks again, as a type change does.
 */
export function refetchTopSearchSuggestions() {
    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("top-search"));
    appState._lastTopSearchRequestValue = null;
    if (window.htmx && input && input.value.trim() !== "") {
        window.htmx.trigger(input, "input");
    }
}

/**
 * Saves the menu's Search Only Current Library and Folder checkbox, which the click has already
 * flipped. It is checked while `ui.top_search_all_libraries` is off, so the value saved is the
 * opposite of the box.
 *
 * A failed save flips it back, so the box never shows a state the server does not hold.
 *
 * @param {Element} box
 */
async function saveSearchAllLibrariesToggle(box) {
    const shell = document.querySelector(".top-search-shell");
    if (!(shell instanceof HTMLElement) || !(box instanceof HTMLInputElement)) {
        return;
    }
    const allLibraries = !box.checked;
    shell.dataset.searchAllLibraries = allLibraries ? "1" : "0";
    try {
        const response = await postForm("/settings/save", {key: "ui.top_search_all_libraries", value: allLibraries ? "1" : "0"});
        if (!response.ok) {
            throw new Error("Save failed");
        }
        refetchTopSearchSuggestions();
    } catch {
        shell.dataset.searchAllLibraries = allLibraries ? "0" : "1";
        getComboboxFromElement(box)?.setFooterToggle(allLibraries);
        toast.error("Could not save Search Only Current Library and Folder.");
    }
}

/**
 * Adds the tab's places and lenses to a suggestions request, so the server names in each
 * row's href what the left click keeps and a new tab from a row lands in the same place. A
 * page without the media table sends none, and its rows open the jump alone.
 *
 * @param {Event} event `htmx:configRequest`
 */
function addTabStateToSuggestionRequest(event) {
    const detail = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail);
    if (!(detail?.elt instanceof HTMLElement)
        || (detail.elt.id !== "top-search" && !detail.elt.matches(LATER_PARTS))) {
        return;
    }
    // HTMX hands over its parameters as a proxy of the form data, so each is set in place.
    for (const [name, value] of Object.entries(collectTabState())) {
        detail.parameters[name] = value;
    }
}

document.addEventListener("htmx:configRequest", addTabStateToSuggestionRequest);

registerActions({
    "top-search.toggle-all-libraries": (element) => {
        void saveSearchAllLibrariesToggle(element);
    },
});

/**
 * The Filters settings the shell carries, each by the `dataset` name that holds it. The Media
 * Table settings form posts each under its key.
 */
const SHELL_SETTINGS = {
    "ui.top_search_all_libraries": "searchAllLibraries",
    "ui.jump_keeps_filter_preset": "jumpKeepsFilterPreset",
    "ui.title_keeps_filter_preset": "titleKeepsFilterPreset",
};

/**
 * Writes what a Media Table settings save stored onto the shell.
 *
 * The layout writes the shell once per page load, so a search from the settings page would
 * otherwise follow the values the page loaded with. The footer toggle is a second copy of
 * the setting, checked while it is off, and moves with it.
 *
 * @param {Event} event the form's `htmx:afterRequest`
 */
function followSavedShellSettings(event) {
    const form = event.currentTarget;
    const shell = document.querySelector(".top-search-shell");
    const detail = /** @type {CustomEvent} */ (event).detail;
    // An inline control inside the form sends its own request, which saves nothing here.
    const path = detail?.requestConfig?.path ?? detail?.path;
    if (!(form instanceof HTMLFormElement) || !(shell instanceof HTMLElement)
        || path !== form.getAttribute("hx-post") || !settingsSaveSucceeded(detail)) {
        return;
    }
    let changed = false;
    for (const [key, name] of Object.entries(SHELL_SETTINGS)) {
        const field = form.querySelector(`input[type="hidden"][name="${key}"]`);
        const value = field instanceof HTMLInputElement && field.value === "0" ? "0" : "1";
        if (!(field instanceof HTMLInputElement) || shell.dataset[name] === value) {
            continue;
        }
        shell.dataset[name] = value;
        changed = true;
        if (name === "searchAllLibraries") {
            getComboboxFromElement(document.getElementById("top-search-type-filter"))?.setFooterToggle(value !== "1");
        }
    }
    if (changed) {
        refetchTopSearchSuggestions();
    }
}

registerPageInit("media-table-settings", () => {
    document.getElementById("settings-media-table-form")?.addEventListener("htmx:afterRequest", followSavedShellSettings);
});

export function initTopSearchDismissal() {
    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("top-search"));
    const shell = document.querySelector(".top-search-shell");
    const suggestions = document.getElementById("top-search-suggestions");
    if (!input || !shell || !suggestions) {
        return;
    }

    suggestions.classList.add("is-hidden");
    followOpenField(shell);

    // Committing the typed query to the table.
    //
    // The table search does not hang off the input's own `change` event. `change` fires on
    // any blur, and the type filter is a combobox whose click target is a transparent input
    // laid over the icon, so clicking it moves focus off #top-search and runs a keyword search
    // mid-sentence that nobody asked for. Narrowing which kinds of thing the dropdown offers
    // is not a request to search now.
    //
    // An edited query is therefore staged on change and released once the whole search area,
    // the input and its filter control, has lost focus. Enter still commits at once, through
    // the keydown handler below, and a filter change fires the suggestion request alone.
    //
    // The staged flag lives in appState rather than in this closure, because every commit that
    // replaces it, such as a suggestion click or the search row, cancels it from another
    // module through cancelFilterAutoApply.
    const flushSearchCommit = () => {
        if (!appState._topSearchCommitPending) {
            return;
        }
        jumpToAllLibrariesForTextSearch(input);
        queueFilterAutoApply();
    };

    // Focus has not settled while the blur is being delivered, and `document.activeElement`
    // is still the outgoing element or `<body>`. One turn later it is whatever took over,
    // which is the only thing that says whether the search area was left.
    const releaseSearchCommitIfFocusLeft = () => {
        window.setTimeout(() => {
            if (shell.contains(document.activeElement)) {
                return;
            }
            flushSearchCommit();
        }, 0);
    };

    input.addEventListener("change", () => {
        // Only the Media Table has a table to query again. Elsewhere Enter navigates to it,
        // which the keydown handler does.
        if (!isMediaTablePage()) {
            return;
        }
        appState._topSearchCommitPending = true;
        releaseSearchCommitIfFocusLeft();
    });

    // The input fires `change` once per edit, so the staged commit survives the detour through
    // the filter control. Focus leaving the shell later, from the combobox rather than from
    // the input, is still the search being left.
    shell.addEventListener("focusout", releaseSearchCommitIfFocusLeft);

    // The highlight state, which the keyboard and the mouse both move.
    let _highlightedIndex = -1;

    const getSuggestionItems = () =>
        Array.from(suggestions.querySelectorAll(".search-suggestion-item"));

    /**
     * Highlights a row, and names it on the field for a screen reader, which reads the row the
     * arrows reach while the focus stays in the field.
     *
     * @param {number} index
     */
    const highlightItem = (index) => {
        getSuggestionItems().forEach((item, i) => {
            item.id = `top-search-option-${i}`;
            item.classList.toggle("is-highlighted", i === index);
            item.setAttribute("aria-selected", i === index ? "true" : "false");
            if (i === index) {
                item.scrollIntoView({block: "nearest"});
                input.setAttribute("aria-activedescendant", item.id);
            }
        });
        _highlightedIndex = index;
    };

    // New suggestions arrive through HTMX. The PHP template adds `.is-highlighted` to the
    // search row, so the index moves to 0 and the dropdown is shown.
    suggestions.addEventListener("htmx:afterSettle", (event) => {
        if (event.target instanceof Element && event.target.closest(LATER_PARTS)) {
            // The part comes after the rows on screen, whose highlight stays where it is.
            showTopSearchSuggestionsIfReady();
            return;
        }
        const items = getSuggestionItems();
        if (items.length > 0) {
            highlightItem(0);
            showTopSearchSuggestionsIfReady();
        } else {
            _highlightedIndex = -1;
            input.removeAttribute("aria-activedescendant");
        }
    });

    // A list that did not load says so, in place of the answer to an earlier text, whose rows
    // would otherwise stand under the new one. An aborted request says nothing.
    for (const name of ["htmx:responseError", "htmx:sendError"]) {
        input.addEventListener(name, (event) => {
            if (event.target !== input) {
                return;
            }
            const line = document.createElement("div");
            line.className = "search-suggestions-footer";
            line.textContent = "Could not search.";
            suggestions.replaceChildren(line);
            _highlightedIndex = -1;
            input.removeAttribute("aria-activedescendant");
            showTopSearchSuggestionsIfReady();
        });
    }

    // Files that did not load say so in their own place.
    for (const name of ["htmx:responseError", "htmx:sendError"]) {
        suggestions.addEventListener(name, (event) => {
            const files = event.target instanceof Element ? event.target.closest(".search-suggestions-files") : null;
            if (files) {
                files.textContent = "Could not search files.";
                files.classList.add("search-suggestions-footer");
            }
        });
    }

    // Keep the fallback visible until the artwork has decoded. Artwork the server was too busy to
    // send is asked for again by app/picture-retry and stays pending meanwhile, and one that
    // fails after its last try removes the image alone, so the browser never shows its
    // broken-image glyph.
    suggestions.addEventListener("load", (event) => {
        const image = event.target;
        if (image instanceof HTMLImageElement && image.matches("[data-search-poster]")) {
            image.classList.remove("is-pending");
        }
    }, true);
    suggestions.addEventListener("error", (event) => {
        const image = event.target;
        if (image instanceof HTMLImageElement && image.matches("[data-search-poster]") && !askPictureAgain(image)) {
            image.remove();
        }
    }, true);

    suggestions.addEventListener("click", (event) => {
        const item = event.target instanceof Element
            ? event.target.closest('[data-action="select-suggestion-filter"]')
            : null;
        if (!item) {
            return;
        }
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            cancelFilterAutoApply();
            return;
        }
        event.preventDefault();
        openSuggestionFilter(item);
    });

    suggestions.addEventListener("auxclick", (event) => {
        if (event.target instanceof Element && event.target.closest(".search-suggestion-item[href]")) {
            cancelFilterAutoApply();
        }
    });

    shell.addEventListener("change", (event) => {
        const target = event.target;
        if (!(target instanceof HTMLInputElement) || target.name !== "types") {
            return;
        }
        postForm("/ui/media/search-types", {types: target.value}).catch(() => { /* best-effort */ });
        appState._lastTopSearchRequestValue = null;
        if (window.htmx && input.value.trim() !== "") {
            window.htmx.trigger(input, "input");
        }
    });

    // A mouse hover takes the highlight over, so one row looks active.
    suggestions.addEventListener("mouseover", (/** @type {MouseEvent} */ event) => {
        const item = /** @type {Element|null} */ (event.target)?.closest(".search-suggestion-item");
        if (!item) {
            return;
        }
        const items = getSuggestionItems();
        const idx = items.indexOf(item);
        if (idx >= 0 && idx !== _highlightedIndex) {
            highlightItem(idx);
        }
    });

    input.addEventListener("focus", () => {
        appState._topSearchValueOnFocus = String(input.value || "");
        showTopSearchSuggestionsIfReady();

        // A popup that is already visible is not triggered again, which would flicker.
        if (!suggestions.classList.contains("is-hidden")) {
            return;
        }

        // Fetch the suggestions again through HTMX, so the dropdown reappears with nothing
        // retyped. The deduplication guard is reset, so a repeated query, carrying the same
        // text as the last request, is not suppressed.
        if (window.htmx) {
            appState._lastTopSearchRequestValue = null;
            window.htmx.trigger(input, "input");
        }
    });

    input.addEventListener("input", () => {
        dropTopSearchRequests();
        showTopSearchSuggestionsIfReady();
    });

    // The keyboard: the arrows and Enter.
    input.addEventListener("keydown", (/** @type {KeyboardEvent} */ event) => {
        // An arrow key walks the suggestion list while it is visible.
        if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            const items = getSuggestionItems();
            if (items.length === 0 || suggestions.classList.contains("is-hidden")) {
                return;
            }
            event.preventDefault();
            let next;
            if (event.key === "ArrowDown") {
                next = _highlightedIndex < 0 ? 0 : (_highlightedIndex + 1) % items.length;
            } else {
                next = _highlightedIndex < 0 ? items.length - 1 : (_highlightedIndex - 1 + items.length) % items.length;
            }
            highlightItem(next);
            return;
        }

        // Enter fires a highlighted suggestion's action, and otherwise runs a text search.
        if (event.key === "Enter") {
            event.preventDefault();
            // Every branch below is a commit, so nothing the box staged or queued for later
            // arrives on top of it.
            cancelFilterAutoApply();
            if (!suggestions.classList.contains("is-hidden")) {
                const items = getSuggestionItems();
                const active = items[_highlightedIndex];
                if (active) {
                    const action = active.getAttribute("data-action");
                    if (action === "select-suggestion-title") {
                        openTopSearchTitle(active);
                        return;
                    }
                    if (action === "select-suggestion-filter") {
                        openSuggestionFilter(active);
                        return;
                    }
                    if (action === "scan-this-path") {
                        hideTopSearchSuggestions();
                        /** @type {HTMLElement} */ (active).click(); // delegate to the existing click handler
                        return;
                    }
                    // A search-all or unrecognized kind falls through to the text search.
                }
            }

            runTopSearch();
        }
    });

    input.addEventListener("blur", () => {
        window.setTimeout(() => {
            if (!shell.contains(document.activeElement)) {
                hideTopSearchSuggestions();
            }
        }, 0);
    });

    // The menu controller hides the suggestions on a click outside the shell, and a drag
    // that began inside it is not one.
    document.addEventListener("click", (event) => {
        if (!isOutsideClick(event, shell)) {
            return;
        }
        // This is the backstop for a staged commit. A click on something that refuses focus,
        // such as a popover that calls preventDefault on its own mousedown, moves no focus, so
        // focusout never fires although the search has been left.
        flushSearchCommit();
    });
}

/** What the search field shows while its full placeholder would be cut off, if this fits. */
export const SHORT_TOP_SEARCH_PLACEHOLDER = "Search";

/**
 * The px the full placeholder leaves free before it shows, so a measure that differs from the
 * drawn text by a pixel or two, as another face's rounding can, never shows it touching the
 * field's edge.
 */
export const TOP_SEARCH_PLACEHOLDER_MARGIN = 8;

/**
 * The placeholder for a field with `room` px for text: the full one when it fits with
 * {@link TOP_SEARCH_PLACEHOLDER_MARGIN} to spare, else Search, else none, because a cut off word
 * says less than the field's icon.
 *
 * @param {string} full
 * @param {number} fullWidth px the full placeholder takes
 * @param {number} shortWidth px Search takes
 * @param {number} room px between the field's paddings
 * @returns {string}
 */
export function fittingTopSearchPlaceholder(full, fullWidth, shortWidth, room) {
    if (fullWidth + TOP_SEARCH_PLACEHOLDER_MARGIN <= room) {
        return full;
    }
    return shortWidth <= room ? SHORT_TOP_SEARCH_PLACEHOLDER : "";
}

/**
 * Shows the full placeholder only while the field holds all of it, and Search otherwise, as in
 * a narrow window.
 *
 * The page arrives with Search and carries the full text in `data-full-placeholder`, so a field
 * this never measures, because a script failed or an observer never ran, shows Search rather than
 * the full text cut off. It follows the field's own width rather than the window's, because the
 * desktop app's Back, Forward, and Reload leave the field narrower than a browser's at the same
 * window width. It measures again when a web font arrives, because a face with other widths
 * changes the text and leaves the field its size, which the observer does not see.
 */
export function initTopSearchPlaceholder() {
    const input = document.getElementById("top-search");
    if (!(input instanceof HTMLInputElement) || typeof ResizeObserver === "undefined") {
        return;
    }
    const context = document.createElement("canvas").getContext("2d");
    const full = input.dataset.fullPlaceholder || "";
    if (!context || full === "") {
        return;
    }
    const fit = () => {
        const style = getComputedStyle(input);
        context.font = `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
        if ("letterSpacing" in context) {
            context.letterSpacing = style.letterSpacing === "normal" ? "0px" : style.letterSpacing;
        }
        const room = input.clientWidth - (parseFloat(style.paddingLeft) || 0) - (parseFloat(style.paddingRight) || 0);
        input.placeholder = fittingTopSearchPlaceholder(
            full,
            context.measureText(full).width,
            context.measureText(SHORT_TOP_SEARCH_PLACEHOLDER).width,
            room,
        );
    };
    new ResizeObserver(fit).observe(input);
    // A web font can arrive after the first measure, and `ready` can settle before the field's
    // font was even asked for, so each font that finishes loading measures again too.
    document.fonts?.addEventListener?.("loadingdone", fit);
    void document.fonts?.ready.then(fit);
}
