/**
 * Which files Edit Tracks shows: the file search, Supported Files Only, and the issue totals.
 *
 * A hidden file keeps its edits and is left out of Apply, the presets and the content check,
 * which take the files `shownFileIds()` names. The line beside the filters says how many files
 * are hidden and why. An issue total keeps a file it shows while that file holds edits, so a
 * problem fixed there stays in Apply. The filters set each file record's `hidden`, and the list
 * draws the shown files alone.
 */
import {registerActions} from "app/actions";
import {countText} from "app/count-formatter";
import {controlName, hiddenSentence, onReason, paintHiddenLine, searchReason} from "app/hidden-line";
import {modelFiles, shownSupportedFiles} from "app/track-editor-model";
import {isHandEdited, settleReachesTrackList} from "app/track-editor-state";
import {refreshShownFiles} from "app/track-editor-view";

/** @typedef {import("app/track-editor-model").FileRecord} FileRecord */

/** The shown supported files of each dialog as its filters last left them. @type {WeakMap<Element, string>} */
const lastShown = new WeakMap();

/** The issue total each dialog last filtered by. @type {WeakMap<Element, string>} */
const lastSeverity = new WeakMap();

/** The ids of the supported files that show. @returns {Set<string>} */
function shownFileIds() {
    return new Set(shownSupportedFiles().map((file) => file.id));
}

/** The supported files the filters hide, which Apply leaves out. @returns {FileRecord[]} */
function leftOutFiles() {
    return modelFiles().filter((file) => file.supported && file.hidden);
}

/** Whether a track of the file differs from how the dialog opened. @param {FileRecord} file */
function holdsEdits(file) {
    return file.tracks.some((track) => track.view.modifiedFields.length > 0);
}

/** How many hidden files hold edits by hand. @returns {number} */
function hiddenHandEdits() {
    return leftOutFiles().filter((file) => holdsEdits(file) && isHandEdited(file.id)).length;
}

/** Names the hidden files that hold edits by hand, "" when none does. @returns {string} */
function hiddenHandEditsText() {
    const count = hiddenHandEdits();
    return count === 0 ? "" : `${countText(count, "hidden file has", "hidden files have")} edits by hand.`;
}

/** Turns the issue totals' filter off. @param {HTMLElement} root */
function clearIssueFilter(root) {
    root.dataset.issueFilter = "";
    ["warning", "error"].forEach((kind) => document.getElementById(`et-${kind}-count`)?.setAttribute("aria-pressed", "false"));
}

/** Shows the content-check action while a shown file has a track that can start. @param {HTMLElement} root */
function syncAnalysisAction(root) {
    const group = root.closest(".et-modal")?.querySelector("[data-analyze-group]");
    if (group instanceof HTMLElement) {
        group.hidden = !modelFiles().some((file) => !file.hidden
            && file.analysis.some((track) => ["Not analyzed", "Failed"].includes(String(track?.state ?? ""))));
    }
}

/** Shows the files the search and Supported Files Only leave, or those with a chosen kind of issue. */
function filterTrackFiles() {
    const root = document.getElementById("edit-tracks-root");
    const search = document.getElementById("et-file-search");
    const supportedOnly = document.getElementById("et-supported-only");
    if (!(root instanceof HTMLElement) || !(search instanceof HTMLInputElement)
        || !(supportedOnly instanceof HTMLInputElement)) {
        return;
    }

    const query = search.value.trim().toLowerCase();
    let visible = 0;
    let hidden = 0;
    const severity = root.dataset.issueFilter || "";
    const sameSeverity = severity === lastSeverity.get(root);
    lastSeverity.set(root, severity);
    const reasons = new Set();
    modelFiles().forEach((file) => {
        const matches = file.path.toLowerCase().includes(query) || file.filename.toLowerCase().includes(query);
        const unsupported = supportedOnly.checked && !file.supported;
        file.hidden = severity
            ? (severity === "error" ? file.issueErrors : file.issueWarnings) === 0 && !(sameSeverity && !file.hidden && holdsEdits(file))
            : !matches || unsupported;
        if (file.hidden) {
            hidden++;
            if (severity) {
                reasons.add("issues");
            } else {
                if (!matches) { reasons.add("search"); }
                if (unsupported) { reasons.add("supported"); }
            }
            return;
        }
        visible++;
    });

    // The column header hides while no shown file has tracks to edit.
    root.closest(".et-editor-view")?.classList.toggle("has-tracks", shownSupportedFiles().length > 0);

    const empty = document.getElementById("et-filter-empty");
    if (empty instanceof HTMLElement) {
        empty.hidden = visible > 0;
    }
    paintHiddenLine(document.getElementById("et-hidden-line"), hiddenSentence(hidden, "file", "files", [
        ...(reasons.has("issues") ? [`only files with ${controlName(`${severity}s`)} show`] : []),
        ...(reasons.has("search") ? [searchReason(search.value)] : []),
        ...(reasons.has("supported") ? [onReason("Supported Files Only")] : []),
    ]));
    syncAnalysisAction(root);
    refreshShownFiles();
    const shown = [...shownFileIds()].join(" ");
    const before = lastShown.get(root) ?? modelFiles().filter((file) => file.supported).map((file) => file.id).join(" ");
    lastShown.set(root, shown);
    root.dispatchEvent(new Event("edit-tracks:files-filtered", {bubbles: true}));
    if (shown !== before) {
        root.dispatchEvent(new Event("edit-tracks:shown-files-changed", {bubbles: true}));
    }
}

/** Shows every file, with the search empty and both filters off. */
function showAllFiles() {
    const root = document.getElementById("edit-tracks-root");
    const search = document.getElementById("et-file-search");
    const supportedOnly = document.getElementById("et-supported-only");
    if (!root || !(search instanceof HTMLInputElement) || !(supportedOnly instanceof HTMLInputElement)) {
        return;
    }
    search.value = "";
    supportedOnly.checked = false;
    clearIssueFilter(root);
    filterTrackFiles();
}

registerActions({
    "track-editor.show-all": showAllFiles,
});

/** Connects the file filters to the current Edit Tracks dialog. */
function installTrackFileFilter() {
    /** @param {Event} event */
    const onFilterChange = (event) => {
        if (event.target instanceof Element
            && (event.target.id === "et-file-search" || event.target.id === "et-supported-only")) {
            filterTrackFiles();
        }
    };
    document.addEventListener("input", onFilterChange);
    document.addEventListener("change", onFilterChange);
    document.addEventListener("htmx:afterSettle", (event) => {
        if (settleReachesTrackList(event)) {
            filterTrackFiles();
        }
    });
}

export {clearIssueFilter, filterTrackFiles, hiddenHandEdits, hiddenHandEditsText, installTrackFileFilter, leftOutFiles, shownFileIds, syncAnalysisAction};
