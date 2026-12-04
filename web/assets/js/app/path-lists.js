/** Favorites and Recent actions for registered navigation and destination hosts. */

import {normalizeServerPath} from "app/client-paths";
import {csrfToken} from "app/csrf";
import {gateCommit} from "app/dialog-commit";
import {pushLayer} from "app/escape-layers";
import {initIconPicker} from "app/icon-picker";
import {iconClasses} from "app/icons";
import {toast} from "app/toast";

/**
 * @typedef {object} PathListHost
 * @property {"navigate" | "pick"} mode
 * @property {() => string} currentPath
 * @property {(path: string, list: "favorites" | "recent") => void} choose
 * @property {(list: "favorites" | "recent") => HTMLElement | null} showList
 * @property {(panel: HTMLElement, open: boolean) => void} [onFormToggle]
 * @property {() => Record<string, string>} [tabState] the places and lenses a navigate row's
 *     href keeps, sent with every request for the panel
 */

/** @type {WeakMap<HTMLElement, PathListHost>} */
const hosts = new WeakMap();
/** @type {WeakMap<HTMLElement, {destroy: (() => void) | null, layer: import("app/escape-layers").EscapeLayer | null}>} */
const forms = new WeakMap();
/** @type {WeakMap<HTMLElement, {canceled: boolean}>} */
const requests = new WeakMap();
/** @type {Set<string> | null} */
let favoritePaths = null;
let initialized = false;

/**
 * Finds the closest registered host without tying it to a surface selector.
 * @param {HTMLElement} element
 * @returns {PathListHost | null}
 */
function findHost(element) {
    for (let node = /** @type {HTMLElement | null} */ (element); node; node = node.parentElement) {
        const host = hosts.get(node);
        if (host) {
            return host;
        }
    }
    return null;
}

/**
 * Registers the callbacks a surface supplies for its lists.
 * @param {HTMLElement} root
 * @param {PathListHost} host
 */
export function registerPathListHost(root, host) {
    hosts.set(root, host);
    syncFavoriteTriggers();
    syncPathListSelection(root);
}

/**
 * Loads a complete panel in its host's mode, optionally with a favorite form.
 * @param {HTMLElement} panel
 * @param {"favorites" | "recent"} list
 * @param {Record<string, string>} [params]
 */
export function loadPathList(panel, list, params = {}) {
    const host = findHost(panel);
    if (!host || !window.htmx) {
        return;
    }
    const query = new URLSearchParams({mode: host.mode, ...host.tabState?.(), ...params});
    query.set("mode", host.mode);
    requestPanel(panel, "GET", `/partials/path-lists/${list}?${query}`);
}

/**
 * Settles request failures without reporting a panel's deliberate cancellation.
 * @param {HTMLElement} panel
 * @param {"GET" | "POST"} method
 * @param {string} url
 * @param {Record<string, string>} [values]
 */
function requestPanel(panel, method, url, values) {
    const request = {canceled: false};
    requests.set(panel, request);
    void Promise.resolve(window.htmx.ajax(method, url, {
        source: panel, target: panel, swap: "innerHTML", ...(values ? {values} : {}),
    })).catch(() => {
        if (!request.canceled && panel.isConnected) {
            toast.error("The path list request failed. Try again.");
        }
    }).finally(() => {
        if (requests.get(panel) === request) {
            requests.delete(panel);
        }
    });
}

/**
 * Reads the server's path array, ignoring malformed data.
 * @param {string | undefined} raw
 * @returns {string[]}
 */
function readPaths(raw) {
    try {
        const paths = JSON.parse(raw || "[]");
        return Array.isArray(paths) ? paths.filter((path) => typeof path === "string").map(normalizeServerPath) : [];
    } catch {
        return [];
    }
}

/** Seeds the cache before any list has loaded. */
function seedFavoritePaths() {
    if (favoritePaths !== null) {
        return;
    }
    const triggers = /** @type {NodeListOf<HTMLElement>} */ (document.querySelectorAll('[data-path-list-trigger="favorites"][data-favorite-paths]'));
    if (triggers.length > 0) {
        favoritePaths = new Set(Array.from(triggers).flatMap((trigger) => readPaths(trigger.dataset.favoritePaths)));
    }
}

/**
 * Says whether a server-form path is a favorite.
 * @param {string} path
 * @returns {boolean}
 */
export function isFavoritePath(path) {
    seedFavoritePaths();
    const normalized = normalizeServerPath(path);
    return normalized !== "" && (favoritePaths?.has(normalized) ?? false);
}

/** Updates every Favorites trigger from its source field and the shared path cache. */
export function syncFavoriteTriggers() {
    seedFavoritePaths();
    document.querySelectorAll('[data-path-list-trigger="favorites"]').forEach((element) => {
        const trigger = /** @type {HTMLElement} */ (element);
        const source = document.querySelector(trigger.dataset.pathListSource || ":not(*)");
        const icon = trigger.querySelector("i");
        if (icon) {
            const path = source instanceof HTMLInputElement ? source.value : "";
            icon.className = iconClasses(isFavoritePath(path) ? "favorite-selected" : "favorite");
        }
    });
}

/**
 * Marks only the first matching row in each panel, including existing duplicate favorites.
 * @param {HTMLElement} root
 */
export function syncPathListSelection(root) {
    const panels = root.matches("[data-path-list]") ? [root] : /** @type {NodeListOf<HTMLElement>} */ (root.querySelectorAll("[data-path-list]"));
    panels.forEach((panel) => {
        const host = findHost(panel);
        if (!host) {
            return;
        }
        const path = normalizeServerPath(host.currentPath());
        let selected = false;
        panel.querySelectorAll("[data-jump-list-search-text][data-path]").forEach((element) => {
            const row = /** @type {HTMLElement} */ (element);
            const match = !selected && path !== "" && normalizeServerPath(row.dataset.path || "") === path;
            row.classList.toggle("is-selected", match);
            selected ||= match;
        });
    });
}

/**
 * Releases the previous form's picker and escape layer.
 * @param {HTMLElement} panel
 */
function releaseForm(panel) {
    const form = forms.get(panel);
    form?.destroy?.();
    form?.layer?.release();
    forms.delete(panel);
}

/**
 * Releases a closing panel's form and aborts requests issued by that panel.
 * @param {HTMLElement} panel
 */
export function releasePathListPanel(panel) {
    const request = requests.get(panel);
    if (request) {
        request.canceled = true;
    }
    window.htmx?.trigger?.(panel, "htmx:abort");
    releaseForm(panel);
}

/**
 * Cancels within this panel while keeping the host surface open.
 * @param {HTMLElement} panel
 */
function cancelForm(panel) {
    releaseForm(panel);
    loadPathList(panel, "favorites");
}

/**
 * Refreshes form behavior and the shared star cache after a panel swap.
 * @param {HTMLElement} panel
 */
function afterSwap(panel) {
    const host = findHost(panel);
    if (!host) {
        return;
    }
    releaseForm(panel);
    const list = /** @type {HTMLElement | null} */ (panel.querySelector("[data-path-list]"));
    if (!list) {
        return;
    }
    syncPathListSelection(list);
    if (list.dataset.pathList !== "favorites") {
        return;
    }
    favoritePaths = new Set(readPaths(list.dataset.pathListFavorites));
    syncFavoriteTriggers();
    const form = /** @type {HTMLElement | null} */ (list.querySelector("[data-path-list-form]"));
    host.onFormToggle?.(panel, form !== null);
    if (!form) {
        return;
    }
    const state = {destroy: /** @type {(() => void) | null} */ (null), layer: pushLayer({element: form, dismiss: () => cancelForm(panel)})};
    forms.set(panel, state);
    const trigger = /** @type {HTMLElement | null} */ (form.querySelector("[data-path-list-icon-more]"));
    const input = /** @type {HTMLInputElement | null} */ (form.querySelector('[data-path-list-field="icon"]'));
    const quickPicks = /** @type {HTMLElement | null} */ (form.querySelector("[data-path-list-icon-grid]"));
    if (trigger && input && quickPicks) {
        state.destroy = initIconPicker({
            trigger, valueInput: input, profile: "font-awesome-solid", inlineQuickPickRoot: quickPicks,
            groupResults: false, allowEmpty: false,
        });
    }
    /** @type {HTMLInputElement | null} */ (form.querySelector('[data-path-list-field="path"]'))?.focus();
    gateSave(form);
}

/**
 * The form's field values in document order, as one string.
 * @param {HTMLElement} form
 * @returns {string}
 */
function fieldSnapshot(form) {
    return JSON.stringify(Array.from(form.querySelectorAll("[data-path-list-field]"), (field) => /** @type {HTMLInputElement} */ (field).value));
}

/**
 * Holds an edit's Save until a field changes, as STYLE_GUIDELINES "Dialog actions" asks of
 * every commit that edits a stored record. An add form keeps Save enabled, because an empty
 * path is what Save reports.
 * @param {HTMLElement} form
 */
function gateSave(form) {
    const save = /** @type {HTMLButtonElement | null} */ (form.querySelector('[data-path-list-action="save"]'));
    const editing = (/** @type {HTMLInputElement | null} */ (form.querySelector('[data-path-list-field="edit-id"]'))?.value || "") !== "";
    const baseline = fieldSnapshot(form);
    gateCommit(form, () => (save ? [save] : []), () => !editing || fieldSnapshot(form) !== baseline);
}

/**
 * Posts an action back into the panel it came from.
 * @param {HTMLElement} panel
 * @param {Record<string, string>} [values]
 */
function post(panel, /** @type {string} */ list, /** @type {string} */ action, values = {}) {
    const host = findHost(panel);
    if (!host || !window.htmx) {
        return;
    }
    const csrf = csrfToken();
    requestPanel(panel, "POST", `/partials/path-lists/${list}/${action}`, {...host.tabState?.(), ...values, mode: host.mode, _csrf: csrf});
}

/**
 * Posts the open favorite form of one list. An empty path is not sent.
 * @param {HTMLElement} panel
 * @param {HTMLElement} list
 */
function saveForm(panel, list) {
    const save = /** @type {HTMLButtonElement | null} */ (list.querySelector('[data-path-list-form] [data-path-list-action="save"]'));
    if (save?.disabled) {
        return;
    }
    const value = (/** @type {string} */ field) => /** @type {HTMLInputElement | null} */ (list.querySelector(`[data-path-list-field="${field}"]`))?.value.trim() || "";
    const path = value("path");
    if (path === "") {
        return;
    }
    /** @type {Record<string, string>} */
    const values = {path, label: value("label"), group: value("group"), icon: value("icon")};
    const id = value("edit-id");
    if (id) {
        values.id = id;
    }
    post(panel, "favorites", "save", values);
}

/**
 * Saves the favorite form on Enter. The form sits inside the Move and Copy dialogs' own
 * form, where an unhandled Enter would submit the move.
 * @param {KeyboardEvent} event
 */
function onKeydown(event) {
    if (event.key !== "Enter" || event.isComposing || !(event.target instanceof HTMLInputElement)) {
        return;
    }
    const form = event.target.closest("[data-path-list-form]");
    const list = /** @type {HTMLElement | null} */ (form?.closest("[data-path-list]") ?? null);
    const panel = list?.parentElement;
    if (!list || !panel) {
        return;
    }
    event.preventDefault();
    saveForm(panel, list);
}

/**
 * Dispatches row and form actions relative to their owning panel.
 * @param {MouseEvent} event
 */
function onClick(event) {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) {
        return;
    }
    const list = /** @type {HTMLElement | null} */ (target.closest("[data-path-list]"));
    const host = list ? findHost(list) : null;
    if (!host || !list) {
        return;
    }
    const panel = list.parentElement;
    if (!panel) {
        return;
    }
    const action = /** @type {HTMLElement | null} */ (target.closest("[data-path-list-action]"));
    if (action) {
        event.preventDefault();
        event.stopPropagation();
        switch (action.dataset.pathListAction) {
            case "add":
                loadPathList(panel, "favorites", {form: "add", path: host.currentPath()});
                break;
            case "edit":
                loadPathList(panel, "favorites", {form: "edit", id: action.dataset.id || ""});
                break;
            case "delete":
                post(panel, "favorites", "delete", {id: action.dataset.id || ""});
                break;
            case "clear":
                post(panel, "recent", "clear");
                break;
            case "cancel":
                cancelForm(panel);
                break;
            case "favorite":
            case "edit-favorite": {
                const favoritesPanel = host.showList("favorites");
                if (favoritesPanel) {
                    loadPathList(favoritesPanel, "favorites", action.dataset.pathListAction === "favorite"
                        ? {form: "add", path: action.dataset.path || ""}
                        : {form: "edit", id: action.dataset.id || ""});
                }
                break;
            }
            case "save":
                saveForm(panel, list);
                break;
        }
        return;
    }
    const choose = target.closest("[data-path-list-choose]");
    if (!choose || (choose instanceof HTMLAnchorElement
        && (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0))) {
        return;
    }
    event.preventDefault();
    const row = /** @type {HTMLElement | null} */ (choose.closest("[data-path]"));
    host.choose(row?.dataset.path || "", /** @type {"favorites" | "recent"} */ (list.dataset.pathList));
}

/** Installs delegated actions and lifecycle behavior once for every registered host. */
export function initPathLists() {
    if (initialized) {
        return;
    }
    initialized = true;
    syncFavoriteTriggers();
    document.addEventListener("click", onClick);
    document.addEventListener("keydown", onKeydown);
    document.addEventListener("input", (event) => {
        if (!(event.target instanceof HTMLInputElement)) {
            return;
        }
        const input = event.target;
        const sources = /** @type {NodeListOf<HTMLElement>} */ (document.querySelectorAll('[data-path-list-trigger="favorites"][data-path-list-source]'));
        if (Array.from(sources).some((trigger) => input.matches(trigger.dataset.pathListSource || ":not(*)"))) {
            syncFavoriteTriggers();
            syncPathListSelection(document.documentElement);
        }
    });
    document.addEventListener("htmx:afterSwap", (event) => {
        const target = /** @type {CustomEvent} */ (event).detail?.target || event.target;
        if (target instanceof HTMLElement && target.querySelector("[data-path-list]")) {
            afterSwap(target);
        }
    });
}
