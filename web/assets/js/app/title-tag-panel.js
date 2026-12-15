/**
 * The title commands on the media detail panel: the band's ⋯ menu, and the tag editor modal
 * it and the right-click Edit submenu open. It exports `openTitleCommands`,
 * `runTitleCommand`, `openTitleTagDialog` and `initTitleTagPanel`.
 *
 * The band renders a ⋯ button that carries the title, its folder, the folder's file count
 * and write refusal, and the connections that can edit it. A click opens the menu through
 * the right-click menu's builder, so the two kinds of menu look and behave alike.
 *
 * Every command covers the whole title, and the labels say so where a bare verb would read
 * as acting on the file the band shows. The order, the words and the submenus are the right-click
 * menu's of a title folder, and the folder commands are its own rows over the title's folder.
 * Move Title opens that menu's move dialog in title mode, and Delete Title its Delete dialog
 * in title mode. Each "Title in …" row of Edit opens app/title-edit-modal for one connection
 * that holds the title.
 *
 * "Title Tags" fetches `?edit=1`, the modal branch of partials/tags/title-strip.php, into
 * `#title-tag-dialog-mount`. It cannot expand inline, because the detail panel is a
 * fixed-height band with `overflow: hidden` and an editor opened inside it is clipped.
 */

import {parsePayload} from "app/json-payload";
import {requestJson} from "app/json-request";
import {registerActions} from "app/actions";
import {
    contextMenuClickedItem,
    ctxFileSubmenu,
    ctxFolderCopyRows,
    ctxFolderCopyToRow,
    ctxFolderEditRows,
    ctxFolderRenameRows,
    ctxFolderTransferRows,
    ctxItem,
    ctxRunTaskSubmenu,
    ctxScanSubmenu,
    ctxSubmenu,
    dismissContextMenu,
    editTitleRowsHtml,
    EPISODE_MATCHING_ACTION,
    handleFolderContextMenuAction,
    isContextMenuOpenFor,
    loadRowTitles,
    openEpisodeMatching,
    openFolderRow,
    openMoveDialog,
    openTrashDialog,
    presentContextMenu,
    runRowTitleAction,
} from "app/context-menus";
import {countText} from "app/count-formatter";
import {openMetadataChoices} from "app/metadata-choices";
import {openMetadataMatches} from "app/metadata-matches";
import {buildCrossPageTitleUrl, escapeHtml, nameHtml} from "app/core";
import {isMercureLive} from "app/mercure-stream";
import {pathNavJumpTo, pathNavOpenTitle} from "app/path-nav";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {canOpenOnThisMachine, revealLabel} from "app/desktop-open";
import {isDesktopShell} from "app/desktop-shell";
import {iconHtml} from "app/icons";
import {GLOBAL_READ_ONLY_REASON, isLibraryReadOnly, libraryAccessMenuRowHtml, readOnlyReason} from "app/library-access";
import {appState} from "app/state";
import {updatePanelLayout} from "app/panel-layout";
import {pinPopoverToAnchor, unpinPopover} from "app/popover-anchor";
import {clearSelection} from "app/row-selection";
import {applyModelToDom, selectFolder} from "app/selection-model";
import {initSharedTitleTagModal, initTitleTagEditorPicker, showSaveRefusal} from "app/title-tag-modal";
import {openTitleEditDialog} from "app/title-edit-modal";
import {toast} from "app/toast";

/** Where the editor modal is swapped in, which is a sibling of the media panel shell. */
const DIALOG_MOUNT_ID = "title-tag-dialog-mount";
/** The title a move command was opened for, until the move's task is known.
 * @type {TitleSubject|null} */
let pendingTitleSubject = null;
let pendingTitleMove = null;
let moveCheckTimer = 0;

/** Opens the new title path after its move task completes successfully. */
export function settleTitleMove(status) {
    if (!pendingTitleMove || !["completed", "completed_with_errors", "failed", "canceled"].includes(status)) {
        return;
    }
    const move = pendingTitleMove;
    pendingTitleMove = null;
    clearInterval(moveCheckTimer);
    moveCheckTimer = 0;
    if (status === "completed") {
        const currentPath = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-path"))?.value || "";
        if (currentPath === move.sourcePath) {
            if (move.titleId > 0) {
                pathNavOpenTitle(move.titleId, move.titleName, move.targetPath);
            } else {
                pathNavJumpTo(move.targetPath, "title", {trusted: true});
            }
        }
    } else {
        toast.error("The title move did not complete. View the task for details.", {placement: "stack"});
    }
}

/** Checks one move task after launch or while the live event connection is down. */
async function checkTitleMove() {
    const move = pendingTitleMove;
    if (!move) {
        return;
    }
    const response = await requestJson(`/ui/tasks/${move.jobId}`);
    try {
        if (!response.ok) {
            return;
        }
        const payload = response.data;
        if (pendingTitleMove?.jobId === move.jobId) {
            settleTitleMove(String(payload?.data?.job?.status || "").toLowerCase());
        }
    } catch {
        // The next live event or fallback check can still finish this move.
    }
}

/**
 * @typedef {object} TitleSubject The title a command acts on.
 * @property {string} id
 * @property {string} name
 * @property {string} path The title's folder, or "" for a title the scan has not placed.
 * @property {boolean} fileView Whether the band shows one of its files rather than the title.
 */

/**
 * Opens the title commands under the band's ⋯ button, or closes them when they are open.
 *
 * Every command covers the title's folder, so the folder commands are the right-click
 * menu's own rows with the title folder as their path, and they keep one behavior. The menu
 * is built with the right-click menu's builder for the same reason, which also gives it
 * submenus. It opens them toward the start edge, because the button sits at the end edge.
 *
 * @param {HTMLElement} button
 */
export function openTitleCommands(button) {
    if (isContextMenuOpenFor(button)) {
        dismissContextMenu();
        return;
    }
    const subject = titleSubjectOf(button);
    if (subject.id === "") {
        return;
    }
    const rect = button.getBoundingClientRect();
    button.setAttribute("aria-expanded", "true");
    const menu = presentContextMenu(titleCommandsHtml(button, subject), rect.right, rect.bottom + 4, {
        anchor: button,
        submenusStart: true,
        onDismiss: () => button.setAttribute("aria-expanded", "false"),
    });
    if (subject.path !== "") {
        void loadRowTitles(menu, [], [subject.path]);
    }
    menu.addEventListener("click", (event) => {
        const item = contextMenuClickedItem(event);
        if (!item) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        const action = String(item.getAttribute("data-action") || "");
        if (action === "copy-title-value") {
            runRowTitleAction(item, menu);
        }
        dismissContextMenu();
        if (action.startsWith("folder-") || action.startsWith("copy-folder") || action === "run-pinned-task") {
            const folderName = subject.path.split(/[\\/]/).filter(Boolean).pop() || subject.name;
            handleFolderContextMenuAction(action, subject.path, folderName, [subject.path], item.getAttribute("data-task-key"));
        } else if (action === "edit-title") {
            runTitleCommand(`edit-title:${Number(item.getAttribute("data-connection-id")) || 0}`, subject);
        } else if (action === EPISODE_MATCHING_ACTION) {
            openEpisodeMatching(item);
        } else {
            runTitleCommand(action, subject);
        }
    });
}

/**
 * @param {HTMLElement} button
 * @returns {TitleSubject}
 */
function titleSubjectOf(button) {
    return {
        id: String(button.dataset.mediaTitleId || ""),
        name: String(button.dataset.titleName || ""),
        path: String(button.dataset.titlePath || ""),
        fileView: button.dataset.fileView === "1",
    };
}

/**
 * The title commands, in the order and words of the Media Table's right-click menu of a title
 * folder, with its submenus. A title the scan has not placed has no folder, so it keeps only the
 * commands that need none: the title rows of Edit, and Delete Title.
 *
 * Moving and deleting a title change its files, so both carry the folder's write refusal,
 * as do the folder commands that write. Editing tags and running a task do not: a tag is not
 * a file, and the picker refuses a writing task on its own.
 *
 * @param {HTMLElement} button
 * @param {TitleSubject} subject
 * @returns {string}
 */
function titleCommandsHtml(button, subject) {
    const fileCount = Number(button.dataset.titleFileCount || 0);
    const summary = String(button.dataset.titleSummary || "");
    const noWrite = readOnlyReason(button);
    const off = noWrite === "" ? "" : " is-disabled";
    const why = noWrite === "" ? "" : ` data-tooltip="${escapeHtml(noWrite)}"`;
    const hasFolder = subject.path !== "";

    const files = fileCount === 1 ? "the title's file" : `all ${countText(fileCount, "file", "files")} of the title`;
    const covers = hasFolder && fileCount > 0 ? ` data-tooltip="${escapeHtml(`Each command covers ${files}, in any view`)}"` : "";
    let html = `<div class="menu-heading menu-heading--subject"${covers}>`
        + `<span class="menu-item-label">${nameHtml(subject.name)}</span>`
        + (hasFolder && summary !== "" ? `<span class="menu-item-meta">${escapeHtml(summary)}</span>` : "")
        + "</div>";
    html += '<div class="menu-sep"></div>';
    if (hasFolder) {
        html += ctxItem("go-to-title-folder", `${iconHtml("folder-open")} Open`);
        html += ctxItem(
            "open-title-new-tab",
            `<i class="fa-solid fa-arrow-up-right-from-square"></i> ${isDesktopShell() ? "Open in New Window" : "Open in New Tab"}`,
        );
        if (canOpenOnThisMachine()) {
            html += ctxItem("folder-desktop-reveal", `${iconHtml("folder-path")} ${revealLabel()}`);
        }
        if (fileCount > 0) {
            const named = fileCount === 1 ? "the File" : `All ${escapeHtml(countText(fileCount, "File", "Files"))}`;
            html += ctxItem("select-title-files", `${iconHtml("select-all")} Select ${named}`);
        }
        html += '<div class="menu-sep"></div>';
        html += ctxSubmenu(
            `${iconHtml("run-task")} Run Task`,
            ctxRunTaskSubmenu("folder-run-task", "", "", "", undefined, undefined, noWrite),
        );
        html += ctxScanSubmenu([subject.path], "", "");
    }
    html += ctxSubmenu(
        `${iconHtml("edit-item")} Edit`,
        (hasFolder ? ctxFolderEditRows(off, why) : "")
        + editTitleRowsHtml({titles: [{
            id: Number(subject.id),
            name: subject.name,
            path: subject.path,
            edit_connections: titleEditConnections(button),
            episode_orders: button.dataset.titleEpisodeOrders === "1",
            episode_matching: episodeMatchingOf(button),
            matches: button.dataset.titleMatches === "1",
        }]}, hasFolder),
    );
    if (hasFolder) {
        const noNewFile = isLibraryReadOnly() ? GLOBAL_READ_ONLY_REASON : "";
        html += ctxItem("folder-history", `${iconHtml("history")} History`);
        html += ctxItem("folder-title-history", `${iconHtml("history")} Title History`);
        html += '<div class="menu-sep"></div>';
        html += ctxSubmenu(`${iconHtml("copy-action")} Copy`, ctxFolderCopyRows());
        html += ctxFileSubmenu(
            ctxFolderTransferRows(off, why)
            + ctxItem("move-title", `${iconHtml("move-to")} Move Title\u2026`, off, why)
            + ctxFolderCopyToRow(noNewFile === "" ? "" : " is-disabled", noNewFile === "" ? "" : ` data-tooltip="${escapeHtml(noNewFile)}"`)
            + ctxFolderRenameRows(off, why),
        );
    }
    html += '<div class="menu-sep"></div>';
    html += ctxItem("delete-title", `${iconHtml("delete-item")} Delete Title\u2026`, ` menu-item--danger${off}`, why);
    html += libraryAccessMenuRowHtml();
    return html;
}

/**
 * Where the series' card stands on Episode Matching, from the button's
 * `data-title-episode-matching`, which the Edit submenu opens in place of setting the series'
 * order, or undefined when the button names none.
 *
 * @param {HTMLElement} button
 * @returns {{url: string, tooltip: string} | {why: string} | undefined}
 */
function episodeMatchingOf(button) {
    const place = parsePayload(button.dataset.titleEpisodeMatching || "null");
    if (place && typeof place === "object" && typeof place.url === "string") {
        return {url: place.url, tooltip: String(place.tooltip || "")};
    }
    return place && typeof place === "object" && typeof place.why === "string" ? {why: place.why} : undefined;
}

/**
 * The connections whose Edit Title the menu offers, from the button's
 * `data-title-edit-connections`, in the order the panel lists them.
 *
 * @param {HTMLElement} button
 * @returns {Array<{connection_id: number, name: string}>}
 */
function titleEditConnections(button) {
    const list = parsePayload(button.dataset.titleEditConnections || "[]");
    if (!Array.isArray(list)) {
        return [];
    }
    return list
        .map((entry) => ({connection_id: Number(entry?.connection_id || 0), name: String(entry?.name || "")}))
        .filter((entry) => Number.isInteger(entry.connection_id) && entry.connection_id > 0 && entry.name !== "");
}

/**
 * Runs one title command, from the band's ⋯ menu or from a right-click Edit submenu's title
 * rows.
 *
 * Move Title and the folder commands delegate to the dialogs the right-click menu owns. A
 * title is its folder for those operations, and a second implementation is a second set of
 * behaviors to keep in step.
 *
 * @param {string} action
 * @param {TitleSubject} subject
 */
export function runTitleCommand(action, subject) {
    if (action.startsWith("edit-title:")) {
        // The dialog's Edit Title Tags, Move Title and Delete Title buttons run the same
        // commands, so each keeps one behavior.
        openTitleEditDialog(subject.id, Number(action.slice("edit-title:".length)), (next) => {
            runTitleCommand(next, subject);
        });
        return;
    }
    switch (action) {
        case "select-title-files":
            selectTitleFiles(subject.path);
            break;
        case "go-to-title-folder":
            openFolderRow(subject.path);
            break;
        case "open-title-new-tab":
            window.open(buildCrossPageTitleUrl(Number(subject.id), subject.name, appState.titleKeepsFilterPreset), "_blank", "noopener");
            break;
        case "edit-tags":
            openTitleTagDialog(subject.id, subject.fileView);
            break;
        case "metadata-choices":
            openMetadataChoices([Number(subject.id)]);
            break;
        case "metadata-matches":
            openMetadataMatches(Number(subject.id));
            break;
        case "move-title":
            if (subject.path !== "") {
                pendingTitleSubject = subject;
                openMoveDialog([], [subject.path], "titles", true);
            }
            break;
        case "delete-title":
            openTrashDialog([], [], {titleIds: [subject.id], mode: "titles", titleLocked: true});
            break;
    }
}

/**
 * Makes the title's folder the selection, as checking its folder row does, so it covers files
 * the table has not loaded. The panel then shows the selection.
 *
 * @param {string} titlePath
 */
function selectTitleFiles(titlePath) {
    if (titlePath === "") {
        return;
    }
    clearSelection();
    selectFolder(titlePath);
    applyModelToDom();
    updatePanelLayout();
}

/**
 * Fetches the editor modal for one title and swaps it into the dialog mount.
 *
 * The editor saves into the title's tag lane, `#title-tags-{id}`, which the band draws. A
 * right-click on a row of another title finds no lane, and HTMX sends no request whose target
 * is missing, so a hidden stand-in takes the lane's place until the dialog closes.
 *
 * @param {string} titleId
 * @param {boolean} fileView
 */
export function openTitleTagDialog(titleId, fileView) {
    const mount = document.getElementById(DIALOG_MOUNT_ID);
    if (!mount || !window.htmx || typeof window.htmx.ajax !== "function") {
        return;
    }
    if (!document.getElementById(`title-tags-${titleId}`)) {
        const standIn = document.createElement("div");
        standIn.hidden = true;
        standIn.setAttribute("data-title-tag-stand-in", "");
        const lane = document.createElement("span");
        lane.id = `title-tags-${titleId}`;
        standIn.append(lane);
        mount.after(standIn);
    }
    dialogOpener = focusedOpener();
    const query = fileView ? "?edit=1&file_view=1" : "?edit=1";
    void /** @type {any} */ (window.htmx).ajax("GET", `/partials/title/${titleId}/tags${query}`, {
        target: `#${DIALOG_MOUNT_ID}`,
        swap: "innerHTML",
    });
}

/** @type {HTMLElement|null} */
let dialogOpener = null;
/** @type {import("app/escape-layers").EscapeLayer|null} */
let dialogEscapeLayer = null;

/** Removes the editor modal from the page, and the picker inside it. */
function closeTitleTagDialog() {
    dialogEscapeLayer?.release();
    dialogEscapeLayer = null;
    document.getElementById(DIALOG_MOUNT_ID)?.replaceChildren();
    document.querySelectorAll("[data-title-tag-stand-in]").forEach((standIn) => standIn.remove());
    initTitleTagEditorPicker();
}

registerActions({
    "title-commands.open": (element) => openTitleCommands(/** @type {HTMLElement} */ (element)),
});

// The linked-tag panel behind the collapsed count and overflow chips.
//
// The library stats header reveals its chip tooltips with a CSS `:hover` rule alone. That
// cannot work here, because `.media-panel-view` sets `overflow: hidden`, which the idle panel
// opts out of with `.media-panel-view--idle` and the details panel does not, and no z-index lifts
// a child out of an overflow clip, so the panel is sliced off at the band's edge. It is
// unhidden and pinned as a fixed layer instead, through the app/popover-anchor math the
// combobox menu uses.

/** @type {HTMLElement|null} */
let openHoverPanel = null;
/** @type {HTMLElement|null} */
let openHoverTrigger = null;
/** @type {import("app/escape-layers").EscapeLayer|null} */
let hoverEscapeLayer = null;
/** @type {number} */
let hoverCloseTimer = 0;

/** @param {HTMLElement} chip */
function openHoverPanelFor(chip) {
    const panel = /** @type {HTMLElement|null} */ (chip.querySelector("[data-title-tag-hover-panel]"));
    if (!panel) {
        return;
    }
    window.clearTimeout(hoverCloseTimer);
    if (openHoverPanel && openHoverPanel !== panel) {
        hideHoverPanel();
    }
    panel.hidden = false;
    openHoverPanel = panel;
    openHoverTrigger = chip;
    // Escape closes the panel and returns focus to its chip.
    hoverEscapeLayer = pushLayer({element: panel, dismiss: hideHoverPanel, returnFocus: chip});
    chip.setAttribute("aria-expanded", "true");
    pinPopoverToAnchor(chip, panel, {zIndex: "300"});
}

function hideHoverPanel() {
    hoverEscapeLayer?.release();
    hoverEscapeLayer = null;
    if (!openHoverPanel) {
        return;
    }
    openHoverPanel.hidden = true;
    unpinPopover(openHoverPanel);
    openHoverTrigger?.setAttribute("aria-expanded", "false");
    openHoverPanel = null;
    openHoverTrigger = null;
}

/** Closes after a beat, so the pointer can cross the gap into the panel. */
function scheduleHoverClose() {
    window.clearTimeout(hoverCloseTimer);
    hoverCloseTimer = window.setTimeout(() => {
        if (!openHoverTrigger?.contains(document.activeElement)) {
            hideHoverPanel();
        }
    }, 160);
}

/**
 * The page-level wiring: dismissing the dialog, the tag search box, and closing the dialog
 * once a save, or a rule exclusion, has come back successfully.
 *
 * main.js registers it once. The handlers are delegated, so they keep working across every
 * swap of the dialog and of the detail panel.
 */
export function initTitleTagPanel() {
    initSharedTitleTagModal();

    document.body.addEventListener("ctx:pathMoved", (event) => {
        const detail = /** @type {CustomEvent} */ (event).detail || {};
        const subject = pendingTitleSubject;
        const sourcePath = subject?.path || "";
        if (!subject || !sourcePath || !Array.isArray(detail.folderPaths) || !detail.folderPaths.includes(sourcePath)) {
            return;
        }
        pendingTitleSubject = null;
        const jobId = Number(detail.jobId || 0);
        const destination = String(detail.destinationPath || "");
        if (jobId < 1 || destination === "") {
            return;
        }
        const folderName = sourcePath.split(/[\\/]/).filter(Boolean).pop() || "";
        const separator = destination.lastIndexOf("\\") > destination.lastIndexOf("/") ? "\\" : "/";
        const targetPath = destination.replace(/[\\/]+$/, "") + separator + folderName;
        pendingTitleMove = {jobId, sourcePath, targetPath, titleId: Number(subject.id || 0), titleName: subject.name};
        clearInterval(moveCheckTimer);
        moveCheckTimer = setInterval(() => {
            if (!isMercureLive()) {
                void checkTitleMove();
            }
        }, 5000);
        void checkTitleMove();
    });
    window.addEventListener("task-progress-event", (event) => {
        const detail = parsePayload(/** @type {CustomEvent} */ (event).detail);
        if (pendingTitleMove && Number(detail?.task_job_id || detail?.job_id || 0) === pendingTitleMove.jobId) {
            settleTitleMove(String(detail.status || "").toLowerCase());
        }
    });
    // A move that ended while live updates were down sent its end to nobody.
    document.body.addEventListener("live-updates-opened", () => {
        if (pendingTitleMove) {
            void checkTitleMove();
        }
    });

    // The count and overflow chips share a fixed popup. Delegated events keep it working
    // after the detail panel swaps to another title.
    document.body.addEventListener("pointerover", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const chip = target?.closest("[data-title-tag-hover]");
        if (chip) {
            openHoverPanelFor(/** @type {HTMLElement} */ (chip));
        } else if (openHoverPanel && !target?.closest("[data-title-tag-hover-panel]")) {
            scheduleHoverClose();
        }
    });
    document.body.addEventListener("pointerout", (event) => {
        const related = event instanceof PointerEvent && event.relatedTarget instanceof Element
            ? event.relatedTarget
            : null;
        if (related?.closest("[data-title-tag-hover], [data-title-tag-hover-panel]")) {
            return;
        }
        scheduleHoverClose();
    });
    document.body.addEventListener("focusin", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const chip = target?.closest("[data-title-tag-hover]");
        if (chip) {
            openHoverPanelFor(/** @type {HTMLElement} */ (chip));
        } else if (openHoverPanel) {
            hideHoverPanel();
        }
    });
    document.body.addEventListener("focusout", (event) => {
        const related = event.relatedTarget instanceof Element ? event.relatedTarget : null;
        if (!related?.closest("[data-title-tag-hover]")) {
            scheduleHoverClose();
        }
    });
    document.body.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const chip = target?.closest("[data-title-tag-hover]");
        if (chip && !target?.closest("[data-title-tag-hover-panel]")) {
            openHoverPanelFor(/** @type {HTMLElement} */ (chip));
        } else if (!chip && openHoverPanel) {
            hideHoverPanel();
        }
    });
    document.addEventListener("keydown", (event) => {
        const target = event.target instanceof HTMLElement ? event.target : null;
        if ((event.key === "Enter" || event.key === " ") && target?.matches("[data-title-tag-hover]")) {
            event.preventDefault();
            event.stopPropagation();
            openHoverPanelFor(target);
        }
    }, true);
    // A pinned panel is a fixed layer with no relationship to the row it came from, so it
    // goes the moment the panel behind it is replaced, and then alone. HTMX events bubble to
    // body from every live region, so hiding on any swap lets the sidebar task widget tear
    // this panel down every few seconds for the length of a library scan. The swap target
    // says what is being replaced.
    document.body.addEventListener("htmx:beforeSwap", (event) => {
        const target = event.target;
        if (openHoverPanel && target instanceof Element && target.contains(openHoverPanel)) {
            hideHoverPanel();
        }
    });

    document.body.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }
        if (target.closest("[data-title-tag-dialog-close]")) {
            closeTitleTagDialog();
            return;
        }
        // A click on the backdrop closes it, and a click on the dialog inside does not.
        if (target.matches(".title-tag-dialog-backdrop")) {
            closeTitleTagDialog();
        }
    });

    // Filter the tri-state chip list in the bulk dialog as the text is typed. The
    // single-title editor has no search box of its own, because its picker's input is the
    // search, and the bulk dialog's list is checkboxes, because only a checkbox can say
    // mixed, so that list still needs one.
    document.body.addEventListener("input", (event) => {
        const input = event.target instanceof HTMLInputElement ? event.target : null;
        if (!input || !input.hasAttribute("data-title-tag-search")) {
            return;
        }
        const needle = input.value.trim().toLowerCase();
        const scope = input.closest(".modal-content") || document;
        scope.querySelectorAll("[data-tag-label]").forEach((node) => {
            const label = /** @type {HTMLElement} */ (node);
            const matches = needle === "" || String(label.dataset.tagLabel || "").includes(needle);
            label.hidden = !matches;
        });
    });

    // The editor modal arrives as a swap into the dialog mount, so its picker is built here
    // rather than at page init, and rebuilt on every swap, because the panel behind it is
    // fetched again on every row click.
    document.body.addEventListener("htmx:afterSwap", (event) => {
        const target = event.target;
        if (target instanceof Element && target.id === DIALOG_MOUNT_ID) {
            initTitleTagEditorPicker();
            // Escape closes the dialog and nothing else, so the detail panel that opened it
            // keeps the reader's place. A picker, a menu or the New Tag dialog opened inside
            // it is a layer above it and closes first.
            const backdrop = target.querySelector(".title-tag-dialog-backdrop");
            if (backdrop instanceof HTMLElement) {
                dialogEscapeLayer = pushLayer({element: backdrop, dismiss: closeTitleTagDialog, returnFocus: dialogOpener});
            }
        }
    });

    // The save posts to the strip rather than to the dialog, so the dialog is taken down here
    // once the response is in. A save an app reverted or refused answers with the editor
    // again, retargeted into the dialog mount, and the dialog stays open on it. A save the
    // server refused swaps nothing, so its footer says why.
    document.body.addEventListener("htmx:afterRequest", (event) => {
        const detail = /** @type {{elt?: Element, xhr?: XMLHttpRequest}} */
            (/** @type {CustomEvent} */ (event).detail || {});
        if (!(detail.elt instanceof HTMLFormElement) || !detail.elt.matches(".title-tag-editor-form")) {
            return;
        }
        const status = detail.xhr ? detail.xhr.status : 0;
        if (status < 200 || status >= 300) {
            showSaveRefusal(detail.elt, detail.xhr);
        } else if (!detail.xhr?.getResponseHeader("HX-Retarget")) {
            closeTitleTagDialog();
        }
    });
}
