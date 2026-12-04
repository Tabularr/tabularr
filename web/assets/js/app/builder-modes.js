/**
 * Shared mode and view switching for the three preset builder modals.
 *
 * It sets the `data-view` attribute on the modal dialog, which drives the CSS visibility of
 * the default-only, export, import, templates, and merge regions. Every mode switch, Cancel and the
 * return to default included, routes through `setBuilderView`, and the per-builder view
 * state lives on `appState`.
 *
 * It also owns the hamburger menu flyout the three builders share, and the one rule for
 * whether a builder's preset list takes a choice.
 */

import {setCalloutText} from "app/callout";
import {getCombobox} from "app/combobox";
import {dom} from "app/dom";
import {openMenu} from "app/menu-controller";
import {iconClasses, iconHtml} from "app/icons";
import {setInlineStatus} from "app/inline-status";
import {dropDraftSource, syncPresetSource} from "app/preset-source";
import {appState} from "app/state";
import {pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";

/** @type {Record<string, () => HTMLElement | null>} */
const MODAL_MAP = {
    column: dom.columnBuilderModal,
    filter: dom.filterBuilderModal,
    style: dom.styleBuilderModal,
};

/** @type {Record<string, () => HTMLElement | null>} */
const HAMBURGER_MENU_MAP = {
    column: dom.columnBuilderHamburgerMenu,
    filter: dom.filterBuilderHamburgerMenu,
    style: dom.styleBuilderHamburgerMenu,
};

/**
 * The region each view reveals, which is the set `data-view` toggles in shared-builder.css.
 *
 * Focus after a switch belongs inside one of these.
 * @type {Record<string, string>}
 */
const VIEW_REGION_SELECTOR = {
    default: ".shared-builder-default-only",
    export: ".shared-builder-export",
    import: ".shared-builder-import",
    templates: ".shared-builder-templates",
    merge: ".shared-builder-merge",
    review: ".preset-review",
};

/**
 * Per-builder teardown for the open hamburger's anchor tracking.
 * @type {Record<string, (() => void) | null>}
 */
const untrackHamburger = {column: null, filter: null, style: null};

/**
 * Per-builder handle of the open hamburger in the menu controller.
 * @type {Record<string, import("app/menu-controller").MenuHandle | null>}
 */
const hamburgerMenus = {column: null, filter: null, style: null};

/**
 * @param {"column"|"filter"|"style"} builder
 * @param {"default"|"export"|"import"|"templates"|"merge"|"review"} view
 * @returns {void}
 */
export function setBuilderView(builder, view) {
    const getModal = MODAL_MAP[builder];
    if (!getModal) {
        return;
    }
    const modal = getModal();
    if (!modal) {
        return;
    }

    // Persist the view state so other modules can read it.
    switch (builder) {
        case "column":
            appState.columnBuilderView = view;
            break;
        case "filter":
            appState.filterBuilderView = view;
            break;
        case "style":
            appState.styleBuilderView = view;
            break;
    }

    modal.setAttribute("data-view", view);

    // Close the hamburger when switching away from default.
    if (view !== "default") {
        closeBuilderHamburger(builder);
    }

    // Focus the first focusable element inside the region that just became visible, so a
    // keyboard lands in the right place after a mode switch. The query is scoped to the
    // region rather than the modal, because a modal-wide query matches the header's close
    // button first and parks focus there on every switch.
    requestAnimationFrame(() => {
        const region = modal.querySelector(VIEW_REGION_SELECTOR[view]);
        if (region instanceof HTMLElement) {
            firstFocusable(region)?.focus();
        }
    });
}

/**
 * Returns the first control in `region` that can take focus.
 *
 * `:not([hidden])` is not enough, because it tests the hidden attribute and an
 * `<input type="hidden">`, which every builder opens with, passes it and then absorbs the
 * focus call. The check is for a laid-out box instead.
 *
 * @param {HTMLElement} region
 * @returns {HTMLElement | null}
 */
function firstFocusable(region) {
    const candidates = region.querySelectorAll(
        'button:not([disabled]), input:not([type="hidden"]):not([disabled]), textarea:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])',
    );
    for (const el of candidates) {
        if (!(el instanceof HTMLElement) || el.hidden || el.closest("[hidden]")) {
            continue;
        }
        const cs = getComputedStyle(el);
        if (cs.display !== "none" && cs.visibility !== "hidden") {
            return el;
        }
    }
    return null;
}

/**
 * Runs a builder's Save with its button showing a busy spinner.
 *
 * Saving a preset is a server round trip followed by a table refetch, so the button has to
 * say it registered the click. The busy state is painted before `run` is called, because a
 * save starts with synchronous work such as flushing pending token inputs and syncing row
 * state, which would hold the main thread through the frame meant to show the spinner.
 *
 * @template T
 * @param {"column"|"filter"|"style"} builder
 * @param {() => Promise<T>} run
 * @returns {Promise<T>}
 */
export async function withBuilderSaveBusy(builder, run) {
    // Save & Close marks itself, and the Save beside it stays as it is.
    const closing = document.querySelector(`[data-builder="${builder}"] [data-builder-command="save-close"][aria-busy="true"]`);
    const restore = closing ? () => {
    } : markBuilderButtonBusy(document.getElementById(builder + "-builder-save-btn"));
    try {
        await paintedFrame();
        return await run();
    } finally {
        restore();
    }
}

/**
 * Draws the button that leads a builder's footer for the builder's mode.
 *
 * A saved preset offers Delete Preset. A new preset has nothing to delete, so the same
 * button discards the draft and reopens the preset shown before it, as a ghost button.
 *
 * @param {"column"|"filter"|"style"} builder
 * @param {string} mode "create" for a new preset, anything else for a saved one
 * @returns {void}
 */
export function syncBuilderDeleteButton(builder, mode) {
    const button = document.getElementById(builder + "-builder-delete-btn");
    if (!(button instanceof HTMLElement)) {
        return;
    }
    const creating = mode === "create";
    button.classList.toggle("btn--danger", !creating);
    button.classList.toggle("btn--ghost", creating);
    button.innerHTML = creating
        ? iconHtml("action-cancel", "button-icon") + "Discard Draft"
        : iconHtml("delete-item", "button-icon") + "Delete Preset";
}

/**
 * Whether each builder holds a new draft the person started, which switching presets would
 * discard. New Preset and a draft loaded from a file or a template hold one.
 * @type {Record<string, boolean>}
 */
const heldDrafts = {column: false, filter: false, style: false};

/**
 * The saved presets each builder's list offers.
 * @type {Record<string, () => Array<Record<string, unknown>>>}
 */
const LISTED_PRESETS = {
    column: () => appState.columnPresets,
    filter: () => appState.filterPresets,
    style: () => appState.stylePresets,
};

/**
 * Whether a builder's preset list takes a choice.
 *
 * It takes one when it lists a saved preset, unless the builder holds a new draft the person
 * started and is not editing a saved preset. The empty builder a page opens with no presets
 * holds no such draft, so a template imported into it makes the list usable.
 *
 * @param {{presetCount: number, editing: boolean, draftHeld: boolean}} state
 * @returns {boolean}
 */
export function presetListEnabled(state) {
    return state.presetCount > 0 && (state.editing || !state.draftHeld);
}

/**
 * Records whether a builder holds a new draft the person started, and brings its preset list
 * into step.
 *
 * @param {"column"|"filter"|"style"} builder
 * @param {boolean} held
 * @returns {void}
 */
export function holdBuilderDraft(builder, held) {
    showPresetNotes(builder, []);
    dropDraftSource(builder);
    heldDrafts[builder] = held;
    syncBuilderPresetList(builder);
}

/**
 * Enables or disables a builder's preset list by `presetListEnabled()`. Each builder runs it
 * after every change to the list and to the preset it edits, so no render decides it alone.
 *
 * @param {"column"|"filter"|"style"} builder
 * @returns {void}
 */
export function syncBuilderPresetList(builder) {
    syncPresetSource(builder);
    const combo = getCombobox(builder + "-builder-preset-combo");
    if (!combo) {
        return;
    }
    const ids = (LISTED_PRESETS[builder]?.() ?? []).map((preset) => String(preset?.id || "")).filter((id) => id !== "");
    const presetIdInput = document.getElementById(builder + "-builder-preset-id");
    const editingId = presetIdInput instanceof HTMLInputElement ? presetIdInput.value : "";
    combo.setDisabled(!presetListEnabled({
        presetCount: ids.length,
        editing: editingId !== "" && ids.includes(editingId),
        draftHeld: heldDrafts[builder] === true,
    }));
}

/**
 * Says in a builder's footer status line that its preset was saved.
 *
 * The builder stays open after a save, so this line is the confirmation. The builder's next
 * edit clears it through `clearBuilderStatus()`, so it never reports a save over a change
 * that is not saved.
 *
 * @param {"column"|"filter"|"style"} builder
 * @returns {void}
 */
export function showBuilderSaved(builder) {
    setInlineStatus(document.getElementById(builder + "-builder-status"), "Preset saved.");
}

/**
 * Says what the preset a builder loaded lost, or hides the notice. The notice goes when the
 * builder loads another preset or saves this one.
 * @param {"column"|"filter"|"style"} builder
 * @param {string[]} notes
 * @returns {void}
 */
export function showPresetNotes(builder, notes) {
    const notice = document.getElementById(builder + "-builder-notes");
    if (notice) {
        notice.hidden = notes.length === 0;
        setCalloutText(notice, notes.length === 0 ? "" : ["Check this preset before you save it.", ...notes].join(" "));
    }
}

/**
 * Empties a builder's footer status line.
 * @param {"column"|"filter"|"style"} builder
 * @returns {void}
 */
export function clearBuilderStatus(builder) {
    setInlineStatus(document.getElementById(builder + "-builder-status"), "");
}

/**
 * Swaps a Save button's icon for the busy spinner and disables it. A button with no icon
 * gets the spinner in front of its label until the restore.
 *
 * Disabling a focused button drops focus to the page. The builder stays open after a save,
 * so the restore gives focus back to the button unless something else took it meanwhile.
 *
 * @param {HTMLElement | null} button
 * @returns {() => void} restores the button to exactly how it was
 */
export function markBuilderButtonBusy(button) {
    if (!(button instanceof HTMLButtonElement)) {
        return () => {
        };
    }
    const found = button.querySelector("i");
    const icon = found ?? document.createElement("i");
    if (!found) {
        icon.setAttribute("aria-hidden", "true");
        button.prepend(icon);
    }
    const previousIconClass = found ? found.className : "";
    const wasDisabled = button.disabled;
    const hadFocus = document.activeElement === button;
    icon.className = iconClasses("busy-spinner") + " fa-spin spinner button-icon";
    button.disabled = true;
    button.setAttribute("aria-busy", "true");

    return () => {
        if (found) {
            icon.className = previousIconClass;
        } else {
            icon.remove();
        }
        button.disabled = wasDisabled;
        button.removeAttribute("aria-busy");
        const focusDropped = document.activeElement === null || document.activeElement === document.body;
        if (hadFocus && focusDropped && button.isConnected) {
            button.focus();
        }
    };
}

/** Longest the save will wait for a paint that may never come. */
const PAINT_YIELD_TIMEOUT_MS = 50;

/**
 * Resolves once the browser has painted, or after a short timeout, whichever lands first.
 *
 * Two requestAnimationFrame callbacks are used, because one runs before the paint it
 * precedes and cannot put the spinner on screen before synchronous work resumes.
 *
 * The timeout is what keeps the save running. A hidden or uncomposited page never runs a
 * requestAnimationFrame callback, so waiting on one alone leaves a Save clicked in a window
 * that is then hidden with nothing to resume it.
 *
 * @returns {Promise<void>}
 */
function paintedFrame() {
    return new Promise((resolve) => {
        const done = () => {
            window.clearTimeout(timer);
            resolve();
        };
        const timer = window.setTimeout(done, PAINT_YIELD_TIMEOUT_MS);
        if (typeof requestAnimationFrame === "function") {
            requestAnimationFrame(() => requestAnimationFrame(done));
        }
    });
}

/**
 * Toggles the hamburger flyout menu for a builder.
 * @param {"column"|"filter"|"style"} builder
 * @returns {void}
 */
export function toggleBuilderHamburger(builder) {
    const getMenu = HAMBURGER_MENU_MAP[builder];
    if (!getMenu) {
        return;
    }
    const menu = getMenu();
    if (!menu) {
        return;
    }

    if (menu.hidden) {
        menu.hidden = false;
        // The menu lives inside .shared-builder-body, an overflow:auto scroll host that
        // clips an absolutely positioned descendant, and no z-index leaves an overflow
        // clip. Lift it into a fixed layer pinned to its own button and keep it there
        // while the modal scrolls or moves.
        const btn = hamburgerButtonFor(menu);
        if (btn) {
            // Drop a tracker still running from an earlier open. Closing the whole modal
            // hides the menu without routing through closeBuilderHamburger, so a stale
            // tracker survives.
            untrackHamburger[builder]?.();
            const pin = {zIndex: hamburgerZIndex(menu)};
            pinPopoverToAnchor(btn, menu, pin);
            untrackHamburger[builder] = trackAnchor(btn, menu, pin);
        }
        // The menu controller closes any other open menu, closes this one on an outside click,
        // and lets Escape close the flyout alone, with the builder around it left open.
        hamburgerMenus[builder] = openMenu({element: menu, anchor: btn, dismiss: () => closeBuilderHamburger(builder), returnFocus: btn});
    } else {
        closeBuilderHamburger(builder);
    }
}

/**
 * The hamburger button a menu belongs to, its sibling inside the wrapper.
 * @param {HTMLElement} menu
 * @returns {HTMLElement | null}
 */
function hamburgerButtonFor(menu) {
    const btn = menu.parentElement?.querySelector(".shared-builder-hamburger-btn");
    return btn instanceof HTMLElement ? btn : null;
}

/**
 * Returns the stylesheet's z-index for the menu, carried to the fixed layer so --z-popover
 * stays the one source of the stacking order.
 * @param {HTMLElement} menu
 * @returns {string}
 */
function hamburgerZIndex(menu) {
    const z = getComputedStyle(menu).zIndex;
    return z && z !== "auto" ? z : "";
}

/**
 * Closes the hamburger flyout for a builder.
 * @param {"column"|"filter"|"style"} builder
 * @returns {void}
 */
export function closeBuilderHamburger(builder) {
    const getMenu = HAMBURGER_MENU_MAP[builder];
    if (!getMenu) {
        return;
    }
    hamburgerMenus[builder]?.release();
    hamburgerMenus[builder] = null;
    const menu = getMenu();
    if (menu) {
        menu.hidden = true;
        untrackHamburger[builder]?.();
        untrackHamburger[builder] = null;
        unpinPopover(menu);
    }
}

// Typing a builder's preset name is an edit no builder records as one, so the saved status
// clears here.
document.addEventListener("input", (e) => {
    const match = e.target instanceof HTMLInputElement ? /^(column|filter|style)-builder-name$/.exec(e.target.id) : null;
    if (match) {
        clearBuilderStatus(/** @type {"column"|"filter"|"style"} */ (match[1]));
    }
});
