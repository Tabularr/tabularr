import {holdPersistedValue, writeControlValue} from "app/control-registry";
import {countNoun} from "app/count-formatter";
import {joinedList} from "app/list-words";

/**
 * The view a library selection shows on the Media page.
 *
 * Each library can name a Default View in the Add Library and Edit Library dialogs. When one
 * library is picked and it names a view, or several are picked and every one names the same
 * view, the page shows that view. Otherwise it shows the person's own view, which is Settings,
 * Media Table, Default View when that names a view, and otherwise the last view they picked
 * themselves. `App\Web\Services\LibraryViews::forSelection()` holds the same rule for a page load.
 *
 * A library's view is never the person's own, so while one is in force the remembered state
 * carries the person's own view in its place. A view picked by hand inside a library's view
 * counts until the next library selection, and changes nothing the person keeps. The view
 * buttons take the accent border of a narrowing filter while a library's view shows, and the
 * chosen button's tooltip names the view and the library.
 *
 * `fetchTable()` in `app/presets` calls {@link settleLibraryView} before every table request, so
 * every way the library selection changes, the menu, a jump, Back and Forward, reaches it.
 */

/** The name of each view, as its button's tooltip says it. */
const VIEW_NAMES = /** @type {Record<string, string>} */ ({flat: "Flat View", folder: "Folder View", tree: "Tree View", posters: "Posters View"});

/** @type {Record<string, {view: string, name: string}>} the view and name of each library that names one, by its id */
let byId = {};
/** The person's own view. */
let ownView = "";
/** @type {string | null} the library selection the view was last settled for, or null before the page is read */
let settledFor = null;
/** @type {{view: string, libraries: string[]} | null} the library view in force for that selection */
let inForce = null;
/** Whether the person picked a view by hand while the library's view was in force. */
let pickedByHand = false;

/**
 * The view a selection of libraries shows and the names of the libraries that set it, or null
 * when the person's own view applies.
 *
 * @param {number[]} ids
 * @param {Record<string, {view: string, name: string}>} views
 * @returns {{view: string, libraries: string[]} | null}
 */
export function viewForSelection(ids, views) {
    /** @type {string | null} */
    let view = null;
    /** @type {string[]} */
    const names = [];
    for (const id of ids) {
        const named = views[String(id)];
        if (!named || (view !== null && named.view !== view)) {
            return null;
        }
        view = named.view;
        names.push(named.name);
    }
    return view === null ? null : {view, libraries: names};
}

/** @returns {string} the library selection, the library control's comma-separated ids */
function selection() {
    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-library-ids"));
    return String(input?.value || "").trim();
}

/** @returns {number[]} */
function selectedIds() {
    const value = selection();
    return value === "" || value === "__all__"
        ? []
        : value.split(",").map((id) => Number(id.trim())).filter((id) => id > 0);
}

/** @returns {boolean} whether the table shows a work folder, which replaces the library selection */
function inWorkFolder() {
    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-work-folder-id"));
    return String(input?.value || "") !== "";
}

/** @returns {string} the view on screen */
function currentView() {
    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("view-mode"));
    return String(input?.value || "");
}

/**
 * Shows `view` in the view control and on the view buttons, without a request of its own.
 *
 * @param {string} view
 */
function showView(view) {
    writeControlValue({domId: "view-mode", multiValue: false, key: "view"}, view);
    const hidden = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-view"));
    if (hidden) {
        hidden.value = view;
    }
    document.querySelectorAll(".view-toggle-btn[data-view]").forEach((button) => {
        button.classList.toggle("is-active", /** @type {HTMLElement} */ (button).dataset.view === view);
    });
}

/** Keeps the person's own view in the remembered state while a library's view is in force. */
function holdOwnView() {
    holdPersistedValue("view", inForce !== null ? ownView : null);
}

/** Marks the view buttons while a library's view shows, and names the view and the library. */
function renderIndicator() {
    const group = document.querySelector(".view-toggle-group");
    if (!group) {
        return;
    }
    const shown = inForce !== null && !pickedByHand ? inForce : null;
    group.classList.toggle("is-library-view", shown !== null);
    group.querySelectorAll(".view-toggle-btn[data-view]").forEach((element) => {
        const button = /** @type {HTMLElement} */ (element);
        const view = button.dataset.view || "";
        const name = VIEW_NAMES[view] || view;
        const label = shown !== null && shown.view === view
            ? `${name}, set by the ${joinedList(shown.libraries)} ${countNoun(shown.libraries.length, "library", "libraries")}.`
            : name;
        button.dataset.tooltip = label;
        button.setAttribute("aria-label", label);
    });
}

/** Reads the page's library views and the view the page shows. */
export function initLibraryView() {
    const page = window.mediaUiBootstrap?.libraryView;
    if (!page) {
        return;
    }
    byId = page.by_id && typeof page.by_id === "object" ? page.by_id : {};
    ownView = String(page.own || currentView());
    settledFor = selection();
    inForce = inWorkFolder() ? null : viewForSelection(selectedIds(), byId);
    // A view the address named stands for one picked by hand.
    pickedByHand = inForce !== null && !page.shown;
    holdOwnView();
    renderIndicator();
}

/**
 * Shows the view of a library selection that changed since the last request: the view the
 * libraries name, or the person's own. It changes nothing while the selection stands, so a view
 * picked by hand stays until the next selection.
 *
 * @returns {boolean} whether the selection changed
 */
export function settleLibraryView() {
    if (settledFor === null || inWorkFolder()) {
        return false;
    }
    const current = selection();
    if (current === settledFor) {
        return false;
    }
    settledFor = current;
    inForce = viewForSelection(selectedIds(), byId);
    pickedByHand = false;
    const view = inForce !== null ? inForce.view : ownView;
    if (view !== "" && view !== currentView()) {
        showView(view);
    }
    holdOwnView();
    renderIndicator();
    return true;
}

/**
 * Takes a view the person picked by hand: inside a library's view it counts until the next
 * library selection, and anywhere else it is the person's own view.
 *
 * @param {string} view
 */
export function noteViewPicked(view) {
    if (settledFor === null) {
        return;
    }
    if (inForce !== null) {
        pickedByHand = true;
    } else {
        ownView = view;
    }
    holdOwnView();
    renderIndicator();
}
