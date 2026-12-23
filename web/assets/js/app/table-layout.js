import {folderSortDirection, sortFoldersBy} from "app/folder-sort";
import {escapeHtml, SHOW_ALL_FILTER_PRESET_ID} from "app/core";
import {pathBaseName} from "app/client-paths";
import {formatCount} from "app/count-formatter";
import {buildFilterChipHtml, taskResultsChips, tempFilterChips} from "app/filter-chips";
import {clearAllFiltersAndSubmit, submitFilters} from "app/filters";
import {busyTitleHtml, emptyStateTextHtml} from "app/empty-state";
import {iconHtml} from "app/icons";
import {randomIllustration} from "app/illustrations";
import {appState} from "app/state";
import {tableScrollSelector} from "app/dom";
import {keepTreeAcrossReload} from "app/grid-tree";
import {getMediaGrid, onMediaGrid} from "app/media-grid";
import {scaleAutoWidth} from "app/column-room";

/**
 * The media table's layout: the header the canvas grid draws its columns from, with the
 * pinned-column offsets, the column widths and their fit to content, the table's own size,
 * the header interactions and the empty-state overlay.
 */

/** @type {Map<string, number>} */
const horizontalScrollBeforeSwap = new Map();

/**
 * Records the horizontal position when a response is ready to replace its table.
 * @param {Element | null} target
 */
function rememberTableHorizontalScroll(target) {
    if (!(target instanceof Element) || !target.id) {
        return;
    }
    const shell = target.querySelector(tableScrollSelector);
    if (shell instanceof HTMLElement) {
        horizontalScrollBeforeSwap.set(target.id, shell.scrollLeft);
    }
}

/**
 * Restores the offset after column sizing, before the swap handler yields to paint.
 * @param {Element | null} target
 */
function restoreTableHorizontalScroll(target) {
    if (!(target instanceof Element) || !horizontalScrollBeforeSwap.has(target.id)) {
        return;
    }
    const left = horizontalScrollBeforeSwap.get(target.id) ?? 0;
    horizontalScrollBeforeSwap.delete(target.id);
    const shell = target.querySelector(tableScrollSelector);
    if (shell instanceof HTMLElement) {
        shell.scrollLeft = Math.min(left, Math.max(0, shell.scrollWidth - shell.clientWidth));
    }
}

/**
 * The vertical position the next table swap keeps, and the fetch it is kept for. A swap
 * otherwise opens at the top.
 *
 * @type {{top: number, requestId: number} | null}
 */
let keptScrollTop = null;

/** Keeps the table's vertical position across the fetch that follows at once. */
function keepTableScroll() {
    const shell = document.querySelector("#media-table-wrapper " + tableScrollSelector);
    keptScrollTop = shell instanceof HTMLElement
        ? {top: shell.scrollTop, requestId: appState._tablePerfRequestSeq + 1}
        : null;
}

/**
 * Restores the position keepTableScroll() kept, when the swap is of the fetch it was kept for.
 * The grid is built by then and is as tall as its rows.
 */
function restoreTableScroll() {
    const kept = keptScrollTop;
    keptScrollTop = null;
    const shell = document.querySelector("#media-table-wrapper " + tableScrollSelector);
    if (kept && shell instanceof HTMLElement && kept.requestId === appState._tablePerfRequestSeq) {
        shell.scrollTop = kept.top;
    }
}

function initMediaTableHeaderInteractions() {
    const table = /** @type {HTMLTableElement | null} */ (document.querySelector("#media-table-wrapper .media-table"));
    // The Posters view's headers are as wide as their words, and app/posters-view sorts by them.
    if (!(table instanceof HTMLTableElement) || table.classList.contains("media-table--posters")) {
        return;
    }

    applySoftMinimumWidths();
    applyTemporaryColumnWidths();
    updateTableWidth();
    applyPinnedColumnOffsets();

    if (/** @type {HTMLElement} */ (table).dataset.headerInteractionsBound === "1") {
        return;
    }
    /** @type {HTMLElement} */ (table).dataset.headerInteractionsBound = "1";

    const hiddenSort = /** @type {HTMLSelectElement | null} */ (document.getElementById("filter-sort"));
    const hiddenDir = /** @type {HTMLSelectElement | null} */ (document.getElementById("filter-dir"));

    /** @type {HTMLElement[]} */ (Array.from(table.querySelectorAll("th[data-column-key]"))).forEach((header) => {
        const columnKey = String(header.getAttribute("data-column-key") || "");
        const sortKey = String(header.getAttribute("data-sort-key") || "").trim();
        const sortable = header.getAttribute("data-sortable") === "1" && sortKey !== "";

        const resizeHandle = header.querySelector(".media-table-resize-handle");
        if (resizeHandle) {
            resizeHandle.addEventListener("dblclick", (event) => {
                event.preventDefault();
                event.stopPropagation();
                fitColumnToResidentRows(columnKey);
                header.dataset.justResizedUntil = String(Date.now() + 220);
            });

            resizeHandle.addEventListener("mousedown", (event) => {
                const mouseEvent = /** @type {MouseEvent} */ (event);
                mouseEvent.preventDefault();
                mouseEvent.stopPropagation();

                const startX = mouseEvent.clientX;
                const startWidth = header.getBoundingClientRect().width;
                let dragged = false;

                document.body.classList.add("is-column-resizing");

                // The least width a drag leaves a column.
                const HARD_MINIMUM = 25;

                const onMove = (() => {
                    /** @type {number | null} */
                    let rafId = null;
                    let pendingClientX = mouseEvent.clientX;
                    return (/** @type {MouseEvent} */ moveEvent) => {
                        pendingClientX = moveEvent.clientX;
                        if (rafId !== null) {
                            return;
                        }
                        rafId = window.setTimeout(() => {
                            rafId = null;
                            const delta = pendingClientX - startX;
                            const nextWidth = Math.max(HARD_MINIMUM, Math.round(startWidth + delta));
                            if (Math.abs(delta) > 2) {
                                dragged = true;
                            }
                            setTemporaryColumnWidth(columnKey, `${nextWidth}px`);
                            applyPinnedColumnOffsets();
                            redrawCanvasColumns();
                        }, 0);
                    };
                })();

                const onUp = () => {
                    document.removeEventListener("mousemove", onMove);
                    document.removeEventListener("mouseup", onUp);
                    document.body.classList.remove("is-column-resizing");
                    if (dragged) {
                        header.dataset.justResizedUntil = String(Date.now() + 220);
                    }
                };

                document.addEventListener("mousemove", onMove);
                document.addEventListener("mouseup", onUp);
            });
        }

        if (sortable) {
            header.addEventListener("click", (/** @type {MouseEvent} */ event) => {
                const clickTarget = /** @type {Element | null} */ (event.target);
                if (clickTarget?.closest(".media-table-resize-handle")) {
                    return;
                }

                const resizedUntil = Number(header.dataset.justResizedUntil || "0");
                if (resizedUntil > Date.now()) {
                    return;
                }

                const activeSort = String(hiddenSort?.value || "");
                const activeDir = String(hiddenDir?.value || "desc").toLowerCase() === "asc" ? "asc" : "desc";
                const sorted = activeSort === sortKey;
                const nextDir = folderSortDirection(header, sorted && activeDir === "asc" ? "desc" : "asc", sorted ? activeDir : "asc");
                sortFoldersBy(header, nextDir);

                if (hiddenSort) {
                    hiddenSort.value = sortKey;
                }
                if (hiddenDir) {
                    hiddenDir.value = nextDir;
                }

                // Tree view draws again from its root, and the folders open now stay open.
                keepTreeAcrossReload(getMediaGrid());
                submitFilters();
            });
        }
    });
}

// Row selection, through the checkboxes.

/** @type {number | null} */
let _loadingOverlayTimer = null;
const LOADING_OVERLAY_DELAY_MS = 100;

/**
 * Watches the table's wrapper, which fills the height the page leaves it. The media panel
 * opening or closing above it moves the table without resizing the window, and the wrapper's
 * size is what changes then.
 */
const overlayWrapperResize = typeof ResizeObserver === "function" ? new ResizeObserver(() => repositionVisibleOverlay()) : null;
/** @type {Element | null} */
let observedOverlayWrapper = null;

function repositionVisibleOverlay() {
    const overlay = document.getElementById("media-table-overlay");
    if (overlay && overlay.classList.contains("is-visible")) {
        positionOverlayOnWrapper();
    }
}

function positionOverlayOnWrapper() {
    const wrapper = document.getElementById("media-table-wrapper");
    const virtualShell = wrapper?.querySelector(".virtual-table-shell");
    const shell = virtualShell || wrapper;
    const overlay = document.getElementById("media-table-overlay");
    if (!shell || !overlay) {
        return;
    }
    if (overlayWrapperResize && wrapper && wrapper !== observedOverlayWrapper) {
        overlayWrapperResize.disconnect();
        overlayWrapperResize.observe(wrapper);
        observedOverlayWrapper = wrapper;
    }

    // The overlay covers the shell, and its height is clamped to the visible viewport, so the
    // centered content stays on screen.
    const shellRect = shell.getBoundingClientRect();
    let r = {top: shellRect.top, left: shellRect.left, width: shellRect.width, height: shellRect.height};
    // The empty table's picture starts below the column headers, so a short table, such as one
    // that the open statistics panel leaves, keeps its headers in sight. The loading veil covers
    // the headers too, because they change with the rows it waits for.
    const header = overlay.dataset.overlayMode === "empty" ? shell.querySelector("thead") : null;
    if (header) {
        const headerBottom = Math.min(header.getBoundingClientRect().bottom, shellRect.bottom);
        if (headerBottom > r.top) {
            r = {top: headerBottom, left: r.left, width: r.width, height: shellRect.bottom - headerBottom};
        }
    }
    // The height is clamped to the visible viewport below the overlay's top edge.
    const clampH = (window.innerHeight || document.documentElement.clientHeight) - r.top;
    if (r.height > clampH) {
        r = {top: r.top, left: r.left, width: r.width, height: clampH};
    }
    overlay.style.setProperty("--overlay-top", r.top + "px");
    overlay.style.setProperty("--overlay-left", r.left + "px");
    overlay.style.setProperty("--overlay-width", r.width + "px");
    overlay.style.setProperty("--overlay-height", r.height + "px");
}

// Reposition the overlay on a resize while it is visible.
window.addEventListener("resize", repositionVisibleOverlay);

// The table's width, and the Auto columns' widths, are computed against the window's and the
// wrapper's widths at swap time, so a window resize refreshes them rather than leaving them stale
// until the next swap. It is debounced, because resize fires once a frame while the window's
// edge is dragged.
/** @type {number | null} */
let tableResizeRefreshTimer = null;
window.addEventListener("resize", function () {
    if (tableResizeRefreshTimer !== null) {
        window.clearTimeout(tableResizeRefreshTimer);
    }
    tableResizeRefreshTimer = window.setTimeout(function () {
        tableResizeRefreshTimer = null;
        if (!document.querySelector("#media-table-wrapper .media-table")) {
            return;
        }
        updateTableWidth();
        // The window's width changes the auto columns' widths, which shifts the left offset of
        // every pinned column after them.
        applyPinnedColumnOffsets();
    }, 150);
});

/**
 * @param {boolean} isLoading
 * @param {string} [message]
 * @param {number} [delayMs]
 */
function setMediaTableLoading(isLoading, message = "", delayMs = LOADING_OVERLAY_DELAY_MS) {
    const overlay = document.getElementById("media-table-overlay");

    if (isLoading) {
        if (overlay && message !== "") {
            overlay.dataset.loadingMessage = message;
        } else if (overlay?.dataset.loadingMessage) {
            // HTMX's global beforeRequest hook repeats this call after fetchTable() has
            // named the work. Keep the request's first, more specific description.
            message = overlay.dataset.loadingMessage;
        }
        const inner = overlay && overlay.querySelector(".media-table-overlay-inner");
        if (inner) {
            inner.classList.remove("is-lifted");
            const pendingPath = appState._pendingScanPath;
            if (pendingPath && typeof pendingPath === "string") {
                // A path scan was queued, so the overlay shows a scanning indicator rather
                // than the generic loading one, which says that content is being discovered
                // and appears once the scan completes.
                inner.innerHTML = emptyStateTextHtml("Scanning…", "Files will appear when the scan completes.", {busy: true});
            } else {
                inner.innerHTML = busyTitleHtml(message || "Loading…");
            }
        }

        if (overlay) {
            overlay.dataset.overlayMode = "loading";
            if (overlay.classList.contains("is-visible")) {
                // It is already showing, such as the empty state, so it is repositioned now.
                positionOverlayOnWrapper();
            } else if (!_loadingOverlayTimer) {
                // It is hidden, and the delay keeps a fast response from flashing it.
                _loadingOverlayTimer = window.setTimeout(function () {
                    _loadingOverlayTimer = null;
                    const ov = document.getElementById("media-table-overlay");
                    if (ov) {
                        positionOverlayOnWrapper();
                        ov.classList.add("is-visible");
                    }
                }, Math.max(0, delayMs));
            }
        }
    } else {
        if (_loadingOverlayTimer !== null) {
            clearTimeout(_loadingOverlayTimer);
        }
        _loadingOverlayTimer = null;
        if (overlay) {
            overlay.classList.remove("is-visible");
            delete overlay.dataset.overlayMode;
            delete overlay.dataset.loadingMessage;
        }
    }
}

/**
 * Renders the empty-state overlay again in place, while it is what is on screen.
 *
 * It runs when something the overlay reads has changed underneath it, which today is the scan
 * button's state, read by {@link isScanActiveFromButton}.
 *
 * The mode guard is the point. The overlay node is shared with the loading state, and
 * rendering the empty state over a load in flight replaces a spinner that is being waited on
 * with a stale count of nothing.
 */
function refreshEmptyOverlayIfShown() {
    const overlay = document.getElementById("media-table-overlay");
    if (!overlay?.classList.contains("is-visible") || overlay.dataset.overlayMode !== "empty") {
        return;
    }
    const lastScanId = lastCompletedScanFromButton()?.jobId ?? 0;
    if ((overlayShowedScanning && !isScanActiveFromButton()) || lastScanId !== overlayLastScanId) {
        // A scan has finished since this view was drawn. Rendering here puts a message about
        // an empty library back over one that has just been filled, because the rows exist and
        // this view predates them, so the rows are fetched instead. The page can learn of the
        // finished scan without having seen it run, when its pushes went out before the page's
        // stream opened or do not reach the page, and then only the last finished scan's id
        // says that something changed.
        overlayShowedScanning = false;
        overlayLastScanId = lastScanId;
        submitFilters();
        return;
    }
    showEmptyOverlay();
}

/**
 * Fetches the table when a scanned row arrives under the scanning overlay, and says whether it
 * did.
 *
 * The overlay covers the table and only a table swap takes it down, so a row inserted under it
 * stays hidden until the scan finishes. The table rendered for zero rows is replaced instead,
 * once. Clearing the flag sends the rest of the burst down the ordinary row-mutation path.
 *
 * @returns {boolean}
 */
function fetchTableIfScanningOverlayShown() {
    const overlay = document.getElementById("media-table-overlay");
    if (!overlayShowedScanning || !overlay?.classList.contains("is-visible") || overlay.dataset.overlayMode !== "empty") {
        return false;
    }
    overlayShowedScanning = false;
    submitFilters();
    return true;
}

/**
 * Fetches the table when rows arrive while the empty state covers it, and says whether it did.
 *
 * A reload draws the rows that came, but the empty state stays over them, because only a table
 * swap takes it down. A table filtered to a library a scan has not reached yet says that no
 * files match, and the library's files then arrived behind that message. The grid reports the
 * rows of each block that arrives, so a filter the new files do not match fetches nothing and
 * its message stays as it is.
 *
 * @param {number} rowCount the rows of the block that arrived
 * @returns {boolean}
 */
function fetchTableIfRowsArrivedUnderEmptyOverlay(rowCount) {
    const overlay = document.getElementById("media-table-overlay");
    if (rowCount < 1 || !overlay?.classList.contains("is-visible") || overlay.dataset.overlayMode !== "empty") {
        return false;
    }
    overlayShowedScanning = false;
    submitFilters();
    return true;
}

/**
 * Collects the filter values the form holds that are not the default, mirroring
 * pathNavFilterChips() and adding the path and the title, which have no path-nav chip.
 *
 * Each entry carries a `clearAction` matching the path-nav data-action, so the document-level
 * click delegation in path-nav.js handles the clear button.
 * @returns {import("app/filter-chips").FilterChip[]}
 */
function collectActiveFilters() {
    /** @type {import("app/filter-chips").FilterChip[]} */
    const filters = [];

    // The path filter, which has its own handler, because path-nav has no clear-path action.
    const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-path"));
    const pathValue = String(pathInput?.value ?? "").trim();
    if (pathValue !== "") {
        filters.push({key: "Path: ", value: pathValue, clearAction: "overlay-clear-path"});
    }

    // The library scope, whose ids are resolved to names from the combobox's options.
    const libraryInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-library-ids"));
    if (libraryInput?.value && libraryInput.value !== "__all__") {
        const ids = libraryInput.value.split(",").map(function (s) {
            return s.trim();
        }).filter(function (s) {
            return s !== "";
        });
        let libraryLabel = libraryInput.value; // fallback: raw IDs
        if (ids.length > 0) {
            const libNameMap = getLibraryNameMap();
            if (ids.length === 1) {
                libraryLabel = libNameMap[ids[0]] || ("#" + ids[0]);
            } else {
                libraryLabel = ids.length + " selected";
            }
        }
        filters.push({key: "Library: ", value: libraryLabel, clearAction: "path-nav-clear-library"});
    }

    // The search query, which path-nav-clear-search handles.
    const qInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-q"));
    const qValue = String(qInput?.value ?? "").trim();
    if (qValue !== "") {
        filters.push({key: "Search: ", value: qValue, clearAction: "path-nav-clear-search"});
    }

    // The filter preset, where it is not the show-all one, which path-nav-clear-preset
    // handles.
    const presetInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-preset-id"));
    const presetId = String(presetInput?.value ?? "").trim();
    if (presetId !== "" && presetId !== SHOW_ALL_FILTER_PRESET_ID) {
        const preset = (appState.filterPresets || []).find(
            (/** @type {*} */ p) => String(p.id || "") === presetId,
        );
        const presetName = preset?.name ? String(preset.name) : "Filter active";
        filters.push({key: "Filter Preset: ", value: presetName, clearAction: "path-nav-clear-preset"});
    }

    // The task-results view scopes the table to one job's output, so it can empty the table
    // on its own and is named among the reasons why.
    filters.push(...taskResultsChips());

    // The temporary filter empties the table as often as any preset, and its chip is the only
    // place it is visible, so the overlay lists it too.
    filters.push(...tempFilterChips());

    return filters;
}

/**
 * Handles a click on an overlay filter chip whose clear action, `overlay-clear-path` or
 * `overlay-clear-title`, path-nav does not know.
 * @param {string} clearAction
 */
function handleOverlayChipClear(clearAction) {
    if (clearAction === "overlay-clear-path") {
        const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-path"));
        const pathNavInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
        if (pathInput) {
            pathInput.value = "";
        }
        if (pathNavInput) {
            pathNavInput.value = "";
        }
    }
    submitFilters();
}

/**
 * Checks whether any libraries are configured.
 * @returns {boolean}
 */
function hasConfiguredLibraries() {
    // Read the combobox's data-combo attribute for a library option beyond the all-libraries
    // sentinel.
    const comboEl = document.getElementById("library-preset-combo");
    if (!comboEl) {
        return false;
    }
    try {
        const raw = comboEl.getAttribute("data-combo") || "{}";
        const cfg = JSON.parse(raw);
        const options = cfg.options || [];
        return options.some(function (/** @type {{value: string}} */ o) {
            return o.value !== "__all__";
        });
    } catch {
        return false;
    }
}

/**
 * Reads the library combobox's data-combo JSON and returns each library id against its
 * display name.
 * @returns {Record<string, string>}
 */
function getLibraryNameMap() {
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
        // Fall back to the raw ids.
    }
    return map;
}

/**
 * The empty table's two lines when its filters match files in libraries the Libraries menu leaves
 * out, or null: the heading "No files found in this library.", and under it a count such as "212
 * files in other libraries match these filters.". The Libraries menu chooses one library at a
 * time, and a list of libraries in the URL is narrowed to its first, so the heading speaks of one.
 * Neither line names the library, because a name of any length would wrap, and the chips
 * under them name the libraries already. The server counts the filters over all libraries only
 * for an empty table the menu narrows, and writes the count on the table as
 * `data-all-library-matches`. A count of 0 leaves the overlay as it is, because no library holds
 * a match.
 * @returns {{title: string, hint: string}|null}
 */
function filesInOtherLibraries() {
    const shell = /** @type {HTMLElement | null} */ (document.querySelector("#media-table-wrapper .virtual-table-shell"));
    const count = Number.parseInt(shell?.dataset.allLibraryMatches ?? "", 10);
    const libraryInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-library-ids"));
    const ids = String(libraryInput?.value ?? "").split(",").map((id) => id.trim()).filter((id) => id !== "" && id !== "__all__");
    if (!Number.isFinite(count) || count < 1 || ids.length === 0) {
        return null;
    }
    return {
        title: "No files found in this library.",
        hint: count === 1 ? "1 file in another library matches these filters." : `${formatCount(count)} files in other libraries match these filters.`,
    };
}

/**
 * Whether a scan job is active, read off the server-rendered scan button,
 * `#scan-libraries-btn[data-scan-active]`.
 *
 * That button is the page's authority on scan state. Its wrapper fetches
 * /partials/scan-button again on every Mercure `scan-state-changed` push, and on the
 * `refresh-scan-button` fallback where Mercure is off, so reading it costs nothing and cannot
 * disagree with the toolbar on screen. Asking the API here adds a second answer that goes
 * stale on its own.
 *
 * @returns {boolean}
 */
function isScanActiveFromButton() {
    const btn = document.getElementById("scan-libraries-btn");
    return btn instanceof HTMLElement && btn.dataset.scanActive === "1";
}

/**
 * The last scan that ran to completion, read off the server-rendered button
 * {@link isScanActiveFromButton} reads, which is fetched again on every `scan-state-changed`
 * push, and so exactly when a scan finishes.
 *
 * `null` means no scan has ever completed, which is the one state where saying that no scan
 * has started is true. An empty table after a completed scan is a different fact and needs a
 * different sentence: a scan that walks a library and indexes none of it otherwise sends the
 * reader hunting for a scan that has already run.
 *
 * @returns {{jobId: number, skipped: number}|null}
 */
function lastCompletedScanFromButton() {
    const btn = document.getElementById("scan-libraries-btn");
    if (!(btn instanceof HTMLElement)) {
        return null;
    }
    const jobId = Number.parseInt(btn.dataset.scanLastCompletedId || "0", 10);
    if (!Number.isFinite(jobId) || jobId <= 0) {
        return null;
    }
    const skipped = Number.parseInt(btn.dataset.scanLastCompletedSkipped || "0", 10);
    return {jobId, skipped: Number.isFinite(skipped) && skipped > 0 ? skipped : 0};
}

/** True while the overlay on screen is the scanning one, which {@link refreshEmptyOverlayIfShown} reads. */
let overlayShowedScanning = false;

/**
 * The id of the last finished scan when the overlay on screen was drawn, 0 for none, which
 * {@link refreshEmptyOverlayIfShown} compares with the button's.
 */
let overlayLastScanId = 0;

/**
 * Shows the media table overlay in its empty state. It picks one of five cases, in order.
 *
 * With filters active it shows the filter chips, and a link that clears them all when a filter
 * beyond a task's results is active. When the filters match files in libraries the Libraries
 * menu leaves out, it says how many and offers Show All Libraries. On a finder's results it names what the run found in the
 * task's words: a run with no findings says so, and a run whose findings have all left the
 * library says how many there were. With no library configured it says so and links to the
 * libraries settings page. With a scan running it says it is scanning. With a scan completed it
 * says the scan finished and indexed no file, and links to the run. With libraries and no file
 * it says no scan has started and links to starting one.
 *
 * The running and the completed cases each exist because the last case swallows them. The
 * first scan of a fresh library produces no row until its file walk ends, so for that time the
 * page says no scan has started over a scan that is running, and offers to start another. One
 * step later, a scan that finishes and indexes nothing, because no library owns the files it
 * walked, sends the page back to the same claim. Only the last case, with no completed scan on
 * record, can say it truthfully.
 */
function showEmptyOverlay() {
    const overlay = document.getElementById("media-table-overlay");
    // A refused filter's table has no rows for the reason it shows, which the overlay would cover.
    if (!overlay || document.querySelector("#media-table-wrapper [data-filter-refusal]")) {
        return;
    }

    const inner = overlay.querySelector(".media-table-overlay-inner");
    if (!inner) {
        return;
    }

    const activeFilters = collectActiveFilters();
    // Builds an overlay `<img>`. `poolKey` draws an illustration from
    // SettingsRegistry::ILLUSTRATION_POOLS, rerolled on each call. An empty or missing pool
    // yields no `<img>`, because there is no static fallback asset and pointing at one that
    // is not there ships a broken image.
    const overlayImg = (poolKey) => {
        const src = randomIllustration(poolKey);
        if (!src) {
            return "";
        }
        return '<span class="empty-state__art"><img src="' + src
            + '" alt="" class="empty-state__illustration" aria-hidden="true" width="500" height="300"></span>';
    };
    const pendingScan = appState._pendingScanPath;
    const pendingScanError = appState._pendingScanError;
    let html = "";
    let lifted = false;
    // The scanning branch below arms it again. It is cleared here, so the filters, no
    // libraries and idle branches leave no stale claim that a scan was running.
    overlayShowedScanning = false;
    overlayLastScanId = lastCompletedScanFromButton()?.jobId ?? 0;

    if (pendingScan && typeof pendingScan === "string") {
        // A path scan was queued, so the overlay shows a scanning indicator rather than
        // saying no scan has started, because discovery is in progress.
        html += emptyStateTextHtml("Scanning…", "Files will appear when the scan completes.", {busy: true});
    } else if (pendingScanError && typeof pendingScanError.path === "string") {
        // The queued scan was rejected, because the typed path is not on disk or for another
        // reason, so the overlay says why rather than leaving the scanning message stuck.
        const errorBasename = pathBaseName(pendingScanError.path) || pendingScanError.path;
        html += iconHtml("error-alert", "empty-state__icon");
        html += emptyStateTextHtml("Path not found.", "&quot;" + escapeHtml(errorBasename) + "&quot;<br>does not exist on disk.", {markup: true});
    } else if (activeFilters.length > 0) {
        const resultsChip = taskResultsChips()[0];
        const additionalFilters = activeFilters.filter((filter) => filter.clearAction !== resultsChip?.clearAction);
        const workFolderInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-work-folder-id"));
        const hasAdditionalFilters = additionalFilters.length > 0 || Number(workFolderInput?.value || 0) > 0;
        const resultContext = /** @type {HTMLElement | null} */ (document.querySelector("#media-table-wrapper .task-result-context"));
        let message = "No files match your filters.";
        if (resultsChip && resultContext?.dataset.resultFinder === "1") {
            const matchCount = Number(resultContext.dataset.resultMatchCount);
            const matchWord = resultContext.dataset.resultMatchWord || "found";
            const file = matchWord === "found" ? "file this run found" : `${matchWord} file`;
            const files = matchWord === "found" ? "files this run found" : `${matchWord} files`;
            if (matchCount === 0) {
                message = matchWord === "found" ? "This run found no files." : `This run found no ${files}.`;
            } else if (!hasAdditionalFilters && matchCount > 0) {
                message = matchCount === 1
                    ? `The ${file} is no longer in the library.`
                    : `None of the ${formatCount(matchCount)} ${files} are still in the library.`;
            }
        }
        const elsewhere = resultsChip ? null : filesInOtherLibraries();
        html += overlayImg("media_files_not_found");
        html += emptyStateTextHtml(elsewhere?.title ?? message, elsewhere?.hint ?? "");
        html += '<div class="media-table-overlay-filters">';
        html += activeFilters.map((f) => buildFilterChipHtml(f)).join("");
        html += "</div>";
        // The buttons sit side by side on one row.
        let actions = "";
        if (elsewhere) {
            // The document's path-nav handler clears the library scope and loads the table again.
            actions += '<button type="button" class="media-table-overlay-link" data-action="path-nav-clear-library">Show All Libraries</button>';
        }
        if (hasAdditionalFilters) {
            actions += '<a href="#" class="media-table-overlay-link media-table-overlay-clear-link">Clear All Filters</a>';
        }
        if (actions !== "") {
            html += `<div class="empty-state__actions">${actions}</div>`;
        }
    } else if (!hasConfiguredLibraries()) {
        // A fresh install's welcome. Get Started opens the setup on Welcome, and the block
        // sits a control height above the center, with the magnifier robot no other screen
        // shows.
        lifted = true;
        html += overlayImg("media_no_libraries");
        html += emptyStateTextHtml("No libraries yet.", "Setup connects your apps, finds your libraries, and runs the first scan.");
        html += `<a href="${escapeHtml(window.mediaUiBootstrap?.setupWelcomeUrl ?? "#")}" class="btn btn--primary media-table-overlay-start">${iconHtml("setup")} Get Started</a>`;
    } else if (isScanActiveFromButton()) {
        // This takes the shape of the path-scan branch above: a spinner and a statement that
        // rows will appear, rather than a link that starts a scan already running.
        overlayShowedScanning = true;
        html += emptyStateTextHtml("Scanning…", "Files will appear as the scan discovers them.", {busy: true});
    } else if (lastCompletedScanFromButton()) {
        // A scan has finished and the table is still empty. Saying that no scan has started
        // is false here, and it is the most misleading thing the page can say, because it
        // names an action already taken and offers to repeat it, which is a loop. The overlay
        // says what happened and points at the run that says why, because the closing
        // sentence naming the unowned files lives on that job.
        const lastScan = /** @type {{jobId: number, skipped: number}} */ (lastCompletedScanFromButton());
        html += overlayImg("media_files_not_found");
        html += emptyStateTextHtml("Scan finished, but no files were indexed.", lastScan.skipped > 0
            ? "No configured library path owns the files that were found.<br>Check your library paths against where the files are."
            : "The scan found nothing to index under your library paths.", {markup: true});
        // It opens the run, which carries the closing sentence that names the cause, over a
        // dashboard that no remembered choice narrows.
        html += (lastScan.skipped > 0
            ? `<a href="${escapeHtml(window.mediaUiBootstrap?.librarySettingsUrl ?? "#")}" class="media-table-overlay-link">Check library paths</a>`
            : `<a href="${escapeHtml(window.mediaUiBootstrap?.dashboardUrl ? `${window.mediaUiBootstrap.dashboardUrl}?job=${lastScan.jobId}` : "#")}" class="media-table-overlay-link">See what the scan did</a>`);
    } else {
        html += overlayImg("media_files_not_scanned");
        html += emptyStateTextHtml("Scan not started.", "Start a library scan to discover media files.");
        html += '<a href="#" class="media-table-overlay-link media-table-overlay-scan-link">Start a library scan</a>';
    }

    inner.innerHTML = html;
    inner.classList.toggle("is-lifted", lifted);
    // Which content the overlay is showing, so a later render tells the empty state apart
    // from the loading one, which it does not overwrite.
    overlay.dataset.overlayMode = "empty";

    // The event delegation for the links and the chip actions, bound once.
    if (!overlay.dataset.overlayBound) {
        overlay.dataset.overlayBound = "1";
        overlay.addEventListener("click", (event) => {
            const target = event.target instanceof Element ? event.target : null;
            if (!target) {
                return;
            }

            const chip = target.closest("[data-action]");
            if (chip && chip instanceof HTMLElement) {
                const action = chip.dataset.action || "";
                if (action === "overlay-clear-path" || action === "overlay-clear-title") {
                    event.stopPropagation();
                    handleOverlayChipClear(action);
                    return;
                }
            }

            if (target.closest(".media-table-overlay-clear-link")) {
                event.preventDefault();
                clearAllFiltersAndSubmit();
                return;
            }

            if (target.closest(".media-table-overlay-scan-link")) {
                event.preventDefault();
                triggerScanAllLibraries();
                return;
            }
        });
    }

    positionOverlayOnWrapper();
    overlay.classList.add("is-visible");
}

/**
 * Scans every library, through the scan button already on the page.
 */
function triggerScanAllLibraries() {
    const btn = /** @type {HTMLElement | null} */ (document.getElementById("scan-libraries-btn"));
    if (btn && window.htmx) {
        window.htmx.trigger(btn, "click");
    }
    const overlay = document.getElementById("media-table-overlay");
    if (overlay) {
        overlay.classList.remove("is-visible");
    }
}

/**
 * @param {string} value
 * @returns {string}
 */
function escapeAttributeSelector(value) {
    return String(value || "").replace(/\\/g, "\\\\").replace(/"/g, '\\"');
}

function applySoftMinimumWidths() {
    const table = document.querySelector("#media-table-wrapper .media-table");
    if (!table) {
        return;
    }

    // The server usually supplies the starting width. This fallback covers a table built in
    // the browser, and a column restored from an older cached fragment.
    /** @type {HTMLElement[]} */ (Array.from(table.querySelectorAll("col[data-column-key]"))).forEach((col) => {
        const key = String(col.getAttribute("data-column-key") || "");
        if (key === "" || col.style.width) {
            return;
        }

        const defaultWidth = col.getAttribute("data-default-width");
        if (defaultWidth) {
            col.style.width = defaultWidth;
        }
    });
}

function applyTemporaryColumnWidths() {
    const table = document.querySelector("#media-table-wrapper .media-table");
    if (!table) {
        return;
    }

    const widths = appState.temporaryColumnWidths || {};
    /** @type {HTMLElement[]} */ (Array.from(table.querySelectorAll("col[data-column-key]"))).forEach((col) => {
        const key = String(col.getAttribute("data-column-key") || "");
        if (key === "") {
            return;
        }
        const width = String(widths[key] || "").trim();
        if (width !== "") {
            col.style.width = width;
        }
    });
}

/**
 * The width of an element's padding and borders.
 *
 * @param {HTMLElement} element
 * @returns {number}
 */
function horizontalInsets(element) {
    const computed = window.getComputedStyle(element);
    return (parseFloat(computed.paddingLeft || "0") || 0)
        + (parseFloat(computed.paddingRight || "0") || 0)
        + (parseFloat(computed.borderLeftWidth || "0") || 0)
        + (parseFloat(computed.borderRightWidth || "0") || 0);
}

/**
 * @param {HTMLElement} header
 * @returns {number}
 */
function measureHeaderNaturalWidth(header) {
    const label = /** @type {HTMLElement | null} */ (header.querySelector(".media-table-header-label"));
    const indicator = /** @type {HTMLElement | null} */ (header.querySelector(".media-table-sort-indicator"));
    let contentWidth = label ? label.scrollWidth : header.scrollWidth;

    if (indicator) {
        const indicatorStyle = window.getComputedStyle(indicator);
        contentWidth += indicator.getBoundingClientRect().width
            + (parseFloat(indicatorStyle.marginLeft || "0") || 0)
            + (parseFloat(indicatorStyle.marginRight || "0") || 0);
    }

    return Math.ceil(contentWidth + horizontalInsets(header) + 2);
}

/**
 * Reports whether pinned columns are enabled.
 * Disabled pinning skips the header scan for each batch of rows.
 * @returns {boolean}
 */
function pinnedColumnsEnabled() {
    const wrapper = document.getElementById("media-table-wrapper");
    if (!(wrapper instanceof HTMLElement)) {
        return true;
    }
    return wrapper.getAttribute("data-pinned-columns") !== "0";
}

/**
 * Whether the auto-expand-columns setting is on, which the Appearance section of the Media
 * Table settings page owns. The page always writes the flag, and a test with no wrapper flag
 * counts as on.
 *
 * @returns {boolean}
 */
function autoExpandColumnsEnabled() {
    const wrapper = document.getElementById("media-table-wrapper");
    if (!(wrapper instanceof HTMLElement)) {
        return true;
    }
    const flag = wrapper.getAttribute("data-auto-expand-columns");
    return flag !== "0";
}

/**
 * The width at which neither a column's header nor any of the grid's held cells in it is cut,
 * or 0 when the grid holds none of its cells. A column with none of its cells held, such as
 * every column of a tree whose open folders hold no file yet, keeps its width, rather than
 * shrinking to its header.
 *
 * @param {HTMLTableElement} table
 * @param {string} key
 * @returns {number}
 */
function measureColumnNaturalWidth(table, key) {
    const grid = canvasGridFor(table);
    const cells = grid ? grid.fitWidth(key) : 0;
    if (cells <= 0) {
        return 0;
    }
    const header = /** @type {HTMLElement | null} */ (table.querySelector(`thead th[data-column-key="${escapeAttributeSelector(key)}"]`));
    return Math.max(header ? measureHeaderNaturalWidth(header) : 0, cells);
}

/**
 * Fits a column to its header and the rows the grid holds, once.
 *
 * The result is a temporary strict width. As a manual drag does, it lives in
 * appState.temporaryColumnWidths and is applied to every replacement table for the rest of
 * the session.
 *
 * @param {string} columnKey
 * @returns {number}
 */
function fitColumnToResidentRows(columnKey) {
    const key = String(columnKey || "").trim();
    const table = /** @type {HTMLTableElement | null} */ (document.querySelector("#media-table-wrapper .media-table"));
    if (key === "" || !(table instanceof HTMLTableElement)) {
        return 0;
    }

    const col = table.querySelector(`col[data-column-key="${escapeAttributeSelector(key)}"]`);
    const measured = col ? measureColumnNaturalWidth(table, key) : 0;
    if (measured <= 0) {
        return 0;
    }
    const fitted = Math.max(25, measured);

    setTemporaryColumnWidth(key, `${Math.ceil(fitted)}px`);
    applyPinnedColumnOffsets();
    redrawCanvasColumns();

    return Math.ceil(fitted);
}

/**
 * Fits every column to its header and the loaded rows, as fitting each one would, with every
 * width read before the first is written. The widths last for the session, as a drag's do.
 *
 * @returns {number} how many columns were fitted
 */
function fitAllColumnsToContent() {
    const table = /** @type {HTMLTableElement | null} */ (document.querySelector("#media-table-wrapper .media-table"));
    if (!(table instanceof HTMLTableElement)) {
        return 0;
    }
    const fits = /** @type {HTMLElement[]} */ (Array.from(table.querySelectorAll("col[data-column-key]")))
        .map((col) => {
            const key = String(col.getAttribute("data-column-key") || "");
            return {col, key, width: key === "" ? 0 : measureColumnNaturalWidth(table, key)};
        })
        .filter(({width}) => width > 0);
    if (!appState.temporaryColumnWidths) {
        appState.temporaryColumnWidths = {};
    }
    for (const {col, key, width} of fits) {
        const value = `${Math.ceil(Math.max(25, width))}px`;
        appState.temporaryColumnWidths[key] = value;
        col.style.width = value;
    }
    if (fits.length > 0) {
        updateTableWidth();
        applyPinnedColumnOffsets();
        redrawCanvasColumns();
    }
    return fits.length;
}

/**
 * Fits each Auto and Fit Content column of a new canvas grid to its header and the grid's
 * first rows, an Auto column up to its maximum, while Auto-Expand Columns is on. It runs once
 * as the grid is built, before its first frame, so the columns never draw at another width
 * first. A width the session set by hand is kept. The grid then widens its columns to each
 * block of rows that arrives, a page the scroll reaches or a tree folder's files, because the
 * first rows can hold none of a column's widest values, as a library that opens with music
 * holds no subtitle tracks, and Fit Column to Content measures every row the grid holds. The
 * Folder view's grid also widens its columns to the folder values as they arrive, and every
 * grid widens them to a row a live update replaces.
 *
 * A font that is still loading at open is measured in the font the page falls back on, and an
 * icon of a style's mark is narrower there, so a cell with a mark for each of three tracks
 * would be cut. The columns are therefore fitted once more when the fonts have loaded, as Fit
 * Column to Content would fit them then. A part of a font that loads later, such as the
 * Cyrillic letters of IBM Plex Sans, which the browser loads when a cell first shows one, widens
 * the columns to every row the grid holds once it has loaded, after the grid has measured its
 * cells again.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 */
function fitColumnsAtOpen(grid) {
    if (!autoExpandColumnsEnabled()) {
        return;
    }
    const started = performance.now();
    fitGridColumns(grid);
    // A paged grid's block can hold only folders, whose own values Folder view shows in some
    // columns, so every block counts, where a tree folder counts once its files are listed.
    grid.onRows((rows) => (grid.listMode ? growColumnsToRows(grid, rows) : growColumns(grid, rows)));
    grid.onFolderValues((rows) => growColumns(grid, rows));
    // A live update puts a fresh copy of one row in place without a block arriving, and the
    // copy can show more than the row did, such as a subtitle track added to the file.
    grid.onReplace((row) => growColumns(grid, [row]));
    const fonts = document.fonts;
    // The grid's own listener, added when it was built, runs first and clears its measured cells.
    fonts?.addEventListener?.("loadingdone", () => growColumns(grid, [...grid.heldRows()]), {signal: grid.signal});
    if (fonts && fonts.status !== "loaded") {
        void fonts.ready.then(() => {
            if (!grid.destroyed && autoExpandColumnsEnabled()) {
                // The grid's own cache of measured cells holds the fallback font's widths until it is cleared.
                grid.restyle();
                fitGridColumns(grid);
            }
        });
    }
    // The table load benchmark reads what the fit adds to opening the table.
    performance.measure("media-grid-fit-at-open", {start: started});
}

/**
 * Fits a grid's Auto and Fit Content columns that the session has not sized by hand to the rows
 * it holds, an Auto column up to its maximum.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 */
function fitGridColumns(grid) {
    const table = grid.table;
    const fits = fittableColumns(table)
        .map(({col, key, maximum}) => ({col, measured: measureColumnNaturalWidth(table, key), maximum}))
        .filter(({measured}) => measured > 0)
        .map(({col, measured, maximum}) => ({col, width: Math.ceil(Math.max(25, Math.min(maximum, measured)))}));
    setFittedWidths(grid, fits);
}

/**
 * The Auto and Fit Content columns a fit may set, with each one's maximum: those the session
 * has not sized by hand.
 *
 * @param {HTMLTableElement} table
 * @returns {Array<{col: HTMLElement, key: string, maximum: number}>}
 */
function fittableColumns(table) {
    return /** @type {HTMLElement[]} */ (Array.from(table.querySelectorAll('col[data-width-mode="auto"], col[data-width-mode="fit-content"]')))
        .map((col) => {
            const key = String(col.getAttribute("data-column-key") || "");
            const configuredMaximum = parseFloat(String(col.getAttribute("data-auto-max-width") || "0")) || 0;
            // An Auto column without a maximum of its own takes the catalog's default ceiling,
            // MediaColumnReferenceCatalog::widthLevelToAutoMaximumPixels.
            const maximum = col.getAttribute("data-width-mode") === "auto"
                ? (configuredMaximum > 0 ? configuredMaximum : 600)
                : Number.POSITIVE_INFINITY;
            return {col, key, maximum};
        })
        .filter(({key}) => key !== "" && String(appState.temporaryColumnWidths?.[key] || "").trim() === "");
}

/**
 * Writes fitted widths to their columns and has the grid read its columns again. Each width is
 * also kept as the column's `data-fitted-width`, the width that shows the cells the fit measured,
 * which updateTableWidth() never draws an Auto column narrower than.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 * @param {Array<{col: HTMLElement, width: number}>} fits
 */
function setFittedWidths(grid, fits) {
    for (const {col, width} of fits) {
        col.style.width = `${width}px`;
        col.dataset.adaptiveBaseWidth = String(width);
        col.dataset.fittedWidth = String(width);
    }
    if (fits.length > 0) {
        updateTableWidth();
        applyPinnedColumnOffsets();
        grid.columnsChanged();
    }
}

/**
 * Widens a tree view's Auto and Fit Content columns to the files a folder just listed, while
 * Auto-Expand Columns is on, so they fit as the table's first rows do. A column only grows, up
 * to its maximum, so opening a folder never narrows what is shown. It reads only the rows that
 * arrived.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 * @param {import("app/grid-blocks").GridRow[]} rows
 */
function growColumnsToRows(grid, rows) {
    if (rows.some((row) => row.kind === "file")) {
        growColumns(grid, rows);
    }
}

/**
 * Widens a grid's Auto and Fit Content columns to the given rows while Auto-Expand Columns is
 * on, a column only growing and up to its maximum: each block of a paged grid as it arrives, a
 * tree folder's files as growColumnsToRows() hands them, or the Folder view's folder rows whose
 * values just arrived, because a folder's value, such as its size, can be wider than every file's.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 * @param {import("app/grid-blocks").GridRow[]} rows
 */
function growColumns(grid, rows) {
    if (!autoExpandColumnsEnabled() || grid.destroyed) {
        return;
    }
    const started = performance.now();
    const table = grid.table;
    const fits = fittableColumns(table)
        .map(({col, key, maximum}) => {
            const cells = grid.fitWidth(key, rows);
            const header = cells > 0 ? /** @type {HTMLElement | null} */ (table.querySelector(`thead th[data-column-key="${escapeAttributeSelector(key)}"]`)) : null;
            const measured = cells > 0 ? Math.max(cells, header ? measureHeaderNaturalWidth(header) : 0) : 0;
            // A column the window narrowed is still as wide as its stored base, which a fit
            // only raises.
            const drawn = grid.columns.find((column) => column.key === key)?.width ?? 0;
            const current = Math.max(drawn, parseFloat(String(col.dataset.adaptiveBaseWidth || "0")) || 0);
            return {col, width: Math.ceil(Math.max(25, Math.min(maximum, measured))), current: Math.ceil(current), measured};
        })
        .filter(({measured, width, current}) => measured > 0 && width > current);
    setFittedWidths(grid, fits);
    performance.measure("media-grid-fit-rows", {start: started});
}

/** Whether new canvas grids are handed to fitColumnsAtOpen() yet. */
let fitAtOpenBound = false;

/** Fits the columns of every canvas grid the page builds from now on, as the setting says. */
function installGridColumnFit() {
    if (!fitAtOpenBound) {
        fitAtOpenBound = true;
        onMediaGrid(fitColumnsAtOpen);
    }
}

/**
 * The canvas grid that draws this table's rows, or null. A table just swapped in has no grid
 * yet, because the grid is built after the header.
 *
 * @param {Element} table
 */
function canvasGridFor(table) {
    const grid = getMediaGrid();
    return grid && grid.table === table ? grid : null;
}

/** Draws the canvas grid's columns at the widths the header now has. */
function redrawCanvasColumns() {
    const table = document.querySelector("#media-table-wrapper .media-table");
    if (table) {
        canvasGridFor(table)?.columnsChanged();
    }
}

/**
 * Gives each pinned header cell its sticky offset and marks the pinned columns, which the
 * canvas grid reads from the header cells. Only a column whose pinned state changed is
 * touched.
 *
 * @param {number} [selectWidth] the select column's width, read before any width was written.
 *   Given, the offsets come from the `col` pixel widths and no layout is read. The caller
 *   passes it only where updateTableWidth reported that those widths are what renders.
 */
function applyPinnedColumnOffsets(selectWidth) {

    const table = document.querySelector("#media-table-wrapper .media-table");
    if (!table) {
        return;
    }
    if (!pinnedColumnsEnabled()) {
        return;
    }

    const headers = Array.from(table.querySelectorAll("thead th[data-column-key]"));
    /** @type {string[]} */
    const pinnedOrder = [];
    for (const th of /** @type {HTMLElement[]} */ (headers)) {
        if (/** @type {HTMLElement} */ (th).getAttribute("data-pinned") === "1") {
            pinnedOrder.push(String(/** @type {HTMLElement} */ (th).getAttribute("data-column-key") || ""));
        }
    }
    const lastPinnedKey = pinnedOrder.length > 0 ? pinnedOrder.at(-1) : null;

    // The previous pinned keys, so only a column whose state changed is touched.
    const previousPinned = Array.isArray(appState._lastPinnedKeys) ? appState._lastPinnedKeys : [];
    const selectTh = /** @type {HTMLElement | null} */ (table.querySelector('thead th[data-col-type="select"]'));
    const fromColumns = selectWidth !== undefined;
    // A drawn width rather than offsetWidth, which rounds the fraction an Auto column the
    // window narrows has, so a pinned column after it meets it without a seam or an overlap.
    let offset = fromColumns ? selectWidth : (selectTh ? selectTh.getBoundingClientRect().width : 0);
    /** @type {Record<string, number>} */
    const pinnedOffsets = {};
    for (const key of pinnedOrder) {
        pinnedOffsets[key] = offset;
        const selector = `[data-column-key="${escapeAttributeSelector(key)}"]`;
        const col = fromColumns ? /** @type {HTMLElement | null} */ (table.querySelector(`col${selector}`)) : null;
        const colWidth = col ? pixelWidth(col.style.width) : 0;
        if (colWidth > 0) {
            offset += colWidth;
            continue;
        }
        const th = /** @type {HTMLElement | null} */ (table.querySelector(`thead th${selector}`));
        offset += th ? th.getBoundingClientRect().width : 0;
    }

    /** @param {string} key @param {Element} el */
    const applyToCell = (key, el) => {
        const isPinnedNow = Object.prototype.hasOwnProperty.call(pinnedOffsets, key);
        const leftPx = isPinnedNow ? (pinnedOffsets[key] + "px") : "";
        const isLast = isPinnedNow && key === lastPinnedKey;
        const htmlEl = /** @type {HTMLElement} */ (el);
        if (isPinnedNow) {
            if (htmlEl.style.left !== leftPx) {
                htmlEl.style.left = leftPx;
            }
            if (!el.classList.contains("is-pinned-col")) {
                el.classList.add("is-pinned-col");
            }
            el.classList.toggle("is-pinned-last", isLast);
        } else {
            if (htmlEl.style.left !== "") {
                htmlEl.style.left = "";
            }
            if (el.classList.contains("is-pinned-col") || el.classList.contains("is-pinned-last")) {
                el.classList.remove("is-pinned-col", "is-pinned-last");
            }
        }
    };

    // The sweep over the columns whose pinned state may have changed.
    const changedKeys = new Set([...previousPinned, ...pinnedOrder]);
    changedKeys.forEach((key) => {
        if (!key) {
            return;
        }
        /** @type {HTMLElement[]} */ (Array.from(table.querySelectorAll(`[data-column-key="${escapeAttributeSelector(key)}"]`))).forEach((el) => {
            applyToCell(key, el);
        });
    });

    // The select header joins the tint when the first data column is pinned. See
    // `.is-before-pinned` in table.css for why this is a class.
    const selectHeader = table.querySelector('thead th[data-col-type="select"]');
    if (selectHeader) {
        selectHeader.classList.toggle("is-before-pinned", headers[0]?.getAttribute("data-pinned") === "1");
    }

    appState._lastPinnedKeys = pinnedOrder;
}

/**
 * A `col` style width in pixels, or 0 where it is empty or in another unit.
 *
 * @param {string} value
 * @returns {number}
 */
function pixelWidth(value) {
    const width = String(value || "").trim().toLowerCase();
    return /^\d+(\.\d+)?px$/.test(width) ? (parseFloat(width) || 0) : 0;
}

/**
 * The layout values that the table's width and its pinned offsets start from.
 *
 * No column write changes them, because the page sets the container's width and the select
 * column's own CSS sets its width. Read after a column write, either one forces a layout of
 * the header, so a caller that writes widths reads them first.
 *
 * @param {Element} table
 * @returns {{containerWidth: number, selectWidth: number, windowWidth: number}}
 */
function measureTableFrame(table) {
    const container = table.parentElement;
    const containerStyle = container ? window.getComputedStyle(container) : null;
    // The grid's end gap is the empty strip after the last column, which media-grid.css
    // declares, so a table that fills its container stops that far short of the edge.
    const reserved = containerStyle
        ? (parseFloat(containerStyle.paddingRight || "0") || 0)
            + (parseFloat(containerStyle.getPropertyValue("--media-grid-end-gap")) || 0)
        : 0;
    const selectTh = /** @type {HTMLElement | null} */ (table.querySelector('thead th[data-col-type="select"]'));
    return {
        containerWidth: container ? Math.max(0, container.clientWidth - reserved) : 0,
        selectWidth: selectTh ? selectTh.getBoundingClientRect().width : 0,
        windowWidth: window.innerWidth,
    };
}

/**
 * The width that shows a column's whole heading: its label's text, the cell's padding, and the
 * sort arrow where the column is sorted, in whole pixels. 0 for a column with no label.
 *
 * @param {HTMLElement|undefined} header the column's header cell
 * @returns {number}
 */
function headingWidth(header) {
    const label = header?.querySelector(".media-table-header-label");
    if (!header || !label) {
        return 0;
    }
    const style = getComputedStyle(header);
    const indicator = header.querySelector(".media-table-sort-indicator");
    const arrow = indicator
        ? indicator.getBoundingClientRect().width + (parseFloat(getComputedStyle(indicator).marginLeft) || 0)
        : 0;

    // scrollWidth rounds the text's width down, and a label a fraction of a pixel too narrow
    // ends in an ellipsis, so the text's own box is measured where the browser has one.
    let text = label.scrollWidth;
    if (typeof document.createRange === "function") {
        const range = document.createRange();
        range.selectNodeContents(label);
        text = Math.max(text, typeof range.getBoundingClientRect === "function" ? range.getBoundingClientRect().width : 0);
    }

    return Math.ceil(text + (parseFloat(style.paddingLeft) || 0) + (parseFloat(style.paddingRight) || 0) + arrow);
}

/**
 * Sets the table's width from its columns and each Auto column's width from its base and the
 * window's width, see scaleAutoWidth. Where the columns leave room the leftmost Auto column takes
 * it, and where they are a little wider than the container that column gives width back, down to
 * the width its heading needs, so the table does not scroll sideways. Where that is not enough the
 * table scrolls and the column keeps its width. A width the person set never narrows. It
 * reads the bases a fit stored and the auto columns' headings, and measures no cell. No auto column
 * draws narrower than its whole heading, the sort arrow of a sorted column included, or narrower
 * than the width a fit measured for its cells, so a fitted column shows in every window what Fit
 * Column to Content shows.
 *
 * @param {{containerWidth: number, selectWidth: number, windowWidth?: number}} [frame] layout read
 *   before any column write, which measureTableFrame explains. Omitted, it is read here, and a
 *   frame without a window width takes the window's.
 * @returns {boolean} whether the `col` widths are the rendered widths. They are not where the
 *   container is wider than the columns and no auto column takes the slack, because the
 *   browser then spreads the slack across every column.
 */
function updateTableWidth(frame) {
    const table = document.querySelector("#media-table-wrapper .media-table");
    // The Posters view's headers are as wide as their words, and the stylesheet spans the shell
    // with them. A width in pixels would keep the room of a scrollbar that appears later.
    if (!table || !table.querySelector("col[data-column-key]")) {
        return false;
    }

    const {containerWidth, selectWidth, windowWidth = window.innerWidth} = frame ?? measureTableFrame(table);

    // The read pass, which collects every width before anything is written. An auto column
    // keeps a stable base width, which the window's width scales.
    // The sticky checkbox column is in the total, so the table's width is accurate.
    let total = selectWidth;

    /** @type {Map<string, HTMLElement>} */
    const headerByKey = new Map();
    /** @type {HTMLElement[]} */ (Array.from(table.querySelectorAll("thead th[data-column-key]"))).forEach((th) => {
        const key = String(th.getAttribute("data-column-key") || "");
        if (key !== "") {
            headerByKey.set(key, th);
        }
    });

    /** @type {Array<{col: HTMLElement, base: number, scaled: number, floor: number}>} */
    const autoCols = [];
    /** @type {HTMLElement[]} */ (Array.from(table.querySelectorAll("col[data-column-key]"))).forEach((col) => {
        const key = String(col.getAttribute("data-column-key") || "");
        let px = 0;
        const isAutoMode = String(col.getAttribute("data-width-mode") || "").toLowerCase() === "auto";
        const hasUserWidth = String(appState.temporaryColumnWidths?.[key] || "").trim() !== "";

        if (isAutoMode && !hasUserWidth) {
            const storedBase = parseFloat(String(col.dataset.adaptiveBaseWidth || "0")) || 0;
            if (storedBase > 0) {
                px = storedBase;
            } else {
                px = pixelWidth(col.style.width);
                if (px === 0) {
                    const th = headerByKey.get(key);
                    px = th ? th.getBoundingClientRect().width : 0;
                }
            }
            px = Math.max(25, Math.round(px));
            // A provider column never narrows below its header, which the server reckons, and no
            // auto column draws narrower than its whole heading, the sort arrow of a sorted
            // column included, so a fit to the column's numbers never cuts its name.
            const heading = Math.max(headingWidth(headerByKey.get(key)), parseFloat(String(col.dataset.headerWidth || "0")) || 0);
            // A column a fit measured keeps the width that shows the cells it measured, as Fit
            // Column to Content shows them, so the window narrows only the widths a fit did not
            // measure, such as a preset's own while Auto-Expand Columns is off.
            const fitted = Math.min(px, parseFloat(String(col.dataset.fittedWidth || "0")) || 0);
            const floor = Math.max(heading, fitted);
            const scaled = Math.max(scaleAutoWidth(px, windowWidth, parseFloat(String(col.dataset.headerWidth || "0")) || 0), floor);
            autoCols.push({col, base: px, scaled, floor});
            total += scaled;
            return;
        }

        // The fast path reads no layout where the column already has a pixel width.
        px = pixelWidth(col.style.width);
        if (px === 0) {
            const th = headerByKey.get(key);
            // The fallback for a width that is not in pixels.
            px = th ? th.getBoundingClientRect().width : 0;
        }
        total += px;
    });

    // The write pass, which sets the auto columns' widths and the table's.
    if (total <= 0) {
        return false;
    }
    // Columns a little wider than the container would scroll the table sideways, so the leftmost
    // auto column, which takes the spare width in a wide window, gives that width back, down to
    // the width its heading needs, or that its cells need where a fit measured them. Where that is
    // not enough the table scrolls anyway, and the column keeps its width, because narrowing it
    // would hide names and save no scrolling.
    if (autoCols.length > 0 && containerWidth > 0 && total > containerWidth) {
        const first = autoCols[0];
        const over = total - containerWidth;
        if (first.scaled - first.floor >= over) {
            first.scaled -= over;
            total -= over;
        }
    }
    // Keep the sub-pixel slack, so the table fills the container.
    const slack = Math.max(0, containerWidth - total);
    if (autoCols.length > 0) {
        autoCols.forEach(({col, base, scaled}, position) => {
            // The leftmost auto column, which is usually the filename, takes the slack, so
            // a preset with few columns looks filled and the fixed columns are untouched.
            const next = scaled + (position === 0 ? slack : 0);
            const nextWidth = `${Number(next.toFixed(2))}px`;
            if (col.style.width !== nextWidth) {
                col.style.width = nextWidth;
            }
            if (String(col.dataset.adaptiveBaseWidth || "") !== String(base)) {
                col.dataset.adaptiveBaseWidth = String(base);
            }
        });
        total += slack;
    }
    /** @type {HTMLElement} */ (table).style.width = Math.max(total, containerWidth) + "px";
    return autoCols.length > 0 || total >= containerWidth;
}

/**
 * @param {string} columnKey
 * @param {string} widthPx
 */
function setTemporaryColumnWidth(columnKey, widthPx) {
    const key = String(columnKey || "").trim();
    if (key === "") {
        return;
    }

    const width = String(widthPx || "").trim();
    if (width === "") {
        return;
    }

    if (!appState.temporaryColumnWidths) {
        appState.temporaryColumnWidths = {};
    }
    appState.temporaryColumnWidths[key] = width;
    const col = /** @type {HTMLElement | null} */ (document.querySelector(`#media-table-wrapper .media-table col[data-column-key="${escapeAttributeSelector(key)}"]`));
    if (col) {
        col.style.width = width;
    }
    updateTableWidth();
}

export {
    applyPinnedColumnOffsets,
    applySoftMinimumWidths,
    applyTemporaryColumnWidths,
    collectActiveFilters,
    escapeAttributeSelector,
    fetchTableIfRowsArrivedUnderEmptyOverlay,
    fetchTableIfScanningOverlayShown,
    fitAllColumnsToContent,
    fitColumnToResidentRows,
    fitColumnsAtOpen,
    initMediaTableHeaderInteractions,
    installGridColumnFit,
    keepTableScroll,
    pinnedColumnsEnabled,
    positionOverlayOnWrapper,
    redrawCanvasColumns,
    refreshEmptyOverlayIfShown,
    rememberTableHorizontalScroll,
    restoreTableHorizontalScroll,
    restoreTableScroll,
    setMediaTableLoading,
    setTemporaryColumnWidth,
    showEmptyOverlay,
    updateTableWidth,
};
