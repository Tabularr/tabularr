/**
 * Reusable folder-selection screen, as a controller over a server-rendered
 * `[data-folder-picker]` panel.
 *
 * src/Web/Controllers/FolderPickerController.php and the folder-picker partials own the
 * filesystem walk, sandboxed to a server-selected scope, and
 * render every level as HTML. This module handles the breadcrumb and drill-in navigation,
 * the multi-select state, and mirroring the selection into a hidden input or an external
 * target input.
 *
 * `loadFolderPicker(config)` renders and wires a panel. `createFolderPicker(config)` wires
 * markup already on the page and returns its API, which is `getSelected`,
 * `setSelected`, `clear`, `refresh`, `navigateTo`, `subscribe`, `getElement` and `destroy`.
 * `initFolderPickersAuto()` wires every panel on the page that is not wired yet, and is
 * called once on load and again after an HTMX swap brings one in. `getFolderPicker(id)` and
 * `getFolderPickerFromElement(el)` find an existing instance.
 *
 * Each list starts with a header row that names its columns. In a picker of several folders its
 * check box checks every row shown, or clears them all when every one is checked, and it reads
 * as checked, partly checked, or clear from the rows shown.
 *
 * Run Task's picker asks for the Libraries level with `libraryLevel`. A switch beside the
 * breadcrumb then leads between Libraries and Library Paths. On Libraries each library's check
 * box checks every path the library holds and its arrow opens the list of those paths. The
 * selection stays a set of paths, so a check made on any level shows on the others, and the line
 * under the list names the libraries whose paths are all checked.
 *
 * A checked folder covers every folder inside it. Checking it clears the checks inside it, a
 * folder inside it draws checked with a box that cannot uncheck it alone, and the selection never
 * names a folder another chosen folder holds, so a task run reads each file once. A folder whose
 * own box is clear but which holds a checked folder deeper down draws partly checked, as a library
 * whose paths are partly checked does.
 */

import {isolate} from "app/core";
import {countNoun, countText} from "app/count-formatter";
import {emptyLineHtml} from "app/empty-state";
import {setValueTitle} from "app/value-title";

/**
 * @typedef {"libraries" | "server" | "outside-libraries" | "library-path"} FolderPickerScope
 *
 * @typedef {{
 *   container: HTMLElement,
 *   multiSelect?: boolean,
 *   selected?: string[],
 *   targetInput?: string | HTMLInputElement | null,
 *   registryId?: string,
 *   scope?: FolderPickerScope,
 *   selectCurrent?: boolean,
 *   onChange?: ((paths: string[]) => void) | null,
 * }} FolderPickerConfig
 *
 * The two sizes are written by the server partial: `fill` stretches the picker down a flex
 * column, and `flush` drops its frame inside a panel that draws its own.
 *
 * @typedef {FolderPickerConfig & {
 *   initialPath?: string,
 *   fill?: boolean,
 *   flush?: boolean,
 *   libraryLevel?: boolean,
 * }} FolderPickerLoadConfig
 *
 * A library as the server lists it for the Libraries level, with the paths its check box checks.
 * @typedef {{id: number, name: string, paths: string[]}} PickerLibrary
 *
 * Where a level sits: a folder or the roots when `level` is "", the libraries when it is
 * "libraries", and one library's paths when it is "library". `library` is the library a level
 * shows or a folder was opened from, or "".
 * @typedef {{path: string, level: string, library: string}} PickerPlace
 *
 * @typedef {{
 *   getSelected: () => string[],
 *   setSelected: (paths: string[]) => void,
 *   clear: () => void,
 *   refresh: () => void,
 *   navigateTo: (path: string) => void,
 *   destroy: () => void,
 *   subscribe: (fn: (paths: string[]) => void) => (() => void),
 *   getElement: () => HTMLElement,
 * }} FolderPickerApi
 */

// Instance registry.

/** @type {Map<string, FolderPickerApi>} */
const _registryById = new Map();

/** @type {WeakMap<HTMLElement, FolderPickerApi>} */
const _registryByElement = new WeakMap();

/**
 * Looks up a folder-picker instance by its registry id.
 * @param {string} id
 * @returns {FolderPickerApi | null}
 */
export function getFolderPicker(id) {
    return _registryById.get(id) ?? null;
}

/**
 * Walks up the DOM tree from an element to find its owning folder-picker instance.
 * @param {Element | null} el
 * @returns {FolderPickerApi | null}
 */
export function getFolderPickerFromElement(el) {
    let node = el;
    while (node) {
        const api = _registryByElement.get(/** @type {HTMLElement} */ (node));
        if (api) {
            return api;
        }
        node = node.parentElement;
    }
    return null;
}

// Helpers.

/**
 * The scopes FolderPickerController names. Any other value reads as `libraries`, the narrowest,
 * as the controller reads it.
 *
 * @type {ReadonlySet<string>}
 */
const SCOPES = new Set(["libraries", "server", "outside-libraries", "library-path"]);

/**
 * @param {unknown} value
 * @returns {FolderPickerScope}
 */
export function pickerScope(value) {
    return typeof value === "string" && SCOPES.has(value) ? /** @type {FolderPickerScope} */ (value) : "libraries";
}

/**
 * Reads the config the server-rendered container carries in its data-* attributes.
 * @param {HTMLElement} container
 */
function readContainerConfig(container) {
    const ds = container.dataset;
    return {
        multi: ds.multi === "1",
        target: ds.target || "",
        pickerId: ds.pickerId || "",
        scope: pickerScope(ds.scope),
        selectCurrent: ds.selectCurrent === "1",
        libraryLevel: ds.libraryLevel === "1",
        libraries: readLibraries(ds.libraries),
    };
}

/**
 * @param {string | undefined} json
 * @returns {PickerLibrary[]}
 */
function readLibraries(json) {
    let parsed;
    try {
        parsed = JSON.parse(json || "[]");
    } catch {
        return [];
    }
    if (!Array.isArray(parsed)) {
        return [];
    }
    return parsed.map((library) => ({
        id: Number(library?.id) || 0,
        name: String(library?.name ?? ""),
        paths: Array.isArray(library?.paths) ? library.paths.map(String) : [],
    }));
}

/**
 * The paths a library row's check box checks.
 * @param {Element} row
 * @returns {string[]}
 */
function rowPaths(row) {
    let parsed;
    try {
        parsed = JSON.parse(row.getAttribute("data-paths") || "[]");
    } catch {
        return [];
    }
    return Array.isArray(parsed) ? parsed.map(String).filter((path) => path !== "") : [];
}

/**
 * Whether `path` is `root` or lies inside it, in the separator the server wrote the root in. A
 * root that holds a slash is joined with a slash, because a Linux or macOS name may hold a backslash.
 * @param {string} path
 * @param {string} root
 */
function liesIn(path, root) {
    if (path === root) {
        return true;
    }
    const separator = root.endsWith("/") || root.endsWith("\\") ? "" : root.includes("\\") && !root.includes("/") ? "\\" : "/";
    return path.startsWith(root + separator);
}

/**
 * Whether a chosen folder other than `path` itself holds it.
 * @param {string} path
 * @param {Iterable<string>} chosen
 */
function heldByAnother(path, chosen) {
    for (const folder of chosen) {
        if (folder !== path && liesIn(path, folder)) {
            return true;
        }
    }
    return false;
}

/**
 * The chosen folders without any that another chosen folder holds, in their order.
 * @param {Iterable<string>} chosen
 * @returns {string[]}
 */
export function outermostFolders(chosen) {
    const all = [...new Set(chosen)];
    return all.filter((path) => !heldByAnother(path, all));
}

/**
 * The line under a picker with the Libraries level: the libraries whose paths are all checked
 * by name, up to three of them, and how many other folders are checked.
 *
 * @param {Iterable<string>} paths
 * @param {PickerLibrary[]} libraries
 * @returns {string}
 */
export function librarySelectionText(paths, libraries) {
    const selected = new Set(outermostFolders(paths));
    if (selected.size === 0) {
        return "";
    }
    const isChecked = (/** @type {string} */ path) => selected.has(path) || heldByAnother(path, selected);
    const reachable = libraries.filter((library) => library.paths.length > 0);
    const whole = reachable.filter((library) => library.paths.every(isChecked));
    const covered = new Set(whole.flatMap((library) => library.paths));
    const others = [...selected].filter((path) => !covered.has(path)).length;

    if (whole.length === 0) {
        return countText(others, "folder is selected.", "folders are selected.");
    }
    let libraryText;
    if (whole.length === reachable.length && whole.length > 1) {
        libraryText = `All ${whole.length} libraries`;
    } else if (whole.length <= 3) {
        // Each name keeps its text direction to itself, so a right-to-left name does not turn
        // the words after it around.
        const names = new Intl.ListFormat("en", {style: "long", type: "conjunction"}).format(whole.map((library) => isolate(library.name)));
        libraryText = `The ${names} ${countNoun(whole.length, "library", "libraries")}`;
    } else {
        libraryText = countText(whole.length, "library", "libraries");
    }
    if (others === 0) {
        return `${libraryText} ${whole.length === 1 ? "is" : "are"} selected.`;
    }
    return `${libraryText} and ${countText(others, "other folder", "other folders")} are selected.`;
}

/**
 * @param {HTMLElement} container
 * @returns {string}
 */
function readParentPath(container) {
    const rows = container.querySelector("[data-fp-rows]");
    return rows instanceof HTMLElement ? String(rows.dataset.parentPath || "") : "";
}

/**
 * Where the level on screen sits, as its rows say.
 * @param {HTMLElement} container
 * @returns {PickerPlace}
 */
function readPlace(container) {
    const rows = container.querySelector("[data-fp-rows]");
    if (!(rows instanceof HTMLElement)) {
        return {path: "", level: "", library: ""};
    }
    return {
        path: String(rows.dataset.parentPath || ""),
        level: String(rows.dataset.level || ""),
        library: placeLibrary(rows.dataset.library),
    };
}

/**
 * A library id as a level carries it, with 0 or nothing read as no library.
 * @param {string | null | undefined} value
 */
function placeLibrary(value) {
    return value && value !== "0" ? String(value) : "";
}

/**
 * Fetches, renders and wires one picker through the shared server component.
 *
 * @param {FolderPickerLoadConfig} config
 * @returns {Promise<FolderPickerApi>}
 */
export async function loadFolderPicker(config) {
    const params = new URLSearchParams();
    params.set("multi", config.multiSelect ? "1" : "0");
    params.set("scope", pickerScope(config.scope));
    if (typeof config.targetInput === "string" && config.targetInput !== "") {
        params.set("target", config.targetInput);
    }
    if (config.registryId) {
        params.set("picker_id", config.registryId);
    }
    if (config.initialPath) {
        params.set("initial", config.initialPath);
    }
    if (config.selectCurrent) {
        params.set("select_current", "1");
    }
    if (config.fill) {
        params.set("fill", "1");
    }
    if (config.flush) {
        params.set("flush", "1");
    }
    if (config.libraryLevel) {
        params.set("library_level", "1");
    }

    const response = await fetch("/partials/folder-picker?" + params.toString(), {credentials: "same-origin"});
    if (!response.ok) {
        throw new Error("HTTP " + response.status);
    }

    config.container.innerHTML = await response.text();
    const panel = /** @type {HTMLElement | null} */ (config.container.querySelector("[data-folder-picker]"));
    if (!panel) {
        throw new Error("The folder picker response did not contain a picker.");
    }

    panel.classList.add("fp-initialized");
    return createFolderPicker({...config, container: panel});
}

// Factory.

/**
 * Wires the behavior onto an already rendered `[data-folder-picker]` panel.
 * @param {FolderPickerConfig} config
 * @returns {FolderPickerApi}
 */
export function createFolderPicker(config) {
    const container = config.container;
    const fromData = readContainerConfig(container);

    const isMulti = config.multiSelect !== undefined ? Boolean(config.multiSelect) : fromData.multi;
    const targetInputId = config.targetInput !== undefined ? config.targetInput : (fromData.target || null);
    const registryId = config.registryId || fromData.pickerId || undefined;
    const scope = config.scope !== undefined ? pickerScope(config.scope) : fromData.scope;
    const canSelectCurrent = !isMulti && (config.selectCurrent !== undefined
        ? Boolean(config.selectCurrent)
        : fromData.selectCurrent);
    const onChange = config.onChange || null;
    const libraryLevel = isMulti && fromData.libraryLevel;
    const libraries = fromData.libraries;

    const levelEl = /** @type {HTMLElement | null} */ (container.querySelector("[data-fp-level]"));
    const footerEl = /** @type {HTMLElement | null} */ (container.querySelector("[data-fp-footer]"));
    const countEl = /** @type {HTMLElement | null} */ (container.querySelector("[data-fp-count]"));
    const clearBtn = /** @type {HTMLButtonElement | null} */ (container.querySelector("[data-fp-clear]"));
    const selectCurrentBtn = /** @type {HTMLButtonElement | null} */ (container.querySelector("[data-fp-select-current]"));
    const hiddenInput = /** @type {HTMLInputElement | null} */ (container.querySelector("[data-fp-hidden]"));

    /** @type {Set<string>} */
    const selected = new Set(outermostFolders((Array.isArray(config.selected) ? config.selected : []).map(String)));
    /** @type {Array<(paths: string[]) => void>} */
    const subscribers = [];

    let currentParentPath = readParentPath(container);
    let currentPlace = readPlace(container);
    let destroyed = false;
    // Monotonic load counter: two rapid drill-ins race their fetches, and
    // without this guard the response that arrives last wins, even where it belongs to the
    // older click. Only the newest load may touch the DOM.
    let loadSeq = 0;

    // Multi-select mode surfaces a running "N selected" count; single-select
    // (e.g. the move/copy destination picker) has nothing useful to show there.
    if (!isMulti && !canSelectCurrent && footerEl) {
        footerEl.hidden = true;
    }

    /** @param {PickerPlace} place */
    function buildChildrenUrl(place) {
        // The scope is a server-owned root policy. The request can choose the policy but
        // cannot supply a root, and the server re-checks containment on every request.
        const params = new URLSearchParams();
        params.set("path", place.path);
        params.set("scope", scope);
        if (isMulti) {
            params.set("multi", "1");
        }
        if (libraryLevel) {
            params.set("library_level", "1");
            params.set("level", place.level);
            params.set("library", place.library);
        }
        return "/partials/folder-picker/children?" + params.toString();
    }

    /**
     * Whether a folder is checked, by its own box or by a checked folder that holds it.
     * @param {string} path
     */
    function isChecked(path) {
        return selected.has(path) || heldByAnother(path, selected);
    }

    /** Drops every chosen folder another chosen folder holds, so the selection names each once. */
    function dropHeldFolders() {
        const outermost = new Set(outermostFolders(selected));
        [...selected].forEach((path) => {
            if (!outermost.has(path)) {
                selected.delete(path);
            }
        });
    }

    /**
     * The state of a row that stands for `paths`: checked when every one is checked, partly
     * checked when some are, or when a folder inside one of them is.
     * @param {string[]} paths
     * @returns {"checked" | "partial" | "unchecked"}
     */
    function pathsState(paths) {
        if (paths.length > 0 && paths.every(isChecked)) {
            return "checked";
        }
        const touched = [...selected].some((chosen) => paths.some((path) => liesIn(chosen, path)));
        return touched ? "partial" : "unchecked";
    }

    function decorateLibraries() {
        levelEl?.querySelectorAll("[data-fp-library]").forEach((row) => {
            const state = pathsState(rowPaths(row));
            row.classList.toggle("is-selected", state === "checked");
            row.classList.toggle("is-partial", state === "partial");
            const selectButton = row.querySelector("[data-fp-checkbox]");
            if (selectButton instanceof HTMLButtonElement) {
                const name = row.getAttribute("data-name") || "";
                selectButton.setAttribute(
                    "aria-label",
                    state === "checked"
                        ? `Remove the ${isolate(name)} library from selection`
                        : `Add the ${isolate(name)} library to selection`,
                );
                selectButton.setAttribute("aria-pressed", state === "checked" ? "true" : state === "partial" ? "mixed" : "false");
            }
        });
    }

    /**
     * Checks every path of a library, or unchecks them all when every one is checked already.
     * @param {string[]} paths
     */
    function toggleLibrary(paths) {
        if (paths.length === 0) {
            return;
        }
        if (paths.every(isChecked)) {
            paths.forEach((path) => selected.delete(path));
        } else {
            paths.filter((path) => !heldByAnother(path, selected)).forEach((path) => selected.add(path));
        }
        notify();
    }

    function decorateSelection() {
        if (!levelEl) {
            return;
        }
        decorateLibraries();
        levelEl.querySelectorAll("[data-fp-folder]").forEach((row) => {
            const path = row.getAttribute("data-path") || "";
            const held = isMulti && heldByAnother(path, selected);
            const state = isMulti ? pathsState([path]) : selected.has(path) ? "checked" : "unchecked";
            row.classList.toggle("is-selected", state === "checked");
            row.classList.toggle("is-partial", state === "partial");
            const selectButton = row.querySelector("[data-fp-checkbox]");
            if (selectButton instanceof HTMLButtonElement) {
                const name = row.getAttribute("data-name") || "folder";
                selectButton.setAttribute(
                    "aria-label",
                    held
                        ? `${isolate(name)} is selected with the checked folder that holds it`
                        : state === "checked" ? `Remove ${isolate(name)} from selection` : `Add ${isolate(name)} to selection`,
                );
                selectButton.setAttribute("aria-pressed", state === "checked" ? "true" : state === "partial" ? "mixed" : "false");
                // A folder a checked folder holds is checked by it, and leaves only when that one does.
                selectButton.disabled = held;
            }
        });
        // The header row reads the folder rows' own states, so it is drawn after them.
        decorateHead();
    }

    /** @returns {string[]} */
    function visibleFolderPaths() {
        if (!levelEl) {
            return [];
        }
        const folders = Array.from(levelEl.querySelectorAll("[data-fp-folder][data-path]"))
            .map((row) => row.getAttribute("data-path") || "")
            .filter((path) => path !== "");
        const libraryPaths = Array.from(levelEl.querySelectorAll("[data-fp-library]")).flatMap(rowPaths);
        return [...folders, ...libraryPaths];
    }

    /**
     * The header row's state: checked when every row shown is checked, partly checked when some
     * are or a row shown is partly checked, and clear otherwise.
     * @returns {"checked" | "partial" | "unchecked"}
     */
    function shownRowsState() {
        const visible = visibleFolderPaths();
        if (visible.length > 0 && visible.every(isChecked)) {
            return "checked";
        }
        const partialRow = levelEl?.querySelector(".folder-picker__row.is-partial") ?? null;
        return partialRow !== null || visible.some(isChecked) ? "partial" : "unchecked";
    }

    /** Draws the header row's check box from the rows shown. */
    function decorateHead() {
        const head = levelEl?.querySelector("[data-fp-head]");
        const box = head?.querySelector("[data-fp-select-all]");
        if (!(head instanceof HTMLElement) || !(box instanceof HTMLButtonElement)) {
            return;
        }
        const state = shownRowsState();
        head.classList.toggle("is-selected", state === "checked");
        head.classList.toggle("is-partial", state === "partial");
        box.setAttribute("aria-pressed", state === "checked" ? "true" : state === "partial" ? "mixed" : "false");
        const noun = currentPlace.level === "libraries" ? "library" : "folder";
        box.setAttribute("aria-label", `${state === "checked" ? "Clear" : "Select"} every ${noun} in this list`);
        // Rows a checked folder above them holds leave only with that folder.
        const visible = visibleFolderPaths();
        box.disabled = visible.length === 0 || visible.every((path) => heldByAnother(path, selected));
    }

    function updateFooter() {
        if (countEl) {
            if (!isMulti || selected.size === 0) {
                countEl.textContent = "";
            } else if (libraryLevel) {
                const line = librarySelectionText(selected, libraries);
                countEl.textContent = line;
                // The line stops at two lines, so one that a long name cut short shows whole on hover.
                setValueTitle(countEl, countEl.scrollHeight > countEl.clientHeight ? line : "");
            } else {
                countEl.textContent = countText(selected.size, "folder selected", "folders selected");
            }
        }
        if (clearBtn) {
            clearBtn.hidden = !isMulti || selected.size === 0;
        }
        if (hiddenInput) {
            hiddenInput.value = Array.from(selected).join(",");
        }
        if (selectCurrentBtn) {
            selectCurrentBtn.hidden = !canSelectCurrent;
            selectCurrentBtn.disabled = currentParentPath === "";
            if (canSelectCurrent) {
                selectCurrentBtn.textContent = "Choose This Folder";
            }
        }
    }

    function toggleSelectAllVisible() {
        if (!isMulti) {
            return;
        }
        const visible = visibleFolderPaths();
        if (visible.length > 0 && visible.every(isChecked)) {
            visible.forEach((path) => selected.delete(path));
        } else {
            visible.filter((path) => !heldByAnother(path, selected)).forEach((path) => selected.add(path));
        }
        notify();
    }

    function clearSelection() {
        selected.clear();
        notify();
    }

    function selectCurrentFolder() {
        if (!canSelectCurrent || currentParentPath === "") {
            return;
        }
        toggleSelect(currentParentPath);
    }

    /** Single-select only: mirror the sole selection into an external input. */
    function writeTargetInput() {
        if (!targetInputId || isMulti) {
            return;
        }
        const input = targetInputId instanceof HTMLInputElement
            ? targetInputId
            : /** @type {HTMLInputElement | null} */ (document.getElementById(targetInputId));
        if (!input) {
            return;
        }
        const [only] = selected;
        input.value = only || "";
        input.dispatchEvent(new Event("input", {bubbles: true}));
        input.dispatchEvent(new Event("change", {bubbles: true}));
    }

    function notify() {
        dropHeldFolders();
        updateFooter();
        decorateSelection();
        writeTargetInput();
        const paths = Array.from(selected);
        if (onChange) {
            onChange(paths);
        }
        subscribers.forEach((fn) => fn(paths));
    }

    /** @param {string} path */
    function toggleSelect(path) {
        if (isMulti) {
            if (selected.has(path)) {
                selected.delete(path);
            } else if (!heldByAnother(path, selected)) {
                selected.add(path);
            }
        } else {
            selected.clear();
            selected.add(path);
        }
        notify();
    }

    /**
     * The place a crumb, the Up button, or a row leads to.
     * @param {Element} element
     * @param {string} library the library to keep when the element names none
     * @returns {PickerPlace}
     */
    function placeOf(element, library = "") {
        return {
            path: element.getAttribute("data-path") || "",
            level: element.getAttribute("data-level") || "",
            library: placeLibrary(element.getAttribute("data-library")) || library,
        };
    }

    /** @param {PickerPlace} place */
    async function loadLevel(place) {
        if (!levelEl || destroyed) {
            return;
        }
        const seq = ++loadSeq;
        levelEl.classList.add("is-loading");
        try {
            const response = await fetch(buildChildrenUrl(place), {credentials: "same-origin"});
            if (!response.ok) {
                throw new Error("HTTP " + response.status);
            }
            const html = await response.text();
            if (destroyed || seq !== loadSeq) {
                return; // superseded by a newer navigation (or torn down)
            }
            levelEl.innerHTML = html;
            currentParentPath = readParentPath(container);
            currentPlace = readPlace(container);
            decorateSelection();
            updateFooter();
        } catch {
            if (!destroyed && seq === loadSeq) {
                showLoadError();
            }
        } finally {
            if (!destroyed && seq === loadSeq) {
                levelEl.classList.remove("is-loading");
            }
        }
    }

    /**
     * Puts the error of a level that did not load in place of the rows and keeps the crumbs and
     * the Up button above it, as the server draws its own errors, so the person goes back up
     * without closing the picker. Nothing on it can be chosen as the current folder.
     */
    function showLoadError() {
        if (!levelEl) {
            return;
        }
        const error = emptyLineHtml("Failed to load folder contents.", {icon: "error-alert", error: true});
        const rows = levelEl.querySelector("[data-fp-rows]");
        if (rows instanceof HTMLElement) {
            rows.innerHTML = error;
            rows.dataset.parentPath = "";
        } else {
            levelEl.innerHTML = error;
        }
        currentParentPath = "";
        updateFooter();
    }

    /** @param {MouseEvent} event */
    function onLevelClick(event) {
        const target = /** @type {Element | null} */ (event.target);
        if (!target) {
            return;
        }

        const crumb = target.closest("[data-fp-crumb]");
        if (crumb instanceof HTMLElement) {
            void loadLevel(placeOf(crumb));
            return;
        }

        const up = target.closest("[data-fp-up]");
        if (up instanceof HTMLButtonElement && !up.disabled) {
            void loadLevel(placeOf(up));
            return;
        }

        if (isMulti && target.closest("[data-fp-select-all]")) {
            toggleSelectAllVisible();
            return;
        }

        const libraryRow = target.closest("[data-fp-library]");
        if (libraryRow instanceof HTMLElement) {
            if (target.closest("[data-fp-checkbox]")) {
                toggleLibrary(rowPaths(libraryRow));
                return;
            }
            void loadLevel({path: "", level: "library", library: placeLibrary(libraryRow.getAttribute("data-fp-library"))});
            return;
        }

        const row = target.closest("[data-fp-folder]");
        if (!(row instanceof HTMLElement)) {
            return;
        }
        const path = row.getAttribute("data-path") || "";
        if (path === "") {
            return;
        }

        if (isMulti && target.closest("[data-fp-checkbox]")) {
            toggleSelect(path);
            return;
        }

        // A folder keeps the library its level was opened from, so its crumbs lead back through it.
        void loadLevel({path, level: "", library: currentPlace.library});
    }

    if (levelEl) {
        levelEl.addEventListener("click", onLevelClick);
    }
    if (clearBtn && isMulti) {
        clearBtn.addEventListener("click", clearSelection);
    }
    if (selectCurrentBtn && canSelectCurrent) {
        selectCurrentBtn.addEventListener("click", selectCurrentFolder);
    }

    decorateSelection();
    updateFooter();

    /** @type {FolderPickerApi} */
    const api = {
        getSelected() {
            return Array.from(selected);
        },

        setSelected(paths) {
            selected.clear();
            (Array.isArray(paths) ? paths : []).forEach((p) => selected.add(String(p)));
            notify();
        },

        clear() {
            clearSelection();
        },

        refresh() {
            void loadLevel(currentPlace);
        },

        navigateTo(path) {
            void loadLevel({path, level: "", library: ""});
        },

        destroy() {
            if (destroyed) {
                return;
            }
            destroyed = true;
            if (levelEl) {
                levelEl.removeEventListener("click", onLevelClick);
            }
            if (clearBtn) {
                clearBtn.removeEventListener("click", clearSelection);
            }
            if (selectCurrentBtn) {
                selectCurrentBtn.removeEventListener("click", selectCurrentFolder);
            }
            _registryByElement.delete(container);
            if (registryId) {
                _registryById.delete(registryId);
            }
        },

        subscribe(fn) {
            subscribers.push(fn);
            return () => {
                const idx = subscribers.indexOf(fn);
                if (idx >= 0) {
                    subscribers.splice(idx, 1);
                }
            };
        },

        getElement() {
            return container;
        },
    };

    _registryByElement.set(container, api);
    if (registryId) {
        _registryById.set(registryId, api);
    }

    return api;
}

// Auto-initialization.

/**
 * Wires every `[data-folder-picker]` panel on the page that is not initialized yet, from its
 * own data-* attributes.
 *
 * Calling it again is safe, as `htmx:afterSettle` does, because a panel already wired is
 * skipped.
 */
export function initFolderPickersAuto() {
    document.querySelectorAll("[data-folder-picker]:not(.fp-initialized)").forEach((el) => {
        el.classList.add("fp-initialized");
        createFolderPicker({container: /** @type {HTMLElement} */ (el)});
    });
}
