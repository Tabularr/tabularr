/**
 * The live tail viewer on the Logs settings page.
 *
 * The file table and its Refresh button are plain HTMX. This module owns the one thing HTMX
 * cannot express, which is an offset-based follow of a growing file. It keeps the file
 * choice, the download link and the level list, and `app/log-pane` draws and filters the
 * lines.
 *
 * The shared log follower polls only while Follow is on and the tab is visible.
 * It stops on a 404 and backs off on errors. Log tails are a documented exception to
 * Mercure updates because publishing each append feeds back into publisher failure logs.
 *
 * The server hands back raw text plus offsets, which App\Core\Logging\LogTailReader produces.
 * Splitting, level detection and coloring happen in the browser, so a filter change costs no
 * round trip.
 */

import {requestJson} from "app/json-request";
import {NOT_REACHED} from "app/core";
import {dom} from "app/dom";
import {iconClasses} from "app/icons";
import {getCombobox} from "app/combobox";
import {closeModal, openModal, wireModalBackdropClose} from "app/settings-editor-core";

import {createLogFollower} from "app/log-tail";
import {parseLines} from "app/log-lines";
import {createLogPane} from "app/log-pane";

/**
 * Wires up the viewer.
 *
 * Calling it on a page without one is safe. The log directory may be unconfigured, and the
 * view then renders a notice and no viewer.
 */
export function initLogsPage() {
    const viewer = dom.logsViewer();
    if (!(viewer instanceof HTMLElement)) {
        return;
    }

    const tailUrl = viewer.dataset.tailUrl || "/ui/logs/tail";
    const downloadUrl = viewer.dataset.downloadUrl || "/ui/logs/download";
    const stateUrl = viewer.dataset.stateUrl || "/ui/logs/state";

    const state = {
        file: viewer.dataset.defaultFile || "",
        carry: "",
        prevLevel: "INFO",
        following: true,
    };

    const fileCombo = getCombobox("logs-file-combo");
    const levelCombo = getCombobox("logs-level-combo");
    const textFilter = dom.logsTextFilter();
    const followToggle = dom.logsFollowToggle();
    const downloadLink = dom.logsDownloadCurrent();
    const jumpBottom = dom.logsJumpBottom();
    const viewerModal = dom.logsViewerModal();
    const openViewerButton = dom.logsOpenViewer();
    const closeViewerButton = dom.logsCloseViewer();
    const view = createLogPane(viewer, {jump: jumpBottom instanceof HTMLElement ? jumpBottom : null});

    function isViewerOpen() {
        return viewerModal instanceof HTMLElement && viewerModal.isConnected && !viewerModal.hidden;
    }

    /** Hands the view the filter inputs, read again each time so no state duplicates the DOM. */
    function reapplyFilters() {
        view.setFilters({
            min: String(levelCombo?.getValue() || "DEBUG"),
            needle: textFilter instanceof HTMLInputElement ? textFilter.value : "",
        });
    }

    function resetViewer(resetSource = true) {
        view.clear();
        state.carry = "";
        state.prevLevel = "INFO";
        if (resetSource) {
            follower.reset();
        }
    }

    /** @param {boolean} following */
    function renderFollowToggle(following) {
        if (!(followToggle instanceof HTMLElement)) {
            return;
        }
        followToggle.replaceChildren();
        const icon = document.createElement("i");
        icon.className = following ? iconClasses("transport-pause") : iconClasses("transport-play");
        icon.setAttribute("aria-hidden", "true");
        followToggle.appendChild(icon);
        followToggle.appendChild(document.createTextNode(following ? " Pause Updates" : " Resume Updates"));
    }

    /** @param {boolean} following */
    function setFollowing(following) {
        state.following = following;
        if (!following) {
            follower.cancel();
        }
        renderFollowToggle(following);
        if (following && isViewerOpen()) {
            view.jumpToEnd();
            void tick();
        }
    }

    /** @param {string} name */
    function selectFile(name) {
        if (name === "" || name === state.file) {
            return;
        }
        state.file = name;
        if (fileCombo && fileCombo.getValue() !== name) {
            fileCombo.setValue(name, true);
        }
        syncDownloadHref();
        resetViewer();
        void tick();
    }

    function syncDownloadHref() {
        if (downloadLink instanceof HTMLAnchorElement) {
            downloadLink.href = `${downloadUrl}?file=${encodeURIComponent(state.file)}`;
        }
    }

    const follower = createLogFollower({
        url: (offset, identity) => `${tailUrl}?file=${encodeURIComponent(state.file)}&offset=${offset}&identity=${encodeURIComponent(identity)}`,
        active: () => state.following && isViewerOpen() && state.file !== "",
        chunk: (data) => {
            if (data.reset) {
                resetViewer(false);
                view.notice("Log file rotated. This is the current tail.");
            }
            const parsed = parseLines(data.chunk || "", state.carry, state.prevLevel);
            state.carry = parsed.carry;
            state.prevLevel = parsed.prevLevel;
            view.append(parsed.lines);
        },
        missing: () => {
            setFollowingSilently(false);
            view.notice("This log file is no longer available (rotated or removed).");
        },
        error: (error) => {
            console.error("[settings-logs] tail poll failed:", error);
            view.notice(error instanceof Error ? error.message : NOT_REACHED);
        },
    });

    function tick() {
        return follower.tick();
    }

    /** Stops following without the re-tick setFollowing() does. */
    function setFollowingSilently(following) {
        state.following = following;
        if (!following) {
            follower.cancel();
        }
        renderFollowToggle(following);
    }

    /**
     * Reads what the two dropdowns should offer and applies it to the live comboboxes.
     *
     * Both lists describe state outside this page, which is the log directory's contents and
     * the `minimum_log_level` setting, so a file or a threshold that changed since first
     * paint has to reach them without a page reload. The Refresh button and every opening of
     * the viewer come through here.
     *
     * The instances are updated in place rather than rendered again, because replacing the
     * combobox markup drops the change subscriptions wired below and the filter with them. A
     * failure is logged and otherwise silent, so the toolbar keeps the options it has, which
     * are merely old, and the viewer stays usable.
     */
    async function refreshToolbar() {
        const response = await requestJson(stateUrl, {headers: {Accept: "application/json"}});
        try {
            if (!response.ok) {
                throw new Error(response.message);
            }
            const data = response.data?.data;
            if (!data) {
                throw new Error("state returned no data");
            }

            if (fileCombo && Array.isArray(data.files)) {
                // Keep the file being watched while it is still there, and otherwise fall
                // back to the server's default, rather than leave a selection that cannot
                // tail.
                const names = data.files.map((option) => String(option.value));
                const keep = names.includes(state.file) ? state.file : String(data.defaultFile || "");
                fileCombo.setOptions(data.files, keep);
                if (keep !== state.file) {
                    selectFile(keep);
                }
            }

            if (levelCombo && Array.isArray(data.levels)) {
                // A floor that has risen strands the selection on a level nothing is written
                // at any more, so the selection moves up to the new floor.
                const current = String(levelCombo.getValue() || "");
                const stillSelectable = data.levels.some(
                    (option) => String(option.value) === current && !option.disabled,
                );
                levelCombo.setOptions(
                    data.levels,
                    stillSelectable ? current : String(data.defaultLevel || "DEBUG"),
                );
                // setOptions() does not notify subscribers, so re-filter what is on screen.
                reapplyFilters();
            }
        } catch (e) {
            console.error("[settings-logs] toolbar refresh failed:", e);
            view.notice(e instanceof Error ? e.message : NOT_REACHED);
        }
    }

    // Listeners.
    fileCombo?.subscribe((value) => selectFile(String(value)));
    levelCombo?.subscribe(reapplyFilters);
    if (textFilter instanceof HTMLInputElement) {
        textFilter.addEventListener("input", reapplyFilters);
    }
    if (followToggle instanceof HTMLElement) {
        followToggle.addEventListener("click", () => setFollowing(!state.following));
    }

    // "View" in the file table selects that file in the viewer. It is delegated on the
    // inventory wrapper rather than the tbody, because paging replaces the whole table
    // through HTMX. The wrapper stays and the tbody does not.
    const fileInventory = dom.logsFileInventory() ?? dom.logsFileTableBody();
    if (fileInventory instanceof HTMLElement) {
        fileInventory.addEventListener("click", (event) => {
            const target = event.target instanceof Element ? event.target.closest("[data-logs-view]") : null;
            if (target instanceof HTMLElement) {
                selectFile(target.dataset.logsView || "");
                openViewer();
            }
        });
    }

    function openViewer() {
        if (!(viewerModal instanceof HTMLElement)) {
            return;
        }
        openModal(viewerModal);
        view.scrollIfPinned();
        // The toolbar's two lists have to be true the moment it becomes visible, because the
        // page may have been open since before the log level changed or the newest log file
        // existed.
        void refreshToolbar();
        if (state.following) {
            void tick();
        }
    }

    function closeViewer() {
        if (viewerModal instanceof HTMLElement) {
            closeModal(viewerModal);
            follower.cancel();
        }
    }

    openViewerButton?.addEventListener("click", openViewer);
    closeViewerButton?.addEventListener("click", closeViewer);
    if (viewerModal instanceof HTMLElement) {
        wireModalBackdropClose(viewerModal, closeViewer);
    }

    reapplyFilters();
    syncDownloadHref();
    renderFollowToggle(true);
}
