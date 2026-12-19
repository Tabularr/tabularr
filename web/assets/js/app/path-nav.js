import {requestJson} from "app/json-request";
import {toast} from "app/toast";
import {displayPath, normalizeServerPath, toForwardSlashes} from "app/client-paths";
import {formatCount} from "app/count-formatter";
import {createComboBox, getCombobox} from "app/combobox";
import {dismissContextMenu} from "app/context-menus";
import {collectTabState, getDescriptor, writeControlValue} from "app/control-registry";
import {isolate, isolatePath, isPathInput, nameHtml, pathHtml, SHOW_ALL_FILTER_PRESET_ID} from "app/core";
import {csrfToken, csrfHeaders} from "app/csrf";
import {clearDetailSelectionForTableReload} from "app/detail-panel";
import {loadingStateHtml} from "app/empty-state";
import {pushLayer} from "app/escape-layers";
import {
    buildFilterChipHtml,
    ADDITIONAL_FILES_CLEAR_ACTION,
    additionalFilesChips,
    TASK_RESULTS_CLEAR_ACTION,
    taskResultsChips,
    TEMP_FILTER_CLEAR_ACTION,
    TEMP_FILTER_EDIT_ACTION,
    tempFilterChips,
} from "app/filter-chips";
import {applyFilterPresetAdditionalFiles, beginJump, clearAllFiltersAndSubmit, reconcilePlaces, setAdditionalFiles, submitFilters} from "app/filters";
import {iconClasses, iconHtml} from "app/icons";
import {loadPathList, registerPathListHost, syncFavoriteTriggers} from "app/path-lists";
import {openMenu} from "app/menu-controller";
import {pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";
import {dom} from "app/dom";
import {applyTempFilterFromUrl, clearTempFilter, editTempFilter, getTempFilterRules} from "app/temp-filter";
import {clearTitlePlace, getTitlePlace, setTitlePlace, titlePlaceHolds} from "app/title-place";
import {fetchTable, renderFilterPresetSelect, renderLibraryPresetSelect, updateLibraryScopeWarning} from "app/presets";
import {appState} from "app/state";
import {returnToPostersPlace, postersPlace} from "app/posters-view";
import {connectionCovers} from "app/path-media-servers";
import {ASK_CONNECTIONS_ACTION, askConnectionsToRescan, confirmScanAction, installScanFallbackPoll, isLibraryScanActive, quickScanOptions} from "app/media-table-scan";
/**
 * The path navigation bar: the breadcrumbs, the filter chips beside them, the back, forward,
 * up and refresh buttons, and the four jump-list panels for favorites, recent paths, title
 * tags and task results.
 *
 * The panels are server-rendered HTML partials loaded through `htmx.ajax()`. This module owns
 * the navigation stack, the input wiring, the button state and the CSRF pass-through, and it
 * renders the chips through app/filter-chips so the table overlay shows the same markup.
 */

/** The back and forward stack, which lives for this page's session alone.
 * @type {string[]} */
const _pathNavStack = [];
/** The title place of each stack entry, in step with the stack, null for a path.
 * @type {Array<import("app/title-place").TitlePlace|null>} */
const _pathNavStackTitles = [];
/** Where the Posters view stood at each stack entry, null where the table showed something else.
 * @type {Array<import("app/posters-view").PostersPlace|null>} */
const _pathNavStackPlaces = [];
let _pathNavStackPos = -1;
/** Whether the table being fetched is a step of the browser's own history. */
let _pathNavHistoryStep = false;

/** The library paths read from data-library-paths on the nav bar, which bound a typed path.
 * @type {string[]} */
let _pathNavLibraryPaths = [];

/**
 * Says whether a path sits inside an allowed library path, or whether no restriction is
 * configured.
 * @param {string} path
 * @returns {boolean}
 */
function pathNavIsAllowed(path) {
    if (_pathNavLibraryPaths.length === 0) {
        return true;
    }
    const p = toForwardSlashes(String(path || "")).replace(/\/+$/, "");
    if (p === "") {
        return true;
    } // empty = show all libraries (allowed)
    return _pathNavLibraryPaths.some((lib) => {
        const l = toForwardSlashes(String(lib || "")).replace(/\/+$/, "");
        return l !== "" && (p === l || p.startsWith(l + "/"));
    });
}

/**
 * The scan menu for a folder, which starts with the plain Scan of the folder. Ask Connections
 * to Rescan appears only where a connection covers it.
 * @param {string} path
 * @returns {import("app/combobox").ComboboxOption[]}
 */
function pathNavScanOptions(path) {
    return quickScanOptions({
        connection: connectionCovers(path, appState.availableProviders),
    }, {plainScan: true});
}

/**
 * @param {string} url
 * @param {string} [method]
 * @param {Object<string, *> | null} [body]
 * @returns {Promise<Object<string, *> | null>}
 */
async function pathNavFetch(url, method = "GET", body = null) {
    /** @type {Record<string, string>} */
    const headers = {"X-Requested-With": "XMLHttpRequest", ...csrfHeaders()};
    /** @type {RequestInit} */
    const opts = {method, credentials: "same-origin", headers};
    if (body !== null) {
        headers["Content-Type"] = "application/json";
    }
    const res = await requestJson(url, {...opts, ...(body === null ? {} : {json: body})});
    return res.ok ? res.data : null;
}

/**
 * Records a path in the history. Nothing waits on the request.
 * @param {string} path
 * @returns {void}
 */
function pathNavRecordRecentPath(path) {
    if (!path || !isPathInput(path)) {
        return;
    }
    void pathNavFetch("/ui/path-lists/recent/add", "POST", {path});
}

/**
 * Pushes a path onto the back and forward stack.
 * @param {string} path
 * @returns {void}
 */
function pathNavPushStack(path) {
    const title = getTitlePlace();
    if (_pathNavStackPos >= 0 && _pathNavStack[_pathNavStackPos] === path) {
        // The same folder opened as a title, or left as a title, stays one entry.
        _pathNavStackTitles[_pathNavStackPos] = title;
        return;
    }
    // Navigating to a new path truncates the forward history.
    _pathNavStack.splice(_pathNavStackPos + 1);
    _pathNavStackTitles.splice(_pathNavStackPos + 1);
    _pathNavStackPlaces.splice(_pathNavStackPos + 1);
    _pathNavStack.push(path);
    _pathNavStackTitles.push(title);
    _pathNavStackPos = _pathNavStack.length - 1;
    pathNavUpdateStackButtons();
}

/**
 * Keeps where the Posters view stands with the entry a step is about to leave.
 *
 * @param {string} target the folder the step goes to
 * @returns {void}
 */
function pathNavKeepPlace(target) {
    if (_pathNavStackPos >= 0) {
        _pathNavStackPlaces[_pathNavStackPos] = postersPlace(target);
    }
}

/** @returns {void} */
function pathNavUpdateStackButtons() {
    const backBtn = /** @type {HTMLButtonElement | null} */ (document.getElementById("path-nav-back"));
    const fwdBtn = /** @type {HTMLButtonElement | null} */ (document.getElementById("path-nav-forward"));
    const upBtn = /** @type {HTMLButtonElement | null} */ (document.getElementById("path-nav-up"));
    const scanBtn = /** @type {HTMLElement | null} */ (document.getElementById("path-nav-scan-btn"));
    if (backBtn) {
        backBtn.disabled = (_pathNavStackPos <= 0);
    }
    if (fwdBtn) {
        fwdBtn.disabled = (_pathNavStackPos >= _pathNavStack.length - 1);
    }
    const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    const currentPath = pathInput?.value?.trim() || "";
    getCombobox("path-nav-scan-combo")?.setOptions(pathNavScanOptions(currentPath), "");
    if (scanBtn && !scanBtn.dataset.scanning) {
        getCombobox("path-nav-scan-combo")?.setDisabled(currentPath === "");
    }
    if (upBtn) {
        const parent = pathNavParentPath(currentPath);
        const parentBlocked = parent !== "" && !pathNavIsAllowed(parent);
        if (currentPath === "") {
            upBtn.disabled = true;
            upBtn.dataset.tooltip = "Already at top level";
        } else if (parent === "" || parentBlocked) {
            upBtn.disabled = false;
            upBtn.dataset.tooltip = "Clear path and show all libraries";
        } else {
            upBtn.disabled = false;
            upBtn.dataset.tooltip = "Up one level";
        }
    }
}

/**
 * The root a path's walk starts from, in forward-slash form: `//host/share` for a share, `C:`
 * for a drive, and "" for a POSIX path, whose root is its leading slash. A share's host and
 * share are one root, because `//host` and `/host/share` name no folder.
 * @param {string} p A path with forward slashes and no trailing slash.
 * @returns {string}
 */
function pathNavRootOf(p) {
    const share = /^\/\/[^/]+\/[^/]+/.exec(p);
    if (share) {
        return share[0];
    }
    const drive = /^[A-Za-z]:(?=\/|$)/.exec(p);
    return drive ? drive[0] : "";
}

/**
 * The folder above `path`, or "" when nothing is above it, as for a share's root.
 * @param {string} path
 * @returns {string}
 */
function pathNavParentPath(path) {
    const p = toForwardSlashes(String(path || "")).trim().replace(/\/+$/, "");
    if (p === "" || (p.startsWith("//") && p.length <= pathNavRootOf(p).length)) {
        return "";
    }
    const slash = p.lastIndexOf("/");
    if (slash <= 0) {
        return "";
    }
    return p.slice(0, slash);
}

/**
 * @param {string} path
 * @param {boolean} [addToStack]
 * @returns {void}
 */
/**
 * Returns the path to show in the nav bar.
 *
 * A path ending in something that looks like a filename, meaning it has a dot extension,
 * shows its parent directory instead, so the bar names the folder being browsed.
 * @param {string} path
 * @returns {string}
 */
function pathNavDisplayPath(path = "") {
    if (!path) {
        return "";
    }
    const p = toForwardSlashes(String(path)).replace(/\/+$/, "");
    const slash = p.lastIndexOf("/");
    if (slash < 0) {
        return p;
    }
    const lastSeg = p.slice(slash + 1);
    // The last segment is stripped only when it looks like a filename, meaning the part
    // after the last dot is short, holds no space and is alphanumeric, which is a plausible
    // extension such as .mkv, .mp4 or .srt. That leaves a directory name holding a dot, such
    // as "#HORIZON2.0 ANIMATION PROJECT (2025) {tvdb-900715}", alone.
    if (lastSeg !== "." && lastSeg !== "..") {
        const dotIdx = lastSeg.lastIndexOf(".");
        if (dotIdx >= 0) {
            const ext = lastSeg.slice(dotIdx + 1);
            if (ext.length >= 1 && ext.length <= 10 && !ext.includes(" ")) {
                return p.slice(0, slash);
            }
        }
    }
    return p;
}

/**
 * Moves the table to a folder and clears nothing, which is a step. A jump runs
 * {@link pathNavJumpTo} instead.
 *
 * @param {string} [path]
 * @param {boolean} [addToStack]
 * @param {{trusted?: boolean}} [opts] `trusted` marks a path that came from the app's own
 *        data, such as a search hit or a title row, rather than from typed input
 */
function pathNavGoTo(path = "", addToStack = true, opts = {}) {
    // The allow-list guards typed input against leaving the configured libraries. A path the
    // app resolved from the database is a different thing and can sit outside them, because a
    // library path that was removed leaves its titles behind and media identity is durable.
    // A search hit whose folder is no longer covered would be refused here, and this is a
    // bare return, so the click would do nothing at all.
    if (path !== "" && !opts.trusted && !pathNavIsAllowed(path)) {
        return;
    }
    if (addToStack) {
        pathNavKeepPlace(path);
    }

    // A title shares the path's place, so any folder other than the title's own leaves it.
    if (!titlePlaceHolds(path)) {
        clearTitlePlace();
    }

    // A path that changed clears a stale title detail, so the header returns to the library
    // panel. The new path may fill the title detail again once it resolves.
    const oldFilterPath = String(
        /** @type {HTMLInputElement | null} */ (document.getElementById("filter-path"))?.value || "",
    ).trim();
    if (path !== oldFilterPath) {
        clearDetailSelectionForTableReload();
    }

    const pathNavInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    if (pathNavInput) {
        pathNavInput.value = path;
    }

    // Push the displayed directory rather than the filename, so the stack matches what
    // pathNavOnNavigated sees after the HTMX response. Otherwise typing a file path pushes
    // the raw path and the after-settle handler pushes the parent directory, which leaves a
    // duplicate entry that takes two Back clicks to undo one step.
    //
    // It is called navDirPath rather than displayPath, because it is a server-form directory
    // string that feeds the stack, the recents request and the nav input, and this module
    // imports a `displayPath` translator from client-paths. Shadowing that name would hide a
    // server value behind a translated-looking one and make a later displayPath(x) call in
    // this function a TypeError.
    // A title's own place may end in a dot and a word, and a loose file's title is the file.
    const navDirPath = titlePlaceHolds(path) ? path : pathNavDisplayPath(path);
    if (addToStack) {
        pathNavPushStack(navDirPath);
    }
    pathNavUpdateStackButtons();
    if (navDirPath !== "") {
        pathNavRecordRecentPath(navDirPath);
    }

    // The folder a person opens is asked about again, so a folder that changed on disk since the
    // path bar last asked shows its chevron as it is now.
    subfolderAnswers.delete(path);
    // Update the breadcrumbs. pathNavRenderCrumbs handles an empty path and the filter chips.
    // submitFilters() moves path-nav-input into filter-path.
    pathNavRenderCrumbs(path);
    pathNavCloseSubfolderPanel();

    submitFilters();

    // Show the directory rather than the filename in the nav bar, once the request is sent.
    if (pathNavInput) {
        pathNavInput.value = navDirPath;
    }
    // The skip flag is set only while the input has focus, because a blur will fire and the
    // navigation it would repeat has to be suppressed. With the input unfocused no blur is
    // pending and the flag would leak into the next focus and blur, blocking the crumb render
    // on a later outside click.
    if (pathNavInput && document.activeElement === pathNavInput) {
        appState._pathNavSkipNextBlur = true;
    }
}

/**
 * Jumps to a folder, which docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings"
 * defines as going somewhere else: a typed path, a recent or favorite path, or a title.
 *
 * It drops what a jump drops, writes the folder and lets a library that does not hold it
 * give way, then moves the table there. A title also clears the typed query, because the
 * title answers it. A path the allow-list refuses changes nothing.
 *
 * @param {string} path
 * @param {"path"|"title"} [target]
 * @param {{trusted?: boolean}} [opts] as {@link pathNavGoTo} takes them
 */
function pathNavJumpTo(path, target = "path", opts = {}) {
    if (path !== "" && !opts.trusted && !pathNavIsAllowed(path)) {
        return;
    }
    beginJump(target);
    if (target === "title") {
        const hiddenQ = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-q"));
        if (hiddenQ) {
            hiddenQ.value = "";
        }
        const topSearch = /** @type {HTMLInputElement | null} */ (document.getElementById("top-search"));
        if (topSearch) {
            topSearch.value = "";
        }
    }
    const pathNavInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    if (pathNavInput) {
        pathNavInput.value = path;
    }
    reconcilePlaces("path");
    pathNavGoTo(path, true, opts);
}

/**
 * Opens a title, which docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings"
 * defines as a jump to the title's place. It drops what opening a title drops, makes the
 * title the place with its folder as the path, and lets a library that does not hold it give
 * way. An episode, a track, or a file opens selected inside it.
 *
 * The folder is the title's own `title_path` out of the database, so the nav bar's allow-list
 * for typed input does not apply to it.
 *
 * @param {number} titleId
 * @param {string} name
 * @param {string} path the title's folder
 * @param {{fileId?: number, filePath?: string}} [select] the file to select inside the title
 */
function pathNavOpenTitle(titleId, name, path, select = {}) {
    if (!(titleId > 0) || path === "") {
        return;
    }
    beginJump("title");
    setTitlePlace(titleId, name, path);
    const pathNavInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    if (pathNavInput) {
        pathNavInput.value = path;
    }
    reconcilePlaces("path");
    const fileId = Number(select.fileId || 0);
    // A page is UTF-8 and cannot hold a path that is not, so such a file is known by its id alone.
    const filePath = normalizeServerPath(select.filePath || "");
    appState._pendingFileHighlight = fileId > 0
        ? {filename: filePath.slice(filePath.lastIndexOf("/") + 1), fullPath: filePath, dirPath: path, fileId}
        : null;
    pathNavGoTo(path, true, {trusted: true});
}

/**
 * Goes into a title as a step from where the table stands, so the search, the filter, and the
 * libraries stay. The title becomes the place, as a title's own link makes it.
 *
 * @param {number} titleId
 * @param {string} name
 * @param {string} path the title's folder, or its file for a title kept as one loose file
 */
function pathNavEnterTitle(titleId, name, path) {
    if (!(titleId > 0) || path === "") {
        return;
    }
    // The place is read while the table still shows the titles, and setting it changes no row.
    setTitlePlace(titleId, name, path);
    pathNavGoTo(path, true, {trusted: true});
}

/** Makes the current stack entry's title the place again, ahead of going to its folder. */
function pathNavRestoreStackTitle() {
    const title = _pathNavStackTitles[_pathNavStackPos] ?? null;
    if (title !== null) {
        setTitlePlace(title.id, title.name, title.path, title.label);
    } else {
        clearTitlePlace();
    }
}

/** @returns {void} */
function pathNavBack() {
    if (_pathNavStackPos <= 0) {
        return;
    }
    pathNavKeepPlace("");
    _pathNavStackPos--;
    pathNavRestoreStackTitle();
    returnToPostersPlace(_pathNavStackPlaces[_pathNavStackPos] ?? null);
    pathNavGoTo(_pathNavStack[_pathNavStackPos] || "", false);
}

/** @returns {void} */
function pathNavForward() {
    if (_pathNavStackPos >= _pathNavStack.length - 1) {
        return;
    }
    pathNavKeepPlace(_pathNavStack[_pathNavStackPos + 1] || "");
    _pathNavStackPos++;
    pathNavRestoreStackTitle();
    returnToPostersPlace(_pathNavStackPlaces[_pathNavStackPos] ?? null);
    pathNavGoTo(_pathNavStack[_pathNavStackPos] || "", false);
}

/** @returns {void} */
function pathNavUp() {
    const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    const currentPath = pathInput?.value?.trim() || "";
    const parent = pathNavParentPath(currentPath);
    if (currentPath === "") {
        return;
    }
    if (parent === "" || !pathNavIsAllowed(parent)) {
        pathNavGoTo("");
        return;
    }
    pathNavGoTo(parent);
}

// Panel loaders.

/** Loads Favorites through the shared path-list host. */
function pathNavLoadAndShowFavorites() {
    const panel = dom.pathNavFavoritesPanel();
    if (panel) {
        loadPathList(panel, "favorites");
    }
}

/** Loads Recent through the shared path-list host. */
function pathNavLoadAndShowRecentPaths() {
    const panel = dom.pathNavRecentPathsPanel();
    if (panel) {
        loadPathList(panel, "recent");
    }
}

/**
 * Load the tags panel.
 *
 * The tab's places and lenses ride along on every open. The server bakes the answer
 * to `ui.tags_all_libraries` and the Keep switches into each row's href, so a new tab
 * lands where a left click would.
 *
 * @returns {void}
 */
function pathNavLoadAndShowTags() {
    if (!window.htmx) {
        return;
    }
    const params = new URLSearchParams(collectTabState());
    window.htmx.ajax("GET", `/partials/path-nav/tags?${params.toString()}`, {
        target: "#path-nav-tags-panel", swap: "innerHTML",
    });
}

/**
 * Show one title tag, from a tags-list row's own href.
 *
 * A tag is a lens and replaces the temporary filter. With Open Tags in All Libraries on it
 * first jumps to every library, as docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view
 * settings" states. Off, it narrows the current places, task results included. The href
 * names the rules and the preset and library that answer, so the apply reads them back.
 *
 * @param {string} href
 * @returns {boolean} true when the tag view was applied.
 */
function pathNavApplyTagFilter(href) {
    // The jump runs before the apply, never after. applyTempFilterFromUrl() ends in the
    // table fetch, which has to see the places the jump left.
    if (appState.tagsAllLibraries) {
        beginJump("all_libraries");
    }

    if (!applyTempFilterFromUrl(href, {lensOnly: true})) {
        return false;
    }

    const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    pathNavRenderCrumbs(pathInput?.value?.trim() || "");
    return true;
}

/**
 * Tint the tags button while the table is showing one title tag and nothing else.
 *
 * One rule, and that rule a title-tag rule. A temporary filter carrying a tag and
 * something besides is not a tag view, and a lit button there promises a scope the
 * table is not in.
 *
 * @returns {void}
 */
function pathNavUpdateTagsBtn() {
    const btn = document.getElementById("path-nav-tags-btn");
    if (!btn) {
        return;
    }
    const rules = getTempFilterRules();
    const isTagScope = rules.length === 1
        && String(/** @type {*} */ (rules[0])?.source || "") === "title"
        && String(/** @type {*} */ (rules[0])?.field || "") === "title_tags";
    btn.classList.toggle("path-nav-btn--is-tag-scoped", isTagScope);
}

/**
 * Mark the first visible unpinned tag for the group divider.
 * The divider disappears when a search leaves either group empty.
 *
 * @param {Element} body
 * @returns {void}
 */
function pathNavMarkPinGroupStart(body) {
    const rows = /** @type {HTMLElement[]} */ (Array.from(body.querySelectorAll("[data-pinned]")));
    const visible = rows.filter((row) => !row.hidden);
    const hasPinned = visible.some((row) => row.dataset.pinned === "1");
    let taken = false;
    rows.forEach((row) => {
        const startsGroup = !row.hidden && hasPinned && !taken && row.dataset.pinned === "0";
        if (startsGroup) {
            taken = true;
        }
        row.classList.toggle("path-nav-tag-row--group-start", startsGroup);
    });
}

/** @returns {void} */
function pathNavLoadAndShowTaskResults() {
    if (window.htmx) {
        window.htmx.ajax("GET", "/partials/task-results-list", {
            target: "#path-nav-task-results-panel", swap: "innerHTML",
        });
    }
}

/**
 * Enter (jobId > 0) or leave (jobId === 0) the media table's task-results view.
 * Writes the task_results control, updates the chip, and reloads the table via
 * the standard fetchTable() path (which builds the request + shareable URL from
 * the control registry).
 *
 * @param {number} jobId
 * @param {string} label
 * @returns {void}
 */
function pathNavApplyTaskResults(jobId, label) {
    // Opening a task's results is a jump whose results replace the folder and the library.
    if (jobId > 0) {
        beginJump("task_results");
    }
    const pageDescriptor = getDescriptor("page");
    if (pageDescriptor) {
        writeControlValue(pageDescriptor, "1");
    }
    const descriptor = getDescriptor("task_results");
    if (descriptor) {
        writeControlValue(descriptor, jobId > 0 ? String(jobId) : "");
    }

    // The chip is rendered from the control by taskResultsChips(); the job's display name
    // is not part of the control's value, so it rides along on the element.
    const control = /** @type {HTMLInputElement | null} */ (document.getElementById("task-result-job-id"));
    if (control) {
        control.dataset.taskLabel = jobId > 0 ? (label || "").trim() : "";
    }
    const taskContextDescriptor = getDescriptor("task_context_columns");
    if (taskContextDescriptor) {
        writeControlValue(taskContextDescriptor, "");
    }
    document.dispatchEvent(new CustomEvent("task-results-view-changed"));

    const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    pathNavRenderCrumbs(pathInput?.value?.trim() || "");
    fetchTable();
}

// Dropdown toggle logic.

/**
 * The four jump-list panels, each with the button that opens it.
 *
 * One list, because closing a panel, marking its button collapsed and returning
 * focus to that button are three things that must name the same pairs.
 *
 * @type {Record<string, string>}
 */
const PATH_NAV_DROPDOWN_TRIGGERS = {
    "path-nav-recent-paths-panel": "path-nav-recent-paths-btn",
    "path-nav-favorites-panel": "path-nav-favorites-btn",
    "path-nav-tags-panel": "path-nav-tags-btn",
    "path-nav-task-results-panel": "path-nav-task-results-btn",
};

/** @type {import("app/menu-controller").MenuHandle|null} */
let dropdownEscapeLayer = null;

/** The tallest a breadcrumb's folder list gets, which `.menu` sets in its stylesheet.
 * @type {number} */
const SUBFOLDER_LIST_MAX_HEIGHT = 320;

/** The function that stops each open list from following its control, by list id.
 * @type {Map<string, () => void>} */
const pathNavFollowing = new Map();

/**
 * Pins an open list of the bar to its control as a fixed layer held inside the window, and
 * keeps it there while it is open. The table's frame clips what hangs from the bar, and a
 * list's size changes when its rows arrive, so it is pinned again at every size.
 *
 * @param {HTMLElement} anchor
 * @param {HTMLElement} panel
 * @param {{end?: boolean, maxHeight?: number}} options
 * @returns {void}
 */
function pathNavFollow(anchor, panel, options) {
    pathNavStopFollowing(panel);
    pinPopoverToAnchor(anchor, panel, options);
    const stopTracking = trackAnchor(anchor, panel, options);
    const sizes = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(() => {
        if (!panel.hidden && anchor.isConnected) {
            pinPopoverToAnchor(anchor, panel, options);
        }
    });
    sizes?.observe(panel);
    pathNavFollowing.set(panel.id, () => {
        stopTracking();
        sizes?.disconnect();
    });
}

/**
 * @param {HTMLElement} panel
 * @returns {void}
 */
function pathNavStopFollowing(panel) {
    const stop = pathNavFollowing.get(panel.id);
    if (stop) {
        pathNavFollowing.delete(panel.id);
        stop();
        unpinPopover(panel);
    }
}

/**
 * Shows one dropdown under its button. The menu controller closes any other open menu and
 * closes this one on a click outside the button's wrap. Escape closes it and returns focus to
 * the button, so the detail panel and anything else behind the bar stay as they are.
 *
 * @param {HTMLElement} panel
 * @param {HTMLElement|null} btn
 * @returns {void}
 */
function pathNavShowDropdown(panel, btn) {
    panel.hidden = false;
    if (btn) {
        btn.setAttribute("aria-expanded", "true");
        pathNavFollow(btn, panel, {end: true});
    }
    dropdownEscapeLayer = openMenu({
        element: panel,
        anchor: btn?.parentElement ?? btn,
        dismiss: pathNavCloseAllDropdowns,
        returnFocus: btn,
    });
}

/** @returns {void} */
function pathNavCloseAllDropdowns() {
    dropdownEscapeLayer?.release();
    dropdownEscapeLayer = null;
    Object.entries(PATH_NAV_DROPDOWN_TRIGGERS).forEach(([panelId, btnId]) => {
        const panel = document.getElementById(panelId);
        if (panel) {
            panel.hidden = true;
            pathNavStopFollowing(panel);
        }
        const btn = document.getElementById(btnId);
        if (btn) {
            btn.setAttribute("aria-expanded", "false");
        }
    });
    // Remove the form-open class, so the favorites body is visible the next time the panel
    // opens.
    document.getElementById("path-nav-favorites-panel")?.classList.remove("path-nav-favorites-panel--form-open");
}

/**
 * @param {string} panelId
 * @param {string} btnId
 * @param {() => void} loadFn
 * @returns {void}
 */
function pathNavToggleDropdown(panelId, btnId, loadFn) {
    const panel = document.getElementById(panelId);
    const btn = document.getElementById(btnId);
    if (!panel || !btn) {
        return;
    }

    const isOpen = !panel.hidden;
    pathNavCloseAllDropdowns();
    if (!isOpen) {
        pathNavShowDropdown(panel, btn);
        loadFn();
    }
}

// Breadcrumb display.

/**
 * Builds the {path, label} chip objects from a full path string.
 * @param {string} path
 * @returns {Array<{path: string, label: string}>}
 */
function pathNavBuildChips(path) {
    const p = toForwardSlashes(String(path || "")).replace(/\/+$/, "");
    if (!p) {
        return [];
    }

    // Find the deepest library root that holds this path.
    let libRoot = "";
    for (const lib of _pathNavLibraryPaths) {
        const l = toForwardSlashes(String(lib || "")).replace(/\/+$/, "");
        if (!l) {
            continue;
        }
        if ((p === l || p.startsWith(l + "/")) && l.length > libRoot.length) {
            libRoot = l;
        }
    }

    /** @type {Array<{path: string, label: string}>} */
    const chips = [];
    if (libRoot) {
        chips.push({path: libRoot, label: libRoot});
        const rest = p.slice(libRoot.length).split("/").filter(Boolean);
        let cum = libRoot;
        for (const seg of rest) {
            cum += "/" + seg;
            chips.push({path: cum, label: seg});
        }
    } else {
        // With no matching library root, split by segment and let the first chip carry the
        // whole root: a share's host and share, a drive letter, or the first folder of a
        // POSIX path with its leading slash.
        const root = pathNavRootOf(p);
        const parts = p.slice(root.length).split("/").filter(Boolean);
        let cum = root;
        if (root) {
            chips.push({path: root, label: root});
        }
        parts.forEach((seg, i) => {
            cum += "/" + seg;
            chips.push({path: cum, label: i === 0 && !root ? cum : seg});
        });
    }
    return chips;
}

/**
 * Builds the chips for every active filter, such as a search or a preset.
 * @returns {Array<{label: string, clearAction: string}>}
 */
function pathNavFilterChips() {
    /** @type {import("app/filter-chips").FilterChip[]} */
    const chips = [];

    // The search query chip.
    const filterQ = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-q"));
    const q = String(filterQ?.value || "").trim();
    if (q) {
        chips.push({key: "Search: ", value: q, clearAction: "path-nav-clear-search"});
    }

    // The filter preset chip.
    const presetInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-preset-id"));
    const presetId = String(presetInput?.value || "").trim();
    if (presetId && presetId !== "__none__") {
        const preset = (appState.filterPresets || []).find((p) => String(/** @type {*} */ (p).id || "") === presetId);
        const chip = (preset?.name)
            ? {key: "Filter Preset: ", value: String(preset.name), clearAction: "path-nav-clear-preset"}
            : {key: "", value: "Filter active", clearAction: "path-nav-clear-preset"};
        chips.push(chip);
    }

    // The library chip, whose ids resolve to names through the combobox options.
    const libraryInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-library-ids"));
    if (libraryInput?.value && libraryInput.value !== "__all__") {
        const ids = libraryInput.value.split(",").map(function (s) {
            return s.trim();
        }).filter(function (s) {
            return s !== "";
        });
        let libraryChip = {key: "", value: "Library", clearAction: "path-nav-clear-library"};
        if (ids.length > 0) {
            const libNameMap = pathNavGetLibraryNameMap();
            libraryChip = ids.length === 1
                ? {key: "Library: ", value: (libNameMap[ids[0]] || ("#" + ids[0])), clearAction: "path-nav-clear-library"}
                : {key: "Libraries: ", value: ids.length + " selected", clearAction: "path-nav-clear-library"};
        }
        chips.push(libraryChip);
    }

    // The task-results scope is a filter like the ones above, so it sits in the chip row
    // rather than in the button cluster.
    chips.push(...taskResultsChips());

    // The temporary-filter chips, one per rule, each of them editable as well as clearable.
    chips.push(...tempFilterChips());

    // The Also Show mode, which shows the files around the matches of the filters above.
    chips.push(...additionalFilesChips());

    return chips;
}

/**
 * Reads the library combobox's data-combo JSON and returns the map from a library id to its
 * display name.
 * @returns {Record<string, string>}
 */
function pathNavGetLibraryNameMap() {
    /** @type {Record<string, string>} */
    const map = {};
    try {
        const comboEl = document.getElementById("library-preset-combo");
        if (comboEl) {
            const raw = comboEl.getAttribute("data-combo") || "{}";
            const cfg = JSON.parse(raw);
            const options = /** @type {Array<{value: string, label: string}>} */ (cfg.options || []);
            for (const opt of options) {
                if (opt.value && opt.value !== "__all__") {
                    map[opt.value] = opt.label;
                }
            }
        }
    } catch {
        // Fall back to the empty map.
    }
    return map;
}

/**
 * Keeps the global reset visible while any content filter is active, and labels it with how
 * many filters it will clear.
 *
 * The count says what the reset clears, which matters most where the chips are off screen:
 * with `path_nav.show_filter_chips` off the button sits beside an empty field and names
 * nothing. The count includes the path, because the reset clears that too.
 *
 * @param {string} path
 * @param {import("app/filter-chips").FilterChip[]} activeFilterChips
 * @returns {void}
 */
function pathNavUpdateClearAllButton(path, activeFilterChips) {
    const clearAllButton = document.getElementById("path-nav-clear-all");
    if (!clearAllButton) {
        return;
    }

    const count = activeFilterChips.length + (path.trim() === "" ? 0 : 1);
    clearAllButton.hidden = count === 0;

    const label = document.getElementById("path-nav-clear-all-label");
    if (label) {
        label.textContent = count > 1 ? `Clear Filters (${formatCount(count)})` : "Clear Filters";
    }
    clearAllButton.setAttribute(
        "data-tooltip",
        count > 1 ? `Clear all ${formatCount(count)} filters` : "Clear the active filter",
    );
}

/**
 * Renders the breadcrumb chips into #path-nav-crumbs.
 * @param {string} path
 * @returns {void}
 */
function pathNavRenderCrumbs(path) {
    const crumbs = document.getElementById("path-nav-crumbs");
    if (!crumbs) {
        return;
    }

    const chips = pathNavBuildChips(path);
    // path_nav.show_filter_chips hides the search, preset and library chips, because each of
    // those filters is visible in its own control and the chip is a convenience. A chip
    // marked `alwaysShow` has no control anywhere, as the temporary filter and the
    // task-results view do not, so its chip is the only sign the filter is active and the
    // only way to clear it, and it ignores the setting.
    const activeFilterChips = pathNavFilterChips();
    const filterChips = activeFilterChips.filter(
        (fc) => appState.showFilterChipsInPathBar || fc.alwaysShow === true,
    );
    pathNavUpdateClearAllButton(path, activeFilterChips);

    if (!chips.length && !filterChips.length) {
        // Empty the row as well as hiding it. Leaving the last render in place keeps a
        // cleared chip one pathNavEnterCrumbMode() away from reappearing.
        crumbs.innerHTML = "";
        pathNavExitCrumbMode();
        return;
    }

    /**
     * @param {string} s
     * @returns {string}
     */
    const esc = (s) => s.replace(/&/g, "&amp;").replace(/"/g, "&quot;").replace(/</g, "&lt;");
    // While a title is the place, its folder's crumb names the title and carries its icon. A
    // title whose name another title has is named by its folder, which the server says.
    const title = getTitlePlace();
    const titleCrumb = title !== null && title.name !== "" && chips.length > 0
        && normalizeServerPath(chips[chips.length - 1].path) === normalizeServerPath(title.path)
        ? chips.length - 1
        : -1;
    let html = "";
    if (chips.length > 0) {
        html += '<div class="path-nav-path-filter">';
        chips.forEach((chip, index) => {
            // A label and a tooltip follow the chosen path form, and data-path and
            // data-chip-path stay in server form, because a click navigates to them and the
            // subfolder lookup queries them.
            const chipLabel = displayPath(chip.label);
            const isTitle = index === titleCrumb;
            const labelHtml = isTitle ? `${iconHtml("title")}${nameHtml(title?.label || title?.name || "")}` : pathHtml(chipLabel);
            const tooltip = isTitle ? `Title: ${isolate(title?.name || "")} in ${isolatePath(displayPath(chip.path))}` : `Go to ${isolatePath(displayPath(chip.path))}`;
            html += `<div class="path-nav-chip${isTitle ? " path-nav-chip--title" : ""}" data-chip-path="${esc(chip.path)}"${isTitle ? " data-title-crumb" : ""}>`;
            // A real <button> rather than a <span data-action>, because the breadcrumb is the
            // way up the tree and a span cannot be reached by Tab.
            html += `<button type="button" class="path-nav-chip-label" data-action="path-nav-go" data-path="${esc(chip.path)}" data-tooltip="${esc(tooltip)}">${labelHtml}</button>`;
            // The chevron is always rendered and starts hidden, and the subfolder check
            // reveals it.
            html += `<button type="button" class="path-nav-chip-sep" hidden data-action="path-nav-open-subfolders" data-path="${esc(chip.path)}" data-tooltip="Browse subfolders" aria-label="Browse subfolders of ${esc(chipLabel)}">${iconHtml("submenu-arrow")}</button>`;
            html += "</div>";
        });
        html += '<button type="button" class="path-nav-clear-path" data-action="path-nav-clear-path"'
            + ' data-tooltip="Clear path filter" aria-label="Clear path filter">'
            + iconHtml("remove-item") + "</button>";
        html += "</div>";
    }

    filterChips.forEach((fc) => {
        html += buildFilterChipHtml(fc);
    });

    crumbs.innerHTML = html;
    pathNavEnterCrumbMode();

    // Reveal the chevron buttons of the chips that have subfolders.
    const chipPaths = chips.map(c => c.path);
    if (chipPaths.length > 0) {
        void pathNavCheckSubfolders(chipPaths);
    }
}

/**
 * Whether each folder the path bar has asked about holds a subfolder, or the request that will
 * say so while it is on its way, by the folder's server path, for as long as the page is open.
 * The path bar is drawn when a click goes and again when its page arrives, so a folder is asked
 * about once rather than at every drawing, and a library folder of many titles is asked about
 * once rather than at every click inside it. {@see pathNavGoTo()} forgets the answer of the
 * folder a person opens, so a folder that changed on disk is asked about again then.
 * @type {Map<string, Promise<boolean>>}
 */
const subfolderAnswers = new Map();

/**
 * Reveals the hidden chevron button of each breadcrumb path that has subfolders, asking in one
 * request about the paths no earlier drawing asked about.
 * @param {string[]} paths
 * @returns {Promise<void>}
 */
async function pathNavCheckSubfolders(paths) {
    const unasked = [...new Set(paths)].filter((p) => !subfolderAnswers.has(p));
    if (unasked.length > 0) {
        const params = new URLSearchParams();
        unasked.forEach(p => params.append("paths[]", p));
        const request = pathNavFetch(`/ui/path-nav/check-subfolders?${params.toString()}`).then((data) => {
            if (!data?.ok || !data?.data) {
                // A failed request leaves no answer, so the next drawing asks again.
                unasked.forEach((p) => subfolderAnswers.delete(p));
                return /** @type {Record<string, boolean>} */ ({});
            }
            return /** @type {Record<string, boolean>} */ (data.data);
        });
        unasked.forEach((p) => subfolderAnswers.set(p, request.then((answers) => answers[p] === true)));
    }
    const answers = await Promise.all(paths.map(async (p) => [p, await (subfolderAnswers.get(p) ?? false)]));
    const crumbs = document.getElementById("path-nav-crumbs");
    if (!crumbs) {
        return;
    }
    const hasSubfolders = new Map(answers);
    crumbs.querySelectorAll('[data-action="path-nav-open-subfolders"]').forEach((btn) => {
        const el = /** @type {HTMLElement} */ (btn);
        if (hasSubfolders.get(el.dataset.path || "") === true) {
            el.hidden = false;
        }
    });
}

/** @returns {void} */
function pathNavEnterCrumbMode() {
    const wrap = document.getElementById("path-nav-input-wrap");
    const crumbs = document.getElementById("path-nav-crumbs");
    if (!wrap || !crumbs) {
        return;
    }
    wrap.classList.add("is-crumb-mode");
    crumbs.hidden = false;
}

/** @returns {void} */
function pathNavExitCrumbMode() {
    const wrap = document.getElementById("path-nav-input-wrap");
    const crumbs = document.getElementById("path-nav-crumbs");
    if (!wrap || !crumbs) {
        return;
    }
    wrap.classList.remove("is-crumb-mode");
    crumbs.hidden = true;
}

/** Switches to text edit mode, which a click on the crumbs area or on empty space does.
 * @returns {void} */
function pathNavEnterEditMode() {
    pathNavExitCrumbMode();
    pathNavCloseSubfolderPanel();
    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    if (input) {
        input.focus();
        input.select();
    }
}

/** @type {import("app/menu-controller").MenuHandle|null} */
let subfolderEscapeLayer = null;

/** @returns {void} */
function pathNavCloseSubfolderPanel() {
    subfolderEscapeLayer?.release();
    subfolderEscapeLayer = null;
    const panel = document.getElementById("path-nav-subfolder-panel");
    if (panel) {
        panel.hidden = true;
        pathNavStopFollowing(panel);
        panel.dataset.openPath = "";
    }
}

/**
 * Clears the path filter alone. Every other active filter stays.
 *
 * @returns {void}
 */
function pathNavClearPath() {
    clearTitlePlace();
    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    if (input) {
        input.value = "";
    }

    pathNavPushStack("");
    pathNavUpdateStackButtons();
    pathNavRenderCrumbs("");
    pathNavCloseSubfolderPanel();
    submitFilters();
}

// Initialization.

/**
 * Marks a path group or filter chip `is-clearing` while its clear button is under the pointer
 * or shows keyboard focus, which paints the group red so what the click removes is visible.
 * A move between the button and its icon changes nothing.
 * @param {Event} event
 */
function markClearTarget(event) {
    const button = event.target instanceof Element ? event.target.closest(".path-nav-clear-path, .path-nav-chip-clear-filter") : null;
    if (!button) {
        return;
    }
    const related = /** @type {MouseEvent | FocusEvent} */ (event).relatedTarget;
    if (related instanceof Node && button.contains(related)) {
        return;
    }
    const hovered = event.type === "pointerover" || (event.type !== "pointerout" && button.matches(":hover"));
    const focused = event.type !== "focusout" && button.matches(":focus-visible");
    button.closest(".path-nav-path-filter, .path-nav-chip--filter")?.classList.toggle("is-clearing", hovered || focused);
}

/** @returns {void} */
function initPathNavBar() {
    const bar = document.getElementById("path-nav-bar");
    if (!bar) {
        return;
    }

    const actions = /** @type {HTMLElement | null} */ (bar.querySelector(".path-nav-actions"));
    if (actions) {
        registerPathListHost(actions, {
            mode: "navigate",
            currentPath: () => /** @type {HTMLInputElement | null} */ (dom.pathNavInput())?.value || "",
            choose(path) {
                pathNavCloseAllDropdowns();
                pathNavCloseSubfolderPanel();
                pathNavJumpTo(path);
            },
            showList(list) {
                pathNavCloseAllDropdowns();
                const panel = list === "favorites" ? dom.pathNavFavoritesPanel() : dom.pathNavRecentPathsPanel();
                const button = list === "favorites" ? dom.pathNavFavoritesBtn() : dom.pathNavRecentPathsBtn();
                if (panel) {
                    pathNavShowDropdown(panel, button);
                }
                return panel;
            },
            onFormToggle(panel, open) {
                panel.classList.toggle("path-nav-favorites-panel--form-open", open);
            },
            tabState: collectTabState,
        });
    }
    bar.addEventListener("jump-list:filtered", (event) => {
        const body = event.target instanceof Element ? event.target.querySelector("[data-jump-list-body]") : null;
        if (body) {
            pathNavMarkPinGroupStart(body);
        }
    });

    // Load the library paths that bound a typed path.
    try {
        _pathNavLibraryPaths = JSON.parse(bar.dataset.libraryPaths || "[]");
    } catch {
        _pathNavLibraryPaths = [];
    }

    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    const clearAllBtn = document.getElementById("path-nav-clear-all");
    const editPathBtn = document.getElementById("path-nav-edit-path");
    const crumbs = document.getElementById("path-nav-crumbs");

    // The stack starts with the place the page opened on, so Back returns to every library too.
    // The crumbs are always rendered, so the filter, search and library chips appear even with
    // no path in the URL.
    const initialPath = input ? input.value.trim() : "";
    pathNavPushStack(initialPath);
    window.addEventListener("popstate", () => {
        _pathNavHistoryStep = true;
    });
    pathNavRenderCrumbs(initialPath);
    pathNavUpdateStackButtons();

    // In the crumbs area, clicking empty space rather than a chip enters edit mode.
    if (crumbs) {
        crumbs.addEventListener("click", (e) => {
            // A click on a chip action does not enter edit mode.
            if (e.target instanceof Element && e.target.closest("[data-action]")) {
                return;
            }
            pathNavEnterEditMode();
        });
    }

    // In the input, Enter commits the path.
    if (input) {
        input.addEventListener("keydown", (e) => {
            if (e.key === "Enter") {
                e.preventDefault();
                const newPath = input.value.trim();
                if (newPath !== _inputValueOnFocus) {
                    pathNavJumpTo(newPath);
                } else {
                    pathNavGoTo(newPath, true);
                }
            }
        });

        input.addEventListener("input", () => {
            pathNavUpdateStackButtons();
        });
        // A blur commits a changed value, and restores the crumbs whenever a path is set.
        let _inputValueOnFocus = "";
        // While the field is being edited it is a layer: Escape restores the crumbs when there
        // is a path, leaves the field, and closes the bar's dropdowns.
        /** @type {import("app/escape-layers").EscapeLayer|null} */
        let editEscapeLayer = null;
        input.addEventListener("focus", () => {
            _inputValueOnFocus = input.value;
            appState._pathNavSkipNextBlur = false;
            editEscapeLayer = pushLayer({
                element: input,
                dismiss: () => {
                    const current = input.value.trim();
                    if (current) {
                        pathNavRenderCrumbs(current);
                    }
                    input.blur();
                    pathNavCloseAllDropdowns();
                },
            });
        });
        input.addEventListener("blur", () => {
            editEscapeLayer?.release();
            editEscapeLayer = null;
            if (appState._pathNavSkipNextBlur) {
                appState._pathNavSkipNextBlur = false;
                _inputValueOnFocus = input.value;
                return;
            }
            window.setTimeout(() => {
                if (input.value !== _inputValueOnFocus) {
                    pathNavJumpTo(input.value.trim());
                } else {
                    // Rerender the crumbs even where the value did not change, because that
                    // restores the filter, search and library chips for an empty path.
                    pathNavRenderCrumbs(input.value.trim());
                }
            }, 150); // slight delay so dropdown item clicks register first
        });
    }

    // The field's leading icon is also the way into edit mode. Clicking the empty part of the
    // crumb row does that too, and the text input is display:none in crumb mode, so without a
    // real button here the path field has no keyboard entry point.
    if (editPathBtn) {
        editPathBtn.addEventListener("click", (e) => {
            e.stopPropagation();
            pathNavEnterEditMode();
        });
    }

    if (clearAllBtn) {
        clearAllBtn.addEventListener("click", clearAllFiltersAndSubmit);
    }

    if (bar.dataset.filterResetBound !== "1") {
        bar.dataset.filterResetBound = "1";
        document.addEventListener("media-filters-cleared", () => {
            pathNavRenderCrumbs("");
            pathNavUpdateStackButtons();
        });
    }

    const backBtn = /** @type {HTMLButtonElement | null} */ (document.getElementById("path-nav-back"));
    const fwdBtn = /** @type {HTMLButtonElement | null} */ (document.getElementById("path-nav-forward"));
    const upBtn = /** @type {HTMLButtonElement | null} */ (document.getElementById("path-nav-up"));
    const refreshBtn = document.getElementById("path-nav-refresh");
    const scanBtn = /** @type {HTMLElement | null} */ (document.getElementById("path-nav-scan-btn"));

    if (backBtn) {
        backBtn.addEventListener("click", () => pathNavBack());
    }
    if (fwdBtn) {
        fwdBtn.addEventListener("click", () => pathNavForward());
    }
    if (upBtn) {
        upBtn.addEventListener("click", () => pathNavUp());
    }
    if (refreshBtn) {
        refreshBtn.addEventListener("click", () => {
            appState._nextTableFetchReason = "refresh";
            fetchTable();
        });
    }

    // The scan menu for the current path, scoped to the nav bar's path. Purge is not offered
    // here, because it belongs to the libraries settings.
    if (scanBtn) {
        /** @type {HTMLElement} */
        const _scanBtn = scanBtn;
        /** @type {() => void} */
        let _stopScanFallback = () => {
        };

        /**
         * @param {boolean} scanning
         * @returns {void}
         */
        function _setScanBtnState(scanning) {
            _scanBtn.dataset.scanning = scanning ? "1" : "";
            const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
            getCombobox("path-nav-scan-combo")?.setDisabled(scanning || (pathInput?.value?.trim() === ""));
            const icon = _scanBtn.querySelector(".combobox-icon");
            if (icon) {
                icon.classList.toggle("fa-spin", scanning);
            }
        }

        // mercure.js dispatches `scan-state-changed` whenever a scan-family job changes
        // status, and the state is rechecked with one fetch per pushed event, so nothing
        // polls while Mercure is live.
        document.body.addEventListener("scan-state-changed", () => {
            void isLibraryScanActive().then(_setScanBtnState);
        });
        // A push sent while live updates were down reached nobody, so the state is read once more.
        document.body.addEventListener("live-updates-opened", () => {
            void isLibraryScanActive().then(_setScanBtnState);
        });

        const scanCombo = createComboBox({
            container: _scanBtn,
            options: pathNavScanOptions(input?.value?.trim() || ""),
            selectedValue: "",
            icon: iconClasses("scan-and-update"),
            placeholder: "",
            ariaLabel: "Scans for this path",
            closeOnSelect: true,
            checkmark: false,
            className: "combobox--icon-menu combobox--icon-menu-nav combobox--sm",
            registryId: "path-nav-scan-combo",
            onChange: (value) => {
                void (async () => {
                    const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
                    const path = pathInput?.value?.trim() || "";
                    if (path === "") {
                        scanCombo.setValue("", true);
                        return;
                    }
                    // The request runs as a task of its own, which is no scan, so the button
                    // is not held busy for it.
                    if (value === ASK_CONNECTIONS_ACTION) {
                        scanCombo.setValue("", true);
                        await askConnectionsToRescan({path});
                        return;
                    }
                    if (value === "deep-scan-and-update" && !await confirmScanAction(value, "this folder")) {
                        scanCombo.setValue("", true);
                        return;
                    }

                    _setScanBtnState(true);
                    requestJson("/ui/media/scan-path", {form: {path, scan_gates: String(value)}}).then(result => {
                        if (!result.ok) {
                            toast.error(result.message);
                            return null;
                        }
                        return result.data;
                    })
                        .then(json => {
                            if (json?.ok) {
                                _stopScanFallback();
                                // Mercure drives the button back to idle through
                                // scan-state-changed, and installScanFallbackPoll is the
                                // slow fallback for the stretches where the connection is
                                // not delivering, which does nothing otherwise.
                                _stopScanFallback = installScanFallbackPoll(_setScanBtnState);
                                const sidebarScan = document.getElementById("sidebar-scan-activity");
                                if (sidebarScan && window.htmx) {
                                    window.htmx.trigger(sidebarScan, "refresh");
                                }
                            } else {
                                _stopScanFallback();
                                _setScanBtnState(false);
                            }
                        }).catch(() => {
                        _stopScanFallback();
                        _setScanBtnState(false);
                    });

                    scanCombo.setValue("", true);
                })();
            },
        });
        // createComboBox's `disabled` option is captured once and never reread, and
        // setDisabled() is the only call that keeps the open guard in step, so the initial
        // state goes through it rather than through the config.
        scanCombo.setDisabled((input?.value?.trim() || "") === "");
    }

    // The chips of the path bar and of the table's no-matches overlay share the clear buttons.
    for (const type of ["pointerover", "pointerout", "focusin", "focusout"]) {
        document.addEventListener(type, markClearTarget);
    }

    // Every click inside a dropdown panel is delegated from the document.
    document.addEventListener("click", (e) => {
        if (!(e.target instanceof Node)) {
            return;
        }

        // The task and live-update flow replaces a path-navigation control while it
        // reconciles converted files, so the dropdown triggers are delegated from the
        // document and a button that was just swapped in keeps its binding.
        const trigger = e.target instanceof Element
            ? e.target.closest("#path-nav-recent-paths-btn, #path-nav-favorites-btn, #path-nav-tags-btn, #path-nav-task-results-btn")
            : null;
        if (trigger?.id === "path-nav-recent-paths-btn") {
            dismissContextMenu();
            pathNavToggleDropdown("path-nav-recent-paths-panel", trigger.id, pathNavLoadAndShowRecentPaths);
            return;
        }
        if (trigger?.id === "path-nav-favorites-btn") {
            dismissContextMenu();
            pathNavToggleDropdown("path-nav-favorites-panel", trigger.id, pathNavLoadAndShowFavorites);
            return;
        }
        if (trigger?.id === "path-nav-tags-btn") {
            dismissContextMenu();
            pathNavToggleDropdown("path-nav-tags-panel", trigger.id, pathNavLoadAndShowTags);
            return;
        }
        if (trigger?.id === "path-nav-task-results-btn") {
            dismissContextMenu();
            pathNavToggleDropdown("path-nav-task-results-panel", trigger.id, pathNavLoadAndShowTaskResults);
            return;
        }

        if (e.target instanceof Element && e.target.closest(".icon-picker-panel")) {
            return;
        }

        // The shared path-list handler owns these clicks, including opening a different popover.
        if (e.target instanceof Element && bar.contains(e.target) && e.target.closest("[data-path-list]")) {
            return;
        }

        const targetEl = e.target instanceof Element ? e.target : null;

        // Every jump-list row is an <a href> carrying the destination the in-page apply
        // produces, so a modified click belongs to the browser. A middle click never reaches
        // this listener, because it fires auxclick rather than click, which is why the rows
        // are links rather than buttons.
        const jumpRowLink = targetEl?.closest(
            'a[data-action="path-nav-go"], a[data-path-list-choose], a[data-action="path-nav-tag-go"], a[data-action="task-results-open"]',
        ) || null;
        if (jumpRowLink && (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0)) {
            return;
        }

        // Pin or unpin a tag. It is checked before the row link below, so the pin never
        // applies the filter it sits on, and it is a sibling of that link rather than a
        // child, so there is no navigation to prevent.
        const pinBtn = targetEl?.closest('[data-action="path-nav-toggle-tag-pin"]') || null;
        if (pinBtn instanceof Element) {
            e.stopPropagation();
            const tagKey = (/** @type {HTMLElement} */ (pinBtn)).dataset.tagKey || "";
            if (tagKey !== "" && window.htmx) {
                // A pin decides the row order, so the server sends the rendered list back
                // rather than a status this would sort again. The tab state travels with it,
                // because the rows coming back carry hrefs.
                window.htmx.ajax("POST", "/partials/path-nav/tags/pin", {
                    target: "#path-nav-tags-panel",
                    swap: "innerHTML",
                    values: {
                        ...collectTabState(),
                        tag_key: tagKey,
                        _csrf: csrfToken(),
                    },
                });
            }
            return;
        }

        // Show one tag. Clicking the same tag again does not turn it off, and the chip's
        // clear button in the scope field is the undo.
        const tagItem = targetEl?.closest('a[data-action="path-nav-tag-go"]') || null;
        if (tagItem instanceof Element) {
            e.preventDefault();
            pathNavCloseAllDropdowns();
            pathNavApplyTagFilter((/** @type {HTMLAnchorElement} */ (tagItem)).href);
            return;
        }

        // Open a task-results job in the media table's results view.
        const taskResultsItem = targetEl?.closest('[data-action="task-results-open"]') || null;
        if (taskResultsItem instanceof Element) {
            e.preventDefault();
            e.stopPropagation();
            pathNavCloseAllDropdowns();
            const el = /** @type {HTMLElement} */ (taskResultsItem);
            const jobId = parseInt(el.dataset.jobId || "0", 10);
            const label = el.dataset.label || "";
            if (jobId > 0) {
                pathNavApplyTaskResults(jobId, label);
            }
            return;
        }

        // Follow a breadcrumb label in place.
        const goItem = targetEl?.closest('[data-action="path-nav-go"]') || null;
        if (goItem instanceof Element) {
            e.preventDefault();
            pathNavCloseAllDropdowns();
            pathNavCloseSubfolderPanel();
            pathNavGoTo((/** @type {HTMLElement} */ (goItem)).dataset.path || "", true);
            return;
        }

        // Open the subfolder dropdown from a breadcrumb chevron.
        const sepBtn = targetEl?.closest('[data-action="path-nav-open-subfolders"]') || null;
        if (sepBtn instanceof Element) {
            e.stopPropagation();
            const folderPath = (/** @type {HTMLElement} */ (sepBtn)).dataset.path || "";
            const panel = document.getElementById("path-nav-subfolder-panel");
            if (!panel) {
                return;
            }

            // The panel closes when it is already showing this path.
            if (!panel.hidden && panel.dataset.openPath === folderPath) {
                pathNavCloseSubfolderPanel();
                return;
            }

            panel.dataset.openPath = folderPath;
            panel.innerHTML = loadingStateHtml();
            panel.hidden = false;
            pathNavFollow(/** @type {HTMLElement} */ (sepBtn), panel, {maxHeight: SUBFOLDER_LIST_MAX_HEIGHT});
            // The menu controller closes any other open menu and closes the folder list on a
            // click outside it and every chevron, since another chevron moves it. Escape
            // closes it and returns focus to its chevron.
            subfolderEscapeLayer = openMenu({
                element: panel,
                anchor: sepBtn,
                isInside: (node) => node instanceof Element && node.closest('[data-action="path-nav-open-subfolders"]') !== null,
                dismiss: pathNavCloseSubfolderPanel,
                returnFocus: /** @type {HTMLElement} */ (sepBtn),
            });

            if (window.htmx) {
                window.htmx.ajax("GET", `/partials/path-nav/subfolders?path=${encodeURIComponent(folderPath)}`, {
                    target: "#path-nav-subfolder-panel", swap: "innerHTML",
                });
            }
            return;
        }

        // Clear the complete breadcrumb path while retaining every other filter.
        if (targetEl?.closest('[data-action="path-nav-clear-path"]')) {
            e.stopPropagation();
            pathNavClearPath();
            return;
        }

        // Clear the search chip.
        if (targetEl?.closest('[data-action="path-nav-clear-search"]')) {
            e.stopPropagation();
            const topSearch = /** @type {HTMLInputElement | null} */ (document.getElementById("top-search"));
            if (topSearch) {
                topSearch.value = "";
            }
            const filterQ = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-q"));
            if (filterQ) {
                filterQ.value = "";
            }
            // Remove the chip from the crumbs at once.
            const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
            const currentPath = pathInput?.value?.trim() || "";
            pathNavRenderCrumbs(currentPath);
            submitFilters();
            return;
        }

        // Clear the filter preset chip.
        if (targetEl?.closest('[data-action="path-nav-clear-preset"]')) {
            e.stopPropagation();
            // Clearing the chip shows every file.
            const defaultPresetId = SHOW_ALL_FILTER_PRESET_ID;
            appState.currentFilterPresetId = defaultPresetId;
            // Update #preset-id before renderFilterPresetSelect, so it reads the new value.
            const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("preset-id"));
            if (presetIdInput) {
                presetIdInput.value = defaultPresetId;
            }
            // renderFilterPresetSelect repaints the dropdown.
            renderFilterPresetSelect();
            // Sync the filter-preset-id hidden input too, so the chip reads the new value.
            const hiddenPreset = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-preset-id"));
            if (hiddenPreset) {
                hiddenPreset.value = defaultPresetId;
            }
            applyFilterPresetAdditionalFiles(defaultPresetId);
            // Remove the chip from the crumbs at once.
            const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
            const currentPath = pathInput?.value?.trim() || "";
            pathNavRenderCrumbs(currentPath);
            submitFilters();
            return;
        }

        // Clear the library chip.
        if (targetEl?.closest('[data-action="path-nav-clear-library"]')) {
            e.stopPropagation();
            const libraryInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-library-ids"));
            if (libraryInput) {
                libraryInput.value = "";
                renderLibraryPresetSelect();
                updateLibraryScopeWarning();
            }
            const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
            const currentPath = pathInput?.value?.trim() || "";
            pathNavRenderCrumbs(currentPath);
            submitFilters();
            return;
        }

        // Leave the task-results view. pathNavApplyTaskResults() repaints the crumbs and
        // reloads the table itself.
        if (targetEl?.closest(`[data-action="${TASK_RESULTS_CLEAR_ACTION}"]`)) {
            e.stopPropagation();
            pathNavApplyTaskResults(0, "");
            return;
        }

        // Clear the temporary filter. clearTempFilter() submits, so unlike the chips above
        // this needs only the crumb repaint.
        if (targetEl?.closest(`[data-action="${TEMP_FILTER_CLEAR_ACTION}"]`)) {
            e.stopPropagation();
            clearTempFilter();
            const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
            pathNavRenderCrumbs(pathInput?.value?.trim() || "");
            return;
        }

        // Return the Also Show mode to Matching files.
        if (targetEl?.closest(`[data-action="${ADDITIONAL_FILES_CLEAR_ACTION}"]`)) {
            e.stopPropagation();
            setAdditionalFiles("");
            const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
            pathNavRenderCrumbs(pathInput?.value?.trim() || "");
            submitFilters();
            return;
        }

        // Edit the temporary filter, which opens the filter builder seeded with its rules.
        // Nothing is repainted, because the filter is unchanged until Apply.
        if (targetEl?.closest(`[data-action="${TEMP_FILTER_EDIT_ACTION}"]`)) {
            e.stopPropagation();
            editTempFilter();
            return;
        }

    });
}

/**
 * Pushes the current path onto the stack after a table navigation.
 *
 * The table fetch's success path calls it, so back and forward stay in step.
 * @returns {void}
 */
function pathNavOnNavigated() {
    const pathNavInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    const path = pathNavInput ? pathNavInput.value.trim() : "";
    const historyStep = _pathNavHistoryStep;
    _pathNavHistoryStep = false;
    if (historyStep && path !== _pathNavStack[_pathNavStackPos] && path === _pathNavStack[_pathNavStackPos - 1]) {
        _pathNavStackPos--;
    } else if (historyStep && path !== _pathNavStack[_pathNavStackPos] && path === _pathNavStack[_pathNavStackPos + 1]) {
        _pathNavStackPos++;
    } else if (path) {
        pathNavPushStack(path);
    }
    pathNavUpdateStackButtons();
    syncFavoriteTriggers();
    pathNavUpdateTagsBtn();
    // Refresh the crumbs, so the filter chips show even with an empty path.
    pathNavRenderCrumbs(path);
}

export {
    initPathNavBar,
    pathNavBack,
    pathNavEnterTitle,
    pathNavBuildChips,
    pathNavClearPath,
    pathNavCloseAllDropdowns,
    pathNavCloseSubfolderPanel,
    pathNavEnterCrumbMode,
    pathNavEnterEditMode,
    pathNavExitCrumbMode,
    pathNavFetch,
    pathNavFilterChips,
    pathNavForward,
    pathNavGoTo,
    pathNavIsAllowed,
    pathNavJumpTo,
    pathNavOpenTitle,
    pathNavApplyTagFilter,
    pathNavLoadAndShowFavorites,
    pathNavLoadAndShowRecentPaths,
    pathNavLoadAndShowTags,
    pathNavOnNavigated,
    pathNavParentPath,
    pathNavPushStack,
    pathNavRecordRecentPath,
    pathNavRenderCrumbs,
    pathNavToggleDropdown,
    pathNavUp,
    pathNavUpdateStackButtons,
    pathNavUpdateTagsBtn,
};
