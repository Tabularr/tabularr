/**
 * The action bar of the Edit Tracks dialog.
 *
 * It shows under the list while any track is selected and acts on the selection
 * track-editor-selected.js holds: Language, Title, Flags, Move, Remove, and the X that
 * clears the selection. Language opens a menu that writes when a language is picked. Title and
 * Flags open a popover, from track-editor-actions-title.js and
 * track-editor-actions-flags.js, that writes when its confirm button is pressed. Move opens a
 * menu from track-editor-actions-move.js that writes when a move is picked. Remove writes at
 * once. Every write drives the rows' own controls as one Undo step, and a toast then says
 * what changed and offers Undo.
 */
import {watchDialogRemoval} from "app/dialog-removal";
import {countText, formatCount} from "app/count-formatter";
import {escapeHtml} from "app/core";
import {openMenu} from "app/menu-controller";
import {iconClasses} from "app/icons";
import {pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";
import {searchFieldHtml} from "app/search-field";
import {dismissToast, dismissToastsWithin, toast} from "app/toast";
import {onFlagsChange, onFlagsClick, renderFlagsPanel, resetFlagDraft} from "app/track-editor-actions-flags";
import {onMoveClick, renderMoveMenu} from "app/track-editor-actions-move";
import {
    onTitleClick,
    onTitleInput,
    onTitleKeydown,
    renderTitlePanel,
    resetTitleDraft,
    unmountTitlePanel,
} from "app/track-editor-actions-title";
import {batchEditorMutation} from "app/track-editor-batch";
import {UNDO_CHANGED, beginEditTracksGesture, latestEditTracksUndo, undoEditTracks} from "app/track-editor-history";
import {languageTagText} from "app/language-field";
import {languageDisplayName} from "app/track-editor-rows";
import {
    SELECTION_CHANGED,
    clearTrackSelection,
    selectedTrackRows,
    shownTrackRows,
    trackSelection,
} from "app/track-editor-selected";
import {emptyQuery, facetOptions, summary} from "app/track-editor-selection";
import {isKept, readField, setCheckbox, setLanguage} from "app/track-editor-state";

/**
 * What a popover of the bar needs from it: its element, the kept selected tracks and what they
 * hold, a write as one Undo step, closing, drawing again, and the bar button it opened from.
 *
 * @typedef {{
 *   panel: HTMLElement,
 *   rows: () => import("app/track-editor-model").TrackRecord[],
 *   summary: () => ReturnType<typeof summary>,
 *   close: (refocus: boolean) => void,
 *   run: (mutate: () => void, message: string) => void,
 *   redraw: () => void,
 *   anchor: HTMLElement|null,
 * }} ActionHost
 */

/** The tallest the language menu grows, as the selector's menus do. */
const MENU_MAX_HEIGHT = 320;

/** The open surface: "language", "title", "properties", "move" or "". */
let openKind = "";
/** @type {HTMLElement|null} */
let openButton = null;
/** @type {import("app/menu-controller").MenuHandle|null} */
let escapeLayer = null;
/** @type {(() => void)|null} */
let stopTracking = null;
/** @type {MutationObserver|null} */
let dialogObserver = null;

/** @type {HTMLElement|null} */
let undoToast = null;
/** The Undo step the toast takes back. @type {*|null} */
let undoStep = null;

function root() {
    return document.getElementById("edit-tracks-root");
}

function bar() {
    return document.getElementById("et-actions");
}

/** @param {string} kind */
function barButton(kind) {
    const button = bar()?.querySelector(`[data-et-action="${kind}"]`);
    return button instanceof HTMLElement ? button : null;
}

/** A body-level menu a bar button opens, built once. @param {string} id @param {string} role */
function bodyMenu(id, role) {
    let el = document.getElementById(id);
    if (!(el instanceof HTMLElement)) {
        el = document.createElement("div");
        el.id = id;
        el.className = "menu menu--sm menu--fixed " + id;
        el.setAttribute("role", role);
        el.hidden = true;
        el.addEventListener("click", onSurfaceClick);
        el.addEventListener("input", onSurfaceInput);
        el.addEventListener("keydown", onMenuKeydown);
        document.body.appendChild(el);
    }
    return el;
}

/** The menu the Language button opens. */
function languageMenu() {
    return bodyMenu("et-action-languages", "dialog");
}

/** The body-level popover the Title and Flags buttons open, built once. */
function actionPanel() {
    let el = document.getElementById("et-action-panel");
    if (!(el instanceof HTMLElement)) {
        el = document.createElement("div");
        el.id = "et-action-panel";
        el.className = "popover popover--fixed popover--flush et-action-panel";
        el.setAttribute("role", "dialog");
        el.hidden = true;
        el.addEventListener("click", onSurfaceClick);
        el.addEventListener("input", onSurfaceInput);
        el.addEventListener("change", onSurfaceChange);
        el.addEventListener("keydown", onPanelKeydown);
        document.body.appendChild(el);
    }
    return el;
}

/** The surface a kind opens. @param {string} kind */
function surfaceFor(kind) {
    return kind === "language" ? languageMenu() : kind === "move" ? bodyMenu("et-action-move", "menu") : actionPanel();
}

/** A language as the bar names it: its name, or its code where the name is unknown. @param {string} code */
function languageLabel(code) {
    return code === "" ? "None" : languageDisplayName(code) || languageTagText(code);
}

/** The kept selected tracks, which Language, Title and Flags write to. */
function editableRows() {
    return selectedTrackRows();
}

/** What the bar shows for the kept selected tracks. */
function editableSummary() {
    const selection = trackSelection();
    const ids = new Set(shownTrackRows().filter((row) => selection.ids.has(row.rowId) && !row.removed).map((row) => row.rowId));
    return summary({...selection, ids}, shownTrackRows());
}

/** @returns {ActionHost} */
function actionHost() {
    return {
        panel: openKind === "move" ? surfaceFor("move") : actionPanel(),
        rows: editableRows,
        summary: editableSummary,
        close: closeSurface,
        run: runEdit,
        redraw: () => {
            renderSurface();
            focusFirst(actionPanel());
        },
        anchor: barButton("title"),
    };
}

// The bar.

/** Draws the bar from the selection, and hides it when nothing is selected. */
function renderBar() {
    const el = bar();
    if (!(el instanceof HTMLElement)) {
        return;
    }
    const selection = trackSelection();
    el.hidden = selection.ids.size === 0;
    el.parentElement?.classList.toggle("has-actions", !el.hidden);
    if (el.hidden) {
        closeSurface(false);
        const owner = root()?.closest(".modal-content") || root();
        if (owner instanceof HTMLElement) {
            dismissToastsWithin(owner);
        }
        undoToast = null;
        undoStep = null;
        return;
    }
    const all = summary(selection, shownTrackRows());
    const kept = editableSummary();
    const count = el.querySelector("[data-et-action-count]");
    if (count) {
        count.textContent = formatCount(all.count);
    }
    const editable = kept.count > 0;
    setValue("language", !editable ? "" : kept.language.mixed ? "Mixed" : languageLabel(kept.language.value));
    setValue("title", !editable ? "" : kept.title.mixed ? "Mixed" : kept.title.value || "None");
    ["language", "title", "properties", "move"].forEach((kind) => {
        const button = barButton(kind);
        if (button instanceof HTMLButtonElement) {
            button.disabled = !editable;
            button.toggleAttribute("data-tooltip", !editable);
            if (!editable) {
                button.dataset.tooltip = "Every selected track is marked for removal.";
            }
        }
    });
    const remove = barButton("remove");
    if (remove instanceof HTMLElement) {
        const label = remove.querySelector("[data-et-action-label]");
        const icon = remove.querySelector("i");
        if (label) {
            label.textContent = all.allRemoved ? "Restore" : "Remove";
        }
        if (icon) {
            icon.className = iconClasses(all.allRemoved ? "restore-track" : "delete-item");
        }
        remove.dataset.tooltip = all.allRemoved
            ? "Keep the selected tracks."
            : "Remove the selected tracks from their files. Removing a track rewrites the whole file.";
    }
    if (openKind !== "" && !editable) {
        closeSurface(false);
    } else if (openKind !== "") {
        renderSurface();
    }
}

/** @param {string} kind @param {string} text */
function setValue(kind, text) {
    const value = barButton(kind)?.querySelector("[data-et-action-value]");
    if (value) {
        value.textContent = text;
    }
}

// Opening and closing.

/** @param {string} kind */
function openSurface(kind) {
    const button = barButton(kind);
    if (!(button instanceof HTMLElement)) {
        return;
    }
    closeSurface(false);
    openKind = kind;
    openButton = button;
    if (kind === "title") {
        resetTitleDraft();
    } else if (kind === "properties") {
        resetFlagDraft();
    }
    const surface = surfaceFor(kind);
    surface.dataset.kind = kind;
    surface.setAttribute("aria-label", kind.charAt(0).toUpperCase() + kind.slice(1));
    renderSurface();
    surface.hidden = false;
    button.setAttribute("aria-expanded", "true");
    // The bar sits at the bottom of the list, so its surfaces open over it.
    const options = kind === "language" ? {maxHeight: MENU_MAX_HEIGHT, above: true} : {above: true};
    pinPopoverToAnchor(button, surface, options);
    stopTracking = trackAnchor(button, surface, options);
    // Closes the open surface once the dialog that owns its button has gone.
    dialogObserver = watchDialogRemoval(() => openButton, () => closeSurface(false));
    // The menu controller closes any other open menu and closes the surface on a click
    // outside it and its button. Escape leaves the surface for its bar button, and the dialog
    // around it stays open. A format picker opened inside the surface nests in it and closes
    // first.
    escapeLayer = openMenu({
        element: surface,
        anchor: button,
        dismiss: () => closeSurface(true),
        close: () => closeSurface(false),
        returnFocus: button,
    });
    focusFirst(surface);
}

/** @param {boolean} refocus whether focus returns to the bar button */
function closeSurface(refocus) {
    const kind = openKind;
    const button = openButton;
    openKind = "";
    openButton = null;
    escapeLayer?.release();
    escapeLayer = null;
    stopTracking?.();
    stopTracking = null;
    dialogObserver?.disconnect();
    dialogObserver = null;
    unmountTitlePanel();
    if (kind !== "") {
        const surface = surfaceFor(kind);
        surface.hidden = true;
        surface.innerHTML = "";
        unpinPopover(surface);
    }
    button?.setAttribute("aria-expanded", "false");
    if (refocus && button instanceof HTMLElement && button.isConnected) {
        button.focus();
    }
}

/** @param {HTMLElement} surface */
function focusFirst(surface) {
    const target = surface.querySelector("input[type=search], input[type=text]")
        || surface.querySelector('[aria-checked="true"], [aria-pressed="true"]')
        || surface.querySelector("button:not([disabled])");
    if (target instanceof HTMLElement) {
        target.focus();
    }
}

function renderSurface() {
    if (openKind === "language") {
        languageMenu().innerHTML = languageMenuHtml(editableSummary());
    } else if (openKind === "title") {
        renderTitlePanel(actionHost());
    } else if (openKind === "properties") {
        renderFlagsPanel(actionHost());
    } else if (openKind === "move") {
        renderMoveMenu(actionHost());
    }
}

// Language.

/** The languages in the shown files, of the types selected, most used first. @param {string[]} types */
function languagesInUse(types) {
    const query = emptyQuery();
    types.forEach((type) => query.type.add(type));
    return facetOptions(shownTrackRows(), query).language.filter((key) => key !== "");
}

/** Every language the dialog offers, from its option list. @returns {string[]} */
function allLanguages() {
    const template = document.getElementById("et-lang-options");
    if (!(template instanceof HTMLTemplateElement)) {
        return [];
    }
    return [...template.content.querySelectorAll("[data-value]")]
        .map((option) => option.getAttribute("data-value") || "")
        .filter((value) => value !== "");
}

/** @param {string} code @param {string} current @param {boolean} inUse */
function languageItemHtml(code, current, inUse) {
    const checked = code.toLowerCase() === current;
    return `<button type="button" class="menu-item" role="menuitemradio" aria-checked="${checked ? "true" : "false"}"`
        + ` data-et-language="${escapeHtml(code)}"${inUse ? " data-et-in-use" : " hidden"}>`
        + `<i class="${escapeHtml(iconClasses("selected-check"))} menu-item-check" aria-hidden="true"></i>`
        + `<span class="menu-item-label">${escapeHtml(languageLabel(code))}</span>`
        + `<span class="menu-item-meta">${escapeHtml(code)}</span></button>`;
}

/** @param {ReturnType<typeof summary>} kept */
function languageMenuHtml(kept) {
    const current = kept.language.mixed ? "" : kept.language.value;
    const used = languagesInUse(kept.types);
    const usedKeys = new Set(used);
    const placeholder = kept.language.mixed
        ? "Mixed: " + mixedLanguageNames().join(", ")
        : current === "" ? "No language" : `${languageLabel(current)} (${current})`;
    const rest = allLanguages().filter((code) => !usedKeys.has(code.toLowerCase()));
    return `<div class="menu-heading">Language of ${escapeHtml(countText(kept.count, "track", "tracks"))}</div>`
        + '<div class="menu-search">' + searchFieldHtml({small: true, fill: true, attributes: {
            "class": "et-action-language-find", "placeholder": placeholder, "aria-label": "Find a language",
            "autocomplete": "off", "spellcheck": "false",
        }}) + "</div>"
        + '<div class="menu-scroll">'
        + used.map((code) => languageItemHtml(code, current, true)).join("")
        + '<button type="button" class="menu-item" data-et-more-languages>'
        + '<span class="menu-item-label">More Languages…</span></button>'
        + rest.map((code) => languageItemHtml(code, current, false)).join("")
        + "<div data-et-no-language></div>"
        + "</div>";
}

/** The names of the languages the kept selected tracks hold, in the order they first appear. */
function mixedLanguageNames() {
    return [...new Set(editableRows().map((row) => languageLabel(readField(row, "language").toLowerCase())))];
}

/**
 * Shows the languages matching the find field. An empty field shows the ones in use and More
 * languages, which shows the rest.
 *
 * @param {string} text @param {boolean} [showAll]
 */
function filterLanguages(text, showAll = false) {
    const menu = languageMenu();
    const needle = text.trim().toLowerCase();
    let shown = 0;
    menu.querySelectorAll("[data-et-language]").forEach((item) => {
        if (!(item instanceof HTMLElement)) {
            return;
        }
        const visible = needle === ""
            ? showAll || item.hasAttribute("data-et-in-use")
            : String(item.textContent || "").toLowerCase().includes(needle);
        item.hidden = !visible;
        shown += visible ? 1 : 0;
    });
    const more = menu.querySelector("[data-et-more-languages]");
    if (more instanceof HTMLElement) {
        more.hidden = needle !== "" || showAll;
    }
    // A note's display rule beats `hidden`, so the note is drawn only while it applies.
    const none = menu.querySelector("[data-et-no-language]");
    if (none instanceof HTMLElement) {
        none.innerHTML = shown > 0 || needle === "" ? "" : '<div class="menu-note">No language matches.</div>';
    }
}

/** Writes one language to every kept selected track. @param {string} code */
function writeLanguage(code) {
    const rows = editableRows().filter((row) => readField(row, "language") !== code);
    closeSurface(true);
    if (rows.length === 0) {
        return;
    }
    runEdit(() => rows.forEach((row) => setLanguage(row, code)),
        `Set the language of ${countText(rows.length, "track", "tracks")} to ${languageLabel(code)}`);
}

/** Moves focus among a menu's rows, and picks the first language from the find field. @param {KeyboardEvent} event */
function onMenuKeydown(event) {
    const menu = surfaceFor(openKind);
    const items = [...menu.querySelectorAll(".menu-item:not([hidden]):not(:disabled)")];
    const at = items.indexOf(/** @type {Element} */ (document.activeElement));
    const field = menu.querySelector(".et-action-language-find");
    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
        event.preventDefault();
        const step = event.key === "ArrowDown" ? 1 : -1;
        const next = at === -1 ? (step > 0 ? items[0] : items[items.length - 1]) : items[(at + step + items.length) % items.length];
        if (next instanceof HTMLElement) {
            next.focus();
        }
    } else if (event.key === "Enter" && event.target === field) {
        event.preventDefault();
        const first = items.find((item) => item.hasAttribute("data-et-language"));
        if (first) {
            writeLanguage(first.getAttribute("data-et-language") || "");
        }
    }
}

// Remove.

/** Marks the selected tracks for removal, or keeps them again when every one is marked. */
function toggleRemoval() {
    const restore = summary(trackSelection(), shownTrackRows()).allRemoved;
    const rows = selectedTrackRows({includeUnkept: true}).filter((row) => isKept(row) !== restore);
    if (rows.length === 0) {
        return;
    }
    runEdit(() => rows.forEach((row) => setCheckbox(row, "keep", restore)),
        restore ? `Restored ${countText(rows.length, "track", "tracks")}` : `Marked ${countText(rows.length, "track", "tracks")} for removal`);
}

// One Undo step and its toast.

/**
 * Runs one bulk write as one Undo step, then says what changed with an Undo of its own.
 *
 * @param {() => void} mutate @param {string} message
 */
function runEdit(mutate, message) {
    const r = root();
    if (!r) {
        return;
    }
    batchEditorMutation(() => {
        beginEditTracksGesture(r, false);
        mutate();
    });
    if (undoToast) {
        dismissToast(undoToast);
    }
    undoStep = latestEditTracksUndo();
    const step = undoStep;
    undoToast = toast.success(message, {
        anchor: bar(),
        action: {
            label: "Undo",
            onClick: () => {
                if (latestEditTracksUndo() === step) {
                    undoEditTracks();
                }
            },
        },
    });
}

/** Takes the toast away once its step is no longer the one Undo takes back. */
function syncUndoToast() {
    if (undoToast && latestEditTracksUndo() !== undoStep) {
        dismissToast(undoToast);
        undoToast = null;
        undoStep = null;
    }
}

// Events.

/** @param {MouseEvent} event */
function onBarClick(event) {
    const button = event.target instanceof Element ? event.target.closest("#et-actions [data-et-action]") : null;
    if (!(button instanceof HTMLButtonElement) || button.disabled) {
        return;
    }
    const kind = button.getAttribute("data-et-action") || "";
    if (kind === "clear") {
        closeSurface(false);
        clearTrackSelection();
    } else if (kind === "remove") {
        closeSurface(false);
        toggleRemoval();
    } else if (openKind === kind) {
        closeSurface(true);
    } else {
        openSurface(kind);
    }
}

/** @param {MouseEvent} event */
function onSurfaceClick(event) {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) {
        return;
    }
    const language = target.closest("[data-et-language]");
    if (language) {
        writeLanguage(language.getAttribute("data-et-language") || "");
        return;
    }
    if (target.closest("[data-et-more-languages]")) {
        filterLanguages("", true);
        languageMenu().querySelector("[data-et-language]:not([data-et-in-use])")?.scrollIntoView?.({block: "nearest"});
        return;
    }
    if (openKind === "title") {
        onTitleClick(target, actionHost());
    } else if (openKind === "properties") {
        onFlagsClick(target, actionHost());
    } else if (openKind === "move") {
        onMoveClick(target, actionHost());
    }
}

/** @param {Event} event */
function onSurfaceInput(event) {
    const target = event.target;
    if (!(target instanceof HTMLInputElement)) {
        return;
    }
    if (target.classList.contains("et-action-language-find")) {
        filterLanguages(target.value);
    } else if (openKind === "title") {
        onTitleInput(target, actionHost());
    }
}

/** @param {Event} event */
function onSurfaceChange(event) {
    if (event.target instanceof HTMLInputElement && openKind === "properties") {
        onFlagsChange(event.target);
    }
}

/** @param {KeyboardEvent} event */
function onPanelKeydown(event) {
    if (openKind === "title") {
        onTitleKeydown(event, actionHost());
    }
}

function installActionBar() {
    document.addEventListener("click", onBarClick);
    document.addEventListener(SELECTION_CHANGED, renderBar);
    document.addEventListener(UNDO_CHANGED, syncUndoToast);
}

installActionBar();

export {closeSurface, renderBar};
