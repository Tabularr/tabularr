/**
 * The Libraries settings page: the lifecycle of the library and path modals, and the action
 * menus on the library cards and the path rows.
 *
 * HTMX handles adding and editing through the form's hx-post. Deleting runs from here in
 * `deleteScope`, because it lives in the action menu beside Purge rather than in the edit
 * dialog and has no form to carry hx-* attributes. Either way the server answers with the
 * rerendered #library-list partial.
 *
 * The library card menu and the path row menu carry the same action set, which
 * partials/settings-libraries-list.php builds once, so the two dropdown handlers below stay
 * in step. An action added to that list needs a case in handleLibDropdownAction and in
 * handlePathDropdownAction, or choosing it does nothing at the level that lacks one.
 *
 * A modal is filled from the data-* attributes on the clicked card, so it reads the data the
 * server rendered rather than a mirror of it.
 *
 * This module fills the modals from the dataset, syncs each combobox value into its hidden
 * input before an HTMX submit, builds the path connection choices from the bootstrap object,
 * updates the title-folder location preview, closes a modal on a backdrop click, and
 * dispatches the two action menus.
 *
 * The scan button's state comes from HTMX refetching /partials/scan-button.
 */

import {requestJson} from "app/json-request";
import {beginRecheck} from "app/recheck-button";
import {setCalloutText} from "app/callout";
import {APP_NAME, extractErrorMessage, isolate, pathHtml} from "app/core";
import {countNoun, countText, formatCount} from "app/count-formatter";
import {badgeHtml} from "app/badge";
import {closeModal, normalizeConnectionFromServer, openModal, setModalMessageEl, showFolderState, wireModalBackdropClose} from "app/settings-editor-core";
import {createComboBox, getCombobox} from "app/combobox";
import {confirmAsk, confirmDialog} from "app/confirm";
import {confirmLines} from "app/confirm-lines";
import {CHANGE_LOCATION_EVENT, confirmScanAction, initScanLibrariesMenu, installScanFallbackPoll, reportScanLaunch} from "app/media-table-scan";
import {registerActions} from "app/actions";
import {postForm} from "app/csrf";
import {showQueuedReadsOf} from "app/queued-read";
import {toast} from "app/toast";
import {displayPath, displaySeparator, forDisplay} from "app/client-paths";
import {availableProviderServices, filterProviderMenuOptions, mediaServerForAction, mediaServerTypes, serviceIcon} from "app/service-icons";
import {logoElement} from "app/logo";
import {isOwnHtmxRequest} from "app/htmx-origin";
import {gateFormCommit} from "app/dialog-commit";
import {queuedJobAnswer, whenFollowedJobEnds} from "app/restore-job";
import {initMediaLocationDialog, openMediaLocationDialog} from "app/settings-media-location";
import {patchLiveRegion, processInside} from "app/live-morph";

// --- Title folder location helpers ---

/**
 * What one title folder is called for each media type.
 *
 * Title is this app's word for the thing a movie, a series and an album all are, and it
 * is the right word in the schema. On this dialog it leaves the reader to work out which
 * of their kinds of library it applies to, so the control is the same and only its name
 * follows the type chosen above it.
 *
 * `noun` names the folders in the description, `folder` names the preview placeholder and
 * `label` heads the field. `file` names the file that is a title of its own when it sits
 * where a title folder would, which a movie path and an Other path read that way, so their
 * preview shows it beside the folder. A series or music path has none, because an episode
 * or a track belongs in a folder. Other, stored as `unknown`, keeps the generic title wording.
 *
 * @type {Record<string, {noun: string, folder: string, file: string, label: string}>}
 */
const DEPTH_WORDING = {
    movie: {noun: "movie folders", folder: "movie folder", file: "movie file", label: "Movie Folders"},
    series: {noun: "series folders", folder: "series folder", file: "", label: "Series Folders"},
    music: {noun: "album folders", folder: "album folder", file: "", label: "Album Folders"},
    unknown: {noun: "title folders", folder: "title folder", file: "file", label: "Title Folders"},
};

/**
 * Whether the user has chosen the dialog's Title Folders, or the path is a saved one. Until
 * then the field follows the media type through {@link defaultTitleDepth}.
 */
let titleDepthChosen = false;

// --- Metadata choices ---

/** The form's own fields of the path's metadata choices, by the config key each posts. */
const METADATA_KEYS = ["metadata_source", "episode_order", "provider_language", "certification_country", "use_original_title", "read_nfo"];

/**
 * The form's field of a metadata choice, which the save posts.
 *
 * @param {string} key
 * @returns {HTMLInputElement|null}
 */
function metadataInput(key) {
    return document.querySelector('#path-form input[name="' + key + '"]');
}

/**
 * Fills the form's metadata fields from a path row's JSON and shows what the row says of them.
 *
 * @param {string} raw
 * @param {string} summary
 */
export function fillPathMetadata(raw, summary) {
    /** @type {Record<string, unknown>} */
    let stored = {};
    try {
        stored = JSON.parse(raw || "{}") || {};
    } catch {
        stored = {};
    }
    METADATA_KEYS.forEach(function (key) {
        const input = metadataInput(key);
        if (input) {
            input.value = String(stored[key] ?? "");
        }
    });
    const shown = document.getElementById("path-metadata-summary");
    if (shown) {
        shown.textContent = summary || "Follows the defaults";
    }
}

/**
 * Asks the server again for a part of the path's metadata choices, from the form as it stands.
 *
 * @param {string} id the element that asks
 * @param {string} event
 */
function askPathMetadata(id, event) {
    const element = document.getElementById(id);
    const htmx = /** @type {any} */ (window).htmx;
    if (element && htmx) {
        htmx.trigger(element, event);
    }
}

/**
 * Copies a touched field of the panel into the form's own, and asks what a save would change.
 *
 * @param {Event} event
 */
export function followPathMetadata(event) {
    const target = event.target;
    if (!(target instanceof HTMLInputElement) || !target.closest("#path-metadata-form")) {
        return;
    }
    const key = /** @type {HTMLElement|null} */ (target.closest("[data-path-metadata]"))?.dataset.pathMetadata || "";
    const input = METADATA_KEYS.includes(key) ? metadataInput(key) : null;
    if (input) {
        const differs = target.value === DIFFERS_BY_PATH;
        input.value = differs || (target.type === "checkbox" && !target.checked) ? "" : target.value;
        markSeveralChange(key, !differs);
        askPathMetadata("path-metadata-changes", "path-metadata-changed");
    }
}

// --- Several paths at once ---

/** The value a field of several paths shows when they do not share one, which keeps each path's own. */
const DIFFERS_BY_PATH = "differs-by-path";

/** The choices of the Access field. */
const ACCESS_OPTIONS = [
    {value: "0", label: "Read and Write"},
    {value: "1", label: "Read Only"},
];

/**
 * The fields the person changed in the dialog of several paths, which the save posts as `bulk_changed`.
 * A field left out keeps each path's own value.
 *
 * @type {Set<string>}
 */
const severalChanges = new Set();

/** Whether the path dialog edits several paths, which its enabled targets field says. */
function editsSeveralPaths() {
    const targets = /** @type {HTMLInputElement|null} */ (document.getElementById("path-targets"));
    return targets !== null && !targets.disabled;
}

/**
 * Notes that the person changed a field of the dialog of several paths, or took the change back by
 * choosing Differs by Path again.
 *
 * @param {string} name
 * @param {boolean} changed
 */
function markSeveralChange(name, changed) {
    if (!editsSeveralPaths()) {
        return;
    }
    if (changed) {
        severalChanges.add(name);
    } else {
        severalChanges.delete(name);
    }
    const field = /** @type {HTMLInputElement|null} */ (document.getElementById("path-bulk-changed"));
    if (field) {
        field.value = [...severalChanges].join(",");
    }
}

/**
 * The sentence under a field whose selected paths do not agree, or "" when they do.
 *
 * @param {number} having how many of the paths have the value
 * @param {number} total how many paths are selected
 * @param {string} one what one path has, such as "is monitored"
 * @param {string} many what several have, such as "are monitored"
 * @param {string} after what changing the field does
 * @returns {string}
 */
function differsLine(having, total, one, many, after) {
    if (having === 0 || having === total) {
        return "";
    }
    return "Differs by path: " + formatCount(having) + " of the " + formatCount(total) + " selected paths "
        + countNoun(having, one, many) + ". " + after;
}

/**
 * Shows a line under a field, or hides it when it says nothing.
 *
 * @param {string} id
 * @param {string} text
 */
function showLine(id, text) {
    const line = document.getElementById(id);
    if (line) {
        line.textContent = text;
        line.hidden = text === "";
    }
}

/**
 * Puts the dialog in the shape for several paths, or back in the shape for one. The rows that belong to
 * one path alone hide, and their inputs are disabled so the browser neither checks nor posts them.
 *
 * @param {boolean} several
 */
function setSeveralShape(several) {
    const form = document.getElementById("path-form");
    if (!form) {
        return;
    }
    form.querySelectorAll("[data-path-one-only]").forEach((element) => {
        const row = /** @type {HTMLElement} */ (element);
        row.hidden = several;
        row.querySelectorAll("input, select, textarea, button").forEach((control) => {
            const input = /** @type {HTMLInputElement} */ (control);
            if (several && !input.disabled) {
                input.disabled = true;
                input.dataset.severalDisabled = "";
            } else if (!several && input.dataset.severalDisabled !== undefined) {
                input.disabled = false;
                delete input.dataset.severalDisabled;
            }
        });
    });
    form.querySelectorAll("[data-path-several-only]").forEach((row) => {
        /** @type {HTMLElement} */ (row).hidden = !several;
    });
    ["path-targets", "path-bulk-changed"].forEach((id) => {
        const input = /** @type {HTMLInputElement|null} */ (document.getElementById(id));
        if (input) {
            input.disabled = !several;
            input.value = "";
        }
    });
    document.querySelectorAll("#path-modal [data-path-scope]").forEach((scope) => {
        scope.textContent = several ? "the selected paths" : "this path";
    });
    const saveAndScan = document.getElementById("save-scan-path-btn");
    if (saveAndScan) {
        saveAndScan.hidden = several;
    }
    const inotify = /** @type {HTMLInputElement|null} */ (document.getElementById("path-inotify-enabled"));
    if (inotify) {
        inotify.indeterminate = false;
    }
    showLine("path-inotify-differs", "");
    showLine("path-access-differs", "");
    severalChanges.clear();
}

/**
 * Opens the path dialog for several selected paths. A field shows the value the paths share, or says
 * Differs by path, and the save changes only the fields the person changed.
 *
 * @param {HTMLElement[]} rows the selected .library-path-row elements
 */
function openSeveralPathsModal(rows) {
    if (rows.length === 0) {
        return;
    }
    const title = document.getElementById("path-modal-title");
    if (title) {
        title.textContent = "Edit " + countText(rows.length, "Library Path", "Library Paths");
        delete title.dataset.formTitle;
    }
    showExceptionsPanel(false, false);
    setSeveralShape(true);

    const targets = /** @type {HTMLInputElement|null} */ (document.getElementById("path-targets"));
    if (targets) {
        targets.value = JSON.stringify(rows.map((row) => ({library: row.dataset.pathLibraryKey || "", path: row.dataset.pathPath || ""})));
    }
    const list = document.getElementById("path-several-list");
    if (list) {
        list.replaceChildren(...rows.map((row) => {
            const item = document.createElement("li");
            item.innerHTML = pathHtml(forDisplay(row.dataset.pathPath || ""));
            return item;
        }));
    }

    // A metadata field the paths share holds its value, and one they do not is left empty.
    const stored = rows.map((row) => {
        try {
            return /** @type {Record<string, unknown>} */ (JSON.parse(row.dataset.pathMetadata || "{}") || {});
        } catch {
            return {};
        }
    });
    METADATA_KEYS.forEach((key) => {
        const input = metadataInput(key);
        if (input) {
            const values = new Set(stored.map((each) => String(each[key] ?? "")));
            input.value = values.size === 1 ? [...values][0] : "";
        }
    });
    const summaries = new Set(rows.map((row) => row.dataset.pathMetadataSummary || "Follows the defaults"));
    const summary = document.getElementById("path-metadata-summary");
    if (summary) {
        summary.textContent = summaries.size === 1 ? [...summaries][0] : "Differs by path";
    }
    // Closing the Metadata fields asks the server for the summary, so it runs once the form holds the new paths.
    showMetadataPanel(false, false);
    const metadataFields = document.getElementById("path-metadata-fields");
    if (metadataFields) {
        metadataFields.textContent = "";
    }

    const readOnly = rows.filter((row) => row.dataset.pathReadOnly === "1").length;
    const accessDiffers = readOnly > 0 && readOnly < rows.length;
    getCombobox("path-access-combo")?.setOptions(
        accessDiffers ? [{value: DIFFERS_BY_PATH, label: "Differs by Path"}, ...ACCESS_OPTIONS] : ACCESS_OPTIONS,
        accessDiffers ? DIFFERS_BY_PATH : (readOnly > 0 ? "1" : "0"),
    );
    showLine("path-access-differs", differsLine(readOnly, rows.length, "is read only", "are read only", "Choosing an access sets every selected path the same."));

    const monitored = rows.filter((row) => row.dataset.pathInotifyEnabled === "1").length;
    const inotify = /** @type {HTMLInputElement|null} */ (document.getElementById("path-inotify-enabled"));
    if (inotify) {
        inotify.checked = monitored === rows.length;
        inotify.indeterminate = monitored > 0 && monitored < rows.length;
    }
    showLine("path-inotify-differs", differsLine(monitored, rows.length, "is monitored", "are monitored", "Checking or clearing the box sets every selected path the same."));
    showWatchFolders("");
    // The note stays when this server cannot watch any folder, because that holds for every selected
    // path, and its line about a network share leaves, because the share check runs on one path.
    const shareNote = document.getElementById("path-inotify-share-note");
    if (shareNote) {
        shareNote.hidden = true;
    }
    const detail = document.getElementById("path-inotify-detail");
    if (detail) {
        detail.hidden = detail.querySelector("[data-host-cannot-watch]") === null;
    }

    setModalMessageEl(document.getElementById("path-modal-message"), "", "");
    setPathCommitRoles(true);
    lastPathSubmitter = null;
    if (elements.pathModal) {
        openModal(/** @type {HTMLElement} */ (elements.pathModal));
    }
    scrollPathDialogToTop();
    gateFormCommit(/** @type {HTMLFormElement|null} */ (document.getElementById("path-form")), true);
}

/** The card of the paths table, which carries the selecting state. */
function pathsCard() {
    return /** @type {HTMLElement|null} */ (document.querySelector("#library-list .library-paths"));
}

/**
 * The rows of the paths whose checkbox is checked.
 *
 * @returns {HTMLElement[]}
 */
function selectedPathRows() {
    return /** @type {HTMLElement[]} */ ([...document.querySelectorAll("#library-list [data-path-select]:checked")]
        .map((box) => box.closest(".library-path-row"))
        .filter((row) => row instanceof HTMLElement));
}

/**
 * Sets a checkbox that stands for several to all, none, or some of them.
 *
 * @param {HTMLInputElement|null} box
 * @param {HTMLInputElement[]} boxes
 */
function summarizeBoxes(box, boxes) {
    if (!box) {
        return;
    }
    const checked = boxes.filter((each) => each.checked).length;
    box.checked = boxes.length > 0 && checked === boxes.length;
    box.indeterminate = checked > 0 && checked < boxes.length;
}

/** Draws the selection again: each library's checkbox, the one in the head, and the bulk bar. */
function refreshPathSelection() {
    const listEl = document.getElementById("library-list");
    if (!listEl) {
        return;
    }
    listEl.querySelectorAll("tbody[data-library-key]").forEach((group) => {
        summarizeBoxes(
            group.querySelector("[data-library-paths-select]"),
            /** @type {HTMLInputElement[]} */ ([...group.querySelectorAll("[data-path-select]")]),
        );
    });
    summarizeBoxes(
        listEl.querySelector("[data-paths-select-all]"),
        /** @type {HTMLInputElement[]} */ ([...listEl.querySelectorAll("tbody[data-library-key]:not([hidden]) [data-path-select]")]),
    );
    const count = selectedPathRows().length;
    const bar = /** @type {HTMLElement|null} */ (listEl.querySelector("[data-paths-bulk]"));
    if (bar) {
        bar.hidden = count === 0;
    }
    const said = listEl.querySelector("[data-paths-select-count]");
    if (said) {
        said.textContent = countText(count, "path", "paths") + " selected";
    }
}

/** Clears every path's checkbox. */
function clearPathSelection() {
    document.querySelectorAll("#library-list [data-path-select]").forEach((box) => {
        /** @type {HTMLInputElement} */ (box).checked = false;
    });
    refreshPathSelection();
}

/** Whether Select Multiple is on, which a patch of the list keeps. */
let selectingPaths = false;

/**
 * Turns Select Multiple on or off. Turning it off clears the selection.
 *
 * @param {boolean} on
 */
function setSelectingPaths(on) {
    selectingPaths = on;
    pathsCard()?.classList.toggle("library-paths--selecting", on);
    // The checkbox cells are hidden by attribute, which the data table reads to keep its gutter.
    document.querySelectorAll("#library-list .library-col-select").forEach((cell) => {
        /** @type {HTMLElement} */ (cell).hidden = !on;
    });
    document.querySelectorAll("#library-list [data-paths-select-toggle]").forEach((toggle) => {
        toggle.setAttribute("aria-pressed", on ? "true" : "false");
    });
    if (!on) {
        clearPathSelection();
    }
}

/**
 * Follows a checked or cleared checkbox of the paths table. A library's checkbox sets each of its paths,
 * and the one in the head sets every path shown.
 *
 * @param {HTMLInputElement} box
 */
function followPathSelection(box) {
    if (box.hasAttribute("data-library-paths-select")) {
        box.closest("tbody")?.querySelectorAll("[data-path-select]").forEach((each) => {
            /** @type {HTMLInputElement} */ (each).checked = box.checked;
        });
    } else if (box.hasAttribute("data-paths-select-all")) {
        document.querySelectorAll("#library-list tbody[data-library-key]:not([hidden]) [data-path-select]").forEach((each) => {
            /** @type {HTMLInputElement} */ (each).checked = box.checked;
        });
    }
    refreshPathSelection();
}

/** The title each panel gives the dialog, which is the name of the path menu's item that opens it. */
const PANEL_TITLES = Object.freeze({metadata: "Metadata Settings", exceptions: "Title Folder Exceptions"});

/**
 * Names the panel that shows in the dialog's title, or puts the dialog's own title back when
 * `name` is null. The dialog is labeled by its title, so a screen reader names the panel too.
 * The dialog's own title waits in `data-form-title` while a panel shows.
 *
 * @param {string|null} name
 */
function titlePanel(name) {
    const title = document.getElementById("path-modal-title");
    if (!title) {
        return;
    }
    if (name === null) {
        if (title.dataset.formTitle !== undefined) {
            title.textContent = title.dataset.formTitle;
            delete title.dataset.formTitle;
        }
        return;
    }
    if (title.dataset.formTitle === undefined) {
        title.dataset.formTitle = title.textContent || "";
    }
    title.textContent = name;
}

/**
 * Scrolls the path dialog's body back to its top. The dialog stays in the page between opens and keeps
 * where its body was scrolled, so without this a dialog opened after a Cancel, at 1366 by 768 pixels,
 * shows the Path field and Media Type scrolled out of sight. Every open runs it once the dialog shows,
 * because a browser ignores a scroll position written to an element that is not displayed, and before
 * anything that scrolls the body itself, such as a panel shown or a field focused, so that scroll still lands.
 */
function scrollPathDialogToTop() {
    const body = document.querySelector("#path-modal .modal-body");
    if (body instanceof HTMLElement) {
        body.scrollTop = 0;
    }
}

/**
 * Shows the metadata fields in place of the dialog's rows, or the rows again.
 *
 * @param {boolean} show
 * @param {boolean} [moveFocus] false when the dialog is opening and places focus itself
 */
function showMetadataPanel(show, moveFocus = true) {
    const form = document.getElementById("path-form");
    const panel = document.getElementById("path-metadata-panel");
    if (!form || !panel || (!show && panel.hidden)) {
        return;
    }
    form.hidden = show;
    panel.hidden = !show;
    const back = document.getElementById("path-modal-back");
    if (back) {
        back.hidden = !show;
    }
    titlePanel(show ? PANEL_TITLES.metadata : null);
    if (show) {
        // The rows were scrolled down to the button that opened the panel, which starts at the top.
        scrollPathDialogToTop();
    }
    if (!show) {
        askPathMetadata("path-metadata-summary", "path-metadata-summary");
        if (moveFocus) {
            document.getElementById("path-metadata-edit")?.focus();
        }
        return;
    }
    const several = editsSeveralPaths();
    const pathInput = /** @type {HTMLInputElement|null} */ (document.getElementById("path-input"));
    const pathLabel = document.getElementById("path-metadata-path");
    if (pathLabel) {
        pathLabel.textContent = several ? "" : (pathInput?.value || "").trim();
        pathLabel.hidden = several;
    }
    const heading = document.getElementById("path-metadata-path-label");
    if (heading) {
        heading.textContent = several ? "Paths: " : "Path: ";
    }
    const selected = document.getElementById("path-metadata-paths");
    if (selected) {
        const count = document.querySelectorAll("#path-several-list li").length;
        selected.textContent = several ? countText(count, "selected path", "selected paths") : "";
        selected.hidden = !several;
    }
    askPathMetadata("path-metadata-fields", "path-metadata-load");
    back?.focus();
}

/**
 * Where a new path of this media type starts its title folders. Music is one folder down,
 * because Lidarr keeps each album folder inside its artist folder.
 *
 * @param {string} mediaType
 * @returns {string}
 */
export function defaultTitleDepth(mediaType) {
    return mediaType === "music" ? "2" : "1";
}

/**
 * The wording for a media type, and the generic title wording for Other and for a new path
 * whose type is not chosen yet.
 *
 * @param {string} mediaType
 * @returns {{noun: string, folder: string, file: string, label: string}}
 */
export function depthWording(mediaType) {
    return DEPTH_WORDING[mediaType] || DEPTH_WORDING.unknown;
}

/**
 * The sentence under Media Type. Other says what such a path does and leaves out, because
 * it is the type a person picks for a folder that fits no other, and every other type, or
 * none yet, says what the choice decides.
 *
 * @param {string} mediaType
 * @returns {string}
 */
export function mediaTypeHelp(mediaType) {
    if (mediaType === "unknown") {
        return "Other is for media that is not movies, series, or music, as Other Videos is in Plex."
            + " Tabularr makes a title of each folder and of each file directly in the path, reads MediaInfo,"
            + " and runs the tasks that work on files, but matches no title on TMDB or TVDB,"
            + " reads no episodes or tracks, and takes no media manager.";
    }
    return "Choose what the path holds, because the media type decides how Tabularr reads its titles and which services it asks about them.";
}

/**
 * Writes the sentence under Media Type for the type the dialog holds.
 *
 * @param {string} mediaType
 */
function refreshMediaTypeHelp(mediaType) {
    const help = document.getElementById("path-media-type-help");
    if (help) {
        help.textContent = mediaTypeHelp(mediaType);
    }
}

/**
 * The wording for the media type currently selected in the dialog.
 * @returns {{noun: string, folder: string, file: string, label: string}}
 */
function currentDepthWording() {
    const cb = getCombobox("path-media-type-combo");
    return depthWording(cb ? String(cb.getValue() || "") : "");
}

/**
 * What sits at the title place in a layout, such as `[series folder]`, or
 * `[movie folder] or [movie file]` for a type whose loose file is a title of its own.
 *
 * @param {{folder: string, file: string}} wording
 * @returns {string}
 */
export function titleSlot(wording) {
    return "[" + wording.folder + "]" + (wording.file === "" ? "" : " or [" + wording.file + "]");
}

/**
 * The sentence under Title Folders: where the title folders sit, and for a type whose loose
 * file is a title of its own, that such a file is one.
 *
 * @param {{noun: string, file: string}} wording
 * @returns {string}
 */
export function depthHelp(wording) {
    const folders = wording.noun.charAt(0).toUpperCase() + wording.noun.slice(1)
        + " sit at the selected location below this path.";
    if (wording.file === "") {
        return folders;
    }
    const title = wording.file === "movie file" ? "movie" : "title";
    return folders + " A " + wording.file + " directly at that location, outside any folder, is a " + title + " of its own.";
}

/**
 * Builds the preview for one title folder location. The typed path is named as Show Paths As
 * says, so with Client Paths a server path reads as the person's own computer names it.
 *
 * @param {string} rawPath
 * @param {number} depth
 * @param {string} slot what sits at the title place, from {@link titleSlot}
 * @returns {string}
 */
export function buildDepthPreview(rawPath, depth, slot) {
    const normalized = rawPath.replace(/\\/g, "/").replace(/\/+$/, "");
    const display = normalized === "" ? "Path" : displayPath(normalized);
    const sep = normalized === "" ? " / " : displaySeparator(display);

    const parts = [display];
    for (let i = 1; i < depth; i++) {
        parts.push("[folder]");
    }
    parts.push(slot);

    return parts.join(sep);
}

/**
 * Rereads the path and media type, then refreshes the location choice and preview.
 *
 * @param {string|number} [selectedValue]
 */
function refreshDepthField(selectedValue) {
    const pathInput = /** @type {HTMLInputElement} */ (document.getElementById("path-input"));
    if (!pathInput) {
        return;
    }

    const combo = getCombobox("path-title-depth-options");
    const selected = selectedValue !== undefined ? String(selectedValue) : String(combo?.getValue() || "1");
    combo?.setValue(selected, true);

    const wording = currentDepthWording();

    const labelEl = document.getElementById("path-title-depth-label");
    if (labelEl) {
        labelEl.textContent = wording.label;
    }
    const helpEl = document.getElementById("path-title-depth-help");
    if (helpEl) {
        helpEl.textContent = depthHelp(wording);
    }

    const preview = document.getElementById("path-title-depth-preview");
    if (preview) {
        setCalloutText(preview, buildDepthPreview(
            (pathInput.value || "").trim(),
            Number.parseInt(selected, 10) || 1,
            titleSlot(wording),
        ));
    }

    refreshExceptionsField();
}

// --- Title folder exceptions ---

/**
 * The dialog's working title folder exceptions, folder name to depth counted from the
 * folder, as docs/LIBRARY_SCAN_CONTRACT.md "Title folder exceptions" shapes them.
 *
 * It is the one copy the row, the folder list and the save read. An entry equal to what the
 * path's own setting gives is kept here and left out of what is posted, so changing Title
 * Folders back and forth never loses a choice the user made.
 *
 * @type {Map<string, number>}
 */
let titleExceptions = new Map();

/** How many folder names the row's summary shows before it counts the rest. */
const EXCEPTION_SUMMARY_LIMIT = 5;

/** How long the folder search waits after the last keystroke before it asks the server. */
const EXCEPTION_SEARCH_DELAY_MS = 300;

/** The query naming a library path to open on its exceptions list, which the title folder health item links to. */
const TITLE_FOLDERS_PARAM = "title_folders";

/** The address query that opens a library path's dialog, which the watch-limit row on Status links to. */
const EDIT_PATH_PARAM = "edit_path";

/** The address query that opens a library path's dialog on its Title Folders, which the path depth row on Status links to. */
const TITLE_DEPTH_PARAM = "title_depth";

/**
 * Reads a JSON list of `{folder, title_depth}` entries.
 *
 * @param {string} raw
 * @returns {Map<string, number>}
 */
export function parseTitleExceptions(raw) {
    /** @type {Map<string, number>} */
    const map = new Map();
    let decoded = [];
    try {
        decoded = JSON.parse(raw || "[]");
    } catch {
        decoded = [];
    }
    if (!Array.isArray(decoded)) {
        return map;
    }
    decoded.forEach(function (entry) {
        if (entry && typeof entry.folder === "string" && Number.isInteger(entry.title_depth)) {
            map.set(entry.folder, entry.title_depth);
        }
    });
    return map;
}

/**
 * The exceptions that differ from the path's own setting, as the list the save posts.
 *
 * @param {Map<string, number>} exceptions
 * @param {number} pathDepth the path's Title Folders setting
 * @returns {Array<{folder: string, title_depth: number}>}
 */
export function effectiveTitleExceptions(exceptions, pathDepth) {
    /** @type {Array<{folder: string, title_depth: number}>} */
    const list = [];
    exceptions.forEach(function (depth, folder) {
        if (depth + 1 !== pathDepth) {
            list.push({folder: folder, title_depth: depth});
        }
    });
    return list.sort(function (a, b) {
        return a.folder.localeCompare(b.folder, undefined, {numeric: true, sensitivity: "base"});
    });
}

/**
 * The layout one exception gives, such as `Path / Kids / [series folder]`.
 *
 * @param {string} folder
 * @param {number} depth counted from the folder, where 0 is the folder itself
 * @param {string} slot what sits at the title place, from {@link titleSlot}
 * @returns {string}
 */
export function buildExceptionLayout(folder, depth, slot) {
    const parts = ["Path", folder];
    for (let i = 1; i < depth; i++) {
        parts.push("[folder]");
    }
    if (depth > 0) {
        parts.push(slot);
    }
    return parts.join(" / ");
}

/** @returns {number} the Title Folders value the dialog currently holds */
function currentPathDepth() {
    return Number.parseInt(String(getCombobox("path-title-depth-options")?.getValue() || "1"), 10) || 1;
}

/** Writes the working exceptions into the field the save posts and the list's query. */
function syncExceptionInputs() {
    const json = JSON.stringify(effectiveTitleExceptions(titleExceptions, currentPathDepth()));
    const formInput = /** @type {HTMLInputElement|null} */ (document.getElementById("path-title-folder-exceptions"));
    if (formInput) {
        formInput.value = json;
    }
    const query = document.getElementById("path-title-exceptions-query");
    const queryInput = /** @type {HTMLInputElement|null} */ (query?.querySelector('input[name="title_folder_exceptions"]') || null);
    if (queryInput) {
        queryInput.value = json;
    }
}

/** Refreshes the row's wording and summary from the working exceptions. */
function refreshExceptionsField() {
    const wording = currentDepthWording();
    const label = document.getElementById("path-title-exceptions-label");
    if (label) {
        label.textContent = wording.label.replace(/s$/, "") + " Exceptions";
    }
    const help = document.getElementById("path-title-exceptions-help");
    if (help) {
        help.textContent = "The listed folders keep their " + wording.noun
            + " at their own location instead of at " + wording.label + ".";
    }

    syncExceptionInputs();
    const effective = effectiveTitleExceptions(titleExceptions, currentPathDepth());
    const count = document.getElementById("path-title-exceptions-count");
    if (count) {
        count.textContent = effective.length === 0 ? "None" : countText(effective.length, "folder reads", "folders read") + " differently";
    }
    const folders = document.getElementById("path-title-exceptions-folders");
    if (folders) {
        const shown = effective.slice(0, EXCEPTION_SUMMARY_LIMIT).map(function (entry) {
            return badgeHtml(entry.folder, {small: true});
        });
        const rest = effective.length - shown.length;
        // The folder chips are a row whose own gap sets them apart.
        folders.innerHTML = shown.join("") + (rest > 0 ? badgeHtml("+" + formatCount(rest), {small: true, tone: "muted"}) : "");
    }
    refreshExceptionRows();
}

/**
 * Redraws each listed row's layout line and changed mark from the working exceptions, and
 * hides a row's suggestion once the row holds the suggested option.
 */
function refreshExceptionRows() {
    const list = document.getElementById("path-title-exceptions-list");
    if (!list) {
        return;
    }
    const wording = currentDepthWording();
    const pathDefault = currentPathDepth() - 1;
    list.querySelectorAll("[data-path-title-exceptions-header]").forEach(function (header) {
        header.textContent = wording.noun.charAt(0).toUpperCase() + wording.noun.slice(1) + " are";
    });
    list.querySelectorAll("tr[data-folder]").forEach(function (row) {
        const folder = /** @type {HTMLElement} */ (row).dataset.folder || "";
        const depth = titleExceptions.has(folder) ? Number(titleExceptions.get(folder)) : pathDefault;
        const changed = depth !== pathDefault;
        row.classList.toggle("is-changed", changed);
        const layout = /** @type {HTMLElement|null} */ (row.querySelector("[data-path-title-exceptions-layout]"));
        if (layout) {
            layout.hidden = !changed;
            layout.textContent = changed ? buildExceptionLayout(folder, depth, titleSlot(wording)) : "";
        }
        const suggestion = /** @type {HTMLElement|null} */ (row.querySelector("[data-path-title-exceptions-suggestion]"));
        if (suggestion) {
            suggestion.hidden = Number((/** @type {HTMLElement} */ (row)).dataset.suggestedDepth) === depth;
        }
    });
}

/**
 * Loads the folder list for the view and search the panel shows.
 *
 * The request carries the path, the setting and the working exceptions as the dialog holds
 * them, so an unsaved choice survives a page change.
 */
function loadExceptionList() {
    const query = document.getElementById("path-title-exceptions-query");
    const htmx = /** @type {any} */ (window).htmx;
    if (!query || !htmx) {
        return;
    }
    const pathInput = /** @type {HTMLInputElement|null} */ (document.getElementById("path-input"));
    /** @type {HTMLInputElement} */ (query.querySelector('input[name="path"]')).value = (pathInput?.value || "").trim();
    /** @type {HTMLInputElement} */ (query.querySelector('input[name="title_depth"]')).value = String(currentPathDepth());
    syncExceptionInputs();
    htmx.trigger(query, "path-title-exceptions-load");
}

/**
 * Switches the panel between the folders that matter and every folder.
 *
 * @param {string} view "changed" or "all"
 */
function setExceptionsView(view) {
    const query = document.getElementById("path-title-exceptions-query");
    if (!query) {
        return;
    }
    /** @type {HTMLInputElement} */ (query.querySelector('input[name="view"]')).value = view;
    query.querySelectorAll("[data-path-title-exceptions-view]").forEach(function (chip) {
        chip.setAttribute("aria-pressed", chip.getAttribute("data-path-title-exceptions-view") === view ? "true" : "false");
    });
    const search = document.getElementById("path-title-exceptions-search");
    if (search) {
        search.hidden = view !== "all";
    }
    loadExceptionList();
}

/**
 * Shows the folder list in place of the dialog's rows, or the rows again.
 *
 * @param {boolean} show
 * @param {boolean} [moveFocus] false when the dialog is opening and places focus itself
 */
function showExceptionsPanel(show, moveFocus = true) {
    const form = document.getElementById("path-form");
    const panel = document.getElementById("path-title-exceptions-panel");
    if (!form || !panel) {
        return;
    }
    form.hidden = show;
    panel.hidden = !show;
    const back = document.getElementById("path-modal-back");
    if (back) {
        back.hidden = !show;
    }
    titlePanel(show ? PANEL_TITLES.exceptions : null);
    if (show) {
        scrollPathDialogToTop();
    }
    if (!show) {
        if (moveFocus) {
            document.getElementById("path-title-exceptions-edit")?.focus();
        }
        return;
    }
    const pathInput = /** @type {HTMLInputElement|null} */ (document.getElementById("path-input"));
    const pathLabel = document.getElementById("path-title-exceptions-path");
    if (pathLabel) {
        pathLabel.textContent = (pathInput?.value || "").trim();
    }
    const searchInput = /** @type {HTMLInputElement|null} */ (panel.querySelector('input[name="q"]'));
    if (searchInput) {
        searchInput.value = "";
    }
    setExceptionsView("changed");
    document.getElementById("path-modal-back")?.focus();
}

/**
 * Opens the dialog on a path of the list.
 *
 * @param {string} path
 * @returns {string|null} the library's key, or null when the path is not configured
 */
function openSavedPath(path) {
    const target = comparablePath(path);
    const row = /** @type {HTMLElement[]} */ ([...document.querySelectorAll("#library-list .library-path-row")])
        .find((element) => comparablePath(element.dataset.pathPath || "") === target);
    if (!row) {
        return null;
    }
    const libraryKey = row.dataset.pathLibraryKey || "";
    selectLibrary(libraryKey);
    openPathModal(row, libraryKey);

    return libraryKey;
}

/**
 * Says in the path dialog why the scan a save asked for was refused. The save closed the dialog
 * and drew the list again, so the dialog opens on the saved path.
 *
 * @param {Event} event the save's `library-path-scan-refused`
 */
function showRefusedPathScan(event) {
    const detail = /** @type {{path?: string, message?: string}} */ (/** @type {CustomEvent} */ (event).detail) || {};
    if (openSavedPath(String(detail.path ?? "")) !== null) {
        setModalMessageEl(document.getElementById("path-modal-message"), String(detail.message ?? ""), "error");
    }
}

/**
 * Opens the library path the address names: on its exceptions list for `title_folders`, on
 * its Title Folders for `title_depth`, and on its monitoring switch for `edit_path`. The
 * query is dropped from the address first, so a reload shows the page as it is. A path that
 * is not configured opens nothing.
 */
export function openPathFromAddress() {
    const url = new URL(window.location.href);
    const exceptions = url.searchParams.get(TITLE_FOLDERS_PARAM);
    const depth = url.searchParams.get(TITLE_DEPTH_PARAM);
    const wanted = exceptions ?? depth ?? url.searchParams.get(EDIT_PATH_PARAM);
    if (wanted === null) {
        return;
    }
    url.searchParams.delete(TITLE_FOLDERS_PARAM);
    url.searchParams.delete(TITLE_DEPTH_PARAM);
    url.searchParams.delete(EDIT_PATH_PARAM);
    history.replaceState(history.state, "", url.pathname + url.search + url.hash);

    const libraryKey = openSavedPath(wanted);
    if (libraryKey === null) {
        return;
    }
    if (exceptions !== null) {
        showExceptionsPanel(true);
        return;
    }
    if (depth !== null) {
        getCombobox("path-title-depth-options")?.focus();
        return;
    }
    document.getElementById("path-inotify-enabled")?.focus();
}

/**
 * A path with forward slashes and no trailing slash, so a link and a row compare alike.
 *
 * @param {string} path
 * @returns {string}
 */
function comparablePath(path) {
    const forward = path.trim().replace(/\\/g, "/");
    return forward.length > 1 ? forward.replace(/\/+$/, "") : forward;
}

/**
 * Records one row's choice. The option equal to the path's setting removes the exception.
 *
 * @param {string} folder
 * @param {number} depth
 */
function setTitleException(folder, depth) {
    if (depth === currentPathDepth() - 1) {
        titleExceptions.delete(folder);
    } else {
        titleExceptions.set(folder, depth);
    }
    refreshExceptionsField();
}

// --- Connections state (needed only for path connection choices) ---

/** @type {Record<string, unknown>} */
const bootstrap = (/** @type {any} */ (window)).__settingsBootstrap || {};
const connections = Array.isArray(bootstrap.connections) ? bootstrap.connections.map(normalizeConnectionFromServer) : [];

/**
 * Every connection, reachable or not, as a lookup table rather than a source of choices.
 *
 * The dropdowns below offer the reachable connections alone, and that on its own destroys
 * data. A path bound to a connection that has since been disabled finds no matching option,
 * so the manager combobox renders an empty-looking field over a binding that is still there,
 * and the media-server cards, which post exactly the boxes they drew, drop the stored id
 * the next time that dialog is saved for an unrelated reason. A binding that already exists
 * is therefore still shown, marked unavailable and unpickable, and cannot be chosen fresh.
 *
 * @type {Array<{id?: string, name?: string, type?: string}>}
 */
const allConnections = Array.isArray(bootstrap.allConnections)
    ? bootstrap.allConnections.map(normalizeConnectionFromServer)
    : [];

/**
 * @param {string} id
 * @returns {{id?: string, name?: string, type?: string} | null}
 */
function connectionById(id) {
    if (!id) {
        return null;
    }
    return allConnections.filter(function (conn) { return conn.id === id; })[0] || null;
}

/**
 * The metadata sources this install can reach, straight from the server, where
 * `ProviderAvailability::sourceKeys()` fills `enabled_provider_services`.
 *
 * It is taken as given rather than derived from `connections`. Deriving it asks only whether
 * a connection is enabled, which is a different question from the one the server asks when it
 * plans a scan, so a force-update entry could be offered for a provider the scan planner had
 * written off. The server-rendered copy of this menu in settings-libraries-list.php reads the
 * same payload, so the two paints of one menu cannot disagree.
 *
 * @type {Set<string>}
 */
const availableProviders = availableProviderServices(bootstrap.enabledProviders);

const elements = {
    libraryModal: document.getElementById("library-modal"),
    pathModal: document.getElementById("path-modal"),
};

// --- Helpers (combobox population) ---

/**
 * @param {{name?: string, id?: string, type?: string}} connection
 * @returns {string}
 */
function connectionName(connection) {
    return connection.name || connection.id || "Unnamed connection";
}

/**
 * Appends the note that no connection of a role is available, with a link to add one.
 *
 * It is a field note rather than the centered empty state of a list, because it sits under
 * the choices of a form field and reads with the field's other help. The link is the app's
 * reference link, the look every link to a settings page has inside explanatory text.
 *
 * @param {HTMLElement} host
 * @param {string} message
 */
function appendConnectionsEmptyState(host, message) {
    const empty = document.createElement("p");
    empty.className = "field-help path-connection-empty";
    empty.appendChild(document.createTextNode(message + " "));

    const link = document.createElement("a");
    link.className = "reference-link";
    link.href = window.mediaUiBootstrap?.connectionsSettingsUrl ?? "#";
    link.textContent = "Manage connections";
    empty.appendChild(link);
    host.appendChild(empty);
}

/**
 * Builds one radio or checkbox row for a connection.
 *
 * @param {HTMLInputElement} input
 * @param {{id?: string, name?: string, type?: string}|null} connection
 * @param {boolean} unavailable
 * @returns {HTMLLabelElement}
 */
function connectionChoice(input, connection, unavailable) {
    const label = document.createElement("label");
    label.className = "choice-card" + (unavailable ? " is-unavailable" : "");
    label.appendChild(input);

    const copy = document.createElement("span");
    copy.className = "choice-card__body";
    let icon = null;
    if (connection !== null) {
        const type = String(connection.type || "").toLowerCase();
        icon = serviceIcon(type);
        if (icon) {
            copy.appendChild(logoElement(icon.logo, {className: "choice-card__icon"}));
        }
        input.setAttribute("aria-label", connectionName(connection) + (unavailable ? ", unavailable" : ""));
    }

    // The whole connection name, beside the icon. Trimming the service off the front left
    // "Main" beside a Plex icon, and a connection named after its service with an icon and
    // no word at all.
    const name = document.createElement("span");
    name.className = "choice-card__title";
    name.textContent = connection === null ? "None" : connectionName(connection);
    copy.appendChild(name);
    if (unavailable) {
        const meta = document.createElement("span");
        meta.className = "choice-card__meta";
        meta.textContent = "Unavailable";
        copy.appendChild(meta);
    }

    label.appendChild(copy);
    return label;
}

/**
 * Sets Media Type to the kind a media manager holds when the path has no type chosen yet or is
 * Other, because a manager that keeps series makes this a series path and the save refuses the
 * pair otherwise. The change event redraws the managers and the depth wording for the type.
 *
 * @param {{expected_media_type?: string|null}} connection
 */
function adoptManagerMediaType(connection) {
    const combo = getCombobox("path-media-type-combo");
    const kind = connection.expected_media_type;
    const current = combo ? String(combo.getValue() || "") : "";
    if (!combo || !kind || (current !== "" && current !== "unknown")) {
        return;
    }
    combo.setValue(kind);
}

/**
 * @param {string} selectedValue
 * @param {string} selectedMediaType
 */
function refreshPathConnectionOptions(selectedValue, selectedMediaType) {
    selectedValue = selectedValue || "";
    selectedMediaType = selectedMediaType || "";
    const host = document.getElementById("path-connection-options");
    const hidden = /** @type {HTMLInputElement|null} */ (document.getElementById("path-connection-id"));
    if (!host || !hidden) {
        return;
    }
    host.textContent = "";
    hidden.value = selectedValue;

    /** @type {Array<{connection: {id?: string, name?: string, type?: string}, unavailable: boolean}>} */
    const managers = [];
    connections.forEach(function (conn) {
        if (conn.expected_media_type === null || conn.expected_media_type === undefined) {
            return;
        }
        const ok = !selectedMediaType || selectedMediaType === "unknown"
            || selectedMediaType === conn.expected_media_type;
        if (!ok) {
            return;
        }
        managers.push({connection: conn, unavailable: false});
    });

    const alreadyBound = managers.some(function (manager) { return manager.connection.id === selectedValue; });
    if (!alreadyBound && selectedValue) {
        const bound = connectionById(selectedValue);
        if (bound) {
            managers.push({connection: bound, unavailable: true});
        }
    }

    const none = document.createElement("input");
    none.type = "radio";
    none.name = "connection_id_choice";
    none.value = "";
    none.checked = selectedValue === "";
    none.addEventListener("change", function () {
        if (none.checked) {
            hidden.value = "";
        }
    });
    const noneChoice = connectionChoice(none, null, false);
    host.appendChild(noneChoice);

    managers.forEach(function (manager) {
        const input = document.createElement("input");
        input.type = "radio";
        input.name = "connection_id_choice";
        input.value = manager.connection.id || "";
        input.checked = input.value === selectedValue;
        input.disabled = manager.unavailable;
        input.addEventListener("change", function () {
            if (input.checked) {
                hidden.value = input.value;
                adoptManagerMediaType(manager.connection);
            }
        });
        const choice = connectionChoice(input, manager.connection, manager.unavailable);
        host.appendChild(choice);
    });

    if (managers.filter(function (manager) { return !manager.unavailable; }).length === 0) {
        appendConnectionsEmptyState(host, "No compatible media manager is available.");
    }
}

/**
 * Renders the media servers of a path as checkbox cards, the cards the media manager uses.
 *
 * The checked cards post as `media_servers[]`, and none checked posts nothing, which the server
 * reads as an empty list and None. {@see \App\Config\Model\LibraryPath::$mediaServers} is
 * the stored list.
 *
 * @param {string[]} selectedKeys
 */
function refreshPathMediaServerOptions(selectedKeys) {
    const host = document.getElementById("path-media-servers");
    if (!host) {
        return;
    }
    host.textContent = "";

    // The same narrowed payload as the manager cards above. A disabled or keyless media
    // server is not in `connections`, so it is offered only when this path already names it.
    const servers = connections.filter(function (conn) { return conn.media_server; });

    // A server this path already names keeps its card, because this control posts exactly the
    // boxes it draws and dropping the card would delete the stored key on the next save of
    // this dialog, whatever it was opened for. It stays checkable so it can be removed.
    //
    // The map has a null prototype, because its keys are connection ids chosen by hand and a
    // plain object answers truthily for an inherited property name that was never added.
    const unreachable = Object.create(null);
    selectedKeys.forEach(function (key) {
        if (!key || servers.some(function (conn) { return conn.id === key; })) {
            return;
        }
        const stored = connectionById(key);
        if (stored && stored.media_server) {
            unreachable[key] = true;
            servers.push(stored);
        }
    });

    servers.forEach(function (conn, index) {
        const input = document.createElement("input");
        input.type = "checkbox";
        input.name = "media_servers[]";
        input.value = conn.id;
        input.checked = selectedKeys.indexOf(conn.id) !== -1;
        const choice = connectionChoice(input, conn, Boolean(unreachable[conn.id]));
        if (!unreachable[conn.id]) {
            // The folder check writes its answer here. It starts hidden, because a card says
            // nothing about the folder until the server has been asked.
            const meta = document.createElement("span");
            meta.className = "choice-card__meta";
            meta.id = "path-media-server-folder-" + index;
            meta.dataset.folderState = "";
            meta.hidden = true;
            choice.querySelector(".choice-card__body")?.appendChild(meta);
            input.setAttribute("aria-describedby", meta.id);
        }
        host.appendChild(choice);
    });

    if (servers.filter(function (conn) { return !unreachable[conn.id]; }).length === 0) {
        appendConnectionsEmptyState(host, "No media server connection is available.");
    }
}

// --- Media-server folder check ---

/**
 * The path dialog's folder check: the request sequence and what the dialog was opened with.
 *
 * A saved path keeps the check marks it was saved with. `suggested` records that an answer for a
 * changed path replaced them, so typing the saved path back restores `storedKeys`.
 */
const folderCheck = {
    sequence: 0,
    isEdit: false,
    origPath: "",
    /** @type {string[]} */
    storedKeys: [],
    suggested: false,
};

/** @param {string} text the waiting or failure line under the cards, or "" to hide it */
function setFolderCheckStatus(text) {
    const status = document.getElementById("path-media-servers-status");
    if (!status) {
        return;
    }
    status.textContent = text;
    status.hidden = text === "";
}

/** Hides every card's folder answer and the line under the cards. */
function clearFolderResults() {
    document.querySelectorAll("#path-media-servers [data-folder-state]").forEach(function (el) {
        showFolderState(/** @type {HTMLElement} */ (el), "");
    });
    setFolderCheckStatus("");
}

/**
 * Withdraws the answer on screen and any request in flight, which then never applies.
 * The path field calls it on every edit, because an answer describes the path it was asked for.
 */
function cancelFolderCheck() {
    folderCheck.sequence++;
    clearFolderResults();
}

/** @returns {string} the path field as typed, trimmed */
function currentPathText() {
    const input = /** @type {HTMLInputElement|null} */ (document.getElementById("path-input"));
    return input ? input.value.trim() : "";
}

/**
 * Whether an answer for `path` may check servers: a new path, or a saved path whose text changed.
 *
 * @param {string} path
 * @returns {boolean}
 */
function folderCheckMayCheck(path) {
    return !folderCheck.isEdit || path !== forDisplay(folderCheck.origPath).trim();
}

/**
 * Shows each server's answer on its card, and checks the servers holding a new or changed path.
 *
 * A server holding the folder or part of it is checked, and one holding none is cleared. An
 * unreachable server keeps the check mark it has, so the dialog never checks it and a check made by
 * hand survives.
 *
 * @param {Array<{id?: string, state?: string, reason?: string}>} servers
 * @param {boolean} mayCheck
 */
function applyFolderResults(servers, mayCheck) {
    const host = document.getElementById("path-media-servers");
    if (!host) {
        return;
    }
    servers.forEach(function (server) {
        const state = String(server.state || "");
        const input = /** @type {HTMLInputElement|null} */ (
            host.querySelector('input[name="media_servers[]"][value="' + CSS.escape(String(server.id || "")) + '"]')
        );
        const meta = /** @type {HTMLElement|null} */ (input?.closest(".choice-card")?.querySelector("[data-folder-state]") ?? null);
        if (!input || !meta || !showFolderState(meta, state, String(server.reason || ""))) {
            return;
        }
        if (mayCheck && state !== "unknown") {
            input.checked = state === "holds" || state === "holds part";
        }
    });
    folderCheck.suggested = folderCheck.suggested || mayCheck;
}

/**
 * Puts back the check marks a saved path was opened with once the field reads that path again.
 * It needs no answer from the servers, so it holds for a saved folder this machine cannot open.
 */
function restoreSavedChecksIfUnchanged() {
    if (!folderCheckMayCheck(currentPathText())) {
        restoreSavedChecks();
    }
}

/**
 * Puts back the check marks a saved path was opened with, whatever the field reads. Re-point Files
 * saves the stored path, so check marks suggested for the typed path do not belong to that save.
 */
function restoreSavedChecks() {
    if (!folderCheck.suggested) {
        return;
    }
    document.querySelectorAll('#path-media-servers input[name="media_servers[]"]').forEach(function (el) {
        const box = /** @type {HTMLInputElement} */ (el);
        box.checked = folderCheck.storedKeys.indexOf(box.value) !== -1;
    });
    folderCheck.suggested = false;
}

/**
 * Asks every media server whether it holds `path`, and shows the answer on the cards.
 *
 * Each call claims the next sequence number. An answer applies only while it still holds the
 * latest one and the field still reads `path`, so a slow answer for an earlier path is dropped.
 *
 * @param {string} path
 * @returns {Promise<void>}
 */
async function checkMediaServerFolders(path) {
    const sequence = ++folderCheck.sequence;
    clearFolderResults();
    if (path === "" || document.querySelector("#path-media-servers [data-folder-state]") === null) {
        return;
    }
    setFolderCheckStatus("Looking for this folder in each server's libraries");

    /** @type {{ok?: boolean, servers?: unknown}|null} */
    let json = null;
    json = (await requestJson("/settings/libraries/media-server-folders", {form: {path: path}})).data;
    if (sequence !== folderCheck.sequence || currentPathText() !== path) {
        return;
    }
    if (!json || json.ok !== true || !Array.isArray(json.servers)) {
        setFolderCheckStatus("The media servers could not be asked about this folder.");
        return;
    }
    setFolderCheckStatus("");
    applyFolderResults(/** @type {Array<{id?: string, state?: string, reason?: string}>} */ (json.servers), folderCheckMayCheck(path));
}

/**
 * Starts the folder check for a dialog that just opened.
 *
 * A saved path is asked about at once, so its cards show the answer and no check mark changes. A
 * new path waits for validate-path to find the folder.
 *
 * @param {boolean} isEdit
 * @param {string} origPath the stored path, or "" for a new one
 * @param {string[]} storedKeys the servers the saved path names
 */
function startFolderCheck(isEdit, origPath, storedKeys) {
    folderCheck.isEdit = isEdit;
    folderCheck.origPath = origPath;
    folderCheck.storedKeys = storedKeys.slice();
    folderCheck.suggested = false;
    cancelFolderCheck();
    if (isEdit && origPath !== "") {
        void checkMediaServerFolders(currentPathText());
    }
}

/**
 * Opens the note under Monitor for Changes when it has something to say: the host cannot
 * watch, or the path is on a network share, which validate-path marks with
 * `data-network-share` from the mount table.
 */
function syncInotifyDetail() {
    const detail = document.getElementById("path-inotify-detail");
    const shareNote = document.getElementById("path-inotify-share-note");
    if (!detail) {
        return;
    }
    const onShare = document.querySelector("#path-input-status [data-network-share]") !== null;
    if (shareNote) {
        shareNote.hidden = !onShare;
    }
    detail.hidden = !onShare && detail.querySelector("[data-host-cannot-watch]") === null;
}

/**
 * Shows an edited path's folder count from the watcher's last fill under Monitor for
 * Changes, and nothing for a new path or one never counted.
 *
 * @param {string} folders the row's `data-path-watch-folders`, such as "12,345 folders"
 */
function showWatchFolders(folders) {
    const line = document.getElementById("path-watch-folders");
    if (!line) {
        return;
    }
    line.textContent = folders === "" ? "" : folders + " at the last count, one inotify watch each.";
    line.hidden = folders === "";
}

/**
 * Makes the commit that fits the dialog's purpose the primary one: Save and Scan for a new
 * path, which nothing has scanned yet, and Save for an edit.
 *
 * @param {boolean} isEdit
 */
function setPathCommitRoles(isEdit) {
    const save = document.getElementById("save-path-btn");
    const saveAndScan = document.getElementById("save-scan-path-btn");
    if (!save || !saveAndScan) {
        return;
    }
    save.classList.toggle("btn--primary", isEdit);
    save.classList.toggle("btn--secondary", !isEdit);
    saveAndScan.classList.toggle("btn--primary", !isEdit);
    saveAndScan.classList.toggle("btn--secondary", isEdit);
}

/**
 * The submit button the last save went through, so Add Anyway repeats the same choice.
 *
 * @type {HTMLElement|null}
 */
let lastPathSubmitter = null;

// --- Library modal (populate from card dataset) ---

/**
 * @param {HTMLElement|null} cardEl  the .library-detail-name element, or null for a new library
 */
function openLibraryModal(cardEl) {
    const isEdit = cardEl !== null;
    const ds = cardEl ? cardEl.dataset : {};

    /** @type {HTMLElement | null} */
    const titleEl = document.getElementById("library-modal-title");
    if (titleEl) {
        titleEl.textContent = isEdit ? "Edit Library" : "Add Library";
    }

    /** @type {HTMLInputElement} */ (document.getElementById("library-edit-index")).value = isEdit ? (ds.libId || "") : "";
    /** @type {HTMLInputElement} */ (document.getElementById("library-name")).value = ds.libName || "";
    /** @type {HTMLInputElement} */ (document.getElementById("library-description")).value = ds.libDesc || "";
    // The Default View the library names, and Last Used for a new one.
    const defaultView = ds.libDefaultView || "last_used";
    document.querySelectorAll('#library-form input[name="default_view"]').forEach((radio) => {
        /** @type {HTMLInputElement} */ (radio).checked = /** @type {HTMLInputElement} */ (radio).value === defaultView;
    });

    setModalMessageEl(document.getElementById("library-modal-message"), "", "");

    if (elements.libraryModal) {
        openModal(/** @type {HTMLElement} */ (elements.libraryModal));
    }
    gateFormCommit(/** @type {HTMLFormElement|null} */ (document.getElementById("library-form")), isEdit);
}

// --- Move to Library dialog ---

/**
 * The libraries a path of `libraryKey` can move to, as picker options, read from the list's
 * library heads. The heads name libraries alone, so a work folder is never offered.
 *
 * @param {string} libraryKey the config key of the library the path is in
 * @returns {Array<{value: string, label: string}>}
 */
export function moveTargetOptions(libraryKey) {
    /** @type {Array<{value: string, label: string}>} */
    const options = [];
    document.querySelectorAll("#library-list .library-detail-name").forEach((el) => {
        const key = /** @type {HTMLElement} */ (el).dataset.libId || "";
        if (key !== "" && key !== libraryKey && !options.some((option) => option.value === key)) {
            options.push({value: key, label: /** @type {HTMLElement} */ (el).dataset.libName || key});
        }
    });

    return options;
}

/**
 * Opens the Move to Library dialog for the path of `rowEl`, with the first other library chosen.
 *
 * @param {HTMLElement} rowEl the .library-path-row element
 */
function openMovePathModal(rowEl) {
    const modal = document.getElementById("move-path-modal");
    const libraryKey = rowEl.dataset.pathLibraryKey || "";
    const path = rowEl.dataset.pathPath || "";
    const options = moveTargetOptions(libraryKey);
    if (!(modal instanceof HTMLElement) || libraryKey === "" || path === "" || options.length === 0) {
        return;
    }
    /** @type {HTMLInputElement} */ (document.getElementById("move-path-library-key")).value = libraryKey;
    /** @type {HTMLInputElement} */ (document.getElementById("move-path-orig-path")).value = path;
    /** @type {HTMLInputElement} */ (document.getElementById("move-path-path")).value = forDisplay(path);
    getCombobox("move-path-target-combo")?.setOptions(options, options[0].value);
    setModalMessageEl(document.getElementById("move-path-modal-message"), "", "");
    openModal(modal);
}

/**
 * The config key of the library whose part of the detail holds `el`. A library's head, its Paths
 * head, its row group and its danger card each carry it.
 *
 * @param {Element} el
 * @returns {string}
 */
function libraryKeyForElement(el) {
    const part = /** @type {HTMLElement|null} */ (el.closest("[data-library-key]"));
    return part?.dataset.libraryKey || "";
}

/**
 * The head of the library whose part of the detail holds `el`.
 *
 * @param {Element} el
 * @returns {HTMLElement|null}
 */
function libraryHeadFor(el) {
    const key = libraryKeyForElement(el);
    return key === "" ? null : document.querySelector('#library-list .library-detail[data-library-key="' + CSS.escape(key) + '"]');
}

/**
 * The name in the head of the library whose part of the detail holds `el`, which carries what the
 * edit dialog opens with.
 *
 * @param {Element} el
 * @returns {HTMLElement|null}
 */
function libraryNameFor(el) {
    return libraryHeadFor(el)?.querySelector(".library-detail-name") ?? null;
}

// --- Path modal (populate from path code dataset) ---

/**
 * @param {HTMLElement|null} pathEl  the .library-path-row element, or null for a new path
 * @param {string} libraryKey  the owning library's config key, which data-lib-id and
 *        data-path-library-key carry
 */
function openPathModal(pathEl, libraryKey) {
    const isEdit = pathEl !== null;
    const ds = pathEl ? pathEl.dataset : {};
    setSeveralShape(false);

    /** @type {HTMLElement | null} */
    const titleEl = document.getElementById("path-modal-title");
    if (titleEl) {
        titleEl.textContent = isEdit ? "Edit Library Path" : "Add Library Path";
        delete titleEl.dataset.formTitle;
    }

    // The library is identified by its config key and the edited path by its original
    // path string, which is empty for a new path. The server keys on these rather than on a
    // position.
    /** @type {HTMLInputElement} */ (document.getElementById("path-library-id")).value = libraryKey || "";
    /** @type {HTMLInputElement} */ (document.getElementById("path-orig")).value = isEdit ? (ds.pathPath || "") : "";
    // Shown with the separator the path's own root implies, exactly as the list behind this
    // dialog shows it. Displaying the stored form instead puts the same path on screen
    // spelled two ways, once in the field and once in the row beside it.
    //
    // It converts the separator alone. `forDisplay()` translates no mount, so what is posted
    // back addresses the same folder and the server normalizes it again on save. `path-orig`
    // above keeps the raw stored value, because that is the key the server matches the edited
    // path on rather than something to render.
    /** @type {HTMLInputElement} */ (document.getElementById("path-input")).value = forDisplay(ds.pathPath || "");

    // A new path starts with no media type, so the person chooses one rather than saving a movie
    // folder as Other by mistake. A saved path keeps its type, and one saved before types existed is Other.
    const mediaType = isEdit ? (ds.pathMediaType || "unknown") : "";
    getCombobox("path-media-type-combo")?.setValue(mediaType, true);
    refreshMediaTypeHelp(mediaType);

    // Read before the depth field refreshes, because that refresh draws the exceptions row.
    titleExceptions = parseTitleExceptions(ds.pathTitleFolderExceptions || "[]");
    showExceptionsPanel(false, false);
    const exceptionsList = document.getElementById("path-title-exceptions-list");
    if (exceptionsList) {
        exceptionsList.textContent = "";
    }
    titleDepthChosen = isEdit;
    refreshDepthField(isEdit ? (ds.pathTitleDepth || "1") : defaultTitleDepth(mediaType));

    // A new path is monitored unless the user says otherwise, and a saved one keeps its choice.
    /** @type {HTMLInputElement} */ (document.getElementById("path-inotify-enabled")).checked = isEdit ? ds.pathInotifyEnabled === "1" : true;
    showWatchFolders(isEdit ? (ds.pathWatchFolders || "") : "");

    // A new path opens on read and write, which is what a path had before the field
    // existed. The general setting still wins over whatever is chosen here.
    getCombobox("path-access-combo")?.setOptions(ACCESS_OPTIONS, ds.pathReadOnly === "1" ? "1" : "0");
    showMetadataPanel(false, false);
    const metadataFields = document.getElementById("path-metadata-fields");
    if (metadataFields) {
        metadataFields.textContent = "";
    }
    // A new path starts with the NFO reading the page says new paths take, which Setup sets.
    const modalData = document.getElementById("path-modal")?.dataset ?? {};
    fillPathMetadata(
        isEdit ? (ds.pathMetadata || "") : (modalData.newPathMetadata || ""),
        isEdit ? (ds.pathMetadataSummary || "") : (modalData.newPathSummary || ""),
    );

    // Reset on every open, because a stale "Folder exists" from the previously edited path
    // would vouch for a path that is no longer in the field, and its share note with it.
    // The status re-populates on the first keystroke.
    const pathStatus = document.getElementById("path-input-status");
    if (pathStatus) {
        pathStatus.textContent = "";
    }
    syncInotifyDetail();
    setPathCommitRoles(isEdit);
    lastPathSubmitter = null;
    // Same reasoning as the status line above, and the same failure if it is skipped: an
    // acknowledgment left from the last path would vouch for a path that is no longer in
    // the field. "Add Anyway" is a decision about one save, never a setting.
    clearUnreachableAcknowledgment();

    setModalMessageEl(document.getElementById("path-modal-message"), "", "");

    refreshPathConnectionOptions(ds.pathConnectionId || "", mediaType);
    const selectedMediaServers = (ds.pathMediaServers || "").split(",").map(function (s) {
        return s.trim();
    }).filter(function (s) {
        return s !== "";
    });
    refreshPathMediaServerOptions(selectedMediaServers);
    startFolderCheck(isEdit, isEdit ? (ds.pathPath || "") : "", selectedMediaServers);
    if (elements.pathModal) {
        openModal(/** @type {HTMLElement} */ (elements.pathModal));
    }
    // Once the dialog shows, because a browser ignores a scroll position written to a hidden element,
    // and before the caller shows a panel or focuses a field, each of which scrolls the body to it.
    scrollPathDialogToTop();
    gateFormCommit(/** @type {HTMLFormElement|null} */ (document.getElementById("path-form")), isEdit);
}

// --- Purge ---

/**
 * Confirm (with a required "I understand" checkbox) and POST a purge for the
 * given scope. The configuration itself is untouched, so it starts empty until the next scan.
 *
 * The dialog submits the purge immediately (spinner + disabled buttons show
 * the instant "Purge Scanned Data" is clicked) but only closes once it hears
 * back that the purge finished. It is an irreversible action, so the outcome reaches the
 * reader rather than the fact that the click registered. When Mercure is live, that confirmation comes from the
 * `system-library-purge` Mercure event the server publishes after the purge
 * completes (see LibraryMaintenanceController::publishPurgeOutcome), correlated by the
 * `request_id` generated here, rather than from the raw fetch response, so a slow or stalled
 * request does not make the dialog look as though it succeeded early.
 * Without Mercure (or with it disabled via the debug flag), it falls back to
 * resolving from the fetch response directly, so this still works with no
 * htmx+mercure wired up at all.
 *
 * @param {"library"|"path"} scope
 * @param {string} libId  the library id, which the "library" scope requires
 * @param {string} pathId  the path id, which the "path" scope requires
 * @returns {Promise<void>}
 */
// Unreachable paths: the fix, and the override.

/**
 * Put the suggested share into the path field and re-run everything watching it.
 *
 * Writing `.value` fires no event of its own, and both watchers here are event-driven:
 * htmx's own `hx-trigger="input changed"` existence probe, and the title-folder-depth
 * dropdown. One dispatched "input" re-validates the new path and re-counts the depth
 * options, so the user ends up looking at the same confirmation they would have got by
 * typing it, rather than at a warning describing the path it replaced.
 *
 * @param {string} suggestion
 */
function applyPathSuggestion(suggestion) {
    const input = /** @type {HTMLInputElement|null} */ (document.getElementById("path-input"));
    if (!input) {
        return;
    }
    input.value = suggestion;
    input.dispatchEvent(new Event("input", {bubbles: true}));
    input.focus();
}

/** Withdraw any "Add Anyway" acknowledgment currently attached to the dialog. */
function clearUnreachableAcknowledgment() {
    const field = /** @type {HTMLInputElement|null} */ (document.getElementById("path-allow-unreachable"));
    if (field) {
        field.value = "";
    }
}

/**
 * Saves a path this machine cannot open, on purpose.
 *
 * The confirmation names the path and says what actually follows, which is not nothing:
 * the library saves, and then scans find no files until the path becomes reachable. That
 * is a legitimate thing to want (a NAS that is asleep, a drive only this login session
 * can see, and it is why the save is not a wall. It is still not reachable by a mis-click,
 * and a reader who finds an empty library later was told why.
 *
 * The acknowledgment is the PATH, not a flag, and the server honors it only while it
 * still matches the field, which LibraryController::acknowledgedPaths() enforces. Submitting
 * through
 * the real Save button rather than a synthetic request keeps this on exactly the path a
 * normal save takes, htmx indicator and after-request settling included.
 *
 * @param {string} path
 */
async function saveUnreachablePathAnyway(path) {
    const field = /** @type {HTMLInputElement|null} */ (document.getElementById("path-allow-unreachable"));
    const saveBtn = lastPathSubmitter ?? /** @type {HTMLElement|null} */ (document.getElementById("save-path-btn"));
    if (!field || !saveBtn) {
        return;
    }

    const confirmed = await confirmDialog({
        title: "Add a path this machine cannot open?",
        variant: "warning",
        okLabel: "Add Anyway",
        okVariant: "warning",
        message: APP_NAME + " cannot open this path right now, so the library will be saved but will stay empty until the path becomes reachable.",
        detail: [
            {text: path, break: true},
        ],
    });
    if (!confirmed) {
        return;
    }

    field.value = path;
    saveBtn.click();
}

/**
 * The library or the path a dialog acts on, by its name, such as the library "Movies", so a
 * person who chose it from one of many rows can confirm it is the one meant.
 * @param {string} scopeLabel "library" or "path"
 * @param {string} name the library's name or the path, or "" when it is not known
 * @returns {string}
 */
function namedScope(scopeLabel, name) {
    // Isolated, so a name in a right-to-left script or with a direction override turns nothing
    // around it.
    return name.trim() === "" ? "this " + scopeLabel : "the " + scopeLabel + " \"" + isolate(name.trim()) + "\"";
}

/**
 * @param {string} scope
 * @param {string} libId
 * @param {string} pathId
 * @param {string} name the library's name or the path, which the question names
 */
async function purgeScope(scope, libId, pathId, name) {
    const scopeLabel = scope === "path" ? "path" : "library";

    // The menu item, this dialog and its button all name the one action, and all three say
    // what is removed, which is the scanned data, rather than all data, which is untrue and
    // reads as though
    // the library itself goes too.
    const res = await confirmAsk({
        title: "Purge Scanned Data",
        variant: "danger",
        okLabel: "Purge Scanned Data",
        okVariant: "danger",
        message: "This permanently removes all scanned data of " + namedScope(scopeLabel, name) + ". The " + scopeLabel + ", its settings, the files on disk, and the copies in the trash are kept. It starts empty until the next scan.",
        detail: [{text: "This cannot be undone.", variant: "danger"}],
        listLabel: "What will be deleted:",
        list: confirmLines("purge"),
        checkbox: {
            label: "I understand this permanently deletes all scanned data for this " + scopeLabel + " and cannot be undone.",
            required: true,
        },
        task: {
            followJob: true,
            jobStarting: PURGE_STARTING,
            submit: async function () {
                const fields = scope === "path" ? {path_id: pathId} : {library_id: libId};
                const resp = await requestJson("/ui/libraries/purge", {form: fields});
                return queuedJobAnswer(resp.data, PURGE_LOST_ANSWER);
            },
        },
    });

    if (res.confirmed) {
        whenFollowedJobEnds(res, function () {
            const sidebar = document.getElementById("sidebar-scan-activity");
            if (sidebar && window.htmx) {
                window.htmx.trigger(sidebar, "refresh");
            }
            announceLibrariesChanged();
        }, purgeGoesOn);
    }
}

/** The line a purge dialog shows until the queued purge reports its first progress. */
const PURGE_STARTING = "The purge is queued, and it starts as soon as no scan is running.";

/** The error a purge dialog shows when the request that queues the purge answers nothing. */
const PURGE_LOST_ANSWER = "Tabularr did not answer, so the purge may not be queued. The Tasks page shows whether it runs.";

/** Says where the progress of a purge shows once its dialog is closed while it runs. */
function purgeGoesOn() {
    toast.info("The purge goes on in the background, and the Tasks page shows its progress.");
}

// --- Action menus (library card + path row) ---

/**
 * Create comboboxes inside `root` for every unprocessed .lib-scan-combo and
 * .path-actions-combo element.
 *
 * It builds the shared combobox, which brings viewport-aware positioning, the z-index,
 * keyboard navigation and one look. Each one is created here rather than through the
 * `data-combo` auto-initializer, so the onChange callback that dispatches the action is
 * wired with it.
 *
 * It runs again after every swap of `#library-list`, which adding or deleting a path or a
 * library triggers by re-rendering the whole list, and the `.combo-initialized` guard stops a
 * second creation.
 *
 * @param {HTMLElement} root
 */
function initActionMenus(root) {
    root.querySelectorAll(".lib-scan-combo:not(.combo-initialized), .path-actions-combo:not(.combo-initialized)").forEach(function (el) {
        el.classList.add("combo-initialized");
        const container = /** @type {HTMLElement} */ (el);

        // Determine scope: library-level vs path-level
        const isPathCombo = container.classList.contains("path-actions-combo");
        const raw = isPathCombo
            ? (container.getAttribute("data-path-combo") || "{}")
            : (container.getAttribute("data-lib-combo") || "{}");

        /** @type {{options?: Array<{value: string, label: string}>, icon?: string, placeholder?: string, closeOnSelect?: boolean, checkmark?: boolean, separators?: string[]}} */
        let cfg;
        try {
            cfg = JSON.parse(raw);
        } catch {
            return;
        }
        if (!cfg.options) {
            return;
        }

        const libId = container.getAttribute("data-lib-id") || container.getAttribute("data-path-lib-id") || "";
        const pathId = container.getAttribute("data-path-id") || "";

        // For path combos, find the parent row to read dataset
        /** @type {HTMLElement | null} */
        const rowEl = isPathCombo ? /** @type {HTMLElement} */ (container.closest(".library-path-row")) : null;

        /** @type {Record<string, string>} */
        const serviceByAction = {
            "force-servarr": "servarr",
            ...Object.fromEntries(mediaServerTypes().map((server) => ["force-" + server.type, server.type])),
        };
        /**
         * Drops the actions whose provider cannot run and gives each update its service's
         * logo, inside the submenus too. A submenu left empty is dropped.
         *
         * @param {Array<{value: string, label: string, children?: any[]}>} list
         * @returns {Array<{value: string, label: string, children?: any[]}>}
         */
        const decorate = (list) => filterProviderMenuOptions(list, availableProviders).flatMap((option) => {
            if (Array.isArray(option.children)) {
                const children = decorate(option.children);
                return children.length > 0 ? [{...option, children}] : [];
            }
            const icon = serviceIcon(serviceByAction[String(option.value)] || "");
            return [icon ? {...option, icon} : option];
        });
        const options = decorate(cfg.options || []);

        createComboBox({
            container: container,
            options,
            selectedValue: "",
            icon: cfg.icon || "",
            placeholder: cfg.placeholder || "",
            ariaLabel: actionMenuName(container, rowEl),
            closeOnSelect: true,
            checkmark: false,
            className: isPathCombo
                ? "combobox--icon-menu combobox--icon-menu-quiet combobox--sm"
                : "combobox--icon-menu",
            separators: cfg.separators || [],
            registryId: container.id || undefined,
            onChange: function (value) {
                if (isPathCombo && rowEl) {
                    void handlePathDropdownAction(pathId, libId, rowEl, String(value), container.id || "");
                } else {
                    void handleLibDropdownAction(libId, String(value), container.id || "", container);
                }
            },
        });
    });
}

/**
 * The accessible name of an icon-only action menu, which is named after what it acts on.
 * A path row's menu names the path. The library header's menu sits beside the Scan button,
 * so it names the library as more actions.
 *
 * @param {HTMLElement} container
 * @param {HTMLElement|null} pathRow
 * @returns {string}
 */
function actionMenuName(container, pathRow) {
    if (pathRow) {
        const path = (pathRow.dataset.pathPath || "").trim();
        return path === "" ? "Actions" : "Actions for " + path;
    }
    const name = (libraryNameFor(container)?.dataset.libName || "").trim();
    return name === "" ? "More actions" : "More actions for " + name;
}

/**
 * Says that a library was saved, deleted, or purged, so the first scan notice above the list
 * asks again which libraries wait for their first scan. A library added with Save and one whose
 * scanned data was purged both start to wait, and no scan changes state to say so.
 */
function announceLibrariesChanged() {
    document.body.dispatchEvent(new CustomEvent("libraries-changed", {bubbles: true}));
}

/**
 * Patches `#library-list` to match a server-rendered list partial and arms it again.
 *
 * Every endpoint that mutates a library answers with the re-rendered partial. The list carries
 * `data-live-morph`, so HTMX's swap for the modal forms is a patch in place, and a menu-driven
 * delete, which issues its own request because it needs the confirm dialog's task lifecycle,
 * patches it the same way through app/live-morph. Only the nodes whose markup changed are
 * drawn again, so the focus, the filter text, and a checked path stay, and
 * {@link restoreListState} puts back what the script draws over the server's markup.
 *
 * @param {string} html
 */
function applyLibraryListHtml(html) {
    const listEl = document.getElementById("library-list");
    if (!listEl) {
        return;
    }
    if (!patchLiveRegion(listEl, html)) {
        listEl.innerHTML = html;
        processInside(listEl);
    }
    initActionMenus(/** @type {HTMLElement} */ (listEl));
    initScanLibrariesMenu();
    restoreListState();
    announceLibrariesChanged();
}

/**
 * Puts back on the list what the script draws over the server's markup, which renders All
 * Libraries open, every library shown, and the checkbox column hidden: the open library, the
 * filter's hiding, Select Multiple with its checked paths, and the warning dots.
 */
function restoreListState() {
    filterLibraries();
    if (selectingPaths) {
        setSelectingPaths(true);
    }
    refreshPathSelection();
    markUnreachableLibraries();
}

/**
 * Reads the libraries page again and swaps its list in, for a purge that removed a library or a
 * path in its job and for a Change Media Location that rewrote the paths, which answer no list
 * partial the way a delete in the request does.
 */
async function reloadLibraryList() {
    const resp = await fetch("/settings/libraries", {cache: "no-store", credentials: "same-origin"}).catch(() => null);
    if (!resp || !resp.ok) {
        return;
    }
    const page = new DOMParser().parseFromString(await resp.text(), "text/html");
    const fresh = page.getElementById("library-list");
    if (fresh) {
        applyLibraryListHtml(fresh.innerHTML);
    }
}

// --- Master and detail ---

/**
 * The config key of the library whose detail is open, kept across swaps: every endpoint
 * answers with the whole master and detail rendered again with All Libraries open, and the
 * reader was looking at one library. An empty key is All Libraries.
 *
 * @type {string}
 */
let activeLibraryKey = "";

/**
 * Whether a library name passes the master list's filter. The box is read each time,
 * because a swap renders it again empty.
 *
 * @param {string} name
 * @returns {boolean}
 */
function matchesLibraryFilter(name) {
    const input = document.querySelector("#library-list [data-library-filter]");
    const needle = input instanceof HTMLInputElement ? input.value.trim().toLowerCase() : "";
    return needle === "" || name.toLowerCase().indexOf(needle) !== -1;
}

/**
 * Opens one library's detail, or All Libraries for an empty or unknown key, and marks the
 * item in the master list. All Libraries is what the server renders open. The paths card leaves
 * when the filter leaves no library in it.
 *
 * @param {string} key
 */
function selectLibrary(key) {
    const listEl = document.getElementById("library-list");
    if (!listEl) {
        return;
    }
    const items = /** @type {HTMLElement[]} */ ([...listEl.querySelectorAll(".settings-master-item")]);
    const parts = /** @type {HTMLElement[]} */ ([...listEl.querySelectorAll(".library-detail-stack [data-library-key]")]);
    if (items.length === 0) {
        return;
    }
    const target = items.some((item) => item.dataset.libraryKey === key) ? key : "";
    const all = target === "";
    // A selection belongs to the paths in view, so picking another library clears it.
    if (target !== activeLibraryKey) {
        clearPathSelection();
    }
    activeLibraryKey = target;
    items.forEach((item) => {
        const active = (item.dataset.libraryKey || "") === target;
        item.classList.toggle("is-active", active);
        item.setAttribute("aria-selected", active ? "true" : "false");
    });
    listEl.querySelector(".library-detail-stack")?.classList.toggle("library-detail-stack--all", all);
    parts.forEach((part) => {
        part.hidden = all
            ? !matchesLibraryFilter(part.dataset.libraryName || "")
            : part.dataset.libraryKey !== target;
    });
    // A path of a library that the filter hides leaves the selection, so Edit never changes a path out of view.
    listEl.querySelectorAll("tbody[data-library-key][hidden] [data-path-select]:checked").forEach((box) => {
        /** @type {HTMLInputElement} */ (box).checked = false;
    });
    refreshPathSelection();
    const paths = /** @type {HTMLElement|null} */ (listEl.querySelector(".library-paths"));
    if (paths) {
        paths.hidden = paths.querySelector("tbody:not([hidden])") === null;
        // One library's table shows no group row, so its head keeps the strip under its Paths head.
        paths.querySelector("table")?.classList.toggle("data-table--grouped", all);
    }
}

/**
 * Hides the master items whose name does not contain the filter text, and in All Libraries
 * the libraries whose name does not. All Libraries itself always shows.
 */
function filterLibraries() {
    document.querySelectorAll("#library-list .settings-master-item").forEach((element) => {
        const item = /** @type {HTMLElement} */ (element);
        item.hidden = (item.dataset.libraryKey || "") !== "" && !matchesLibraryFilter(item.dataset.libraryName || "");
    });
    selectLibrary(activeLibraryKey);
}

/**
 * Puts the warning dot on every library that owns a path the reachability probe found
 * unopenable.
 *
 * The probe answers into `.library-reachability` after the list has painted, as a callout
 * listing each path in a `<code>` that carries its stored spelling in `data-stored-path`. The
 * detail rows carry the same path in `data-path-path`, so the two are matched on the stored
 * spelling, whichever separators the callout shows. The unchecked list is excluded, because a
 * path the probe skipped was never observed to be unopenable.
 */
function markUnreachableLibraries() {
    const listEl = document.getElementById("library-list");
    if (!listEl) {
        return;
    }
    const unreachable = new Set(
        [...listEl.querySelectorAll(".library-reachability-list:not(.library-reachability-list--unchecked) code")]
            .map((code) => (/** @type {HTMLElement} */ (code).dataset.storedPath ?? code.textContent ?? "").trim()),
    );
    listEl.querySelectorAll(".settings-master-item").forEach((element) => {
        const item = /** @type {HTMLElement} */ (element);
        const key = item.dataset.libraryKey || "";
        const rows = key === "" ? [] : [...listEl.querySelectorAll('.library-path-row[data-path-library-key="' + CSS.escape(key) + '"]')];
        const hit = rows.some((row) => unreachable.has((/** @type {HTMLElement} */ (row)).dataset.pathPath || ""));
        const dot = item.querySelector(".settings-master-dot");
        if (dot instanceof HTMLElement) {
            dot.hidden = !hit;
        }
    });
}

// --- Delete (configuration removal) ---

/**
 * Confirm and delete a library or a path from the configuration.
 *
 * Deliberately a plainer dialog than {@link purgeScope}: this removes only
 * configuration, and the scanned media rows survive, so it asks for one confirmation rather
 * than the acknowledgment checkbox a purge requires. Grading the
 * two the same would train the user to click through both.
 *
 * Task-backed so a rejected delete (unknown library, unwritable config) reports
 * the server's own error inside the dialog instead of closing as if it worked.
 *
 * @param {"library"|"path"} scope
 * @param {Record<string, string>} values  POST body. The server keys on the
 *        library's config key (+ the original path string for a path), never on
 *        a render position. LibraryController::deleteLibrary and deletePath own that.
 * @param {string} name the library's name or the path, which the question names
 * @returns {Promise<void>}
 */
async function deleteScope(scope, values, name) {
    const isPath = scope === "path";
    const scopeLabel = isPath ? "path" : "library";
    let swapHtml = "";

    const res = await confirmAsk({
        title: isPath ? "Delete Path" : "Delete Library",
        variant: "warning",
        okLabel: "Delete",
        okVariant: "warning",
        message: isPath
            ? "This removes " + namedScope("path", name) + " from its library. The files on disk stay."
            : "This removes " + namedScope("library", name) + " and all its paths. The files on disk stay.",
        detail: "Titles, file history, and tags stay unless their scanned data is deleted too, and the files join them again when the path is added back and scanned.",
        listLabel: "What goes away:",
        list: confirmLines("remove"),
        // Opting into the purge reveals the heavier warning, and OK stays disabled until
        // it is acknowledged. Unchecking puts the gentler action back.
        checkbox: {
            label: isPath ? "Also permanently delete all scanned data for this path" : "Also permanently delete all scanned data for this library",
            escalate: {
                detail: [{text: "This cannot be undone.", variant: "danger"}],
                listLabel: "What will also be deleted:",
                list: confirmLines("purge"),
                okLabel: "Delete & Purge",
                okVariant: "danger",
                acknowledge: {
                    label: "I understand this permanently deletes all scanned data for this " + scopeLabel + " and cannot be undone.",
                    required: true,
                },
            },
        },
        task: {
            followJob: true,
            jobStarting: PURGE_STARTING,
            submit: async function (_requestId, state) {
                const fields = Object.assign({}, values);
                const purge = Boolean(state && state.checkboxChecked);
                if (purge) {
                    fields.purge = "1";
                }
                const resp = await postForm(
                    isPath ? "/settings/libraries/path/delete" : "/settings/libraries/delete",
                    fields,
                );
                // A delete answers with the re-rendered list partial (HTML), a delete with its
                // purge with the queued purge's job ID, which removes the library or the path
                // once the scanned data is gone, and a failure with a JSON {ok:false,error}
                // body and a 4xx.
                const body = await resp.text().catch(function () {
                    return "";
                });
                if (resp.ok && purge) {
                    let json = null;
                    try {
                        json = JSON.parse(body);
                    } catch {
                        // An answer that is not JSON reads as no answer.
                    }
                    return queuedJobAnswer(json, PURGE_LOST_ANSWER);
                }
                if (!resp.ok) {
                    let message = "Delete failed.";
                    try {
                        message = extractErrorMessage(JSON.parse(body), message);
                    } catch {
                        // The error body is not JSON, so the generic message stands.
                    }
                    return {ok: false, error: message};
                }
                swapHtml = body;
                return {ok: true};
            },
        },
    });

    if (!res.confirmed) {
        return;
    }
    if (swapHtml !== "") {
        applyLibraryListHtml(swapHtml);
        return;
    }
    // The purge removed the library or the path in its job, so the list is read again once it
    // ends, and a dialog closed while the job runs leaves the list as it is until then.
    whenFollowedJobEnds(res, () => {
        void reloadLibraryList();
    }, purgeGoesOn);
}

// --- Scan dropdown action handler ---

/**
 * Human name for a card/row menu action, for the launch feedback toast.
 *
 * These are the menu's own labels minus the HTML entity the PHP view escapes
 * them with, kept here rather than read back off the combobox because the menu
 * has already been reset to its icon state by the time the response lands.
 *
 * @param {string} action
 * @returns {string}
 */
function menuActionLabel(action) {
    switch (action) {
        case "scan":
            return "Scan";
        case "scan-and-update":
            return "Scan & Update";
        case "deep-scan-and-update":
            return "Deep Scan & Update";
        case "force-mediainfo":
            return "Re-read MediaInfo";
        case "force-servarr":
            return "Get Latest from Media Managers";
        case "force-nfo":
            return "Get Latest from NFO Files";
        default: {
            const server = mediaServerForAction(action, "force-");
            return server ? "Get Latest from " + server.label : "Scan";
        }
    }
}

/**
 * The endpoint, body and confirmed preset of a media server's Get Latest action, or null for
 * any other action. `scope` is the library and the path.
 *
 * @param {string} action
 * @param {Record<string, string>} scope
 * @returns {{endpoint: string, body: Record<string, string>, confirmPreset: string} | null}
 */
function mediaServerActionConfig(action, scope) {
    const server = mediaServerForAction(action, "force-");
    if (!server) {
        return null;
    }
    return {
        endpoint: "/ui/libraries/force-media-server/" + encodeURIComponent(server.type),
        body: scope,
        confirmPreset: "force-populate-" + server.type,
    };
}

/**
 * Map a library-level combobox option value to an API endpoint and POST it.
 *
 * @param {string} libId  the library's numeric database id (what the scan/purge
 *        APIs take). Edit and delete key on the CONFIG KEY instead, which lives
 *        on its head's .library-detail-name[data-lib-id], which is what `containerEl` reaches.
 * @param {string} action
 * @param {string} comboId  the registry id of the combobox to reset after the action
 * @param {HTMLElement} [containerEl]  the combobox container or the button, used to reach the head
 * @returns {Promise<void>}
 */
async function handleLibDropdownAction(libId, action, comboId, containerEl) {
    /** Reset the trigger back to its empty/icon state. */
    const resetCombo = function () {
        const cb = getCombobox(comboId);
        if (cb) {
            cb.setValue("", true);
        }
    };

    /** @type {HTMLElement | null} */
    const nameEl = containerEl ? libraryNameFor(containerEl) : null;

    /** @type {{endpoint: string, body: Record<string, string>, confirmPreset?: string}} */
    let config;
    switch (action) {
        case "edit": {
            resetCombo();
            if (nameEl) {
                openLibraryModal(nameEl);
            }
            return;
        }
        case "delete": {
            resetCombo();
            // Same key the edit form posts as `_prev_id`.
            const configKey = nameEl ? (nameEl.dataset.libId || "") : "";
            if (configKey === "") {
                return;
            }
            await deleteScope("library", {_prev_id: configKey}, nameEl?.dataset.libName || "");
            return;
        }
        case "scan":
            config = {endpoint: "/ui/libraries/scan-library", body: {library_id: libId, scan_gates: "scan"}};
            break;
        case "scan-and-update":
            config = {endpoint: "/ui/libraries/scan-library", body: {library_id: libId, scan_gates: "scan-and-update"}};
            break;
        case "deep-scan-and-update":
            config = {
                endpoint: "/ui/libraries/scan-library",
                body: {library_id: libId, scan_gates: "deep-scan-and-update"},
                confirmPreset: "deep-scan-and-update",
            };
            break;
        case "reread-names": {
            resetCombo();
            await rereadNames({library_id: libId});
            return;
        }
        case "change-location": {
            resetCombo();
            const location = (containerEl ? libraryHeadFor(containerEl)?.dataset.libraryLocation : "") || "";
            openMediaLocationDialog(location, undefined, {libraryId: libId, name: nameEl?.dataset.libName || "This Library"});
            return;
        }
        case "purge": {
            resetCombo();
            await purgeScope("library", libId, "", nameEl?.dataset.libName || "");
            return;
        }
        default:
            return;
    }

    if (config.confirmPreset && !await confirmScanAction(config.confirmPreset, "this library")) {
        return;
    }

    try {
        const resp = await postForm(config.endpoint, config.body);
        // The three outcomes the toolbar split button has: started, queued behind a running
        // scan, or collapsed into one already queued. The same reporter says which. These menus never gave any feedback at all, which
        // was survivable only while a running scan disabled the controls elsewhere
        // and "nothing visible happened" could not mean "your press did nothing".
        await reportScanLaunch(resp, menuActionLabel(action));

        // Refresh scan activity sidebar if present
        const sidebar = document.getElementById("sidebar-scan-activity");
        if (sidebar && window.htmx) {
            window.htmx.trigger(sidebar, "refresh");
        }
        document.body.dispatchEvent(new CustomEvent("refresh-scan-button", {bubbles: true}));
    } catch {
        // A failure here is tolerated, because the scan button's state converges over Mercure.
    }

    resetCombo();
}

/**
 * Read the unparsed names under a library or one of its paths again, and report what linked.
 *
 * It is not a scan, so it neither queues a job nor touches the scan-activity sidebar. The
 * response carries the counts and the server's own sentence, which is what the toast shows.
 *
 * @param {Record<string, string>} body  the scope, as library_id and optionally path_id
 * @returns {Promise<void>}
 */
async function rereadNames(body) {
    const resp = await requestJson("/ui/libraries/reread-names", {form: body});
    const payload = resp.data;
    if (!payload || payload?.ok !== true) {
        toast.error(extractErrorMessage(payload, "The names could not be read again."));
        return;
    }
    toast.success(String(payload.message || "The names were read again."));
}

/**
 * Run one group of the owed refreshes callout: its preset on the libraries that still owe it.
 *
 * A scan group starts one task, on every library when all of them owe it and on the owed
 * libraries otherwise. A heavy group's button names its preset in `data-confirm-preset`, and
 * the header menu's confirmation for that preset is asked first, naming only the owed
 * libraries when they are not all of them. The callout reloads when the scan changes state,
 * and after Re-read Names, which is no scan.
 *
 * @param {HTMLElement} button
 * @returns {Promise<void>}
 */
export async function runOwedRefresh(button) {
    const preset = String(button.dataset.preset || "");
    const label = String(button.dataset.label || preset);
    const libraryIds = String(button.dataset.libraryIds || "").split(",").filter((id) => id !== "");
    const everyLibrary = button.dataset.allLibraries === "1";
    if (preset === "") {
        return;
    }

    // A group only some libraries owe runs on those alone, and the question says so.
    const scope = everyLibrary ? undefined : (libraryIds.length === 1 ? "this library" : "these " + formatCount(libraryIds.length) + " libraries");
    if (button.dataset.confirmPreset && !await confirmScanAction(String(button.dataset.confirmPreset), scope)) {
        return;
    }

    if (preset === "reread-names") {
        const scopes = everyLibrary ? [{}] : libraryIds.map((id) => ({library_id: id}));
        for (const requestScope of scopes) {
            await rereadNames(requestScope);
        }
        document.body.dispatchEvent(new CustomEvent("owed-refreshes-changed", {bubbles: true}));
        return;
    }

    const request = everyLibrary
        ? {endpoint: "/ui/libraries/scan-all", body: {scan_gates: preset}}
        : {endpoint: "/ui/libraries/scan-library", body: {library_ids: libraryIds.join(","), scan_gates: preset}};
    try {
        const resp = await postForm(request.endpoint, request.body);
        await reportScanLaunch(resp, label);
    } catch {
        toast.error("The " + label + " could not be started. The request failed.");
    }

    const sidebar = document.getElementById("sidebar-scan-activity");
    if (sidebar && window.htmx) {
        window.htmx.trigger(sidebar, "refresh");
    }
    document.body.dispatchEvent(new CustomEvent("refresh-scan-button", {bubbles: true}));
}

registerActions({
    "libraries.run-owed-refresh": (element) => {
        void runOwedRefresh(element);
    },
    "libraries.remove-work-folder": (element) => {
        void removeWorkFolder(element);
    },
});

/**
 * Asks before Remove on a work folder, queues the purge of its scanned data, which removes the
 * work folder once the data is gone, and reads the Work Folders section again when it ends.
 *
 * @param {HTMLElement} button
 */
async function removeWorkFolder(button) {
    const id = button.dataset.workFolderId || "";
    if (id === "") {
        return;
    }
    let list = [];
    try {
        list = JSON.parse(button.dataset.confirmList || "[]");
    } catch {
        // A list that does not parse leaves the dialog without one.
    }
    const res = await confirmAsk({
        title: "Remove Work Folder",
        variant: "danger",
        okLabel: "Remove Work Folder",
        okVariant: "danger",
        message: button.dataset.confirmQuestion || "",
        listLabel: "What will be deleted:",
        list: Array.isArray(list) ? list.map(String) : [],
        task: {
            followJob: true,
            jobStarting: PURGE_STARTING,
            submit: async function () {
                const resp = await requestJson("/settings/libraries/work-folders/remove", {form: {id}});
                return queuedJobAnswer(resp.data, PURGE_LOST_ANSWER);
            },
        },
    });
    if (res.confirmed) {
        whenFollowedJobEnds(res, reloadWorkFolders, purgeGoesOn);
    }
}

/** Reads the Work Folders section again and swaps it in. */
function reloadWorkFolders() {
    const section = document.getElementById("work-folders");
    if (section && window.htmx) {
        window.htmx.ajax("GET", "/settings/libraries/work-folders", {target: section, swap: "outerHTML"});
    }
}

/**
 * Map a path-level combobox option value to the appropriate handler.
 * @param {string} pathId
 * @param {string} libId
 * @param {HTMLElement} rowEl  the .library-path-row element
 * @param {string} action
 * @param {string} comboId  the registry id of the combobox to reset after the action
 * @returns {Promise<void>}
 */
async function handlePathDropdownAction(pathId, libId, rowEl, action, comboId) {
    const serverConfig = mediaServerActionConfig(action, {library_id: libId, path_id: pathId});
    switch (serverConfig ? "force-media-server" : action) {
        case "edit": {
            openPathModal(rowEl, rowEl.dataset.pathLibraryKey || "");
            const eCb = getCombobox(comboId);
            if (eCb) {
                eCb.setValue("", true);
            }
            return;
        }
        // Each opens the path's dialog at its own section, as that section's button in the dialog does.
        case "metadata-settings":
        case "title-folder-exceptions": {
            getCombobox(comboId)?.setValue("", true);
            openPathModal(rowEl, rowEl.dataset.pathLibraryKey || "");
            if (action === "metadata-settings") {
                showMetadataPanel(true);
            } else {
                showExceptionsPanel(true);
            }
            return;
        }
        case "scan":
        case "scan-and-update":
        case "deep-scan-and-update":
        case "force-mediainfo":
        case "force-servarr":
        case "force-nfo":
        case "force-media-server": {
            // The endpoints the library-level menu uses, plus a path_id, so the
            // controller narrows the scope to that one configured library path
            // (LibraryMaintenanceController::resolveActionScope). Sending both
            // ids is deliberate: path_id wins, library_id is the fallback if a
            // row somehow renders without one.
            /** @type {{endpoint: string, body: Record<string, string>, confirmPreset?: string}} */
            let config;
            switch (action) {
                case "scan":
                    config = {endpoint: "/ui/libraries/scan-library", body: {library_id: libId, scan_gates: "scan", path_id: pathId}};
                    break;
                case "scan-and-update":
                    config = {endpoint: "/ui/libraries/scan-library", body: {library_id: libId, scan_gates: "scan-and-update", path_id: pathId}};
                    break;
                case "deep-scan-and-update":
                    config = {
                        endpoint: "/ui/libraries/scan-library",
                        body: {library_id: libId, scan_gates: "deep-scan-and-update", path_id: pathId},
                        confirmPreset: "deep-scan-and-update",
                    };
                    break;
                case "force-mediainfo":
                    config = {
                        endpoint: "/ui/libraries/refresh-mediainfo",
                        body: {library_id: libId, path_id: pathId},
                        confirmPreset: "force-populate-mediainfo",
                    };
                    break;
                case "force-servarr":
                    config = {endpoint: "/ui/libraries/force-servarr", body: {library_id: libId, path_id: pathId}};
                    break;
                case "force-nfo":
                    config = {endpoint: "/ui/libraries/scan-library", body: {library_id: libId, scan_gates: "force-read-nfo", path_id: pathId}};
                    break;
                // A media server's Get Latest action. Narrowing to one path narrows which
                // libraries overlap rather than how hard each one is walked, so a server
                // that re-reads every item confirms here too.
                default:
                    if (!serverConfig) {
                        return;
                    }
                    config = serverConfig;
            }

            if (config.confirmPreset && !await confirmScanAction(config.confirmPreset, "this path")) {
                const pCb = getCombobox(comboId);
                if (pCb) {
                    pCb.setValue("", true);
                }
                return;
            }

            try {
                const resp = await postForm(config.endpoint, config.body);
                await reportScanLaunch(resp, menuActionLabel(action));

                const sidebar = document.getElementById("sidebar-scan-activity");
                if (sidebar && window.htmx) {
                    window.htmx.trigger(sidebar, "refresh");
                }
                document.body.dispatchEvent(new CustomEvent("refresh-scan-button", {bubbles: true}));
            } catch {
                // A failure here is tolerated, because the scan button's state converges over
                // Mercure.
            }

            const pCb2 = getCombobox(comboId);
            if (pCb2) {
                pCb2.setValue("", true);
            }
            return;
        }
        case "reread-names": {
            const rCb = getCombobox(comboId);
            if (rCb) {
                rCb.setValue("", true);
            }
            await rereadNames({library_id: libId, path_id: pathId});
            return;
        }
        case "change-location": {
            getCombobox(comboId)?.setValue("", true);
            const path = rowEl.dataset.pathPath || "";
            openMediaLocationDialog(path, undefined, {libraryId: libId, name: path});
            return;
        }
        case "move-to-library": {
            getCombobox(comboId)?.setValue("", true);
            openMovePathModal(rowEl);
            return;
        }
        case "purge": {
            const pCb3 = getCombobox(comboId);
            if (pCb3) {
                pCb3.setValue("", true);
            }
            await purgeScope("path", libId, pathId, rowEl.dataset.pathPath || "");
            return;
        }
        case "delete": {
            const pCb4 = getCombobox(comboId);
            if (pCb4) {
                pCb4.setValue("", true);
            }
            // The same pair the edit form posts: the owning library's config key
            // and the path's original string. `pathId` is the numeric row id and
            // is NOT what this endpoint keys on.
            const libraryKey = rowEl.dataset.pathLibraryKey || "";
            const origPath = rowEl.dataset.pathPath || "";
            if (libraryKey === "" || origPath === "") {
                return;
            }
            await deleteScope("path", {library_config_key: libraryKey, orig_path: origPath}, origPath);
            return;
        }
        default:
            return;
    }
}

/**
 * True when leaving the page would discard work: the scan-settings form is
 * dirty, or a library/path dialog is open (the Connections link lives inside
 * the path dialog, so "modal open" is the case that used to lose the draft
 * with no warning).
 *
 * @returns {boolean}
 */
export function librariesPageHasUnsavedWork() {
    const pathModal = document.getElementById("path-modal");
    const libraryModal = document.getElementById("library-modal");
    const saveBtn = document.getElementById("settings-save-btn");
    const modalOpen = (pathModal instanceof HTMLElement && !pathModal.hidden)
        || (libraryModal instanceof HTMLElement && !libraryModal.hidden);
    const formDirty = saveBtn instanceof HTMLButtonElement && !saveBtn.disabled;
    return modalOpen || formDirty;
}

/**
 * Plain in-app navigation the leave-guard should intercept. Downloads, hash
 * jumps, and HTMX controls are not "leave the page".
 *
 * @param {Element | null} anchor
 * @returns {anchor is HTMLAnchorElement}
 */
function isInternalNavigationLink(anchor) {
    if (!(anchor instanceof HTMLAnchorElement)) {
        return false;
    }
    if (anchor.hasAttribute("download")) {
        return false;
    }
    if (anchor.hasAttribute("hx-get") || anchor.hasAttribute("hx-post")
        || anchor.hasAttribute("hx-put") || anchor.hasAttribute("hx-delete")) {
        return false;
    }
    const href = anchor.getAttribute("href");
    if (!href || href.charAt(0) === "#" || href.indexOf("javascript:") === 0) {
        return false;
    }
    return true;
}

/**
 * Ask before following an in-app link that would discard unsaved library work.
 * A modified click, which opens a new tab, is left alone and the current page stays.
 *
 * Bound on the page shell and on the library/path dialogs, not on `document`:
 * the "add one under Connections" link lives in the path dialog, which sits
 * *outside* `.settings-page`, and a document listener would survive test
 * teardowns.
 */
function wireLeaveGuard() {
    function onClick(event) {
        if (event.defaultPrevented || event.button !== 0) {
            return;
        }
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        const target = event.target;
        if (!(target instanceof Element)) {
            return;
        }
        const anchor = target.closest("a[href]");
        if (!isInternalNavigationLink(anchor) || !librariesPageHasUnsavedWork()) {
            return;
        }
        event.preventDefault();
        const href = anchor.href;
        void confirmDialog({
            title: "Leave without saving?",
            message: "You have unsaved changes on this page.",
            detail: "Leaving now discards them.",
            variant: "warning",
            okLabel: "Leave Page",
        }).then(function (ok) {
            if (ok) {
                window.location.href = href;
            }
        });
    }

    [document.querySelector(".settings-page"),
     document.getElementById("path-modal"),
     document.getElementById("library-modal")].forEach(function (host) {
        if (host instanceof HTMLElement) {
            host.addEventListener("click", onClick);
        }
    });
}

// --- Event wiring ---

export function initLibrariesPage() {
    const list = document.getElementById("library-list");
    if (!list) {
        return;
    }
    const listEl = list;

    wireLeaveGuard();
    initMediaLocationDialog({beforeRepoint: restoreSavedChecks, onMoved: () => void reloadLibraryList()});
    document.body.addEventListener(CHANGE_LOCATION_EVENT, () => openMediaLocationDialog());

    const libModal = /** @type {HTMLElement} */ (elements.libraryModal);
    const pathModal = /** @type {HTMLElement} */ (elements.pathModal);
    const libraryForm = document.getElementById("library-form");
    if (libraryForm instanceof HTMLFormElement) {
        libraryForm.addEventListener("htmx:afterRequest", function (event) {
            if (!isOwnHtmxRequest(libraryForm, event)) {
                return;
            }
            const detail = /** @type {{successful?: boolean}} */ (/** @type {CustomEvent} */ (event).detail);
            if (detail?.successful !== true) {
                return;
            }
            // The server makes a new library's id from its name, and names it in this header.
            const key = /** @type {{xhr?: XMLHttpRequest}} */ (/** @type {CustomEvent} */ (event).detail).xhr?.getResponseHeader("X-Library-Key");
            if (key) {
                selectLibrary(key);
            }
        });
    }

    // A click on the server-rendered master and detail reads its data from the DOM
    // dataset. Delegated on the list, because every endpoint replaces its contents.
    listEl.addEventListener("click", function (e) {
        const target = /** @type {Element} */ (e.target);
        const item = target.closest(".settings-master-item, [data-library-select]");
        if (item instanceof HTMLElement) {
            selectLibrary(item.dataset.libraryKey ?? item.dataset.librarySelect ?? "");
            return;
        }

        const selectToggle = target.closest("[data-paths-select-toggle]");
        if (selectToggle) {
            setSelectingPaths(selectToggle.getAttribute("aria-pressed") !== "true");
            return;
        }
        if (target.closest("[data-paths-select-clear]")) {
            clearPathSelection();
            return;
        }
        if (target.closest("[data-paths-edit]")) {
            // A path selected alone opens its own dialog, which has every setting.
            const rows = selectedPathRows();
            if (rows.length === 1) {
                openPathModal(rows[0], rows[0].dataset.pathLibraryKey || "");
            } else {
                openSeveralPathsModal(rows);
            }
            return;
        }

        // The Add Library button lives inside the list, in the master head or the empty
        // state, so it is delegated with the rest.
        if (target.closest("#add-library-btn")) {
            openLibraryModal(null);
            return;
        }

        const nameEl = target.closest(".library-detail-name");
        if (nameEl) {
            openLibraryModal(/** @type {HTMLElement} */ (nameEl));
            return;
        }

        // The Edit button of the detail head opens the same dialog the name does.
        const editBtn = target.closest("[data-library-edit]");
        if (editBtn) {
            const headName = libraryNameFor(editBtn);
            if (headName) {
                openLibraryModal(headName);
            }
            return;
        }

        const addBtn = target.closest(".add-path-btn");
        if (addBtn) {
            openPathModal(null, libraryKeyForElement(addBtn));
            return;
        }

        // The Refresh and Danger zone buttons run the same actions as the library's menu,
        // through the same handler, with no combobox to reset.
        const actionBtn = target.closest("[data-library-action]");
        if (actionBtn instanceof HTMLElement) {
            void handleLibDropdownAction(actionBtn.dataset.libId || "", actionBtn.dataset.libraryAction || "", "", actionBtn);
        }
    });

    // The checkboxes Select Multiple shows.
    listEl.addEventListener("change", function (e) {
        const target = e.target;
        if (target instanceof HTMLInputElement && target.matches("[data-path-select], [data-library-paths-select], [data-paths-select-all]")) {
            followPathSelection(target);
        }
    });

    // The master list's filter narrows the items by name, and the libraries All Libraries stacks.
    listEl.addEventListener("input", function (e) {
        const target = /** @type {HTMLElement} */ (e.target);
        if (target instanceof HTMLInputElement && target.hasAttribute("data-library-filter")) {
            filterLibraries();
        }
    });

    selectLibrary(activeLibraryKey);

    // An Add Library button outside the list, which the delegate above cannot see.
    /** @type {HTMLElement | null} */
    const addLibraryBtn = document.getElementById("add-library-btn");
    if (addLibraryBtn && !listEl.contains(addLibraryBtn)) {
        addLibraryBtn.addEventListener("click", function () {
            openLibraryModal(null);
        });
    }

    /** @type {HTMLElement | null} */
    const closeLibBtn = document.getElementById("close-library-modal");
    if (closeLibBtn && libModal) {
        closeLibBtn.addEventListener("click", function () {
            closeModal(libModal);
        });
    }

    /** @type {HTMLElement | null} */
    const cancelLibBtn = document.getElementById("cancel-library-modal");
    if (cancelLibBtn && libModal) {
        cancelLibBtn.addEventListener("click", function () {
            closeModal(libModal);
        });
    }

    /** @type {HTMLElement | null} */
    const closePathBtn = document.getElementById("close-path-modal");
    if (closePathBtn && pathModal) {
        closePathBtn.addEventListener("click", function () {
            closeModal(pathModal);
        });
    }

    /** @type {HTMLElement | null} */
    const cancelPathBtn = document.getElementById("cancel-path-modal");
    if (cancelPathBtn && pathModal) {
        cancelPathBtn.addEventListener("click", function () {
            closeModal(pathModal);
        });
    }

    if (libModal) {
        wireModalBackdropClose(libModal, function () {
            closeModal(libModal);
        });
    }
    const moveModal = document.getElementById("move-path-modal");
    if (moveModal) {
        wireModalBackdropClose(moveModal, () => closeModal(moveModal));
        ["close-move-path-modal", "cancel-move-path-modal"].forEach((id) => {
            document.getElementById(id)?.addEventListener("click", () => closeModal(moveModal));
        });
    }
    if (pathModal) {
        wireModalBackdropClose(pathModal, function () {
            closeModal(pathModal);
        });
    }

    // The path preview follows the path as it is typed.
    const pathInputEl = document.getElementById("path-input");
    if (pathInputEl) {
        pathInputEl.addEventListener("input", function () {
            refreshDepthField();
            // Any edit withdraws an "Add Anyway" acknowledgment: it was given for the
            // path the user was shown a warning about, not for whatever the field says
            // now. The server enforces this too (it compares the two), and doing it here
            // as well keeps the hidden field from ever describing a path that is gone.
            clearUnreachableAcknowledgment();
            cancelFolderCheck();
            restoreSavedChecksIfUnchanged();
        });
    }

    // The media servers are asked about a folder once validate-path has found it, which is
    // its answer carrying `data-folder-exists`. Any other answer leaves the cards without one.
    // It listens for afterRequest, which htmx fires on the input once the answer is swapped
    // in. An afterSwap names the status line as its `elt`, so it never reads as the input's own.
    if (pathModal && pathInputEl) {
        pathModal.addEventListener("htmx:afterRequest", function (e) {
            if (!isOwnHtmxRequest(pathInputEl, e)) {
                return;
            }
            syncInotifyDetail();
            if (document.querySelector("#path-input-status [data-folder-exists]") === null) {
                cancelFolderCheck();
                return;
            }
            void checkMediaServerFolders(currentPathText());
        });
    }

    // The three buttons validatePath() can render into #path-input-status.
    //
    // Delegation is on the modal rather than the buttons because that status line is
    // replaced on every keystroke, so a listener bound to a button does not survive the next
    // swap.
    if (pathModal) {
        pathModal.addEventListener("click", function (e) {
            const target = /** @type {HTMLElement|null} */ (e.target);
            if (!target) {
                return;
            }
            const suggestion = target.closest("[data-path-suggestion]");
            if (suggestion) {
                applyPathSuggestion(suggestion.getAttribute("data-path-suggestion") || "");
                return;
            }
            const anyway = target.closest("[data-path-allow-unreachable]");
            if (anyway) {
                void saveUnreachablePathAnyway(anyway.getAttribute("data-path-allow-unreachable") || "");
                return;
            }
            // Check Again asks through the field's own request, so an answer that finds the
            // folder goes on to ask the media servers, as typing the path would.
            // The button stays busy until the field's answer lands, as app/recheck-button says.
            const htmx = /** @type {any} */ (window).htmx;
            const recheck = target.closest("[data-path-recheck]");
            if (recheck instanceof HTMLButtonElement && pathInputEl && htmx) {
                const finish = beginRecheck(recheck);
                pathInputEl.addEventListener("htmx:afterRequest", () => void finish(), {once: true});
                htmx.trigger(pathInputEl, "path-recheck");
            }
        });
    }

    // Filter the library manager options again when the media type changes. The filter
    // otherwise runs when the modal opens alone, so a path added as unknown and then switched
    // to music keeps offering the connections for video. The combobox's hidden input
    // (name="media_type") dispatches a bubbling change event on selection. A selection
    // that no longer matches the new type resets to "None" rather than lingering as a
    // stale hidden value.
    if (pathModal) {
        pathModal.addEventListener("change", function (e) {
            const t = /** @type {HTMLInputElement} */ (e.target);
            if (!t || t.name !== "media_type") {
                return;
            }
            const connectionInput = /** @type {HTMLInputElement|null} */ (document.getElementById("path-connection-id"));
            const current = connectionInput ? connectionInput.value : "";
            // It resolves through `allConnections` rather than the offerable set. A binding
            // the app can no longer reach is still this path's binding, which
            // refreshPathConnectionOptions() redraws as the unavailable entry. Looking it up
            // among the offerable connections finds nothing, and nothing reads here as no
            // longer compatible, so a media-type change clears the stored id without a word.
            // The same
            // loss the media-server cards above are written to prevent, by the same
            // mechanism: a control that redraws itself from a narrowed list.
            const bound = connectionById(current);
            const keep = bound !== null
                && bound.expected_media_type !== null
                && bound.expected_media_type !== undefined
                && (!t.value || t.value === "unknown" || t.value === bound.expected_media_type);
            refreshPathConnectionOptions(keep ? current : "", t.value);
            refreshMediaTypeHelp(t.value);
            refreshDepthField(titleDepthChosen ? undefined : defaultTitleDepth(t.value));
            askPathMetadata("path-metadata-summary", "path-metadata-summary");
        });

        pathModal.addEventListener("change", function (e) {
            const t = /** @type {HTMLInputElement} */ (e.target);
            if (t && t.name === "title_depth") {
                titleDepthChosen = true;
                refreshDepthField(t.value);
            }
        });

        pathModal.addEventListener("change", followPathMetadata);

        // The Access and Monitoring fields of several paths. Differs by Path takes a change back.
        pathModal.addEventListener("change", function (e) {
            const t = /** @type {HTMLInputElement} */ (e.target);
            if (t && t.name === "read_only") {
                markSeveralChange("read_only", t.value !== DIFFERS_BY_PATH);
            } else if (t && t.id === "path-inotify-enabled") {
                markSeveralChange("inotify_enabled", true);
            }
        });

        // NFO Files of several paths that do not agree shows neither checked nor cleared.
        pathModal.addEventListener("htmx:afterSettle", function (e) {
            const target = /** @type {any} */ (e).detail?.target;
            if (target instanceof Element && target.id === "path-metadata-fields") {
                target.querySelectorAll("input[type=checkbox][data-differs]").forEach((box) => {
                    /** @type {HTMLInputElement} */ (box).indeterminate = true;
                });
            }
        });

        // A row of the title folder exceptions list. Its combobox's hidden input fires the
        // change, and the row names the folder.
        pathModal.addEventListener("change", function (e) {
            const t = /** @type {HTMLInputElement} */ (e.target);
            if (!t || t.name !== "folder_title_depth") {
                return;
            }
            const row = /** @type {HTMLElement|null} */ (t.closest("tr[data-folder]"));
            if (row) {
                setTitleException(row.dataset.folder || "", Number.parseInt(t.value, 10) || 0);
            }
        });

        pathModal.addEventListener("click", function (e) {
            const target = /** @type {HTMLElement|null} */ (e.target);
            if (!target) {
                return;
            }
            if (target.closest("#path-title-exceptions-edit")) {
                showExceptionsPanel(true);
                return;
            }
            if (target.closest("#path-metadata-edit")) {
                showMetadataPanel(true);
                return;
            }
            if (target.closest("#path-modal-back")) {
                if (document.getElementById("path-metadata-panel")?.hidden === false) {
                    showMetadataPanel(false);
                } else {
                    showExceptionsPanel(false);
                }
                return;
            }
            const chip = target.closest("[data-path-title-exceptions-view]");
            if (chip) {
                setExceptionsView(chip.getAttribute("data-path-title-exceptions-view") || "changed");
                return;
            }
            if (target.closest("[data-path-title-exceptions-search-all]")) {
                setExceptionsView("all");
                /** @type {HTMLInputElement|null} */ (pathModal.querySelector('#path-title-exceptions-search input[name="q"]'))?.focus();
            }
        });

        // The All view is searched on the server, once the typing pauses.
        const exceptionSearch = /** @type {HTMLInputElement|null} */ (pathModal.querySelector('#path-title-exceptions-search input[name="q"]'));
        if (exceptionSearch) {
            /** @type {ReturnType<typeof setTimeout>|undefined} */
            let searchTimer;
            exceptionSearch.addEventListener("input", function () {
                clearTimeout(searchTimer);
                searchTimer = setTimeout(loadExceptionList, EXCEPTION_SEARCH_DELAY_MS);
            });
        }

        // Each page of the list arrives with its rows drawn for the saved setting, so the
        // working exceptions are laid over them.
        pathModal.addEventListener("htmx:afterSettle", function (e) {
            const target = /** @type {any} */ (e).detail?.target;
            if (target instanceof Element && target.id === "path-title-exceptions-list") {
                refreshExceptionRows();
            }
        });

        // The busy spinner moves into the commit that was pressed, and Add Anyway repeats it.
        pathModal.addEventListener("click", function (e) {
            const target = /** @type {HTMLElement|null} */ (e.target);
            const submitter = target?.closest("#save-path-btn, #save-scan-path-btn");
            if (!(submitter instanceof HTMLElement)) {
                return;
            }
            lastPathSubmitter = submitter;
            const spinner = document.getElementById("path-modal-spinner");
            if (spinner && spinner.parentElement !== submitter) {
                submitter.prepend(spinner, " ");
            }
        });
    }

    listEl.addEventListener("htmx:afterRequest", function () {
        processInside(listEl);
    });
    void (/** @type {any} */ (window.htmx)).process(listEl);

    /**
     * Processes the list again after HTMX has replaced its contents.
     *
     * The target arrives as `event.target` or as `event.detail.target`, depending on the HTMX
     * lifecycle event. The afterSettle and htmx:load hooks also cover a response whose DOM
     * settles after the afterSwap event has bubbled.
     *
     * @param {Event} event
     */
    function initLibraryListAfterHtmx(event) {
        const htmxEvent = /** @type {{target?: EventTarget|null, detail?: {target?: EventTarget|null, elt?: EventTarget|null}}} */ (/** @type {unknown} */ (event));
        const target = htmxEvent.target || htmxEvent.detail?.target || htmxEvent.detail?.elt;
        if (target !== listEl && !(target instanceof Element && listEl.contains(target))) {
            return;
        }
        processInside(listEl);
        initActionMenus(listEl);
        initScanLibrariesMenu();
        // The patch drew the server's markup, which renders All Libraries open; the library
        // the reader had open, the filter, and Select Multiple come back, and the
        // reachability callout, which is one of the swaps that land here, is read again for
        // the warning dots.
        restoreListState();
        // Only a swap of the whole list is a saved library or path. One swap arrives as three
        // lifecycle events, and the notice waits a moment, so it asks once.
        if (target === listEl && event.type === "htmx:afterSwap") {
            announceLibrariesChanged();
        }
    }

    (/** @type {HTMLElement} */ (document.body)).addEventListener("library-path-scan-refused", showRefusedPathScan);
    showQueuedReadsOf(document.getElementById("path-form"));
    showQueuedReadsOf(document.getElementById("library-form"));
    showQueuedReadsOf(document.getElementById("move-path-form"));
    (/** @type {HTMLElement} */ (document.body)).addEventListener("htmx:afterSwap", initLibraryListAfterHtmx);
    (/** @type {HTMLElement} */ (document.body)).addEventListener("htmx:afterSettle", initLibraryListAfterHtmx);
    (/** @type {HTMLElement} */ (document.body)).addEventListener("htmx:load", initLibraryListAfterHtmx);

    initActionMenus(listEl);

    // A row menu open over the library list is closed by app/combobox's swap
    // guard when the list holding it is replaced. That guard is scoped to the swap target, so
    // an unrelated live region cannot reach across and shut it.

    // The Scan Libraries button, which Mercure drives, with a slow fallback.
    // The button lives inside #scan-libraries-btn-wrap, an HTMX wrapper that re-fetches
    // /partials/scan-button on the Mercure `scan-state-changed` event that mercure.js
    // dispatches, so nothing in the browser polls while the connection is delivering.
    // installScanFallbackPoll() is the single sanctioned slow fallback. Each of its ticks
    // does nothing while push is live, and refreshes the server-rendered button until the
    // scan ends while push is down.
    // It is armed with no library too, because adding the first one draws the button.
    let _stopScanFallback = /** @type {() => void} */ (() => {
    });
    const _armScanFallback = () => {
        _stopScanFallback();
        _stopScanFallback = installScanFallbackPoll(() => {
            document.body.dispatchEvent(new CustomEvent("refresh-scan-button", {bubbles: true}));
        });
    };

    // Catch a scan already running when the page loads, and stay armed for an outage
    // that starts later.
    _armScanFallback();

    // Re-arm when the user launches a scan (the button POSTs via HTMX).
    document.body.addEventListener("htmx:afterRequest", (event) => {
        const path = /** @type {any} */ (event).detail?.requestConfig?.path || "";
        if (typeof path === "string" && path.indexOf("/ui/libraries/scan-all") !== -1) {
            _armScanFallback();
        }
    });

    openPathFromAddress();
}
