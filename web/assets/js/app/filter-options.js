/**
 * The path bar's Filter options popover, which holds the switches of the Filters settings.
 *
 * Each row saves its key and writes the new value where the app reads it: an `appState`
 * field, the top search shell's attribute, or both.
 */

import {registerActions} from "app/actions";
import {getComboboxFromElement} from "app/combobox";
import {postForm} from "app/csrf";
import {dom} from "app/dom";
import {createOptionsMenu} from "app/options-menu";
import {registerPageInit} from "app/page-init";
import {pathNavRenderCrumbs} from "app/path-nav";
import {appState} from "app/state";
import {toast} from "app/toast";
import {refetchTopSearchSuggestions} from "app/top-search";

/** @returns {HTMLElement|null} */
function topSearchShell() {
    const shell = document.querySelector(".top-search-shell");
    return shell instanceof HTMLElement ? shell : null;
}

/**
 * The value a row shows: its `appState` field, or else the shell attribute it names.
 *
 * @param {HTMLInputElement} input
 * @returns {boolean|null} null when neither home exists on this page
 */
function currentValue(input) {
    const field = input.dataset.stateField || "";
    if (field !== "") {
        return Boolean(/** @type {Record<string, unknown>} */ (/** @type {unknown} */ (appState))[field]);
    }
    const attribute = input.dataset.shellAttribute || "";
    const value = attribute !== "" ? topSearchShell()?.getAttribute(attribute) : null;
    return value === null || value === undefined ? null : value !== "0";
}

/**
 * Whether a row is checked while its setting is off, as Search Only Current Library and Folder is
 * of `ui.top_search_all_libraries`. Its `data-default` is still the setting's default.
 *
 * @param {HTMLInputElement} input
 */
function isInverted(input) {
    return input.dataset.inverted === "1";
}

/**
 * The setting's value a row's checkbox stands for.
 *
 * @param {HTMLInputElement} input
 */
function storedValue(input) {
    return input.checked !== isInverted(input);
}

/** @returns {HTMLInputElement[]} the menu's switches */
function switches() {
    return /** @type {HTMLInputElement[]} */ ([...(dom.filterOptionsMenu()?.querySelectorAll('input[type="checkbox"][data-setting-key]') ?? [])]);
}

/** @param {HTMLInputElement} input */
function isDefault(input) {
    return input.dataset.default === undefined || storedValue(input) === (input.dataset.default === "1");
}

/** Enables Reset while any switch differs from its default. */
function syncResetButton() {
    const reset = dom.filterOptionsMenu()?.querySelector("#filter-options-reset");
    if (reset instanceof HTMLButtonElement) {
        reset.disabled = switches().every(isDefault);
    }
}

function syncMenuState() {
    switches().forEach((input) => {
        const value = currentValue(input);
        if (value !== null) {
            input.checked = value !== isInverted(input);
        }
    });
    syncResetButton();
}

const optionsMenu = createOptionsMenu({
    menu: dom.filterOptionsMenu,
    button: dom.filterOptionsBtn,
    syncMenuState,
});

/**
 * Writes a row's value to every home it names.
 *
 * `parseBootstrap()` copies `window.mediaUiBootstrap` over `appState` on every table swap, so
 * an `appState` field is written to both, or the next fetch returns it to its page-load value.
 *
 * @param {HTMLInputElement} input
 * @param {boolean} value
 */
function applyValue(input, value) {
    const field = input.dataset.stateField || "";
    if (field !== "") {
        /** @type {Record<string, unknown>} */ (/** @type {unknown} */ (appState))[field] = value;
        if (window.mediaUiBootstrap) {
            /** @type {Record<string, unknown>} */ (/** @type {unknown} */ (window.mediaUiBootstrap))[field] = value;
        }
    }
    const attribute = input.dataset.shellAttribute || "";
    if (attribute !== "") {
        topSearchShell()?.setAttribute(attribute, value ? "1" : "0");
    }
    if (input.dataset.settingKey === "ui.top_search_all_libraries") {
        // The top search's own checkbox is a combobox footer rendered once, so it is told. It is
        // checked while the setting is off, as this row is.
        getComboboxFromElement(document.getElementById("top-search-type-filter"))?.setFooterToggle(!value);
    }
}

/** Draws the path bar's chips again under the current Show Active Filters value. */
function renderChips() {
    const pathInput = dom.pathNavInput();
    pathNavRenderCrumbs(pathInput instanceof HTMLInputElement ? pathInput.value.trim() : "");
}

/**
 * Saves a row's checkbox, which already shows the new value, and writes it to every home.
 *
 * A failed save restores the checkbox and every home of the value, so nothing shows a state
 * the server does not hold.
 *
 * @param {HTMLInputElement} input
 * @returns {Promise<boolean>} whether the server stored the value
 */
async function persistFlag(input) {
    const key = input.dataset.settingKey || "";
    if (key === "") {
        return false;
    }
    const value = storedValue(input);
    applyValue(input, value);
    try {
        const response = await postForm("/settings/save", {key, value: value ? "1" : "0"});
        if (!response.ok) {
            throw new Error("Save failed");
        }
        return true;
    } catch {
        input.checked = !input.checked;
        applyValue(input, !value);
        return false;
    }
}

/**
 * Redraws what the saved rows change: the path bar's chips and the top search's suggestions.
 *
 * @param {HTMLInputElement[]} inputs
 */
function afterSaves(inputs) {
    if (inputs.some((input) => input.dataset.stateField === "showFilterChipsInPathBar")) {
        renderChips();
    }
    if (inputs.some((input) => Boolean(input.dataset.shellAttribute))) {
        refetchTopSearchSuggestions();
    }
}

/** @param {HTMLInputElement} input */
async function saveFlag(input) {
    const rowLabel = input.closest("label")?.querySelector("span")?.textContent?.trim() || "setting";
    syncResetButton();
    if (await persistFlag(input)) {
        afterSaves([input]);
    } else {
        toast.error(`Could not save ${rowLabel}.`);
    }
    syncResetButton();
}

/** Sets every switch that differs from its default back to it, with the saves run together. */
async function resetOptions() {
    const changed = switches().filter((input) => !isDefault(input));
    if (changed.length === 0) {
        return;
    }
    const saved = await Promise.all(changed.map((input) => {
        input.checked = (input.dataset.default === "1") !== isInverted(input);
        return persistFlag(input);
    }));
    afterSaves(changed.filter((_input, index) => saved[index]));
    if (saved.includes(false)) {
        toast.error("Could not reset every filter option.");
    }
    syncResetButton();
}

registerActions({
    "filter-options.toggle": (element) => {
        optionsMenu.toggle(element instanceof HTMLElement ? element : null);
    },
    "filter-options.save-flag": (element) => {
        if (element instanceof HTMLInputElement) {
            void saveFlag(element);
        }
    },
    "filter-options.reset": () => {
        void resetOptions();
    },
});

registerPageInit("media-table", () => {
    // Clear Filters and the filter chips are what the menu's switches decide, so a right
    // click on them opens it. A breadcrumb is a place, not a filter, and keeps the browser's
    // own menu.
    document.addEventListener("contextmenu", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target?.closest("#path-nav-clear-all, .path-nav-chip--filter")) {
            return;
        }
        event.preventDefault();
        optionsMenu.openAtPointer(event.clientX, event.clientY);
    });
});
