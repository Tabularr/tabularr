/**
 * The title the Media Table is opened on, which shares one place with the path.
 *
 * docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings" defines the place. The
 * title control holds the id, and its name and folder ride on it as data attributes. The path
 * holds the same folder, so every request scopes the table as a path does, and the address
 * names the title. Going to any other folder clears the title.
 */

import {normalizeServerPath} from "app/client-paths";
import {getDescriptor} from "app/control-registry";

/**
 * The label is what the path bar's crumb of the title says, the title's name, or its folder's
 * name when another title has the same name. Empty until the server has said, when the crumb
 * shows the name.
 *
 * @typedef {{id: number, name: string, path: string, label: string}} TitlePlace
 */

/**
 * The label the server gave each title the tab has opened, by its id, so a title opened again,
 * by Back or from the search, names itself at once as it did before.
 *
 * @type {Map<number, string>}
 */
const labels = new Map();

/** @returns {HTMLInputElement|null} the title control */
function titleControl() {
    const domId = getDescriptor("title")?.domId || "";
    const element = domId === "" ? null : document.getElementById(domId);
    return element instanceof HTMLInputElement ? element : null;
}

/** @returns {TitlePlace|null} the title the table is on, or null when the place is a path */
export function getTitlePlace() {
    const control = titleControl();
    const id = Number.parseInt(control?.value || "", 10);
    if (!control || !Number.isFinite(id) || id < 1) {
        return null;
    }
    return {
        id,
        name: control.dataset.titleName || "",
        path: control.dataset.titlePath || "",
        label: control.dataset.titleLabel || "",
    };
}

/**
 * Makes a title the place. The caller writes the path, which holds the title's folder.
 *
 * @param {number} id
 * @param {string} name
 * @param {string} path the title's folder
 * @param {string} [label] the crumb's label the server gave, empty when it has not said, which
 *     takes the label it gave the title before
 */
export function setTitlePlace(id, name, path, label = "") {
    const control = titleControl();
    if (!control) {
        return;
    }
    if (id > 0 && label !== "") {
        labels.set(id, label);
    }
    control.value = id > 0 ? String(id) : "";
    control.dataset.titleName = id > 0 ? name : "";
    control.dataset.titlePath = id > 0 ? path : "";
    control.dataset.titleLabel = id > 0 ? label || labels.get(id) || "" : "";
}

/** Leaves the path as the place. */
export function clearTitlePlace() {
    setTitlePlace(0, "", "");
}

/**
 * Whether the title place stays when the table goes to `path`, which it does only for the
 * title's own folder.
 *
 * @param {string} path
 * @returns {boolean}
 */
export function titlePlaceHolds(path) {
    const place = getTitlePlace();
    return place !== null && place.path !== "" && normalizeServerPath(place.path) === normalizeServerPath(path);
}

/**
 * What a history entry records about the title place, because the address names the title
 * but not its folder. Back and Forward read it in app/filters.
 *
 * @returns {{title?: TitlePlace}}
 */
export function titlePlaceHistoryEntry() {
    const place = getTitlePlace();
    return place === null ? {} : {title: place};
}
