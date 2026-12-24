/**
 * The right-click menus of the media table and the dialogs they open.
 *
 * It builds the file, folder and mixed context menus, positions and dismisses them, and
 * runs the action each row names: the clipboard copies, the desktop open and reveal rows,
 * the move, copy, rename, bulk rename, Edit submenu, title tag dialogs, the trash
 * confirms, and the task picker entries.
 *
 * A dialog is fetched as a server partial into #ctx-dialog-anchor, and the server reports
 * the outcome through the `ctx:*` events wired in `wireCtxDialogHtmxEvents`. A path stored
 * in the database is the server's form of it, so every request sends that form and only a
 * displayed path goes through `displayPath()`.
 */

import {requestJson} from "app/json-request";
import {countNoun, countText, formatCount} from "app/count-formatter";
import {openMetadataChoices} from "app/metadata-choices";
import {openMetadataMatches} from "app/metadata-matches";
import {initReleaseInfoForm} from "app/release-info";
import {registerActions} from "app/actions";
import {initBulkRenameDialog} from "app/bulk-rename";
import {browserSystemName, clientMounts, clientPathHeading, displayPath, hasClientMounts, pathBaseName, pathSegments, toClientPath, toForwardSlashes} from "app/client-paths";
import {copyText} from "app/clipboard";
import {closeColumnBuilder} from "app/column-builder";
import {buildCrossPagePathNavUrl, escapeHtml, extractErrorMessage, isMediaTablePage, nameHtml, partsHtml, pathHtml} from "app/core";
import {confirmDialog} from "app/confirm";
import {csrfToken, csrfHeaders} from "app/csrf";
import {beginDelayedButtonBusy, beginDelayedDialogBusy} from "app/ctx-busy";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {GLOBAL_READ_ONLY_REASON, isLibraryReadOnly, libraryAccessMenuRowHtml, readOnlyReason} from "app/library-access";
// Two hosts can act on the three desktop items; which one this is lives in that module.
import {canOpenOnThisMachine, openOnThisMachine, revealLabel} from "app/desktop-open";
import {isDesktopShell, launchUserApp} from "app/desktop-shell";
import {knownUserAppNames, missingAppNote, resolveOpenAction} from "app/opening-rules";
import {importFromPicker} from "app/drop-import";
import {openUploadDialog} from "app/file-upload";
import {ASK_CONNECTIONS_ACTION, askConnectionsToRescan, confirmScanAction, quickScanOptions} from "app/media-table-scan";
import {dismissToastsWithin, toast} from "app/toast";
import {DRY_RUN_EDIT_EVENT, taskKey} from "app/dom";
import {closeFilterBuilder} from "app/filter-builder";
import {destroyDestinationFields, toggleDestinationBrowse} from "app/destination-field";
import {iconClasses, iconGlyph, iconHtml} from "app/icons";
import {htmxRequestOrigin} from "app/htmx-origin";
import {htmxValuesOf, jsonBodySource} from "app/htmx-json-body";
import {setInlineStatus} from "app/inline-status";
import {serviceIcon} from "app/service-icons";
import {logoHtml} from "app/logo";
import {connectionCovers} from "app/path-media-servers";
import {updatePanelLayout} from "app/panel-layout";
import {closePreviewModal, isPreviewableExtension, openCliViewerModal, openInternalXmlWindow, openPreviewModal} from "app/preview-modals";
import {focusRowKey} from "app/row-focus";
import {gridFileRowElement, gridFolderRowElement, gridRowElement, rowElementFocusKey} from "app/grid-row-element";
import {getMediaGrid, onMediaGrid} from "app/media-grid";
import {gridMirror} from "app/grid-mirror";
import {copyRows} from "app/copy-rows";
import {pendRemoval, pendRename} from "app/grid-pending";
import {showRowMenuKeys} from "app/row-menu-keys";
import {laneRowForFile, openRowTaskLog} from "app/row-status";
import {getRowIdFromElement, getUnifiedSelection, syncMasterCheckbox} from "app/row-selection";
import {applyModelToDom, getSelectedFileIds, isPathWithin} from "app/selection-model";
import {
    getSelectionSummarySnapshot,
    selectionFilterParams,
    whenSelectionCounted,
} from "app/selection-summary";
import {isSelectionCounting, selectionReadoutText} from "app/selection-count-text";
import {appState} from "app/state";
import {hideSubmenu, showSubmenu, wireSubmenus} from "app/submenus";
import {escapeAttributeSelector} from "app/table-layout";
import {closeHistoryModal, openHistoryModal} from "app/history-modal";
import {queueAffectedRowsForTask} from "app/row-status";
import {closeTaskPicker, connectionRefusal, getTaskDefByKey, launchPinnedTask, openTaskPicker, setActionsLine, setActionsStatus, settingRefusal, tableLaunchTargets, tableMayNarrow, toolRefusal} from "app/task-picker";
import {navigateToFolderPath} from "app/tree-view";
import {expandAllInTree} from "app/grid-tree";
import {openEpisodeOrder} from "app/set-episode-order";
import {runTitleCommand} from "app/title-tag-panel";
import {applyTrashMode} from "app/trash-dialog";
import {openMenu} from "app/menu-controller";
import {opensTowardStart, pinPopoverToAnchor, trackAnchor} from "app/popover-anchor";
import {setValueTitle, valueTitleHtml} from "app/value-title";

/** Returns a cell's values, including values represented by icons. */
export function readCellText(cell) {
    if (!cell) {
        return "";
    }
    if (!cell.querySelector('.style-deco[data-style-icon-only="true"]')) {
        return String(cell.textContent || "").trim();
    }
    const copy = /** @type {HTMLElement} */ (cell.cloneNode(true));
    copy.querySelectorAll('.style-deco[data-style-icon-only="true"]').forEach((decoration) => {
        decoration.replaceWith(document.createTextNode(decoration.getAttribute("data-tooltip") || decoration.getAttribute("title") || ""));
    });
    return String(copy.textContent || "").trim();
}

/** @type {HTMLElement | null} */
let activeContextMenu = null;
/** The control the active menu hangs from, such as the band's title commands button. */
/** @type {HTMLElement | null} */
let activeContextMenuAnchor = null;
/** Runs once when the active menu goes, so its anchor can say it is closed. */
/** @type {(() => void) | null} */
let activeContextMenuOnDismiss = null;
/** Removes the active menu's document-level dismiss listener, or its arm timer. */
/** @type {(() => void) | null} */
let activeContextMenuCleanup = null;
/** Whether a key is running a menu item, which closes the menu before its title rows could load. */
let menuForKey = false;
/** @type {HTMLElement | null} */
let activeCtxDialog = null;

/** @type {import("app/menu-controller").MenuHandle|null} */
let contextMenuHandle = null;
/**
 * The control focused when the last context menu opened, which a dialog it opens returns to.
 * @type {HTMLElement | null}
 */
let contextMenuOpener = null;
/** @type {import("app/escape-layers").EscapeLayer|null} */
let ctxDialogEscapeLayer = null;
/** @type {HTMLElement | null} */
let ctxDialogOpener = null;

/** @type {WeakMap<HTMLFormElement, () => void>} */
const pendingCtxForms = new WeakMap();

/**
 * Loads a CTX partial and shows a delayed dialog loader during the request.
 *
 * A dialog opened on a selection passes the selection as `params`, and the request then posts
 * them as a JSON body to the dialog's `/open` address, because a selection of thousands of rows
 * is too long for an address and too many fields for a form. Any answer that is not a success
 * says so in a toast, so a dialog never fails without a word.
 *
 * @param {string} url  the dialog's address, with its query when `params` is not given
 * @param {URLSearchParams} [params]  the selection and the dialog's other parameters
 */
export function loadCtxDialog(url, params) {
    if (!window.htmx) {
        return;
    }
    const endBusy = beginDelayedDialogBusy();
    // A request element of its own tells this request's answer from every other's.
    const source = jsonBodySource();
    let failure = "";
    const onAnswer = (/** @type {Event} */ event) => {
        if (htmxRequestOrigin(event) === source && failure === "") {
            failure = ctxDialogFailure(/** @type {CustomEvent} */ (event).detail?.xhr);
        }
    };
    document.addEventListener("htmx:afterRequest", onAnswer);
    Promise.resolve(window.htmx.ajax(params ? "POST" : "GET", params ? url + "/open" : url, {
        source, target: "#ctx-dialog-anchor", swap: "innerHTML",
        ...(params ? {values: htmxValuesOf(params)} : {}),
    })).catch(() => {
        failure = failure || CTX_DIALOG_UNANSWERED;
    }).finally(() => {
        document.removeEventListener("htmx:afterRequest", onAnswer);
        source.remove();
        endBusy();
        // A toast sits in the topmost dialog, which for a slow answer is the loading dialog, so
        // the failure is told once that dialog has closed, or it would close with it.
        if (failure !== "") {
            toast.error(failure);
        }
    });
}

/** What a dialog that got no answer says. */
const CTX_DIALOG_UNANSWERED = "The dialog did not open, because the server did not answer.";

/**
 * The sentence a dialog's answer that is not a success shows, or "" for a success.
 *
 * A 401 says nothing, because the page is already on its way to sign in again. An answer that
 * names its reason in JSON shows that reason, and any other names its error number.
 *
 * @param {XMLHttpRequest | undefined} xhr
 * @returns {string}
 */
export function ctxDialogFailure(xhr) {
    const status = Number(xhr?.status || 0);
    if (status === 0) {
        return CTX_DIALOG_UNANSWERED;
    }
    if (status < 300 || status === 401) {
        return "";
    }
    let reason = "";
    try {
        reason = extractErrorMessage(JSON.parse(String(xhr?.responseText || "")), "").trim();
    } catch {
        // An answer that is not JSON names no reason of its own.
    }
    return reason !== ""
        ? reason
        : `The dialog did not open, because the server answered with error ${status}. The Events page may say why.`;
}

/**
 * Reports a menu action in the Actions area only if it lasts past the delay.
 *
 * @param {string} message
 * @returns {() => boolean}
 */
function beginDelayedActionBusy(message) {
    let shown = false;
    const timer = window.setTimeout(() => {
        shown = true;
        setActionsStatus(message, "busy");
    }, 300);
    return () => {
        window.clearTimeout(timer);
        return shown;
    };
}

/** @type {WeakMap<Element, () => Promise<boolean>>} */
const ctxDialogDismissGuards = new WeakMap();

/**
 * Registers a close-time guard for one dialog root.
 *
 * The guard returns whether the dismissal may proceed.
 *
 * @param {Element} dialogEl
 * @param {() => Promise<boolean>} guard
 */
function setCtxDialogDismissGuard(dialogEl, guard) {
    ctxDialogDismissGuards.set(dialogEl, guard);
}

/** @returns {void} */
function dismissContextMenu() {
    contextMenuHandle?.release();
    contextMenuHandle = null;
    if (activeContextMenuCleanup) {
        activeContextMenuCleanup();
        activeContextMenuCleanup = null;
    }
    if (activeContextMenu) {
        activeContextMenu.remove();
        activeContextMenu = null;
    }
    activeContextMenuAnchor = null;
    const onDismiss = activeContextMenuOnDismiss;
    activeContextMenuOnDismiss = null;
    onDismiss?.();
}

/**
 * Whether the open menu hangs from this control, so a second click on the control closes it.
 * @param {Element | null} anchor
 * @returns {boolean}
 */
function isContextMenuOpenFor(anchor) {
    return activeContextMenu !== null && anchor !== null && activeContextMenuAnchor === anchor;
}

/**
 * Builds and presents a context menu at (x, y).
 *
 * It appends the menu to the body, makes it the active menu, positions it with
 * viewport-edge detection refined after paint once the dimensions are known, focuses it,
 * wires the submenu hover behavior and opens it under app/menu-controller, which closes it
 * on an outside click. The caller attaches its own click handler for the menu's actions.
 *
 * A menu that hangs from a control at the window's end edge, such as the band's title
 * commands, passes `submenusStart`, so its submenus open toward the start edge first.
 *
 * A menu given an `anchor` hangs under that control instead of at (x, y). It lines up with
 * the control's left or right edge by the rule a combobox menu follows, and it follows the
 * control while the page scrolls.
 *
 * @param {string} html  the menu's inner HTML
 * @param {number} x
 * The arrow keys move through the menu and its submenus, as {@link wireContextMenuKeys} says.
 * A menu opened from the keyboard passes `focusFirst`, so its first row takes the focus.
 *
 * @param {number} y
 * @param {{anchor?: HTMLElement, submenusStart?: boolean, onDismiss?: () => void, focusFirst?: boolean}} [options]
 * @returns {HTMLElement} the presented menu element
 */
function presentContextMenu(html, x, y, options = {}) {
    dismissContextMenu();

    const menu = document.createElement("div");
    menu.className = "menu menu--fixed ctx-menu";
    menu.setAttribute("tabindex", "-1");
    menu.setAttribute("role", "menu");
    if (options.submenusStart) {
        menu.dataset.submenus = "start";
    }
    menu.innerHTML = html;
    document.body.appendChild(menu);
    activeContextMenu = menu;
    activeContextMenuAnchor = options.anchor || null;
    activeContextMenuOnDismiss = options.onDismiss || null;

    // Position with viewport-edge detection, after paint, so the dimensions are known.
    const placeMenu = () => {
        const rect = menu.getBoundingClientRect();
        const vw = window.innerWidth;
        const vh = window.innerHeight;
        let left = x;
        let top = y;
        if (left + rect.width > vw - 8) {
            left = x - rect.width;
        }
        if (top + rect.height > vh - 8) {
            top = y - rect.height;
        }
        left = Math.max(4, left);
        top = Math.max(4, top);
        menu.style.left = left + "px";
        menu.style.top = top + "px";
    };

    const anchor = options.anchor;
    /** @type {(() => void) | null} */
    let stopTracking = null;
    if (anchor) {
        const pin = {end: opensTowardStart(anchor)};
        pinPopoverToAnchor(anchor, menu, pin);
        stopTracking = trackAnchor(anchor, menu, pin);
    } else {
        // Place it once, then refine after the render.
        menu.style.left = x + "px";
        menu.style.top = y + "px";
        requestAnimationFrame(placeMenu);
    }
    // The menu controller closes any other open menu and closes this one on a click outside
    // it and its anchor. Escape gives focus back to what had it, usually the row.
    contextMenuOpener = focusedOpener();
    contextMenuHandle = openMenu({
        element: menu,
        anchor: anchor ?? null,
        dismiss: dismissContextMenu,
        returnFocus: contextMenuOpener,
    });
    menu.focus();

    // Submenu hover behavior, and the keys.
    wireSubmenus(menu);
    wireContextMenuKeys(menu);
    if (options.focusFirst) {
        focusMenuRowAt(menu, 0);
    }

    activeContextMenuCleanup = () => {
        stopTracking?.();
    };

    return menu;
}

/** @param {boolean} [force] */
function dismissCtxDialog(force = false) {
    const anchor = document.getElementById("ctx-dialog-anchor");
    const fromAnchor = anchor instanceof HTMLElement ? anchor.querySelector(".modal-backdrop") : null;
    const dialogRoot = fromAnchor instanceof HTMLElement ? fromAnchor : activeCtxDialog;
    if (!force && dialogRoot instanceof Element) {
        const guard = ctxDialogDismissGuards.get(dialogRoot);
        if (typeof guard === "function") {
            void Promise.resolve(guard()).then((ok) => {
                if (ok) {
                    dismissCtxDialog(true);
                }
            });
            return;
        }
    }
    ctxDialogEscapeLayer?.release();
    ctxDialogEscapeLayer = null;
    const active = document.activeElement;
    const focusLeaves = !(active instanceof HTMLElement) || active === document.body
        || Boolean(anchor?.contains(active)) || active.closest(".confirm-backdrop") !== null;
    if (activeCtxDialog) {
        destroyDestinationFields(activeCtxDialog);
        dismissToastsWithin(activeCtxDialog);
        activeCtxDialog.remove();
        activeCtxDialog = null;
    }
    if (anchor instanceof HTMLElement) {
        destroyDestinationFields(anchor);
        dismissToastsWithin(anchor);
    }
    if (focusLeaves && ctxDialogOpener?.isConnected) {
        ctxDialogOpener.focus();
    }
    ctxDialogOpener = null;
    anchor?.dispatchEvent(new Event("ctx:dialogDismissed"));
    if (anchor && anchor.innerHTML.trim() !== "") {
        anchor.innerHTML = "";
    }
}

/**
 * Puts a dialog HTMX has swapped into the anchor on the Escape stack.
 *
 * Escape dismisses it through dismissCtxDialog(), so a dialog with a discard guard asks
 * first, and focus returns to the control or row the dialog was opened from.
 *
 * @param {HTMLElement} anchor
 */
function holdCtxDialogEscape(anchor) {
    const backdrop = anchor.querySelector(".modal-backdrop");
    if (!(backdrop instanceof HTMLElement)) {
        return;
    }
    const active = document.activeElement;
    if (active instanceof HTMLElement && active !== document.body && !anchor.contains(active)) {
        ctxDialogOpener = active;
    } else if (!ctxDialogOpener?.isConnected) {
        ctxDialogOpener = contextMenuOpener?.isConnected ? contextMenuOpener : null;
    }
    contextMenuOpener = null;
    ctxDialogEscapeLayer?.release();
    ctxDialogEscapeLayer = pushLayer({element: backdrop, dismiss: () => dismissCtxDialog()});
}

/**
 * Toggles the destination browser through the shared field module.
 * @param {string} inputId
 * @param {string} statusId
 */
function ctxDialogBrowse(inputId, statusId) {
    const input = document.getElementById(inputId);
    if (input instanceof HTMLInputElement) {
        toggleDestinationBrowse(input, document.getElementById(statusId));
    }
}

/**
 * Dismisses only when the mousedown and the click both land on the backdrop itself.
 *
 * A drag to select text inside a dialog therefore does not close the modal on mouseup.
 * @param {HTMLElement} overlay
 * @param {() => void} onDismiss
 */
function wireBackdropDismiss(overlay, onDismiss) {
    let mousedownOnBackdrop = false;
    overlay.addEventListener("mousedown", (/** @type {MouseEvent} */ e) => {
        mousedownOnBackdrop = (e.target === overlay);
    });
    overlay.addEventListener("click", (/** @type {MouseEvent} */ e) => {
        if (e.target === overlay && mousedownOnBackdrop) {
            onDismiss();
        }
        mousedownOnBackdrop = false;
    });
}

/**
 * @param {HTMLElement} overlay
 * @returns {void}
 */
function wireCtxDialogOverlayDismiss(overlay) {
    wireBackdropDismiss(overlay, dismissCtxDialog);
}

/**
 * Gives the page its scroll back after a self-owned modal closes. A modal stacked on the
 * task monitor closes back to the monitor, which still holds the lock.
 *
 * @returns {void}
 */
function releaseModalScrollLock() {
    if (!document.getElementById("task-monitor-modal")) {
        document.body.style.overflow = "auto";
    }
}

/**
 * Runs the dismissal a backdrop declares, and tells it what dismissed it when it asks.
 *
 * `data-modal-dismiss-reason` is opt-in per element, and the handler is called with no
 * argument without it. That is the whole design: the seven backdrops naming
 * `dismissCtxDialog` reach a function whose first parameter is `force`, so a reason handed
 * to every handler would skip the unsaved-input guard on all seven.
 *
 * @param {string} action
 * @param {Element} backdrop The element the attribute is on, for an action that dismisses it.
 * @returns {void}
 */
function executeModalDismissAction(action, backdrop) {
    const builtInHandlers = {
        closeColumnBuilder: () => closeColumnBuilder(), closeFilterBuilder: () => closeFilterBuilder(), closeTaskPicker: () => closeTaskPicker(), closeHistoryModal: () => closeHistoryModal(), closePreviewModal: () => closePreviewModal(),
        // A modal HTMX swapped in that owns nothing but itself, such as the task log, the
        // subtitle diff and the stages checklist. It is taken off the page rather than
        // hidden, and the scroll lock it set on the body goes with it.
        removeModal: () => {
            backdrop.remove();
            releaseModalScrollLock();
        },
    };

    const builtIn = /** @type {Record<string, () => void>} */ (builtInHandlers)[action] || null;
    if (builtIn) {
        builtIn();
        return;
    }

    const externalHandler = window.mediaUi && typeof (/** @type {Record<string, unknown>} */ (window.mediaUi))[action] === "function"
        ? /** @type {Function} */ (/** @type {unknown} */ ((/** @type {Record<string, unknown>} */ (window.mediaUi))[action]))
        : null;
    if (externalHandler) {
        const reason = /** @type {HTMLElement | undefined} */ (backdrop)?.dataset?.modalDismissReason;
        if (reason) {
            externalHandler(reason);
            return;
        }
        externalHandler();
    }
}

/** @returns {void} */
function wireDeclarativeModalBackdropDismiss() {
    if (document.body.dataset.declarativeModalDismissBound === "1") {
        return;
    }
    document.body.dataset.declarativeModalDismissBound = "1";

    /** @type {Element | null} */
    let mousedownBackdrop = null;

    document.addEventListener("mousedown", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const backdrop = target?.closest("[data-modal-dismiss]") || null;
        mousedownBackdrop = (backdrop && target === backdrop) ? backdrop : null;
    }, true);

    document.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const backdrop = target?.closest("[data-modal-dismiss]") || null;

        if (!backdrop || target !== backdrop || mousedownBackdrop !== backdrop) {
            mousedownBackdrop = null;
            return;
        }

        const action = String(backdrop.getAttribute("data-modal-dismiss") || "").trim();
        if (action !== "") {
            executeModalDismissAction(action, backdrop);
        }
        mousedownBackdrop = null;
    }, true);
}

function wireContextMenuEvents() {
    onMediaGrid(bindGridRowMenus);
}

/**
 * Opens the row menus on a canvas grid. A right-click on a row opens its menu at the pointer,
 * built from a copy of the row with its cells, so the menu reads the row and the clicked cell
 * from the copy.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 */
function bindGridRowMenus(grid) {
    // A folder row's crumbs are links a click follows. A right-click anywhere on the row,
    // crumbs included, opens the menu of the folder the row shows, so ".../Show/Season 01"
    // never acts on Show.
    grid.on("contextmenu", (detail) => {
        // A right-click's press focuses the page's main area rather than the table, so the
        // table's focus goes back to its mirror first. The menu, and a dialog it opens, give
        // the focus back to what had it, which is then the row.
        const mirror = gridMirror(grid);
        if (mirror !== null && document.activeElement !== mirror) {
            mirror.focus({preventScroll: true});
        }
        const row = gridRowElement(grid, detail.row, {cells: true});
        const cell = detail.columnKey === null || detail.columnKey === "__select"
            ? null
            : row.querySelector(`td[data-column-key="${escapeAttributeSelector(detail.columnKey)}"]`);
        const event = detail.event;
        if (openRowMenu(cell ?? row, event.clientX, event.clientY)) {
            event.preventDefault();
            detail.preventDefault();
            showRowMenuKeys(activeContextMenu);
        }
    });
}

/**
 * Runs the first of `actions` the row's own menu offers, as a click on that item does.
 *
 * A key runs a menu item through the menu, so it acts on the rows the menu would and is
 * refused wherever the item is grayed out, with the item's reason in the actions bar. The
 * menu opens and closes within one task, so it never paints, and the focus goes back to where
 * it was, so the table keeps the keys. A dialog the item opens takes the focus after that.
 *
 * @param {HTMLElement} row
 * @param {readonly string[]} actions the `data-action` names to look for, in order
 * @returns {boolean} whether the menu offered one of them
 */
function runRowMenuItem(row, actions) {
    const previous = document.activeElement;
    const rect = row.getBoundingClientRect();
    menuForKey = true;
    try {
        openRowMenu(row, rect.left, rect.bottom);
    } finally {
        menuForKey = false;
    }
    const menu = activeContextMenu;
    const item = menu === null
        ? null
        : actions.map((action) => menu.querySelector(`[data-action="${action}"]`)).find((found) => found !== null);
    const offered = item instanceof HTMLElement;
    if (offered && item.classList.contains("is-disabled")) {
        setActionsStatus(item.dataset.tooltip || "That cannot be done here.", "error");
    } else if (offered) {
        item.click();
    }
    if (activeContextMenu === menu) {
        dismissContextMenu();
    }
    if (previous instanceof HTMLElement && previous.isConnected && document.activeElement !== previous) {
        previous.focus({preventScroll: true});
    }
    return offered;
}

/**
 * Opens the menu of the row holding `target` at (x, y).
 *
 * @param {Element} target
 * @param {number} x
 * @param {number} y
 * @returns {boolean} whether `target` is in a row, which makes the menu this one's to show
 */
function openRowMenu(target, x, y) {
    // ---- Folder row (tree view) ----
    const folderRow = target.closest("tr.folder-row");
    if (folderRow) {
        // The menu is about this row, so light it up and take the highlight off
        // whatever was lit before. A row checked by checkbox keeps its own highlight,
        // which is a different class in app/row-focus.
        focusMenuRow(folderRow);
        const folderPath = (/** @type {HTMLElement} */ (folderRow).dataset.path || "").trim();
        if (!folderPath) {
            return true;
        }
        const folderName = folderRow.querySelector(".folder-name")?.textContent?.trim()
            || folderPath.split("/").filter(Boolean).pop()
            || "Folder";

        // Check whether this folder is part of a selection holding files and folders.
        const unified = getUnifiedSelection();
        const fileItems = unified.filter((i) => i.type === "file");
        const foldrItems = unified.filter((i) => i.type === "folder");
        const inSel = foldrItems.some((f) => f.path === folderPath);

        if (inSel && getSelectedFileIds().length > 0) {
            showMixedContextMenu(x, y, unified, /** @type {*} */ (fileItems), /** @type {*} */ (foldrItems));
        } else {
            // A checked folder makes the checked folder selection the target.
            const scanPaths = (inSel && foldrItems.length > 1)
                ? foldrItems.map((f) => f.path)
                : [folderPath];
            showFolderContextMenu(x, y, folderPath, folderName, scanPaths);
        }
        return true;
    }

    // ---- Media file row ----
    const row = target.closest(".media-row");
    if (!row) {
        return false;
    }
    focusMenuRow(row);

    const rowId = getRowIdFromElement(/** @type {HTMLElement} */ (row));
    if (rowId === null) {
        return true;
    }

    // Find which cell was right-clicked, for "Copy Cell Value".
    /** @type {{ columnKey: string, cellText: string } | null} */
    let cellInfo = null;
    const td = target.closest("td[data-column-key]");
    if (td) {
        const columnKey = String((/** @type {HTMLElement} */ (td).dataset.columnKey || "")).trim();
        if (columnKey !== "") {
            const cellText = readCellText(td);
            cellInfo = {columnKey, cellText};
        }
    }

    const unified = getUnifiedSelection();
    const fileItems = unified.filter((i) => i.type === "file");
    const foldrItems = unified.filter((i) => i.type === "folder");
    const inSel = fileItems.some((f) => f.id === rowId);
    const clickedPath = getPathFromRow(row);
    const coveredBySelectedFolder = foldrItems.some((folder) => isPathWithin(clickedPath, folder.path));

    if ((inSel && foldrItems.length > 0) || coveredBySelectedFolder) {
        showMixedContextMenu(x, y, unified, /** @type {*} */ (fileItems), /** @type {*} */ (foldrItems));
        return true;
    }

    // A file-only selection, or a click outside the current selection.
    let targetIds;
    if (inSel && fileItems.length > 1) {
        targetIds = fileItems.map((file) => file.id);
    } else {
        targetIds = [rowId];
    }

    const label = targetIds.length === 1
        ? (/** @type {HTMLElement} */ (row).dataset.filename || readCellText(row.querySelector('[data-column-key="file.filename"]')) || "Unknown")
        : countText(targetIds.length, "file selected", "files selected");

    showContextMenu(x, y, targetIds, label, cellInfo);
    return true;
}

/**
 * A copy of the file row the canvas grid holds, which carries the row's cells when asked
 * (app/grid-row-element), or null.
 *
 * @param {number|string} rowId
 * @param {{cells?: boolean}} [options]
 * @returns {Element | null}
 */
function getMediaRowById(rowId, options = {}) {
    return gridFileRowElement(rowId, options);
}

/**
 * A copy of the folder row the canvas grid holds, or null.
 *
 * @param {string} folderPath
 * @returns {Element | null}
 */
function getFolderRowByPath(folderPath) {
    return gridFolderRowElement(folderPath);
}

/**
 * Makes the menu's row the focused row. A copy of a canvas grid row is focused by its key,
 * which the grid draws, and which keeps the row in place while a live update reloads it.
 *
 * @param {Element} row
 */
function focusMenuRow(row) {
    focusRowKey(rowElementFocusKey(/** @type {HTMLElement} */ (row)));
}

/**
 * Deselects files a launch takes out of the table. app/grid-pending hides their rows.
 * @param {(number|string)[]} ids
 */
function dropFilesFromSelection(ids) {
    ids.forEach((id) => {
        appState.selectedRowIds.delete(id);
        appState.selectedFileIdToPath.delete(/** @type {number} */ (id));
    });
    applyModelToDom();
    syncMasterCheckbox();
    updatePanelLayout();
}

/**
 * Deselects a folder a launch takes out of the table, the folders under it and the files
 * under it the selection knows the paths of. app/grid-pending hides their rows. A title-scope
 * move is launched from a season row in grouped view, so the event names the promoted title
 * path while the row names the season.
 * @param {string} folderPath
 */
function dropFolderFromSelection(folderPath) {
    const normalizedPath = String(folderPath || "").replace(/\/$/, "");
    const within = (/** @type {string} */ path) => path === normalizedPath || path.startsWith(normalizedPath + "/");
    for (const path of [...appState.selectedFolderPaths]) {
        if (within(path.replace(/\/$/, ""))) {
            appState.selectedFolderPaths.delete(path);
        }
    }
    for (const [id, path] of [...appState.selectedFileIdToPath]) {
        if (within(path)) {
            appState.selectedRowIds.delete(id);
            appState.selectedFileIdToPath.delete(id);
        }
    }
    applyModelToDom();
    syncMasterCheckbox();
    updatePanelLayout();
}

/**
 * @param {Element | null} row
 * @param {string} [fallback]
 * @returns {string}
 */
function getFilenameFromRow(row, fallback = "Unknown") {
    if (!row) {
        return fallback;
    }
    /** @type {HTMLElement} */
    const el = /** @type {HTMLElement} */ (row);
    const fromDataset = String(el.dataset.filename || "").trim();
    if (fromDataset !== "") {
        return fromDataset;
    }
    const fromCell = readCellText(el.querySelector('[data-column-key="file.filename"]'));
    return fromCell !== "" ? fromCell : fallback;
}

/**
 * Hands one of the three desktop actions to whichever host can do it, and reports a
 * failure.
 *
 * The path is the one stored in the database, which is the server's view of it. Both routes
 * want that form: the shell maps it for the client OS on its way out through
 * `forClientOs()`, and the server route hands it back to the machine that spelled it. A
 * browser pointed at a remote server is not offered these items at all, because neither
 * host can act. desktop-open.js has the detail.
 *
 * @param {string} action One of desktop-open, desktop-open-with, desktop-reveal.
 * @param {string} path
 * @returns {Promise<void>}
 */
async function runDesktopAction(action, path) {
    const endBusy = beginDelayedActionBusy("Opening…");
    const done = await openOnThisMachine(action, path);
    const shown = endBusy();
    if (!done.ok) {
        toast.error(done.error);
        if (shown) {
            setActionsLine("Could not open it on this computer.", "error");
        }
    } else if (shown) {
        setActionsStatus("Opened it on this computer.");
    }
}

/**
 * Launches one of this machine's own named apps on a file, from the Open With row it has
 * for itself. Only the desktop shell owns `launchUserApp()`, so there is no `Result` to
 * read here, only a resolved promise or a rejection carrying the host's own error string.
 *
 * @param {string} name
 * @param {string} path
 * @returns {Promise<void>}
 */
async function runUserAppAction(name, path) {
    const endBusy = beginDelayedActionBusy("Opening…");
    try {
        await launchUserApp(name, path);
        const shown = endBusy();
        if (shown) {
            setActionsStatus("Opened it on this computer.");
        }
    } catch (error) {
        const shown = endBusy();
        toast.error(String(error?.message ?? error));
        if (shown) {
            setActionsLine("Could not open it on this computer.", "error");
        }
    }
}

/**
 * Returns the path as the server stores it, read from a media row.
 *
 * @param {Element | null} row
 * @returns {string}
 */
function getPathFromRow(row) {
    if (!row) {
        return "";
    }
    /** @type {HTMLElement} */
    const el = /** @type {HTMLElement} */ (row);
    const fromDataset = String(el.dataset.filePath || "").trim();
    if (fromDataset !== "") {
        return fromDataset;
    }
    const cell = el.querySelector('[data-column-key="file.filename"]');
    return cell ? String(cell.getAttribute("title") || "").trim() : "";
}

/**
 * @param {string} filePath
 * @returns {string}
 */
function getDirectoryFromPath(filePath) {
    const path = String(filePath || "").trim();
    if (path === "") {
        return "";
    }
    const cut = toForwardSlashes(path).lastIndexOf("/");
    if (cut < 0) {
        return "";
    }
    if (cut === 0) {
        return path[0];
    }
    return path.slice(0, cut);
}

/**
 * Resolves the Edit Subtitles scope from video rows or subtitle files in one folder.
 * `openedIds` are the subtitle files, which the modal checks and shows.
 *
 * @param {(number|string)[]} targetIds
 * @returns {{fileIds: (number|string)[], openedIds: (number|string)[], folderPath: string, reason: string}}
 */
function subtitleContextScope(targetIds) {
    const fileIds = [];
    const openedIds = [];
    const folders = new Set();
    let subtitlePaths = 0;
    for (const id of targetIds) {
        const row = getMediaRowById(id);
        if (!row) {
            fileIds.push(id);
            continue;
        }
        const category = String((/** @type {HTMLElement} */ (row)).dataset.fileCategory || "").toLowerCase();
        if (category === "video") {
            fileIds.push(id);
        } else if (category === "subtitle") {
            openedIds.push(id);
            const folder = getDirectoryFromPath(getPathFromRow(row));
            if (folder !== "") {
                folders.add(folder);
                subtitlePaths++;
            }
        }
    }
    if (fileIds.length > 0) {
        return {fileIds, openedIds, folderPath: "", reason: ""};
    }
    if (openedIds.length > 0 && subtitlePaths === openedIds.length && folders.size === 1) {
        return {fileIds: [], openedIds, folderPath: /** @type {string} */ (folders.values().next().value), reason: ""};
    }
    const reason = openedIds.length === 0 ? "Select a video or subtitle file"
        : subtitlePaths !== openedIds.length ? "The subtitle file path is unavailable"
            : "Select subtitle files from one folder";
    return {fileIds: [], openedIds, folderPath: "", reason};
}

/**
 * @param {string} directory
 * @returns {{root: string, rootKey: string, sep: string, segments: string[]}}
 */
function parseDirectoryParts(directory) {
    const input = String(directory || "").trim();
    const defaultParsed = {root: "", rootKey: "", sep: "/", segments: /** @type {string[]} */ ([])};
    if (input === "") {
        return defaultParsed;
    }

    let root = "";
    let rest = input;
    let sep = input.includes("\\") ? "\\" : "/";

    const driveMatch = /^([a-zA-Z]:)([\\/])/.exec(input);
    if (driveMatch) {
        root = driveMatch[1] + driveMatch[2];
        rest = input.slice(root.length);
        sep = driveMatch[2];
    } else if (input.startsWith("\\\\")) {
        root = "\\\\";
        rest = input.replace(/^\\\\+/, "");
        sep = "\\";
    } else if (input.startsWith("/")) {
        root = "/";
        rest = input.replace(/^\/+/, "");
        sep = "/";
    }

    // A path rooted at "/" is a Linux or macOS path, whose names may hold a backslash.
    const segments = (root === "/" ? rest.split("/") : rest.split(/[\\/]+/)).filter((part) => part !== "");
    return {
        root, rootKey: root.toLowerCase(), sep, segments,
    };
}

/**
 * @param {string[]} directories
 * @returns {string}
 */
function getCommonAncestorDirectory(directories) {
    const dirs = directories
        .map((dir) => String(dir || "").trim())
        .filter((dir) => dir !== "");
    if (dirs.length === 0) {
        return "";
    }
    if (dirs.length === 1) {
        return dirs[0];
    }

    const parsed = dirs.map((dir) => parseDirectoryParts(dir));
    const rootKey = parsed[0].rootKey;
    if (!parsed.every((p) => p.rootKey === rootKey)) {
        return "";
    }

    const firstSegments = parsed[0].segments;
    let commonLen = firstSegments.length;
    for (let i = 1; i < parsed.length; i++) {
        const segs = parsed[i].segments;
        let idx = 0;
        while (idx < commonLen && idx < segs.length && segs[idx] === firstSegments[idx]) {
            idx++;
        }
        commonLen = idx;
        if (commonLen === 0) {
            break;
        }
    }

    const parts = firstSegments.slice(0, commonLen);
    const lead = parsed[0];
    if (parts.length === 0) {
        return lead.root;
    }
    const rootPrefix = lead.root !== "" && !lead.root.endsWith(lead.sep)
        ? lead.root + lead.sep
        : lead.root;
    return rootPrefix + parts.join(lead.sep);
}

/**
 * Builds the destination-path prefill and the summary note for a move or copy selection.
 *
 * The prefill is the common ancestor of every selected file's directory and every selected
 * folder's parent directory, which is the path the selection lives under. A file at
 * /lib/Movies/x.mkv and a folder at /lib/Movies/Action therefore both prefill with
 * /lib/Movies. It covers a selection of files, of folders, or of both.
 *
 * @param {(number|string)[]} fileIds
 * @param {string[]} [folderPaths]
 * @returns {{prefillPath: string, noteText: string}}
 */
function buildSelectionPathPrefill(fileIds, folderPaths = []) {
    const fileRows = fileIds
        .map((id) => getMediaRowById(id))
        .filter((row) => row instanceof Element);
    const fileDirectories = fileRows
        .map((row) => getDirectoryFromPath(getPathFromRow(row)))
        .filter((dir) => dir !== "");
    const folderParentDirectories = folderPaths
        .map((path) => getDirectoryFromPath(String(path || "").trim()))
        .filter((dir) => dir !== "");

    // Deduplicate without regard to case, keeping the casing seen first, so the prefill
    // keeps the row's own capitalization.
    const uniqueByKey = new Map();
    [...fileDirectories, ...folderParentDirectories].forEach((dir) => {
        const key = dir.toLowerCase();
        if (!uniqueByKey.has(key)) {
            uniqueByKey.set(key, dir);
        }
    });

    const uniqueDirectories = [...uniqueByKey.values()];
    const prefillPath = getCommonAncestorDirectory(uniqueDirectories);
    const noteText = buildSelectionNoteText(fileIds.length, folderPaths.length, uniqueDirectories.length);

    return {prefillPath, noteText};
}

/**
 * Composes the selection summary shown under the destination input.
 *
 * It covers a selection of files, of folders, or of both, and says when a selection spans
 * more than one directory.
 *
 * @param {number} fileCount
 * @param {number} folderCount
 * @param {number} directoryCount
 * @returns {string}
 */
function buildSelectionNoteText(fileCount, folderCount, directoryCount) {
    const parts = [];
    if (fileCount > 0) {
        parts.push(`${countText(fileCount, "file", "files")}`);
    }
    if (folderCount > 0) {
        parts.push(`${countText(folderCount, "folder", "folders")}`);
    }
    if (parts.length === 0) {
        return "";
    }
    const summary = parts.join(" and ") + " selected.";
    const spread = (fileCount + folderCount) > 1 && directoryCount > 1
        ? ` They are in ${formatCount(directoryCount)} folders.`
        : "";
    return summary + spread;
}

/**
 * @param {Element | null} row
 * @returns {string}
 */
function getExtensionFromRow(row) {
    if (!row) {
        return "";
    }
    const extCell = row.querySelector('[data-column-key="file.file_extension"]');
    let ext = readCellText(extCell).replace(/^\./, "");
    if (ext !== "") {
        return ext;
    }
    const pathOrName = getPathFromRow(row) || getFilenameFromRow(row, "");
    const match = /\.([a-zA-Z0-9]+)$/.exec(pathOrName);
    ext = match ? match[1] : "";
    return ext;
}

/**
 * A file's path, from its row or from the selection when the grid does not hold the row, or "".
 *
 * @param {number|string} id
 * @returns {string}
 */
function pathOfFile(id) {
    const row = getMediaRowById(id);
    return row ? getPathFromRow(row) : appState.selectedFileIdToPath.get(Number(id)) || "";
}

/**
 * What a copy put on the clipboard, with how many files it left out because the page does not
 * know their paths.
 *
 * @param {number} copied
 * @param {number} wanted
 * @param {string} singular
 * @param {string} plural
 * @returns {string}
 */
function copiedText(copied, wanted, singular, plural) {
    const text = `Copied ${countText(copied, singular, plural)} to clipboard.`;
    return copied >= wanted
        ? text
        : `${text} ${countText(wanted - copied, "selected file is", "selected files are")} not loaded in the table and left out.`;
}

/**
 * What a copy of each mode puts on the clipboard, one and many, for the sentence that reports it.
 *
 * @type {Readonly<Record<string, readonly [string, string]>>}
 */
const COPY_NOUNS = Object.freeze({
    path: ["path", "paths"],
    basepath: ["folder path", "folder paths"],
    pathclient: ["client path", "client paths"],
    basepathclient: ["client folder path", "client folder paths"],
    filenamenoext: ["filename without extension", "filenames without extension"],
    filename: ["filename", "filenames"],
});

/**
 * The copy mode of each Copy row that copies paths, by the row's action.
 *
 * @type {Readonly<Record<string, string>>}
 */
const PATH_COPY_MODES = Object.freeze({
    "copy-paths": "path",
    "copy-basepath": "basepath",
    "copy-paths-client": "pathclient",
    "copy-basepath-client": "basepathclient",
});

/**
 * Copies sorted file values and reports the outcome in the Actions area.
 * @param {(string|number)[]} targetIds
 * @param {string} mode
 */
async function copyContextValues(targetIds, mode) {
    // A client mode copies the same value, rewritten to the client's view of it.
    const asClient = mode === "pathclient" || mode === "basepathclient";
    const values = targetIds
        .map((id) => {
            const p = pathOfFile(id);
            if (mode === "path" || mode === "pathclient") {
                return asClient ? toClientPath(p) : p;
            }
            if (mode === "basepath" || mode === "basepathclient") {
                const lastSep = toForwardSlashes(p).lastIndexOf("/");
                const base = lastSep > 0 ? p.slice(0, lastSep) : p;
                return asClient ? toClientPath(base) : base;
            }
            const fname = getFilenameFromRow(getMediaRowById(id), pathBaseName(p) || "");
            if (mode === "filenamenoext") {
                const lastDot = fname.lastIndexOf(".");
                return lastDot > 0 ? fname.slice(0, lastDot) : fname;
            }
            return fname;
        })
        .map((value) => String(value || "").trim())
        .filter((value) => value !== "")
        .sort((a, b) => a.localeCompare(b, undefined, {numeric: true, sensitivity: "base"}));

    if (values.length === 0) {
        setActionsStatus("Nothing to copy.", "error");
        return;
    }

    const text = values.join("\n");
    const endBusy = beginDelayedActionBusy("Copying…");
    const copied = await copyText(text);
    endBusy();

    if (copied) {
        const [singular, plural] = COPY_NOUNS[mode] || COPY_NOUNS.filename;
        setActionsStatus(copiedText(values.length, targetIds.length, singular, plural), "success");
    } else {
        setActionsStatus("Clipboard copy failed.", "error");
    }
}

/**
 * The lines a path Copy row puts on the clipboard for a row menu's paths, sorted, each once.
 *
 * Full Path copies each path. Folder Path copies a file's folder and a folder itself. The client
 * rows copy the same paths as this computer sees them.
 *
 * @param {ReadonlyArray<{path: string, folder: boolean}>} entries server paths, each a file or a folder
 * @param {string} action a path row's action, such as `copy-paths-client`
 * @returns {string[]}
 */
function pathCopyLines(entries, action) {
    const mode = PATH_COPY_MODES[action] || "path";
    const folderOnly = mode === "basepath" || mode === "basepathclient";
    const lines = entries.map(({path, folder}) => {
        const value = folderOnly && !folder ? getDirectoryFromPath(path) : path;
        return mode.endsWith("client") ? toClientPath(value) : value;
    }).map((value) => String(value || "").trim()).filter((value) => value !== "");
    return [...new Set(lines)].sort((a, b) => a.localeCompare(b, undefined, {numeric: true, sensitivity: "base"}));
}

/**
 * Copies a row menu's paths for a path Copy row, one a line, and says so in a toast.
 *
 * @param {ReadonlyArray<{path: string, folder: boolean}>} entries
 * @param {string} action
 * @returns {Promise<boolean>} whether the paths reached the clipboard
 */
async function copyPathEntries(entries, action) {
    const lines = pathCopyLines(entries, action);
    if (lines.length === 0) {
        toast.error("Nothing to copy.");
        return false;
    }
    const copied = await copyText(lines.join("\n"));
    if (copied) {
        const [singular, plural] = COPY_NOUNS[PATH_COPY_MODES[action] || "path"];
        toast.success(`Copied ${countText(lines.length, singular, plural)} to clipboard.`);
    } else {
        toast.error("Clipboard copy failed.");
    }
    return copied;
}

/**
 * @param {number} x
 * @param {number} y
 * @param {(number|string)[]} targetIds
 * @param {string} label
 * @param {{ columnKey: string, cellText: string } | null} [cellInfo]
 */
function showContextMenu(x, y, targetIds, label, cellInfo) {
    dismissContextMenu();

    const isSingle = targetIds.length === 1;
    const firstId = targetIds[0];

    // Work out whether the files are deleted.
    const firstRow = isSingle ? getMediaRowById(firstId) : null;
    const firstRowEl = firstRow ? /** @type {HTMLElement} */ (firstRow) : null;
    const deleted = firstRowEl ? firstRowEl.dataset.deleted === "1"
        : targetIds.some(id => {
            const r = getMediaRowById(id);
            return (/** @type {HTMLElement | null} */ (r))?.dataset.deleted === "1";
        });

    // Why a file change on these rows is refused, or "" while it is allowed. The second
    // reason is a sentence rather than a flag, because the two reads differ: an item that
    // changes these files is refused by their own library, and an item that writes a new
    // file somewhere the user picks is refused by the general setting alone. Copying out
    // of a read-only library into a writable one is the case that distinction protects.
    const noWrite = readOnlyReason(targetIds.map((id) => getMediaRowById(id)));
    const noNewFile = isLibraryReadOnly() ? GLOBAL_READ_ONLY_REASON : "";
    const subtitleScope = subtitleContextScope(targetIds);
    const d = (/** @type {boolean} */ affectsDelete, /** @type {string} */ reason = "") =>
        (affectsDelete && deleted) || reason !== "" ? " is-disabled" : "";
    const dt = (/** @type {boolean} */ affectsDelete, /** @type {string} */ reason = "") => {
        const text = affectsDelete && deleted ? (isSingle ? "File has been deleted" : "Some selected files have been deleted") : reason;
        return text === "" ? "" : ` data-tooltip="${escapeHtml(text)}"`;
    };

    const headerText = isSingle
        ? label
        : countText(targetIds.length, "file selected", "files selected");

    let html = `<div class="menu-heading"${valueTitleHtml(headerText)}>${escapeHtml(headerText)}</div>`;
    html += '<div class="menu-sep"></div>';

    if (isSingle) {
        const fileCategory = String(firstRowEl?.dataset.fileCategory || "").toLowerCase();
        const primaryMedia = fileCategory === "video" || fileCategory === "audio";
        const ext = getExtensionFromRow(firstRowEl);
        html += ctxFileOpenRows(
            resolveOpenAction(ext),
            isPreviewableExtension(ext),
            primaryMedia,
            d(true),
            dt(true),
        );
        html += '<div class="menu-sep"></div>';
    }

    html += ctxSubmenu(
        `<i class="${iconClasses("run-task")}"></i> Run Task`,
        ctxRunTaskSubmenu("run-task", "scan-files", d(true), dt(true), undefined, undefined, noWrite, foldersOfFiles(targetIds).length),
    );
    html += ctxSubmenu(
        `<i class="${iconClasses("edit-item")}"></i> Edit`,
        ctxItem("edit-tracks", `<i class="${iconClasses("edit-tracks")}"></i> Tracks`, d(true, noWrite), dt(true, noWrite))
        // Subtitles stays open on a read-only library, because step 1 only looks. The modal
        // disables its actions with the library's reason instead.
        + ctxItem("edit-subtitles", `<i class="${iconClasses("edit-subtitles")}"></i> Subtitles`, d(true, subtitleScope.reason), dt(true, subtitleScope.reason))
        + ctxItem("release-info", `<i class="${iconClasses("release-info")}"></i> Release Info`, d(true, noWrite), dt(true, noWrite))
        // Episode Cuts opens Adjust Cuts on the split of this video that waits in Staged Files, or
        // Choose Where to Cut on the cuts left by a run that skipped it because it found no break.
        // It stays hidden until the server says the video has one, which it asks once the menu is
        // open, so the table reads nothing for it.
        + (isSingle && String(firstRowEl?.dataset.fileCategory || "").toLowerCase() === "video"
            ? ctxItem("choose-cuts", `<i class="${iconClasses("staged-adjust")}"></i> Episode Cuts`, d(true, noWrite), dt(true, noWrite) + " hidden")
            : "")
        + TITLE_SLOT_EDIT,
    );

    if (isSingle) {
        // Open Task Log is the keyboard route to the log the row's status lane opens on a click.
        html += ctxSubmenu(
            `<i class="${iconClasses("preview")}"></i> View`,
            ctxViewerItems(d(true), dt(true), firstRowEl?.hasAttribute("data-task-job-id") === true),
        );
    }
    html += '<div class="menu-sep"></div>';

    html += ctxSubmenu(
        `<i class="${iconClasses("copy-action")}"></i> Copy`,
        ctxFileCopyItems(cellInfo),
    );

    let fileRows = "";
    if (isSingle) {
        fileRows += ctxFileTransferRows(d(true), dt(true), d(false, noWrite), dt(false, noWrite));
    }
    fileRows += ctxItem("move", `${iconHtml("move-to")} Move to Folder\u2026`, d(true, noWrite), dt(true, noWrite));
    fileRows += ctxItem("copy-to", `<i class="${iconClasses("copy-action")}"></i> Copy to Folder\u2026`, d(true, noNewFile), dt(true, noNewFile));
    if (isSingle) {
        fileRows += ctxItem("rename", `<i class="${iconClasses("edit-item")}"></i> Rename\u2026`, d(true, noWrite), dt(true, noWrite));
    } else {
        fileRows += ctxItem(
            "bulk-rename",
            `${iconHtml("bulk-rename")} Rename Selected Files\u2026`,
            d(true, noWrite),
            dt(true, noWrite),
        );
    }
    html += ctxFileSubmenu(fileRows);
    html += '<div class="menu-sep"></div>';
    html += ctxItem(
        "trash",
        `<i class="${iconClasses("delete-item")}"></i> Move to Trash`,
        ` menu-item--danger${d(true, noWrite)}`,
        dt(true, noWrite),
    );

    html += libraryAccessMenuRowHtml();
    const menu = presentContextMenu(html, x, y);
    void loadRowTitles(menu, targetIds.map(Number), []);
    void revealEpisodeCuts(menu, Number(firstId));

    menu.addEventListener("click", (e) => {
        const item = contextMenuClickedItem(e);
        if (!item) {
            return;
        }
        e.preventDefault();
        e.stopPropagation();
        if (runRowTitleAction(item, menu)) {
            dismissContextMenu();
            return;
        }
        const action = item.getAttribute("data-action");
        const taskKey = item.getAttribute("data-task-key");
        const cellText = item.getAttribute("data-cell-text") || "";
        const columnKey = item.getAttribute("data-column-key") || "";
        const userApp = item.getAttribute("data-user-app") || "";
        const openNote = item.getAttribute("data-open-note") || "";
        if (openNote !== "") {
            toast.info(openNote);
        }
        handleContextMenuAction(action, taskKey, targetIds, label, isSingle, firstId, cellText, columnKey, userApp);
        dismissContextMenu();
    });
}

/**
 * The rows of one level of a context menu that show: the menu's own, or a submenu's.
 *
 * A row in a title slot belongs to the level that holds the slot.
 *
 * @param {HTMLElement} level the `.ctx-menu` or a `.ctx-submenu`
 * @returns {HTMLElement[]}
 */
function contextMenuLevelRows(level) {
    return /** @type {HTMLElement[]} */ ([...level.querySelectorAll(".menu-item")]).filter((row) => {
        if (row.parentElement?.closest(".ctx-menu, .ctx-submenu") !== level) {
            return false;
        }
        for (let node = /** @type {HTMLElement | null} */ (row); node !== null && node !== level; node = node.parentElement) {
            if (node.hidden) {
                return false;
            }
        }
        return true;
    });
}

/**
 * Gives the focus to a row of a level, counted from its start, or from its end when negative.
 *
 * @param {HTMLElement} level
 * @param {number} index
 */
function focusMenuRowAt(level, index) {
    const rows = contextMenuLevelRows(level);
    const row = rows.at(index);
    if (row) {
        row.tabIndex = -1;
        row.setAttribute("role", "menuitem");
        row.focus();
    }
}

/**
 * Moves through a context menu with the keyboard, as through the system's own.
 *
 * Up and Down step through the rows of the level that holds the focus and wrap, Home and End
 * go to its ends, Right, Enter or Space on a row with a list opens it at its first row, Left
 * goes back to the row that opened it, and Enter or Space runs a row as a click does. Tab
 * closes the menu and gives the focus back. Escape belongs to app/escape-layers.
 *
 * @param {HTMLElement} menu
 */
function wireContextMenuKeys(menu) {
    menu.querySelectorAll(".ctx-submenu").forEach((sub) => sub.setAttribute("role", "menu"));
    menu.querySelectorAll(".ctx-submenu-parent").forEach((parent) => {
        parent.setAttribute("aria-haspopup", "menu");
        parent.setAttribute("aria-expanded", "false");
    });
    menu.querySelectorAll(".menu-item").forEach((row) => {
        row.setAttribute("role", "menuitem");
        if (row.classList.contains("is-disabled")) {
            row.setAttribute("aria-disabled", "true");
        }
    });
    menu.addEventListener("keydown", (event) => {
        if (event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }
        const focused = document.activeElement;
        const row = focused instanceof HTMLElement && focused !== menu && menu.contains(focused)
            ? /** @type {HTMLElement | null} */ (focused.closest(".menu-item"))
            : null;
        const level = /** @type {HTMLElement} */ (row?.parentElement?.closest(".ctx-menu, .ctx-submenu") ?? menu);
        const rows = contextMenuLevelRows(level);
        const at = row === null ? -1 : rows.indexOf(row);
        const opensList = row !== null && row.classList.contains("ctx-submenu-parent");
        let handled = true;
        if (event.key === "ArrowDown") {
            focusMenuRowAt(level, at < 0 ? 0 : (at + 1) % rows.length);
        } else if (event.key === "ArrowUp") {
            focusMenuRowAt(level, at < 0 ? -1 : (at - 1 + rows.length) % rows.length);
        } else if (event.key === "Home") {
            focusMenuRowAt(level, 0);
        } else if (event.key === "End") {
            focusMenuRowAt(level, -1);
        } else if (opensList && (event.key === "ArrowRight" || event.key === "Enter" || event.key === " ")) {
            const sub = showSubmenu(menu, /** @type {HTMLElement} */ (row));
            if (sub) {
                focusMenuRowAt(sub, 0);
            }
        } else if (event.key === "ArrowLeft" && level !== menu) {
            const parent = /** @type {HTMLElement | null} */ (level.parentElement?.closest(".ctx-submenu-parent"));
            if (parent) {
                hideSubmenu(parent);
                parent.tabIndex = -1;
                parent.focus();
            }
        } else if (row !== null && (event.key === "Enter" || event.key === " ")) {
            row.click();
        } else if (event.key === "Tab") {
            const opener = contextMenuOpener;
            dismissContextMenu();
            if (opener instanceof HTMLElement && opener.isConnected) {
                opener.focus({preventScroll: true});
            }
        } else {
            handled = false;
        }
        if (handled) {
            event.preventDefault();
            event.stopPropagation();
        }
    });
}

/**
 * A command row. Never a submenu parent.
 *
 * @param {string} action
 * @param {string} inner
 * @param {string} [extraClass]
 * @param {string} [extraAttrs]
 * @returns {string}
 */
function ctxItem(action, inner, extraClass, extraAttrs) {
    return `<div class="menu-item${extraClass || ""}" data-action="${escapeHtml(action)}"${extraAttrs || ""}>${inner}</div>`;
}

/**
 * A row that opens a list. Has no action of its own, as STYLE_GUIDELINES.md "Context menu
 * rows" says.
 *
 * @param {string} labelHtml Icon + label HTML (no trailing arrow)
 * @param {string} childrenHtml
 * @returns {string}
 */
function ctxSubmenu(labelHtml, childrenHtml) {
    return "<div class=\"menu-item ctx-submenu-parent\">"
        + labelHtml
        + '<i class="' + iconClasses("submenu-arrow") + ' menu-item-arrow"></i>'
        + `<div class="menu menu--fixed ctx-submenu" hidden>${childrenHtml}</div>`
        + "</div>";
}

/**
 * The File submenu, which holds what changes or moves the files themselves: Download and
 * Upload or Import, then Move, Copy to Folder, and Rename.
 *
 * @param {string} childrenHtml
 * @returns {string}
 */
function ctxFileSubmenu(childrenHtml) {
    return ctxSubmenu('<i class="fa-solid fa-file"></i> File', childrenHtml);
}

/**
 * The rows of a folder's Edit submenu that work on the files inside it. Subtitles stays open on
 * a read-only library, as in a file's menu.
 *
 * @param {string} writeDisabled The class that disables a row changing files.
 * @param {string} writeTitle
 * @param {string} [readDisabled]
 * @param {string} [readTitle]
 * @returns {string}
 */
function ctxFolderEditRows(writeDisabled, writeTitle, readDisabled = "", readTitle = "") {
    return ctxItem("folder-edit-tracks", `${iconHtml("edit-tracks")} Tracks`, writeDisabled, writeTitle)
        + ctxItem("folder-edit-subtitles", `${iconHtml("edit-subtitles")} Subtitles`, readDisabled, readTitle)
        + ctxItem("folder-release-info", `${iconHtml("release-info")} Release Info`, writeDisabled, writeTitle);
}

/**
 * The History row of a folder, which opens Folder History.
 *
 * @returns {string}
 */
function ctxFolderHistoryRow() {
    return ctxItem("folder-history", `${iconHtml("history")} History`);
}

/**
 * The View submenu of a title folder or a folder inside a title, with the two histories in the
 * order a file's View submenu has them.
 *
 * @returns {string}
 */
function ctxFolderViewSubmenu() {
    return ctxSubmenu(
        `${iconHtml("preview")} View`,
        ctxFolderHistoryRow() + ctxItem("folder-title-history", `${iconHtml("history")} Title History`),
    );
}

/**
 * The rows of a folder's Copy submenu. A folder at or below a title folder gains the title and
 * MusicBrainz groups once its title is read.
 *
 * @returns {string}
 */
function ctxFolderCopyRows() {
    let html = ctxItem("copy-foldername", '<i class="fa-solid fa-folder"></i> Folder Name')
        + ctxItem("copy-folderpath", `${iconHtml("copy-action")} Folder Path`);
    if (hasClientMounts()) {
        html += ctxGroupHeading(clientPathHeading());
        html += ctxItem("copy-folderpath-client", `${clientSystemIcon()} Folder Path`);
    }
    return html + TITLE_SLOT_COPY;
}

/**
 * The transfer rows at the head of a folder's File submenu, under which a separator parts them
 * from Move. A browser cannot hand over a path, so it sends the bytes instead. The shell imports
 * by path, which needs no upload.
 *
 * @param {string} disabled
 * @param {string} title
 * @returns {string}
 */
function ctxFolderTransferRows(disabled, title) {
    const rows = isDesktopShell()
        ? ctxItem("folder-import-files", `${iconHtml("import")} Import Files\u2026`, disabled, title)
            + ctxItem("folder-import-folders", '<i class="fa-solid fa-folder-plus"></i> Import Folders\u2026', disabled, title)
        : ctxItem("folder-upload-files", `${iconHtml("upload")} Upload Files\u2026`, disabled, title);
    return rows + '<div class="menu-sep"></div>';
}

/**
 * @param {string} disabled
 * @param {string} title
 * @returns {string}
 */
function ctxFolderCopyToRow(disabled, title) {
    return ctxItem("folder-copy", `${iconHtml("copy-action")} Copy to Folder\u2026`, disabled, title);
}

/**
 * The rename rows at the end of one folder's File submenu.
 *
 * @param {string} disabled
 * @param {string} title
 * @returns {string}
 */
function ctxFolderRenameRows(disabled, title) {
    return ctxItem("folder-rename", `${iconHtml("edit-item")} Rename Folder\u2026`, disabled, title)
        + ctxItem("folder-bulk-rename", `${iconHtml("bulk-rename")} Rename Files Inside\u2026`, disabled, title);
}

/**
 * The transfer rows at the head of a single file's File submenu, under which a separator
 * parts them from Move. A browser downloads the file and uploads into its folder, as it sends
 * the bytes. The shell reaches both by path, so it imports into the folder and downloads nothing.
 *
 * @param {string} fileDisabled The class that disables a row acting on the file itself.
 * @param {string} fileTitle
 * @param {string} folderDisabled The class that disables a row writing into the file's folder.
 * @param {string} folderTitle
 * @returns {string}
 */
function ctxFileTransferRows(fileDisabled, fileTitle, folderDisabled, folderTitle) {
    if (isDesktopShell()) {
        return ctxItem("import-files-here", `${iconHtml("import")} Import Files Here…`, folderDisabled, folderTitle)
            + ctxItem("import-folders-here", '<i class="fa-solid fa-folder-plus"></i> Import Folders Here…', folderDisabled, folderTitle)
            + '<div class="menu-sep"></div>';
    }
    return ctxItem("download-file", `${iconHtml("download")} Download File`, fileDisabled, fileTitle)
        + ctxItem("upload-files-here", `${iconHtml("upload")} Upload Files Here…`, folderDisabled, folderTitle)
        + '<div class="menu-sep"></div>';
}

/**
 * Pinned-task rows for a Run Task submenu, in display order. Empty string when nothing is pinned.
 *
 * A pinned task whose connection is missing is disabled with that reason. One that writes
 * files is disabled with the reason while library access refuses it, and a finder stays live, which is the same split the launch makes on the
 * server. The declaration is the task's own `writes_files`, so the menu never guesses
 * from a label.
 *
 * @param {string} [readOnlyText] Why a writing task is refused, or "" while it is allowed.
 * @returns {string}
 */
function ctxPinnedTaskItems(readOnlyText) {
    const parts = [];
    for (const id of appState.pinnedTaskKeys) {
        const def = getTaskDefByKey(id);
        if (!def) {
            continue;
        }
        const icon = String(def.icon || iconGlyph("task-fallback"));
        const label = escapeHtml(String(def.label || id));
        const missingConnection = connectionRefusal(def);
        const missingTool = toolRefusal(def);
        const settingOff = settingRefusal(def);
        const refusal = missingConnection !== "" ? missingConnection
            : missingTool !== "" ? missingTool
                : settingOff !== "" ? settingOff : (def.writes_files === true ? readOnlyText || "" : "");
        const cls = refusal !== "" ? " is-disabled" : "";
        const title = refusal !== "" ? ` data-tooltip="${escapeHtml(refusal)}"` : "";
        parts.push(
            `<div class="menu-item${cls}" data-action="run-pinned-task" data-task-key="${escapeHtml(id)}"${title}>`
            + `<i class="fa-solid ${escapeHtml(icon)}"></i> ${label}</div>`,
        );
    }
    return parts.join("");
}

/**
 * Builds the Run Task submenu: Choose Task, Scan Folder and Scan & Update Folder, then the
 * pinned tasks. Scan Folder runs `scanAction` with "-plain" added.
 *
 * The picker comes first as the last named item of the set, with the pinned tasks after
 * it as extras. A folder menu passes no scan action, because its Scan submenu holds the scans.
 *
 * @param {string} chooseAction
 * @param {string} scanAction
 * @param {string} [disabledClass]
 * @param {string} [disabledTitle]
 * @param {string} [scanDisabledClass] Defaults to `disabledClass`. Mixed menus pass a
 *        folder-only predicate so the scan stays available when only a file is deleted.
 * @param {string} [scanDisabledTitle] Defaults to `disabledTitle`.
 * @param {string} [readOnlyText] Why a writing task is refused, or "" while it is allowed.
 *        Choose Task and the scan stay live under it: the picker disables its own
 *        writing tiles with the reason, and a scan writes nothing.
 * @param {number} [scanFolders] How many folders the scan reads. A file is scanned with its folder.
 * @returns {string}
 */
function ctxRunTaskSubmenu(chooseAction, scanAction, disabledClass, disabledTitle, scanDisabledClass, scanDisabledTitle, readOnlyText, scanFolders = 1) {
    const choose = ctxItem(
        chooseAction,
        `<i class="${iconClasses("run-task")}"></i> Choose Task\u2026`,
        disabledClass,
        disabledTitle,
    );
    const scanLabel = countNoun(Math.max(1, scanFolders), "Scan Folder", "Scan Folders");
    const scanAndUpdateLabel = countNoun(Math.max(1, scanFolders), "Scan & Update Folder", "Scan & Update Folders");
    const scanClass = scanDisabledClass !== undefined ? scanDisabledClass : disabledClass;
    const scanTitle = scanDisabledTitle !== undefined ? scanDisabledTitle : disabledTitle;
    const scan = ctxItem(
        scanAction + "-plain",
        `<i class="${iconClasses("rescan")}"></i> ${escapeHtml(scanLabel)}`,
        scanClass,
        scanTitle,
    ) + ctxItem(
        scanAction,
        `<i class="${iconClasses("scan-and-update")}"></i> ${escapeHtml(scanAndUpdateLabel)}`,
        scanClass,
        scanTitle,
    );
    const pinned = ctxPinnedTaskItems(readOnlyText);

    return [choose, scanAction === "" ? "" : scan, pinned].filter((part) => part !== "").join('<div class="menu-sep"></div>');
}

/**
 * The folders that hold the files, each once. A file whose path is not known is left out.
 *
 * @param {number[]} ids
 * @returns {string[]}
 */
function foldersOfFiles(ids) {
    return [...new Set(ids.map((id) => getDirectoryFromPath(pathOfFile(id))).filter((folder) => folder !== ""))];
}

/** Each quick scan entry's action in a folder menu. */
const FOLDER_SCAN_ACTIONS = /** @type {Record<string, string>} */ ({
    "scan": "folder-plain-scan",
    "scan-and-update": "folder-scan",
    "deep-scan-and-update": "folder-deep-scan",
    [ASK_CONNECTIONS_ACTION]: "folder-ask-connections",
});

/**
 * Builds a folder menu's Scan submenu, which holds the quick scan menu's entries. Ask
 * Connections to Rescan needs a connection that covers one of the folders.
 *
 * @param {string[]} paths
 * @param {string} disabledClass
 * @param {string} disabledTitle
 * @returns {string}
 */
function ctxScanSubmenu(paths, disabledClass, disabledTitle) {
    const rows = quickScanOptions({
        connection: paths.some((path) => connectionCovers(path, appState.availableProviders)),
    }, {plainScan: true}).map((option) => ctxItem(
        FOLDER_SCAN_ACTIONS[option.value],
        `<i class="${escapeHtml(String(option.icon))}"></i> ${escapeHtml(option.label)}`,
        disabledClass,
        disabledTitle,
    ) + (option.separator ? '<div class="menu-sep"></div>' : "")).join("");

    return ctxSubmenu(`<i class="${iconClasses("rescan")}"></i> Scan`, rows);
}

/**
 * Builds the Open, Open With and Show in File Manager rows for a single file. The last row
 * takes Finder's name in the Mac window, which `revealLabel()` gives.
 *
 * The primary row is what a double-click or the Open key does: whatever the Default Apps
 * rule for this extension resolved to, already carrying its browser fallback where the
 * rule's own choice needs the shell. "Open With" offers every other way to open this one
 * file once: the in-app preview or Subtitle Manager view when it is not already the primary
 * row, the operating system's default app and chooser while `canOpenOnThisMachine()` is
 * true, and every app this machine knows by name, each skipped when it is already primary.
 *
 * @param {import("app/opening-rules").OpenAction} action
 * @param {boolean} previewable
 * @param {boolean} primaryMedia
 * @param {string} disabledClass
 * @param {string} disabledTitle
 * @returns {string}
 */
function ctxFileOpenRows(action, previewable, primaryMedia, disabledClass, disabledTitle) {
    const inShell = isDesktopShell();
    const canOpenHere = canOpenOnThisMachine();
    const openLabel = primaryMedia
        ? `<i class="${iconClasses("transport-play")}"></i> Play in Desktop Player`
        : '<i class="fa-solid fa-arrow-up-right-from-square"></i> Open';

    // A rule whose app is not on this computer opens with its browser choice, and the click
    // says so rather than opening something the person did not pick without a word.
    const note = missingAppNote(action);
    const noteAttr = note === "" ? "" : ` data-open-note="${escapeHtml(note)}"`;

    let html = "";
    if (action.type === "default_app" || action.type === "ask" || action.type === "user_app") {
        const primaryActionId = action.type === "default_app" ? "desktop-open"
            : action.type === "ask" ? "desktop-open-with"
                : "desktop-user-app";
        const attrs = action.type === "user_app"
            ? disabledTitle + ` data-user-app="${escapeHtml(action.name)}"`
            : disabledTitle;
        html += ctxItem(primaryActionId, openLabel, disabledClass, attrs);
    } else if (action.type === "view" && action.view === "subtitle_manager") {
        html += ctxItem(
            "edit-subtitles",
            `<i class="${iconClasses("edit-subtitles")}"></i> Open`,
            disabledClass,
            disabledTitle + noteAttr,
        );
    } else if (previewable) {
        html += ctxItem(
            "preview",
            `<i class="${iconClasses("preview")}"></i> Open`,
            disabledClass,
            disabledTitle + noteAttr,
        );
    }

    const openWithChildren = [];
    if (previewable && !(action.type === "view" && action.view === "preview")) {
        openWithChildren.push(ctxItem(
            "preview",
            `<i class="${iconClasses("preview")}"></i> Preview in App`,
            disabledClass,
            disabledTitle,
        ));
    }
    if (canOpenHere && action.type !== "default_app") {
        openWithChildren.push(ctxItem(
            "desktop-open",
            primaryMedia
                ? `<i class="${iconClasses("transport-play")}"></i> Desktop Player`
                : '<i class="fa-solid fa-arrow-up-right-from-square"></i> Default App',
            disabledClass,
            disabledTitle,
        ));
    }
    if (canOpenHere && action.type !== "ask") {
        openWithChildren.push(ctxItem(
            "desktop-open-with",
            '<i class="fa-solid fa-arrow-up-right-from-square"></i> Another App\u2026',
            disabledClass,
            disabledTitle,
        ));
    }
    if (inShell) {
        for (const name of knownUserAppNames()) {
            if (action.type === "user_app" && action.name === name) {
                continue;
            }
            openWithChildren.push(ctxItem(
                "desktop-user-app",
                `<i class="fa-solid fa-arrow-up-right-from-square"></i> ${nameHtml(name)}`,
                disabledClass,
                disabledTitle + ` data-user-app="${escapeHtml(name)}"`,
            ));
        }
    }
    const newTabLabel = inShell ? "Open in New Window" : "Open in New Tab";
    openWithChildren.push(ctxItem(
        "open-new-tab",
        `<i class="fa-solid fa-arrow-up-right-from-square"></i> ${newTabLabel}`,
    ));

    if (openWithChildren.length === 1) {
        html += openWithChildren[0];
    } else {
        html += ctxSubmenu(
            '<i class="fa-solid fa-arrow-up-right-from-square"></i> Open With',
            openWithChildren.join(""),
        );
    }

    if (canOpenHere) {
        html += ctxItem(
            "desktop-reveal",
            `<i class="${iconClasses("folder-path")}"></i> ${revealLabel()}`,
        );
    }

    return html;
}

/**
 * Builds the clipboard-copy children for a file row. The file's names and the server's
 * paths come first with no heading. The client's paths, the title, the MusicBrainz links,
 * and the table rows follow, each under a heading, and the title groups arrive once the
 * menu's titles are read. The submenu is Copy, so no row repeats the word.
 *
 * The cell value is offered only when the click landed on a data cell.
 *
 * @param {{ columnKey: string, cellText: string } | null} [cellInfo]
 * @returns {string}
 */
function ctxFileCopyItems(cellInfo) {
    let html = "";
    html += ctxItem("copy-filename", iconHtml("copy-filename") + " Filename");
    html += ctxItem("copy-filename-noext", iconHtml("copy-filename") + " Filename without Extension");
    html += ctxPathCopyRows();
    html += TITLE_SLOT_COPY;
    html += ctxGroupHeading("Table");
    if (cellInfo && cellInfo.cellText !== "") {
        html += `<div class="menu-item" data-action="copy-cell-value" data-cell-text="${escapeHtml(cellInfo.cellText)}" data-column-key="${escapeHtml(cellInfo.columnKey)}">${iconHtml("copy-cell-value")} Cell Value</div>`;
    }
    html += ctxItem("copy-row-json", iconHtml("copy-row-json") + " Row as JSON");
    html += ctxItem("copy-rows-text", iconHtml("copy-rows-text") + " Rows as Text");
    return html;
}

/**
 * The path rows of a file's Copy submenu: Folder Path and Full Path, and both again as this
 * computer sees them when client mounts are set.
 *
 * @returns {string}
 */
function ctxPathCopyRows() {
    let html = ctxItem("copy-basepath", `<i class="${iconClasses("folder-path")}"></i> Folder Path`);
    html += ctxItem("copy-paths", `<i class="${iconClasses("copy-action")}"></i> Full Path`);
    if (hasClientMounts()) {
        html += ctxGroupHeading(clientPathHeading());
        html += ctxItem("copy-basepath-client", `${clientSystemIcon()} Folder Path`);
        html += ctxItem("copy-paths-client", `${clientSystemIcon()} Full Path`);
    }
    return html;
}

/**
 * The copy rows of a row menu outside the Media Table (app/row-menus): Copy Full Path and Copy
 * Folder Path as rows of the menu itself, and both again under the client heading as this
 * computer sees them when client mounts are set. Those menus hold only a few other items and
 * copy nothing but paths, so a Copy submenu would hide two rows behind a third. The rows run
 * the same actions as a file's Copy submenu.
 *
 * A row whose every path is a folder, as each row of Metadata Matches is, gets Copy Folder Path
 * alone, because Copy Full Path of a folder copies the same text.
 *
 * @param {{foldersOnly?: boolean}} [options]
 * @returns {string}
 */
function ctxPathCopyMenuRows({foldersOnly = false} = {}) {
    let html = foldersOnly ? "" : ctxItem("copy-paths", `<i class="${iconClasses("copy-action")}"></i> Copy Full Path`);
    html += ctxItem("copy-basepath", `<i class="${iconClasses("folder-path")}"></i> Copy Folder Path`);
    if (hasClientMounts()) {
        html += ctxGroupHeading(clientPathHeading());
        html += foldersOnly ? "" : ctxItem("copy-paths-client", `${clientSystemIcon()} Copy Full Path`);
        html += ctxItem("copy-basepath-client", `${clientSystemIcon()} Copy Folder Path`);
    }
    return html;
}

/**
 * A separator and a heading that opens a group of a Copy submenu's rows. A heading tells
 * apart rows of one name, as the server's Folder Path and the client's.
 *
 * @param {string} text
 * @returns {string}
 */
function ctxGroupHeading(text) {
    return `<div class="menu-sep"></div><div class="menu-heading">${escapeHtml(text)}</div>`;
}

/** The marks of the systems a browser runs on, by the name `browserSystemName()` gives. */
const SYSTEM_MARKS = {Windows: "fa-brands fa-windows", macOS: "fa-brands fa-apple", Linux: "fa-brands fa-linux"};

/**
 * The icon of a copy row for a path in the client's spelling: the logo of the browser's
 * system, or the folder path icon when the platform names none.
 *
 * @returns {string}
 */
function clientSystemIcon() {
    const mark = /** @type {Record<string, string>} */ (SYSTEM_MARKS)[browserSystemName(/** @type {any} */ (globalThis.navigator))];
    return `<i class="${mark || iconClasses("folder-path")}"></i>`;
}

/**
 * Copy Rows as Text from a row menu: the files the menu acts on, or with null the selection, a
 * selected folder's files and a select all included.
 *
 * @param {Array<number | string> | null} targetIds
 * @returns {Promise<boolean>}
 */
function copyMenuRows(targetIds) {
    const grid = getMediaGrid();
    if (grid === null) {
        return Promise.resolve(false);
    }
    // A select all reaches the menu as the ids it fetched, which the server reads again itself.
    const selection = targetIds === null || appState.selectAllMatching && targetIds.length > 1;
    return copyRows(grid, selection ? undefined : {files: targetIds.map(Number), folders: []});
}

/** Where a Copy submenu's title and MusicBrainz groups land once the menu's titles are read. */
const TITLE_SLOT_COPY = '<div data-title-slot="copy" hidden></div>';

/** Where an Edit submenu's title rows land once the menu's titles are read. */
const TITLE_SLOT_EDIT = '<div data-title-slot="edit" hidden></div>';


/**
 * @typedef {{key: string, title_id: number, values: Record<string, string>}} RowTitleValues
 * @typedef {{url: string, tooltip: string} | {why: string}} EpisodeMatchingPlace
 * @typedef {{id: number, name: string, path: string, edit_connections: Array<{connection_id: number, name: string}>, episode_orders?: boolean, episode_matching?: EpisodeMatchingPlace, matches?: boolean}} RowTitle
 * @typedef {{rows: RowTitleValues[], titles: RowTitle[], member: string}} RowTitles
 */

/**
 * What each open menu's rows say about their titles, from `POST /ui/media/copy-values`.
 * @type {WeakMap<HTMLElement, RowTitles>}
 */
const rowTitlesByMenu = new WeakMap();

/** The values a title shares across its files, which a copy writes once per title. */
const TITLE_WIDE_VALUES = new Set([
    "title", "title_year", "tvdb_id", "tmdb_id", "imdb_id",
    "musicbrainz_release_link", "musicbrainz_release_group_link", "musicbrainz_artist_link",
]);

/**
 * The title group of a Copy submenu. Only an episode has a code, and the names are worded for
 * the rows' episodes or tracks.
 * @param {string} member "Episode" or "Track"
 * @returns {Array<{key: string, label: string, icon: string, nouns: [string, string]}>}
 */
function titleCopyRows(member) {
    const noun = member.toLowerCase();
    return [
        {key: "title", label: "Title", icon: "copy-title", nouns: ["title", "titles"]},
        {key: "title_year", label: "Title and Year", icon: "copy-title", nouns: ["title and year", "titles and years"]},
        {key: "title_code", label: "Title and Episode", icon: "copy-title", nouns: ["title and episode", "titles and episodes"]},
        {key: "entry_title", label: `${member} Title`, icon: "copy-title", nouns: [`${noun} title`, `${noun} titles`]},
    ];
}

/**
 * The MusicBrainz group of a Copy submenu, an album's and a track's links. A link never shows
 * as the row's value, since its ID is too long to read.
 */
const MUSICBRAINZ_COPY_ROWS = [
    {key: "musicbrainz_release_link", label: "Release Link", icon: "copy-external-link", nouns: /** @type {[string, string]} */ (["MusicBrainz release link", "MusicBrainz release links"])},
    {key: "musicbrainz_release_group_link", label: "Release Group Link", icon: "copy-external-link", nouns: /** @type {[string, string]} */ (["MusicBrainz release group link", "MusicBrainz release group links"])},
    {key: "musicbrainz_artist_link", label: "Artist Link", icon: "copy-external-link", nouns: /** @type {[string, string]} */ (["MusicBrainz artist link", "MusicBrainz artist links"])},
    {key: "musicbrainz_track_link", label: "Track Link", icon: "copy-external-link", nouns: /** @type {[string, string]} */ (["MusicBrainz track link", "MusicBrainz track links"])},
];

/** Whether a Copy row copies a MusicBrainz link, which its row never shows. */
const LINK_COPY_KEYS = new Set(MUSICBRAINZ_COPY_ROWS.map((row) => row.key));

/**
 * The title and MusicBrainz groups of a Copy submenu, in order, each with its heading.
 * @param {string} member "Episode" or "Track"
 */
function titleCopyGroups(member) {
    return [{heading: "Title", rows: titleCopyRows(member)}, {heading: "MusicBrainz", rows: MUSICBRAINZ_COPY_ROWS}];
}

/**
 * The most rows of a selection whose titles a menu reads. A selection of the whole Media table
 * holds hundreds of thousands of rows, and reading the titles of every one ran the server out of
 * memory, so a larger selection reads its first rows and its Copy and Edit submenus say so.
 */
export const ROW_TITLES_MOST = 2000;

/**
 * Reads the titles behind a menu's rows, or behind its first {@link ROW_TITLES_MOST} rows, and
 * fills its Copy and Edit submenus with the rows that need them. A menu closed before the answer
 * arrives is left alone, and a failed read leaves the menu as it opened.
 *
 * @param {HTMLElement} menu
 * @param {number[]} files
 * @param {string[]} folders
 * @returns {Promise<void>}
 */
async function loadRowTitles(menu, files, folders) {
    if (menuForKey || !menu.querySelector("[data-title-slot]") || (files.length === 0 && folders.length === 0)) {
        return;
    }
    const selected = files.length + folders.length;
    const readFiles = files.slice(0, ROW_TITLES_MOST);
    const readFolders = folders.slice(0, ROW_TITLES_MOST - readFiles.length);
    const response = await requestJson("/ui/media/copy-values", {json: {files: readFiles, folders: readFolders}});
    const data = response.ok && response.data?.ok ? response.data.data : null;
    if (!data || !Array.isArray(data.rows) || activeContextMenu !== menu) {
        return;
    }
    rowTitlesByMenu.set(menu, data);
    const copyRows = copyTitleRowsHtml(data);
    fillTitleSlot(menu.querySelector('[data-title-slot="copy"]'), copyRows === "" ? "" : copyRows + firstRowsNote("Copies the values", selected));
    const editSlot = menu.querySelector('[data-title-slot="edit"]');
    const editRows = editTitleRowsHtml(data, (editSlot?.previousElementSibling ?? null) !== null);
    fillTitleSlot(editSlot, editRows === "" ? "" : editRows + firstRowsNote("Uses the titles", selected));
}

/**
 * The line under a submenu's title rows that says they act on the first rows of a selection
 * larger than {@link ROW_TITLES_MOST}, or nothing for a smaller one.
 *
 * @param {string} what what the rows do with the first rows, such as "Copies the values"
 * @param {number} selected how many rows the selection holds
 * @returns {string}
 */
export function firstRowsNote(what, selected) {
    if (selected <= ROW_TITLES_MOST) {
        return "";
    }
    return `<div class="menu-note">${escapeHtml(`${what} of the first ${formatCount(ROW_TITLES_MOST)} of the ${formatCount(selected)} selected rows.`)}</div>`;
}

/**
 * Puts the rows in the slot's place, or takes the slot away when there are none.
 * @param {Element | null} slot
 * @param {string} html
 */
function fillTitleSlot(slot, html) {
    if (!slot) {
        return;
    }
    const template = document.createElement("template");
    template.innerHTML = html;
    slot.replaceWith(template.content);
}

/**
 * The title and MusicBrainz groups of a Copy submenu, each under its heading. A row is offered
 * when any of the menu's rows has its value, and for a single row it shows the value it copies,
 * but for a link. A group with no row is left out with its heading.
 *
 * @param {RowTitles} data
 * @returns {string}
 */
function copyTitleRowsHtml(data) {
    const single = data.rows.length === 1 ? data.rows[0] : null;
    return titleCopyGroups(String(data.member || "Episode"))
        .map((group) => ({heading: group.heading, html: group.rows
            .filter((row) => data.rows.some((entry) => String(entry.values?.[row.key] || "") !== ""))
            .map((row) => {
                const meta = single && !LINK_COPY_KEYS.has(row.key)
                    ? `<span class="menu-item-meta menu-item-meta--value">${escapeHtml(String(single.values[row.key] || ""))}</span>`
                    : "";
                return ctxItem(
                    "copy-title-value",
                    `${iconHtml(row.icon)}<span class="menu-item-label">${escapeHtml(row.label)}</span>${meta}`,
                    "",
                    ` data-copy-key="${escapeHtml(row.key)}"`,
                );
            })
            .join("")}))
        .filter((group) => group.html !== "")
        .map((group) => ctxGroupHeading(group.heading) + group.html)
        .join("");
}

/**
 * The title rows of an Edit submenu, which act on the titles behind the rows rather than on a
 * file or a season, under a divider that parts them from the file editors above them. Title
 * Metadata Choices takes every title the rows hold. Metadata Matches, Title Tags, and one Title in
 * {connection} per connection that holds the title follow when every row shares one title, since
 * each opens one title's dialog, and Metadata Matches only for a movie or a series, which have
 * metadata provider matches. The episode order rows close the group for the series a media server
 * holds.
 *
 * @param {Pick<RowTitles, "titles">} data
 * @param {boolean} afterRows whether file editors stand above the title rows, so a divider parts them
 * @returns {string}
 */
function editTitleRowsHtml(data, afterRows) {
    if (!Array.isArray(data.titles) || data.titles.length === 0) {
        return "";
    }
    let html = ctxItem("metadata-choices", `${iconHtml("metadata-choices")} Title Metadata Choices\u2026`);
    if (data.titles.length === 1) {
        const connections = Array.isArray(data.titles[0].edit_connections) ? data.titles[0].edit_connections : [];
        if (data.titles[0].matches === true) {
            html += ctxItem("metadata-matches", `${iconHtml("review-matches")} Metadata Matches…`);
        }
        html += ctxItem("edit-tags", `${iconHtml("title-tags")} Title Tags\u2026`)
            + connections.map((connection) => ctxItem(
                "edit-title",
                `${iconHtml("edit-item")}<span class="menu-item-label">Title in ${nameHtml(String(connection.name || ""))}\u2026</span>`,
                "",
                ` data-connection-id="${Number(connection.connection_id) || 0}"`,
            )).join("");
    }
    return (afterRows ? '<div class="menu-sep"></div>' : "") + html + orderRowsHtml(data);
}

/** The action of the row that opens the card of a menu's one series on Episode Matching. */
export const EPISODE_MATCHING_ACTION = "open-episode-matching";

/**
 * The episode order rows of an Edit submenu. Several series that media servers hold get Set Episode
 * Order in Media Servers and Pin to TVDB, which set them all at once. The one series of a menu gets
 * Open in Episode Matching instead, whether or not a media server holds it, because its order is
 * changed only on its card there, or, when no view of Episode Matching lists it, a note that says
 * why. The server names the place only for a menu whose rows hold one series.
 *
 * @param {Pick<RowTitles, "titles">} data
 * @returns {string}
 */
function orderRowsHtml(data) {
    if (orderTitleIds(data).length > 1) {
        return ctxItem("set-episode-order", `${iconHtml("episode-order")} Set Episode Order in Media Servers\u2026`)
            + ctxItem("pin-episode-order", `${iconHtml("pin")} Pin to TVDB\u2026`);
    }
    const placed = (Array.isArray(data.titles) ? data.titles : []).filter((title) => title.episode_matching !== undefined);
    const place = placed.length === 1 ? placed[0].episode_matching : undefined;
    if (place && "url" in place && place.url.startsWith("/")) {
        return ctxItem(EPISODE_MATCHING_ACTION, `${iconHtml("episode-order")} Open in Episode Matching`, "", ` data-url="${escapeHtml(place.url)}" data-tooltip="${escapeHtml(place.tooltip)}"`);
    }
    return place && "why" in place ? `<div class="menu-note">${escapeHtml(place.why)}</div>` : "";
}

/**
 * Opens the page an Open in Episode Matching row names, the view that lists its series with the
 * series found.
 *
 * @param {Element} item
 */
export function openEpisodeMatching(item) {
    const url = String(item.getAttribute("data-url") || "");
    if (url.startsWith("/")) {
        window.location.assign(url);
    }
}

/** @param {Pick<RowTitles, "titles">} data @returns {number[]} the titles a media server holds as series */
function orderTitleIds(data) {
    return (Array.isArray(data.titles) ? data.titles : []).filter((title) => title.episode_orders === true).map((title) => Number(title.id));
}

/**
 * Runs a title row of a right-click menu: a title or MusicBrainz link copy, one of the Edit
 * submenu's title editors, or an episode order row. Returns whether the row was one.
 *
 * @param {Element} item
 * @param {HTMLElement} menu
 * @returns {boolean}
 */
function runRowTitleAction(item, menu) {
    const action = item.getAttribute("data-action");
    if (!["copy-title-value", "edit-tags", "edit-title", "metadata-choices", "metadata-matches", "set-episode-order", "pin-episode-order", EPISODE_MATCHING_ACTION].includes(String(action))) {
        return false;
    }
    if (action === EPISODE_MATCHING_ACTION) {
        openEpisodeMatching(item);
        return true;
    }
    const data = rowTitlesByMenu.get(menu);
    if (!data) {
        return true;
    }
    if (action === "set-episode-order" || action === "pin-episode-order") {
        void openEpisodeOrder({mode: action === "pin-episode-order" ? "pin" : "set", titles: orderTitleIds(data)});
        return true;
    }
    if (action === "copy-title-value") {
        void copyRowTitleValues(data, String(item.getAttribute("data-copy-key") || ""));
        return true;
    }
    if (action === "metadata-choices") {
        dismissCtxDialog();
        openMetadataChoices(data.titles.map((entry) => Number(entry.id)));
        return true;
    }
    if (action === "metadata-matches") {
        dismissCtxDialog();
        openMetadataMatches(Number(data.titles[0]?.id));
        return true;
    }
    const title = data.titles[0];
    if (title) {
        // The editor refreshes the band's tag lane in the band's own form, a file's or a title's.
        const band = document.querySelector(`[data-action="title-commands.open"][data-media-title-id="${Number(title.id)}"]`);
        runTitleCommand(action === "edit-title" ? `edit-title:${Number(item.getAttribute("data-connection-id")) || 0}` : "edit-tags", {
            id: String(title.id),
            name: String(title.name || ""),
            path: String(title.path || ""),
            fileView: band instanceof HTMLElement && band.dataset.fileView === "1",
        });
    }
    return true;
}

/**
 * Copies one value of every row, a line each. A value the title shares, such as its name or
 * an ID, is written once per title rather than once per file.
 *
 * @param {RowTitles} data
 * @param {string} key
 * @returns {Promise<void>}
 */
async function copyRowTitleValues(data, key) {
    const row = titleCopyGroups(String(data.member || "Episode")).flatMap((group) => group.rows).find((entry) => entry.key === key);
    if (!row) {
        return;
    }
    const seen = new Set();
    const lines = [];
    for (const entry of data.rows) {
        const value = String(entry.values?.[key] || "");
        if (value === "" || (TITLE_WIDE_VALUES.has(key) && seen.has(entry.title_id))) {
            continue;
        }
        seen.add(entry.title_id);
        lines.push(value);
    }
    await copyTextToClipboardSimple(lines.join("\n"), countText(lines.length, row.nouns[0], row.nouns[1]));
}

/**
 * The icon of a viewer row: the tool's own logo, or the viewer icon when it has none.
 *
 * @param {string} service
 * @returns {string}
 */
function viewerToolIcon(service) {
    const artwork = serviceIcon(service);
    return artwork
        ? logoHtml(artwork.logo, {className: "menu-item-icon"})
        : `<i class="${iconClasses("tool-viewer")} menu-item-icon" aria-hidden="true"></i>`;
}

/**
 * Builds a single file's View submenu: History, which is File History, Title History, Open Task
 * Log while the row shows a task, then the four viewer rows.
 *
 * @param {string} disabledClass
 * @param {string} disabledTitle
 * @param {boolean} [taskLog] Whether the row's status lane shows a task.
 * @returns {string}
 */
function ctxViewerItems(disabledClass, disabledTitle, taskLog = false) {
    return ctxItem("history", `<i class="${iconClasses("history")}"></i> History`)
        + ctxItem("title-history", `<i class="${iconClasses("history")}"></i> Title History`)
        + (taskLog ? ctxItem("task-log", `<i class="${iconClasses("view-log")}"></i> Open Task Log`) : "")
        + '<div class="menu-sep"></div>'
        + `<div class="menu-item${disabledClass}" data-action="viewer-mediainfo"${disabledTitle}>${viewerToolIcon("mediainfo")} MediaInfo</div>`
        + `<div class="menu-item${disabledClass}" data-action="viewer-mkvmerge"${disabledTitle}>${viewerToolIcon("mkvtoolnix")} mkvmerge</div>`
        + `<div class="menu-item${disabledClass}" data-action="viewer-ffprobe"${disabledTitle}>${viewerToolIcon("ffprobe")} FFprobe</div>`
        + ctxItem("viewer-internal-xml", `${iconHtml("internal-xml")} Internal XML`, disabledClass, disabledTitle);
}

/**
 * Returns the clicked `[data-action]` item, or null when the click landed on a submenu
 * parent, which only opens the list, or on a disabled row.
 *
 * @param {Event} e
 * @returns {Element | null}
 */
function contextMenuClickedItem(e) {
    if (!(e.target instanceof Element)) {
        return null;
    }
    const item = e.target.closest("[data-action]");
    if (!item || item.classList.contains("is-disabled")) {
        return null;
    }
    return item;
}

/**
 * @param {string | null} action
 * @param {string | null} taskKey
 * @param {(number|string)[]} targetIds
 * @param {string} label
 * @param {boolean} isSingle
 * @param {number|string} firstId
 * @param {string} [cellText]
 * @param {string} [columnKey]
 * @param {string} [userApp] This machine's app name, for a `desktop-user-app` row.
 */
function handleContextMenuAction(action, taskKey, targetIds, label, isSingle, firstId, cellText, columnKey, userApp) {
    switch (action) {
        case "preview": {
            const row = getMediaRowById(firstId);
            const ext = getExtensionFromRow(row);
            const filename = getFilenameFromRow(row, label);
            openPreviewModal(Number(firstId), ext, filename);
        }
            break;
        case "open-new-tab": {
            const row = getMediaRowById(firstId);
            openMediaPathInNewTab(getPathFromRow(row));
        }
            break;
        case "download-file":
            if (isSingle) {
                void downloadFile(firstId);
            }
            break;
        // The file's own folder takes what its File submenu uploads or imports.
        case "upload-files-here":
        case "import-files-here":
        case "import-folders-here": {
            const folder = getDirectoryFromPath(getPathFromRow(getMediaRowById(firstId)));
            if (!isSingle || folder === "") {
                break;
            }
            if (action === "upload-files-here") {
                dismissCtxDialog();
                openUploadDialog(folder, () => dismissCtxDialog(true));
            } else {
                void importFromPicker(folder, {folders: action === "import-folders-here"});
            }
        }
            break;
        // The desktop shell's three actions. Each reports its own failure, because an OS
        // that refuses to open a file is worth saying, unlike a drag, which can be retried.
        case "desktop-open":
        case "desktop-open-with":
        case "desktop-reveal": {
            const path = getPathFromRow(getMediaRowById(firstId));
            if (path) {
                void runDesktopAction(action, path);
            }
        }
            break;
        case "desktop-user-app": {
            const path = getPathFromRow(getMediaRowById(firstId));
            if (path && userApp) {
                void runUserAppAction(userApp, path);
            }
        }
            break;
        case "copy-filename":
            void copyContextValues(targetIds, "filename");
            break;
        case "copy-filename-noext":
            void copyContextValues(targetIds, "filenamenoext");
            break;
        case "copy-basepath":
            void copyContextValues(targetIds, "basepath");
            break;
        case "copy-paths":
            void copyContextValues(targetIds, "path");
            break;
        case "copy-basepath-client":
            void copyContextValues(targetIds, "basepathclient");
            break;
        case "copy-paths-client":
            void copyContextValues(targetIds, "pathclient");
            break;
        case "copy-cell-value":
            if (cellText) {
                void copyTextToClipboardSimple(cellText, "cell value");
            }
            break;
        case "copy-row-json":
            void copyRowAsJson(firstId);
            break;
        case "copy-rows-text":
            void copyMenuRows(targetIds);
            break;
        case "task-log": {
            const row = laneRowForFile(firstId);
            if (row) {
                openRowTaskLog(row);
            }
        }
            break;
        case "viewer-mediainfo":
            if (isSingle) {
                openCliViewerModal(Number(firstId), "mediainfo", label);
            }
            break;
        case "viewer-mkvmerge":
            if (isSingle) {
                openCliViewerModal(Number(firstId), "mkvmerge", label);
            }
            break;
        case "viewer-ffprobe":
            if (isSingle) {
                openCliViewerModal(Number(firstId), "ffprobe", label);
            }
            break;
        case "trash":
            openTrashDialog(targetIds.map(Number), []);
            break;
        case "move":
            openMoveDialog(targetIds);
            break;
        case "copy-to":
            openCopyDialog(targetIds);
            break;
        case "history":
            if (isSingle) {
                openHistoryModal("file", {fileId: firstId});
            }
            break;
        case "title-history": {
            const titleId = Number(getMediaRowById(firstId)?.getAttribute("data-title-id") || 0);
            if (isSingle && titleId > 0) {
                openHistoryModal("title", {titleId});
            }
            break;
        }
        case "viewer-internal-xml":
            if (isSingle) {
                openInternalXmlWindow(Number(firstId), label);
            }
            break;
        case "rename":
            if (isSingle) {
                openRenameDialog(firstId, label);
            }
            break;
        case "bulk-rename":
            openBulkRenameDialog(targetIds);
            break;
        case "edit-tracks":
            openEditTracksDialog(targetIds);
            break;
        case "release-info":
            openReleaseInfoDialog(targetIds);
            break;
        case "choose-cuts":
            if (isSingle) {
                // The dialog loads when it is first opened, so the page fetches it only then.
                void import("app/timeline-adjust").then((timeline) => timeline.openSkippedTimeline(0, Number(firstId)));
            }
            break;
        case "edit-subtitles":
            openSubtitleManager(targetIds);
            break;
        case "run-task": {
            setFilePickerContext(targetIds);
            void openTaskPicker();
            break;
        }
        case "run-pinned-task": {
            if (taskKey) {
                setFilePickerContext(targetIds);
                void launchPinnedTask(taskKey);
            }
            break;
        }
        case "scan-files":
        case "scan-files-plain": {
            const dirs = foldersOfFiles(targetIds);
            if (dirs.length > 0) {
                void launchFolderScan(dirs, action === "scan-files" ? "scan-and-update" : "scan");
            }
            break;
        }
    }
}

/**
 * Points the task picker at the right-clicked files and leaves the table selection alone.
 *
 * A picker closed without a launch then leaves nothing checked behind, so the next
 * right-click on another row targets that row.
 *
 * @param {(number|string)[]} targetIds
 */
function setFilePickerContext(targetIds) {
    appState.pickerContextOverride = targetIds.map((id) => {
        const fileId = Number(id);
        const row = getMediaRowById(fileId);
        const path = pathOfFile(fileId);
        const name = getFilenameFromRow(row, pathBaseName(path) || "File");
        return {type: "file", id: fileId, path, name};
    });
}

/**
 * Points the task picker at these folders rather than at the table selection.
 * @param {string[]} scanPaths
 */
function setFolderPickerContext(scanPaths) {
    appState.pickerContextOverride = scanPaths.map((path) => ({
        type: "folder",
        path,
        name: pathBaseName(path) || "Folder",
    }));
}

// Folder context menu.

/**
 * @param {number} x
 * @param {number} y
 * @param {string} folderPath
 * @param {string} folderName
 * @param {string[]} [scanPaths]
 */
function showFolderContextMenu(x, y, folderPath, folderName, scanPaths) {
    dismissContextMenu();

    const displayLabel = folderName || folderPath.split("/").filter(Boolean).pop() || "Folder";
    // scanPaths holds the paths to scan, for one row or for a multi-row selection.
    const targetScanPaths = (Array.isArray(scanPaths) && scanPaths.length > 0) ? scanPaths : [folderPath];
    const isMulti = targetScanPaths.length > 1;
    const headerLabel = isMulti ? `${formatCount(targetScanPaths.length)} folders selected` : displayLabel;
    // The tooltip follows the display setting, as every visible path surface does.
    // targetScanPaths stays in server form for the actions below.
    const headerTitle = isMulti ? targetScanPaths.map(displayPath).join("\n") : displayLabel;

    // Work out whether the folder is deleted.
    const folderTr = getFolderRowByPath(folderPath);
    const folderTrEl = /** @type {HTMLElement | null} */ (folderTr);
    const deleted = folderTrEl ? folderTrEl.dataset.deleted === "1" : false;

    // The same two reads as the file menu, over the folder rows this menu acts on.
    const noWrite = readOnlyReason(targetScanPaths.map(
        (p) => getFolderRowByPath(p),
    ));
    const noNewFile = isLibraryReadOnly() ? GLOBAL_READ_ONLY_REASON : "";
    const fd = (/** @type {boolean} */ affectsDelete, /** @type {string} */ reason = "") =>
        (affectsDelete && deleted) || reason !== "" ? " is-disabled" : "";
    const fdt = (/** @type {boolean} */ affectsDelete, /** @type {string} */ reason = "") => {
        const text = affectsDelete && deleted ? "Folder has been deleted" : reason;
        return text === "" ? "" : ` data-tooltip="${escapeHtml(text)}"`;
    };

    const inShell = isDesktopShell();
    let html = `<div class="menu-heading"${valueTitleHtml(headerTitle)}>${escapeHtml(headerLabel)}</div>`;
    html += '<div class="menu-sep"></div>';
    html += ctxItem("folder-open", `<i class="${iconClasses("folder-open")}"></i> Open`);
    // Tree view opens a folder and everything under it in one step. Folder view shows or hides
    // the files of every folder from the table options, so its menu offers nothing for that.
    const tableView = document.querySelector("#media-table-wrapper .virtual-table-shell")?.getAttribute("data-view");
    if (!isMulti && tableView === "tree") {
        html += ctxItem("folder-expand-all", `<i class="${iconClasses("expand-all")}"></i> Expand All`);
    }
    if (!isMulti) {
        const newTabLabel = inShell ? "Open in New Window" : "Open in New Tab";
        html += ctxItem(
            "folder-open-new-tab",
            `<i class="fa-solid fa-arrow-up-right-from-square"></i> ${newTabLabel}`,
        );
        if (canOpenOnThisMachine()) {
            html += ctxItem(
                "folder-desktop-reveal",
                `<i class="${iconClasses("folder-path")}"></i> ${revealLabel()}`,
            );
        }
    }
    html += '<div class="menu-sep"></div>';
    html += ctxSubmenu(
        `<i class="${iconClasses("run-task")}"></i> Run Task`,
        ctxRunTaskSubmenu("folder-run-task", "", fd(true), fdt(true), undefined, undefined, noWrite),
    );
    html += ctxScanSubmenu(targetScanPaths, fd(true), fdt(true));
    // Edit fans out to every file in the folder, so it is offered for one title
    // folder or below alone. The server marks a qualifying row with data-title-scope.
    if (!isMulti && folderTrEl?.dataset.titleScope === "1") {
        html += ctxSubmenu(
            `<i class="${iconClasses("edit-item")}"></i> Edit`,
            ctxFolderEditRows(fd(true, noWrite), fdt(true, noWrite), fd(true), fdt(true))
            + TITLE_SLOT_EDIT,
        );
    }
    // Several title folders have the one Edit command that takes many titles.
    if (isMulti && targetScanPaths.every((path) => (/** @type {HTMLElement | null} */ (getFolderRowByPath(path)))?.dataset.titleScope === "1")) {
        html += ctxSubmenu(`<i class="${iconClasses("edit-item")}"></i> Edit`, TITLE_SLOT_EDIT);
    }
    // A title folder or below also has the Title History of its title. A folder above the
    // titles has one history, which stays a plain row.
    if (!isMulti) {
        html += folderTrEl?.dataset.titleScope === "1" ? ctxFolderViewSubmenu() : ctxFolderHistoryRow();
    }
    html += '<div class="menu-sep"></div>';

    html += ctxSubmenu(`<i class="${iconClasses("copy-action")}"></i> Copy`, ctxFolderCopyRows());

    let fileRows = isMulti ? "" : ctxFolderTransferRows(fd(true, noWrite), fdt(true, noWrite));
    fileRows += ctxItem("folder-move", `${iconHtml("move-to")} Move to Folder\u2026`, fd(true, noWrite), fdt(true, noWrite));
    fileRows += ctxFolderCopyToRow(fd(true, noNewFile), fdt(true, noNewFile));
    if (!isMulti) {
        fileRows += ctxFolderRenameRows(fd(true, noWrite), fdt(true, noWrite));
    }
    html += ctxFileSubmenu(fileRows);
    html += '<div class="menu-sep"></div>';
    html += ctxItem(
        "folder-trash",
        `<i class="${iconClasses("delete-item")}"></i> Move to Trash`,
        ` menu-item--danger${fd(true, noWrite)}`,
        fdt(true, noWrite),
    );

    html += libraryAccessMenuRowHtml();
    const menu = presentContextMenu(html, x, y);
    void loadRowTitles(menu, [], targetScanPaths);

    menu.addEventListener("click", (e) => {
        const item = contextMenuClickedItem(e);
        if (!item) {
            return;
        }
        e.preventDefault();
        e.stopPropagation();
        if (runRowTitleAction(item, menu)) {
            dismissContextMenu();
            return;
        }
        const action = item.getAttribute("data-action");
        const taskKey = item.getAttribute("data-task-key");
        handleFolderContextMenuAction(action, folderPath, folderName, targetScanPaths, taskKey);
        dismissContextMenu();
    });
}

/**
 * @param {string | null} action
 * @param {string} folderPath
 * @param {string} folderName
 * @param {string[]} scanPaths
 * @param {string | null} [taskKey]
 */
function handleFolderContextMenuAction(action, folderPath, folderName, scanPaths, taskKey) {
    const isMulti = scanPaths.length > 1;
    switch (action) {
        case "folder-open":
            openFolderRow(folderPath);
            break;
        case "folder-expand-all":
            if (!isMulti) {
                void expandAllInTree(getMediaGrid(), folderPath);
            }
            break;
        case "folder-open-new-tab":
            if (!isMulti) {
                openMediaPathInNewTab(folderPath);
            }
            break;
        case "folder-desktop-reveal":
            if (!isMulti && folderPath) {
                void runDesktopAction("desktop-reveal", folderPath);
            }
            break;
        case "folder-plain-scan":
            void launchFolderScan(scanPaths.length > 0 ? scanPaths : [folderPath], "scan");
            break;
        case "folder-scan":
            void launchFolderScan(scanPaths.length > 0 ? scanPaths : [folderPath]);
            break;
        case "folder-deep-scan":
            void launchFolderDeepScan(scanPaths.length > 0 ? scanPaths : [folderPath]);
            break;
        case "folder-ask-connections":
            void askConnectionsToRescan({paths: scanPaths.length > 0 ? scanPaths : [folderPath]});
            break;
        case "copy-foldername":
            void copyTextToClipboardSimple(folderName || folderPath.split("/").filter(Boolean).pop() || "", "folder name");
            break;
        case "copy-folderpath":
            void copyUnifiedValues(scanPaths.map((path) => ({path})), "path");
            break;
        case "copy-folderpath-client":
            void copyUnifiedValues(scanPaths.map((path) => ({path})), "pathclient");
            break;
        case "folder-trash":
            if (isMulti) {
                openTrashDialog([], scanPaths);
            } else {
                openTrashDialog([], [folderPath]);
            }
            break;
        case "folder-move":
            openMoveDialog([], scanPaths, "folders");
            break;
        case "folder-copy":
            openCopyDialog([], scanPaths, "folders");
            break;
        case "folder-history":
            if (!isMulti) {
                openHistoryModal("folder", {path: folderPath, name: folderName, granularity: "week"});
            }
            break;
        case "folder-title-history":
            if (!isMulti) {
                openHistoryModal("title", {path: folderPath, name: folderName});
            }
            break;
        case "folder-run-task": {
            setFolderPickerContext(scanPaths);
            void openTaskPicker();
            break;
        }
        case "run-pinned-task": {
            if (taskKey) {
                setFolderPickerContext(scanPaths);
                void launchPinnedTask(taskKey);
            }
            break;
        }
        case "folder-rename":
            openFolderRenameDialog(folderPath, folderName);
            break;
        case "folder-bulk-rename":
            withRowActionTargets([], [folderPath], (targets) => {
                if (targets.narrowed) {
                    openBulkRenameDialog(targets.ids);
                } else {
                    void openFolderBulkRenameDialog(folderPath, folderName);
                }
            });
            break;
        case "folder-edit-tracks":
            openFolderEditor(folderPath, "/partials/ctx-dialog/edit-tracks", openFolderEditTracksDialog);
            break;
        case "folder-release-info":
            openFolderEditor(folderPath, "/partials/ctx-dialog/release-info", openFolderReleaseInfoDialog);
            break;
        case "folder-edit-subtitles":
            openFolderEditor(folderPath, "/partials/subtitles", openFolderSubtitleManager);
            break;
        case "folder-import-files":
            void importFromPicker(folderPath);
            break;
        case "folder-import-folders":
            void importFromPicker(folderPath, {folders: true});
            break;
        case "folder-upload-files":
            dismissCtxDialog();
            openUploadDialog(folderPath, () => dismissCtxDialog(true));
            break;
    }
}

// Mixed context menu (files + folders selected).

/**
 * Opens a folder the way the folder-row double-click handler does.
 * @param {string} folderPath
 */
function openFolderRow(folderPath) {
    const fp = String(folderPath || "").trim();
    if (fp === "") {
        return;
    }
    navigateToFolderPath(fp);
}

/**
 * Opens a file or folder in a separate browser tab as a jump to it, so a remembered preset
 * the jump drops or a library that does not hold the path cannot hide it.
 *
 * @param {string} path
 */
function openMediaPathInNewTab(path) {
    const targetPath = String(path || "").trim();
    if (targetPath === "") {
        return;
    }

    window.open(buildCrossPagePathNavUrl(targetPath, appState.jumpKeepsFilterPreset), "_blank", "noopener");
}

/**
 * Hands one file to the browser's own downloads. The server streams it and names it, so a
 * file of any size goes straight to disk.
 *
 * A HEAD asks first, because a refused download in the browser's own list says only
 * "Forbidden". A refusal is asked for again as JSON and shown with the server's sentence. Both
 * take JSON and follow no redirect, so a sign-in that expired refuses the download rather than
 * saving the sign-in page as the file. A HEAD has no body, so a proxy that drops a request's
 * range never sends the page the whole file.
 *
 * @param {number|string} fileId
 * @returns {Promise<void>}
 */
async function downloadFile(fileId) {
    const url = `/ui/files/${encodeURIComponent(String(fileId))}/download`;
    const headers = {Accept: "application/json"};
    // A HEAD has no body, so an accepted one reads as a body failure with its status.
    const probe = await requestJson(url, {method: "HEAD", headers, redirect: "error"});
    if (probe.status !== 200) {
        const refusal = await requestJson(url, {headers: {...headers, Range: "bytes=0-0"}, redirect: "error"});
        const message = refusal.data === null ? "The file could not be downloaded." : refusal.message;
        toast.error(message);
        setActionsLine(escapeHtml(message), "error");
        return;
    }
    const link = document.createElement("a");
    link.href = url;
    link.download = "";
    link.hidden = true;
    document.body.append(link);
    link.click();
    link.remove();
    setActionsStatus("Download started.");
}

/**
 * Posts the given paths to /ui/libraries/scan-folders, then shows the status.
 * @param {string[]} paths
 * @param {string} [scan] the scan's preset
 */
async function launchFolderScan(paths, scan = "scan-and-update") {
    const endBusy = beginDelayedActionBusy("Queuing scan…");
    const resp = await requestJson("/ui/libraries/scan-folders", {json: {paths, scan_gates: scan}});
    const payload = resp.data;
    endBusy();

    if (!resp.ok || !payload?.ok) {
        const msg = extractErrorMessage(payload, "Failed to queue scan.");
        setActionsStatus(escapeHtml(msg), "error");
        return;
    }

    const queued = Array.isArray(payload.data?.queued) ? payload.data.queued : [];
    queued.forEach((job) => queueAffectedRowsForTask(String(payload.data?.task_key || ""), [], job.paths || paths, String(job.job_id || "")));
    const count = paths.length;
    setActionsStatus(
        `Scan queued for ${countText(count, "folder", "folders")}.`, "busy",
    );

    // Tell the scan activity sidebar, when there is one.
    const scanActivity = document.getElementById("sidebar-scan-activity");
    if (scanActivity && window.htmx) {
        window.htmx.trigger(scanActivity, "refresh");
    }
}

/**
 * Asks, then runs Deep Scan & Update over the folders.
 *
 * @param {string[]} paths
 * @returns {Promise<void>}
 */
async function launchFolderDeepScan(paths) {
    if (await confirmScanAction("deep-scan-and-update", paths.length === 1 ? "this folder" : "these folders")) {
        await launchFolderScan(paths, "deep-scan-and-update");
    }
}

/**
 * Shows the context menu for a unified selection holding files and folders.
 *
 * Edit resolves the files and folders named by this selection.
 * @param {number} x
 * @param {number} y
 * @param {Array<{type: string, id?: number, path?: string, name?: string}>} unified
 * @param {Array<{id: number}>} fileItems
 * @param {Array<{path: string}>} foldrItems
 */
function showMixedContextMenu(x, y, unified, fileItems, foldrItems) {
    dismissContextMenu();
    const selectedFileIds = getSelectedFileIds();
    const selectedFileRows = selectedFileIds.map((id) => getMediaRowById(id));
    const selectedFileDeleted = selectedFileRows.some((row) =>
        (/** @type {HTMLElement | null} */ (row))?.dataset.deleted === "1");
    const selectedFileNoWrite = readOnlyReason(selectedFileRows);

    // The count is verified by the server and shared with the selection band through
    // app/selection-summary, so a file also covered by a selected ancestor folder is not
    // counted twice. Until it arrives, only the files selected on their own are known, which
    // are not the files a selected folder holds, so the heading says no number and the count
    // replaces it when it comes.
    const folderCount = foldrItems.length;
    const snapshot = getSelectionSummarySnapshot();
    const counted = !isSelectionCounting({folders: folderCount, accurate: snapshot.accurate, failed: snapshot.failed});
    const headerText = selectionReadoutText({...snapshot, folders: folderCount});

    // Check whether any item is deleted.
    const anyFileDeleted = fileItems.some(item => {
        const row = getMediaRowById(item.id);
        return (/** @type {HTMLElement | null} */ (row))?.dataset.deleted === "1";
    });
    const anyFolderDeleted = foldrItems.some(item => {
        const row = getFolderRowByPath(item.path);
        return (/** @type {HTMLElement | null} */ (row))?.dataset.deleted === "1";
    });
    const anyDeleted = anyFileDeleted || anyFolderDeleted;

    // One refused row refuses the selection, because the action is one action.
    const noWrite = readOnlyReason([
        ...fileItems.map((item) => getMediaRowById(item.id)),
        ...foldrItems.map((item) => getFolderRowByPath(item.path)),
    ]);
    const noNewFile = isLibraryReadOnly() ? GLOBAL_READ_ONLY_REASON : "";
    const editScopeReason = foldrItems.some((item) => {
        const row = getFolderRowByPath(item.path);
        return row !== null && (/** @type {HTMLElement} */ (row)).dataset.titleScope !== "1";
    }) ? "Select title folders or folders inside them" : "";
    const md = (/** @type {boolean} */ affectsDelete, /** @type {string} */ reason = "") =>
        (affectsDelete && anyDeleted) || reason !== "" ? " is-disabled" : "";
    const mdt = (/** @type {boolean} */ affectsDelete, /** @type {string} */ reason = "") => {
        const text = affectsDelete && anyDeleted ? "Some selected files or folders have been deleted" : reason;
        return text === "" ? "" : ` data-tooltip="${escapeHtml(text)}"`;
    };

    let html = `<div class="menu-heading"${valueTitleHtml(headerText)}>${escapeHtml(headerText)}</div>`;
    html += '<div class="menu-sep"></div>';
    html += ctxSubmenu(
        `<i class="${iconClasses("run-task")}"></i> Run Task`,
        ctxRunTaskSubmenu("run-task", "scan-folders", md(true), mdt(true), md(anyFolderDeleted), mdt(anyFolderDeleted), noWrite, foldrItems.length),
    );
    html += ctxSubmenu(
        `<i class="${iconClasses("edit-item")}"></i> Edit`,
        ctxItem("edit-mixed-tracks", `<i class="${iconClasses("edit-tracks")}"></i> Tracks`, md(true, noWrite || editScopeReason), mdt(true, noWrite || editScopeReason))
        + ctxItem("edit-mixed-subtitles", `<i class="${iconClasses("edit-subtitles")}"></i> Subtitles`, md(true, editScopeReason), mdt(true, editScopeReason))
        + ctxItem("mixed-release-info", `<i class="${iconClasses("release-info")}"></i> Release Info`, md(true, noWrite || editScopeReason), mdt(true, noWrite || editScopeReason))
        + TITLE_SLOT_EDIT,
    );
    html += '<div class="menu-sep"></div>';
    let copyItems = ctxItem("copy-names", iconHtml("copy-filename") + " Names")
        + ctxItem("copy-paths", `<i class="${iconClasses("copy-action")}"></i> Full Paths`);
    if (hasClientMounts()) {
        copyItems += ctxGroupHeading(clientPathHeading());
        copyItems += ctxItem("copy-paths-client", `${clientSystemIcon()} Full Paths`);
    }
    copyItems += TITLE_SLOT_COPY;
    copyItems += ctxGroupHeading("Table");
    copyItems += ctxItem("copy-rows-text", iconHtml("copy-rows-text") + " Rows as Text");
    html += ctxSubmenu(`<i class="${iconClasses("copy-action")}"></i> Copy`, copyItems);

    let fileRows = ctxItem("move-mixed", `${iconHtml("move-to")} Move to Folder\u2026`, md(true, noWrite), mdt(true, noWrite));
    fileRows += ctxItem("copy-mixed", `<i class="${iconClasses("copy-action")}"></i> Copy to Folder\u2026`, md(true, noNewFile), mdt(true, noNewFile));
    if (selectedFileIds.length > 0) {
        const renameDisabled = selectedFileDeleted || selectedFileNoWrite !== "" ? " is-disabled" : "";
        const renameReason = selectedFileDeleted ? "Some selected files have been deleted" : selectedFileNoWrite;
        const renameTitle = renameReason === "" ? "" : ` data-tooltip="${escapeHtml(renameReason)}"`;
        fileRows += ctxItem("bulk-rename-selected", `${iconHtml("bulk-rename")} Rename Selected Files\u2026`, renameDisabled, renameTitle);
    }
    html += ctxFileSubmenu(fileRows);
    html += '<div class="menu-sep"></div>';
    html += ctxItem(
        "trash-mixed",
        `<i class="${iconClasses("delete-item")}"></i> Move to Trash`,
        ` menu-item--danger${md(true, noWrite)}`,
        mdt(true, noWrite),
    );

    html += libraryAccessMenuRowHtml();
    const menu = presentContextMenu(html, x, y);
    void loadRowTitles(menu, fileItems.map((f) => Number(f.id)), foldrItems.map((f) => f.path));
    if (!counted) {
        whenSelectionCounted(() => {
            const heading = menu.isConnected ? menu.querySelector(".menu-heading") : null;
            if (heading) {
                const text = selectionReadoutText({...getSelectionSummarySnapshot(), folders: folderCount});
                heading.textContent = text;
                setValueTitle(heading, text);
            }
        });
    }

    menu.addEventListener("click", (e) => {
        const item = contextMenuClickedItem(e);
        if (!item) {
            return;
        }
        e.preventDefault();
        e.stopPropagation();
        if (runRowTitleAction(item, menu)) {
            dismissContextMenu();
            return;
        }
        const action = item.getAttribute("data-action");
        const mixedTaskKey = item.getAttribute("data-task-key");
        switch (action) {
            case "copy-names":
                void copyUnifiedValues(/** @type {*} */ (unified), "name");
                break;
            case "copy-rows-text":
                void copyMenuRows(null);
                break;
            case "copy-paths":
                void copyUnifiedValues(/** @type {*} */ (unified), "path");
                break;
            case "copy-paths-client":
                void copyUnifiedValues(/** @type {*} */ (unified), "pathclient");
                break;
            case "scan-folders-plain":
                void launchFolderScan(foldrItems.map((f) => f.path), "scan");
                break;
            case "scan-folders":
                void launchFolderScan(foldrItems.map((f) => f.path));
                break;
            case "move-mixed":
                openMoveDialog(
                    fileItems.map((f) => f.id),
                    foldrItems.map((f) => f.path),
                    fileItems.length > 0 ? "files" : "folders",
                );
                break;
            case "copy-mixed":
                openCopyDialog(
                    fileItems.map((f) => f.id),
                    foldrItems.map((f) => f.path),
                    fileItems.length > 0 ? "files" : "folders",
                );
                break;
            case "bulk-rename-selected":
                openBulkRenameDialog(selectedFileIds);
                break;
            case "edit-mixed-tracks":
                openMixedEditDialog("/partials/ctx-dialog/edit-tracks", fileItems, foldrItems);
                break;
            case "edit-mixed-subtitles":
                openMixedEditDialog("/partials/subtitles", fileItems, foldrItems);
                break;
            case "mixed-release-info":
                openMixedEditDialog("/partials/ctx-dialog/release-info", fileItems, foldrItems);
                break;
            case "trash-mixed":
                openTrashDialog(
                    unified.filter((item) => item.type === "file").map((item) => Number(item.id)),
                    unified.filter((item) => item.type === "folder").map((item) => item.path),
                );
                break;
            case "run-task":
                appState.pickerContextOverride = /** @type {*} */ (unified);
                void openTaskPicker();
                break;
            case "run-pinned-task":
                if (mixedTaskKey) {
                    appState.pickerContextOverride = /** @type {*} */ (unified);
                    void launchPinnedTask(mixedTaskKey);
                }
                break;
        }
        dismissContextMenu();
    });
}

/**
 * Copies selection names or paths, translating paths for the client when requested.
 * @param {Array<{path: string, name?: string}>} unified
 * @param {string} mode
 */
async function copyUnifiedValues(unified, mode) {
    const values = unified
        .map((item) => {
            if (mode === "path" || mode === "pathclient") {
                const path = item.path || "";
                return mode === "pathclient" ? toClientPath(path) : path;
            }
            // Name mode. A file whose path the page does not know has no name either.
            return item.path === "" ? "" : item.name || item.path.split("/").filter(Boolean).pop() || "";
        })
        .map((v) => String(v).trim())
        .filter((v) => v !== "")
        .sort((a, b) => a.localeCompare(b, undefined, {numeric: true, sensitivity: "base"}));

    if (values.length === 0) {
        setActionsStatus("Nothing to copy.", "error");
        return;
    }

    const text = values.join("\n");
    const endBusy = beginDelayedActionBusy("Copying…");
    const copied = await copyText(text);
    endBusy();
    if (copied) {
        const [singular, plural] = mode === "pathclient" ? ["client path", "client paths"] : mode === "path" ? ["path", "paths"] : ["name", "names"];
        setActionsStatus(copiedText(values.length, unified.length, singular, plural), "success");
    } else {
        setActionsStatus("Clipboard copy failed.", "error");
    }
}

/**
 * Copies a single file row as a JSON object holding the row metadata and every visible
 * column value.
 * @param {number|string} rowId
 * @returns {Promise<void>}
 */
async function copyRowAsJson(rowId) {
    const row = getMediaRowById(rowId, {cells: true});
    if (!row) {
        setActionsStatus("Row not found.", "error");
        return;
    }
    /** @type {HTMLElement} */
    const rowEl = /** @type {HTMLElement} */ (row);

    /** @type {Record<string, string>} */
    const columns = {};
    rowEl.querySelectorAll("td[data-column-key]").forEach((td) => {
        const key = String((/** @type {HTMLElement} */ (td).dataset.columnKey || "")).trim();
        const text = readCellText(td);
        if (key !== "") {
            columns[key] = text;
        }
    });

    const obj = {
        id: Number(rowEl.dataset.rowId) || 0,
        filename: String(rowEl.dataset.filename || ""),
        file_path: String(rowEl.dataset.filePath || ""),
        title_id: Number(rowEl.dataset.titleId) || 0,
        columns,
    };

    const json = JSON.stringify(obj, null, 2);
    const endBusy = beginDelayedActionBusy("Copying…");
    const copied = await copyText(json);
    endBusy();
    if (copied) {
        setActionsStatus("Copied the row as JSON to clipboard.", "success");
    } else {
        setActionsStatus("Clipboard copy failed.", "error");
    }
}

/**
 * Copies one string to the clipboard, for the folder clipboard actions.
 * @param {string} text
 * @param {string} label
 */
async function copyTextToClipboardSimple(text, label) {
    if (!text) {
        setActionsStatus("Nothing to copy.", "error");
        return;
    }
    const endBusy = beginDelayedActionBusy("Copying…");
    const copied = await copyText(text);
    endBusy();
    if (copied) {
        setActionsStatus(`Copied ${label} to clipboard.`, "success");
    } else {
        setActionsStatus("Clipboard copy failed.", "error");
    }
}

/**
 * @param {string} folderPath
 */
function openFolderMoveDialog(folderPath) {
    openMoveDialog([], [folderPath], "folders");
}

/**
 * @param {string} folderPath
 */
function openFolderCopyDialog(folderPath) {
    openCopyDialog([], [folderPath], "folders");
}

/**
 * @param {string} folderPath
 * @param {string} _currentFolderName
 */
function openFolderRenameDialog(folderPath, _currentFolderName) {
    dismissCtxDialog();
    loadCtxDialog("/partials/ctx-dialog/rename?kind=folder&folder_path=" + encodeURIComponent(folderPath));
}

/**
 * Opens a dialog on the files and folders an action on rows of the Media Table takes. A folder
 * stands whole only while the table shows every file it holds. While a filter, a search, or a
 * run's results hide some of its files, it stands for the files of it the table shows, as Run
 * Task takes them, so the dialog names those files and not the folder, or the action says no
 * file matches. `narrowed` says a folder became its files, which opens the dialog on Files.
 * Anywhere else a folder stands whole, and the dialog opens at once.
 *
 * @param {(number|string)[]} fileIds
 * @param {string[]} folderPaths
 * @param {(targets: {ids: number[], folderPaths: string[], narrowed: boolean}) => void} open
 */
function withRowActionTargets(fileIds, folderPaths, open) {
    const ids = fileIds.map(Number).filter((id) => id > 0);
    if (folderPaths.length === 0 || !isMediaTablePage() || !tableMayNarrow()) {
        open({ids, folderPaths, narrowed: false});
        return;
    }
    void tableLaunchTargets(ids, folderPaths).then((targets) => {
        if ("error" in targets) {
            setActionsStatus(targets.error, "error");
            return;
        }
        open({...targets, narrowed: targets.folderPaths.length < folderPaths.length});
    });
}

/**
 * Builds the file_ids[] and folder_paths[] query parameters the move and copy dialogs share
 * on their GET request.
 * @param {(number|string)[]} fileIds
 * @param {string[]} folderPaths
 * @returns {URLSearchParams}
 */
function buildPathSelectionParams(fileIds, folderPaths) {
    const params = new URLSearchParams();
    fileIds.forEach((id) => params.append("file_ids[]", String(id)));
    folderPaths.forEach((path) => params.append("folder_paths[]", path));
    if (fileIds.length > 0 || folderPaths.length > 0) {
        const prefill = buildSelectionPathPrefill(fileIds, folderPaths);
        if (prefill.prefillPath !== "") {
            params.set("prefill_path", prefill.prefillPath);
        }
        if (prefill.noteText !== "") {
            params.set("note_text", prefill.noteText);
        }
    }
    return params;
}

/**
 * Opens the Move dialog for a selection of files, a folder, or both.
 * @param {(number|string)[]} fileIds
 * @param {string[]} [folderPaths]
 * @param {"files"|"folders"|"titles"|""} [operationMode]
 * @param {boolean} [titleLocked] Whether the dialog stays in Titles, as a menu item that says
 *     Title opens it.
 */
function openMoveDialog(fileIds, folderPaths = [], operationMode = "", titleLocked = false) {
    dismissCtxDialog();
    if (window.htmx) {
        // A title moves whole, whatever the table shows of it.
        if (titleLocked || operationMode === "titles") {
            loadMoveDialog(fileIds, folderPaths, operationMode, titleLocked);
            return;
        }
        withRowActionTargets(fileIds, folderPaths, (targets) => loadMoveDialog(targets.ids, targets.folderPaths, targets.narrowed ? "files" : operationMode, false));
    }
}

/**
 * Loads the Move dialog for files and folders an action on rows takes.
 * @param {(number|string)[]} fileIds
 * @param {string[]} folderPaths
 * @param {"files"|"folders"|"titles"|""} operationMode
 * @param {boolean} titleLocked
 */
function loadMoveDialog(fileIds, folderPaths, operationMode, titleLocked) {
    const params = withTableFilters(buildPathSelectionParams(fileIds, folderPaths));
    if (operationMode !== "") {
        params.set("operation_mode", operationMode);
    }
    if (titleLocked) {
        params.set("title_locked", "1");
    }
    loadCtxDialog("/partials/ctx-dialog/move", params);
}

/**
 * The selection's parameters with the table's filters before them, so Move and Copy tell the
 * files the table shows from the ones its filters hide, as the Delete dialog does.
 * @param {URLSearchParams} params
 * @returns {URLSearchParams}
 */
function withTableFilters(params) {
    const filtered = selectionFilterParams();
    params.forEach((value, key) => filtered.append(key, value));
    return filtered;
}

/**
 * Opens the Copy dialog for a selection of files, a folder, or both.
 * @param {(number|string)[]} fileIds
 * @param {string[]} [folderPaths]
 * @param {"files"|"folders"|"titles"|""} [operationMode]
 */
function openCopyDialog(fileIds, folderPaths = [], operationMode = "") {
    dismissCtxDialog();
    if (window.htmx) {
        withRowActionTargets(fileIds, folderPaths, (targets) => loadCopyDialog(targets.ids, targets.folderPaths, targets.narrowed ? "files" : operationMode));
    }
}

/**
 * Loads the Copy dialog for files and folders an action on rows takes.
 * @param {number[]} fileIds
 * @param {string[]} folderPaths
 * @param {"files"|"folders"|"titles"|""} operationMode
 */
function loadCopyDialog(fileIds, folderPaths, operationMode) {
    const params = withTableFilters(buildPathSelectionParams(fileIds, folderPaths));
    if (operationMode !== "") {
        params.set("operation_mode", operationMode);
    }
    loadCtxDialog("/partials/ctx-dialog/copy", params);
}

/**
 * Opens the Task Monitor of the dry run the Delete dialog started.
 *
 * @param {number} jobId
 */
function openDryRunMonitor(jobId) {
    if (jobId < 1 || !window.htmx) {
        return;
    }
    window.htmx.ajax("GET", "/partials/task-monitor/" + jobId, {target: "#task-log-modal-anchor", swap: "innerHTML"});
}

/**
 * Edit Options on a dry run of Move to Trash or Delete Title: the Delete dialog opens on the dry
 * run's files that are still there, with its choices and Dry Run on, Files for Move to Trash and
 * Titles for Delete Title. Nothing runs until the person presses the dialog's button.
 *
 * The lines Edit Options sends with them, such as how many files are gone since, show as toasts,
 * and with no file left the first says why the dialog does not open.
 *
 * @param {{task_key?: string, options?: Record<string, unknown>, targets?: Array<{type: string, path: string, id?: number}>, notices?: Array<{message: string, type: string}>}} edit
 */
function openTrashDialogForDryRun(edit) {
    const fileIds = (edit.targets ?? []).map((target) => Number(target.id || 0)).filter((id) => id > 0);
    const notices = (edit.notices ?? []).filter((notice) => String(notice.message ?? "") !== "");
    if (fileIds.length === 0) {
        toast.error(notices[0]?.message ?? "None of the files of the dry run is in the library any more.");
        return;
    }
    notices.forEach((notice) => (notice.type === "warning" ? toast.warning : toast.info)(notice.message));
    const titles = edit.task_key === taskKey("deleteTitle");
    dismissCtxDialog();
    const params = new URLSearchParams();
    fileIds.forEach((id) => params.append("files[]", String(id)));
    params.set(titles ? "title_locked" : "files_locked", "1");
    params.set("edit", "1");
    ["ask_connections_to_rescan", "unmonitor_in_media_manager", "remove_from_media_manager", "add_list_exclusion"].forEach((name) => {
        if (edit.options?.[name] === true) {
            params.set(name, "1");
        }
    });
    loadCtxDialog("/partials/ctx-dialog/trash", params);
}

document.addEventListener(DRY_RUN_EDIT_EVENT, (event) => {
    const edit = /** @type {CustomEvent} */ (event).detail;
    if (edit?.dialog === "delete") {
        openTrashDialogForDryRun(edit);
    }
});

/**
 * Opens the Delete dialog for a selection, with the table's filters, so it can tell the
 * selected files from the ones the filters hide.
 *
 * @param {(number|string)[]} fileIds
 * @param {string[]} [folderPaths]
 * @param {{titleIds?: (number|string)[], mode?: "files"|"folders"|"titles"|"", titleLocked?: boolean}} [options]
 *     `titleLocked` keeps the dialog in Titles, as a menu item that says Title opens it.
 */
function openTrashDialog(fileIds, folderPaths = [], options = {}) {
    dismissCtxDialog();
    const params = selectionFilterParams();
    fileIds.forEach((id) => params.append("files[]", String(id)));
    folderPaths.forEach((path) => params.append("folders[]", path));
    (options.titleIds || []).forEach((id) => params.append("titles[]", String(id)));
    if (options.mode) {
        params.set("mode", options.mode);
    }
    if (options.titleLocked) {
        params.set("title_locked", "1");
    }
    loadCtxDialog("/partials/ctx-dialog/trash", params);
}

/**
 * @param {number|string} fileId
 * @param {string} _currentFilename
 */
function openRenameDialog(fileId, _currentFilename) {
    dismissCtxDialog();
    loadCtxDialog("/partials/ctx-dialog/rename?kind=file&file_id=" + encodeURIComponent(String(fileId)));
}

/**
 * Opens the Bulk Rename modal for a multi-file selection.
 *
 * The server renders the file list, and bulk-rename.js wires the live preview on
 * htmx:afterSettle.
 * @param {(number|string)[]} targetIds
 */
function openBulkRenameDialog(targetIds) {
    dismissCtxDialog();
    if (!window.htmx) {
        return;
    }
    const params = new URLSearchParams();
    targetIds.forEach((id) => params.append("file_ids[]", String(id)));
    loadCtxDialog("/partials/ctx-dialog/bulk-rename", params);
}

/**
 * Opens the Edit Tracks dialog for the given file ids.
 *
 * It mirrors the bulk-rename dialog loader, and `track-editor.js` takes over once the modal
 * is swapped in.
 * @param {(number|string)[]} targetIds
 */
export function openEditTracksDialog(targetIds) {
    dismissCtxDialog();
    if (!window.htmx) {
        return;
    }
    const params = new URLSearchParams();
    targetIds.forEach((id) => params.append("file_ids[]", String(id)));
    loadCtxDialog("/partials/ctx-dialog/edit-tracks", params);
}

/**
 * Opens an Edit dialog on the files and folders in a mixed selection.
 * @param {string} url
 * @param {Array<{id: number, path: string}>} fileItems
 * @param {Array<{path: string}>} folderItems
 */
function openMixedEditDialog(url, fileItems, folderItems) {
    dismissCtxDialog();
    if (!window.htmx) {
        return;
    }
    withRowActionTargets(fileItems.map((item) => item.id), folderItems.map((item) => item.path), (targets) => {
        const params = new URLSearchParams();
        targets.ids.forEach((id) => params.append("file_ids[]", String(id)));
        targets.folderPaths.forEach((path) => params.append("folder_paths[]", path));
        loadCtxDialog(url, params);
    });
}

/**
 * Shows Episode Cuts in an open file menu when the video's split waits in Staged Files or a split
 * skipped it because it found no break, and leaves it hidden on every other video.
 *
 * @param {HTMLElement} menu
 * @param {number} fileId
 */
async function revealEpisodeCuts(menu, fileId) {
    const item = menu.querySelector('.menu-item[data-action="choose-cuts"]');
    if (!(item instanceof HTMLElement) || !(fileId > 0)) {
        return;
    }
    const response = await requestJson(`/ui/timeline/offered?file_id=${encodeURIComponent(String(fileId))}`);
    if (response.ok && response.data?.data?.offered === true && item.isConnected) {
        item.hidden = false;
    }
}

/**
 * Opens Edit Subtitles for videos or for the folder holding selected subtitle files, on the
 * subtitle files among them.
 *
 * @param {(number|string)[]} targetIds
 */
export function openSubtitleManager(targetIds) {
    dismissCtxDialog();
    if (!window.htmx) {
        return;
    }
    const scope = subtitleContextScope(targetIds);
    if (scope.reason !== "") {
        return;
    }
    const params = new URLSearchParams(scope.folderPath === "" ? {} : {folder_path: scope.folderPath});
    scope.fileIds.forEach((id) => params.append("file_ids[]", String(id)));
    scope.openedIds.forEach((id) => params.append("opened_ids[]", String(id)));
    loadCtxDialog("/partials/subtitles", params);
}

/**
 * Opens Edit Subtitles for every video under a title folder or a folder inside one.
 *
 * @param {string} folderPath
 */
function openFolderSubtitleManager(folderPath) {
    dismissCtxDialog();
    if (!window.htmx || !folderPath) {
        return;
    }
    loadCtxDialog("/partials/subtitles?" + new URLSearchParams({folder_path: folderPath}).toString());
}

/**
 * Opens the Release Info dialog for the given file ids.
 *
 * @param {(number|string)[]} targetIds
 */
function openReleaseInfoDialog(targetIds) {
    dismissCtxDialog();
    if (!window.htmx) {
        return;
    }
    const params = new URLSearchParams();
    targetIds.forEach((id) => params.append("file_ids[]", String(id)));
    loadCtxDialog("/partials/ctx-dialog/release-info", params);
}

/**
 * Opens an editor on a folder: on the files of it the table shows while a filter narrows the
 * table, and on the whole folder otherwise.
 * @param {string} folderPath
 * @param {string} url  the editor's dialog, which takes file ids
 * @param {(folderPath: string) => void} openWhole
 */
function openFolderEditor(folderPath, url, openWhole) {
    dismissCtxDialog();
    withRowActionTargets([], [folderPath], (targets) => {
        if (!targets.narrowed) {
            openWhole(folderPath);
            return;
        }
        const params = new URLSearchParams();
        targets.ids.forEach((id) => params.append("file_ids[]", String(id)));
        loadCtxDialog(url, params);
    });
}

/**
 * Opens the Edit Tracks dialog for every file under a folder.
 *
 * It sends the folder as a one-folder selection, so TrackEditorController scopes it to a title
 * folder or below and holds it to the same file limit as any other selection. The menu row is
 * offered for a qualifying folder alone.
 * @param {string} folderPath
 */
function openFolderEditTracksDialog(folderPath) {
    dismissCtxDialog();
    if (!window.htmx || !folderPath) {
        return;
    }
    const params = new URLSearchParams();
    params.append("folder_paths[]", folderPath);
    loadCtxDialog("/partials/ctx-dialog/edit-tracks?" + params.toString());
}

/**
 * Opens the Release Info dialog for every file under a folder.
 *
 * The server scopes it to a title folder or below and caps the file count, matching
 * Edit Tracks.
 * @param {string} folderPath
 */
function openFolderReleaseInfoDialog(folderPath) {
    dismissCtxDialog();
    if (!window.htmx || !folderPath) {
        return;
    }
    const params = new URLSearchParams({folder_path: folderPath});
    loadCtxDialog("/partials/ctx-dialog/release-info?" + params.toString());
}

/**
 * Opens the Bulk Rename dialog for every file under a folder.
 *
 * The folder fans out to its whole subtree, meaning every file in it and in every subfolder,
 * so this works in tree view, and the server resolves the file list.
 *
 * A preflight call asks the server how many files qualify. Past the configured
 * `ui.bulk_rename_confirm_threshold` a confirm asks before the dialog loads. The threshold
 * comes from the server response, so there is one source for it.
 * @param {string} folderPath
 * @param {string} folderName
 */
async function openFolderBulkRenameDialog(folderPath, folderName) {
    dismissCtxDialog();
    if (!window.htmx || !folderPath) {
        return;
    }

    const token = csrfToken();
    const endBusy = beginDelayedDialogBusy();
    let url;
    try {
        url = "/partials/ctx-dialog/bulk-rename/folder-count?folder_path=" + encodeURIComponent(folderPath);
    } catch (err) {
        endBusy();
        setActionsStatus(
            "Could not load folder files: "
            + escapeHtml(String((/** @type {*} */ (err))?.message || err)), "error");
        return;
    }
    const resp = await requestJson(url, {headers: csrfHeaders(token)});
    const payload = resp.data;
    endBusy();

    if (!resp.ok || !payload?.ok) {
        const msg = extractErrorMessage(payload, "Could not load the files in this folder.");
        setActionsStatus(escapeHtml(msg), "error");
        return;
    }

    const count = Number(payload.count) || 0;
    const selectionHash = typeof payload.selection_hash === "string" ? payload.selection_hash : "";

    // A toast, because the Actions status sits in the selection panel a folder's menu need not open.
    if (count === 0) {
        toast.info("The library holds no file in this folder, so there is nothing to rename.");
        return;
    }
    if (selectionHash === "") {
        setActionsStatus("Could not verify the folder selection.", "error");
        return;
    }

    if (payload.confirm === true) {
        const label = folderName || folderPath.split("/").filter(Boolean).pop() || "this folder";

        // Format the count with thousands separators.
        const formattedCount = formatCount(count);

        const noun = countText(count, "file", "files");

        const ok = await confirmDialog({
            title: "Bulk Rename Files",
            variant: "warning",
            okLabel: `Load ${formattedCount} Files`,
            okVariant: "warning",
            message: `Bulk Rename loads ${noun} from "${label}" and all of its subfolders.`,
            detail: "Nothing is renamed until you apply the preview. Undo Rename puts the old names back until Task Result Retention clears the run's file list.",
        });
        if (!ok) {
            return;
        }
    }

    const params = new URLSearchParams({folder_path: folderPath, selection_hash: selectionHash});
    loadCtxDialog("/partials/ctx-dialog/bulk-rename?" + params.toString());
}

/**
 * Joins the chosen destination parent and the selected source folder name, for the move
 * dialog's result preview.
 *
 * A Windows separator is kept only where the destination is unmistakably Windows-rooted,
 * and a library path is otherwise shown with forward slashes.
 *
 * @param {string} destination
 * @param {string} source
 * @returns {string}
 */
function buildMoveResultPath(destination, source) {
    const cleanDestination = String(destination || "").trim().replace(/[\\/]+$/, "");
    const sourceParts = pathSegments(String(source || "").trim());
    const sourceName = sourceParts.at(-1) || "";
    if (cleanDestination === "" || sourceName === "") {
        return "";
    }
    const separator = cleanDestination.includes("\\") && !cleanDestination.includes("/") ? "\\" : "/";
    return cleanDestination + separator + sourceName;
}

const FITTED_DESTINATION_URL = "/partials/ctx-dialog/path-operation/fitted-name";
const FITTED_DESTINATION_DELAY_MS = 250;

/** @type {WeakMap<Element, {timer: ReturnType<typeof setTimeout>|null, key: string}>} */
const fittedDestinationByDialog = new WeakMap();

/**
 * Asks the server for the name a move or copy of one file writes, after the destination
 * settles. An empty source clears the note, because no single file name shows.
 * @param {Element} dialog
 * @param {string} source
 * @param {string} destination
 */
function refreshFittedDestination(dialog, source, destination) {
    const state = fittedDestinationByDialog.get(dialog) || {timer: null, key: ""};
    fittedDestinationByDialog.set(dialog, state);
    if (state.timer !== null) {
        clearTimeout(state.timer);
        state.timer = null;
    }
    const key = source + "\u0000" + destination.trim();
    state.key = key;
    setInlineStatus(dialog.querySelector("[data-path-operation-fit-note]"), "");
    if (source === "" || destination.trim() === "") {
        return;
    }
    state.timer = setTimeout(() => void requestFittedDestination(dialog, state, key, source, destination), FITTED_DESTINATION_DELAY_MS);
}

/**
 * Shows the fitted destination in the To line, with a note when the name was shortened or
 * refused. An answer for a destination since changed is dropped.
 * @param {Element} dialog
 * @param {{timer: ReturnType<typeof setTimeout>|null, key: string}} state
 * @param {string} key
 * @param {string} source
 * @param {string} destination
 */
async function requestFittedDestination(dialog, state, key, source, destination) {
    state.timer = null;
    if (!dialog.isConnected) {
        return;
    }
    const response = await requestJson(FITTED_DESTINATION_URL, {
        form: new URLSearchParams({source_path: source, destination_path: destination}),
        headers: {"HX-Request": "true"},
    });
    if (!dialog.isConnected || state.key !== key || !response.ok) {
        return;
    }
    const data = /** @type {{data?: {requested?: string, path?: string, refusal?: string}}} */ (response.data).data;
    const note = dialog.querySelector("[data-path-operation-fit-note]");
    if (typeof data?.refusal === "string" && data.refusal !== "") {
        setInlineStatus(note, data.refusal, {tone: "warning"});
        return;
    }
    const path = String(data?.path || "");
    const result = dialog.querySelector("[data-path-operation-result]");
    if (path === "" || path === data?.requested || !(result instanceof HTMLElement)) {
        return;
    }
    result.innerHTML = pathHtml(displayPath(path));
    // The From line above already shows the name asked for.
    setInlineStatus(note, "Shortened by Long Name Handling.");
}

/**
 * Refreshes the Files, Folders and Titles preview after its mode or its destination
 * changes.
 *
 * Which options are disabled stays the server's to decide, and this reflects the chosen
 * option's resolved display metadata.
 *
 * @param {Element} dialog
 * @param {boolean} replaceDestination
 * @param {boolean} clearCollision
 */
function updatePathOperationDialog(dialog, replaceDestination = false, clearCollision = false) {
    const modePanel = dialog.querySelector("[data-path-operation-mode]");
    const destinationInput = dialog.querySelector('input[name="destination_path"]');
    const modeInput = dialog.querySelector('input[name="operation_mode"]');
    if (!(modePanel instanceof HTMLElement)
        || !(destinationInput instanceof HTMLInputElement)
        || !(modeInput instanceof HTMLInputElement)) {
        return;
    }

    const mode = ["files", "folders", "titles"].includes(modeInput.value)
        ? modeInput.value
        : "files";
    const selectedOption = Array.from(modePanel.querySelectorAll("[data-operation-mode]"))
        .find((button) => button.getAttribute("data-operation-mode") === mode);
    if (!(selectedOption instanceof HTMLButtonElement)) {
        return;
    }

    if (replaceDestination) {
        destinationInput.value = String(selectedOption.dataset.destination || "");
    }

    const sourceDisplay = String(selectedOption.dataset.sourceDisplay || "");
    const sourceLabel = String(selectedOption.dataset.sourceLabel || "");
    const resultSuffix = String(selectedOption.dataset.resultSuffix || "");
    const resultCount = Number(selectedOption.dataset.resultCount || 0);
    const sourceOutput = dialog.querySelector("[data-path-operation-source]");
    const resultOutput = dialog.querySelector("[data-path-operation-result]");
    const sourceNameOutput = modePanel.querySelector("[data-path-operation-source-name]");
    // Only the previews below are translated for display. `destinationInput.value` stays in
    // server form, because it is what the form posts and what buildMoveResultPath() computes
    // from, and translating it would submit a path the server cannot resolve.
    if (sourceOutput) {
        sourceOutput.innerHTML = pathHtml(displayPath(sourceDisplay));
    }
    if (resultOutput) {
        if (resultSuffix !== "") {
            resultOutput.innerHTML = pathHtml(displayPath(buildMoveResultPath(destinationInput.value, resultSuffix)));
        } else if (mode !== "files" && resultCount > 1 && destinationInput.value !== "") {
            resultOutput.innerHTML = `<span>${pathHtml(displayPath(destinationInput.value))}</span> ` + partsHtml([sourceLabel]);
        } else {
            resultOutput.innerHTML = pathHtml(displayPath(destinationInput.value));
        }
    }
    // The field draws its value as typed, so the line under it shows the same path with each
    // folder name isolated, where a name that turns the text around turns nothing else.
    const shownDestination = dialog.querySelector("[data-dest-shown] code");
    if (shownDestination) {
        shownDestination.innerHTML = pathHtml(displayPath(destinationInput.value));
    }
    refreshFittedDestination(dialog, mode === "files" && resultSuffix !== "" ? sourceDisplay : "", destinationInput.value);
    if (sourceNameOutput instanceof HTMLElement) {
        sourceNameOutput.textContent = sourceLabel;
        setValueTitle(sourceNameOutput, displayPath(sourceDisplay));
    }
    dialog.querySelectorAll("[data-path-operation-affected]").forEach((preview) => {
        preview.toggleAttribute("hidden", preview.getAttribute("data-path-operation-affected") !== mode);
    });

    const mediaManagerHelper = dialog.querySelector("[data-media-manager-move-helper]");
    if (mediaManagerHelper instanceof HTMLElement) {
        const helper = mode === "titles"
            ? String(mediaManagerHelper.dataset.titleHelper || "")
            : String(mediaManagerHelper.dataset.folderHelper || "");
        const hover = mediaManagerHelper.querySelector("[data-tooltip]");
        const body = mediaManagerHelper.querySelector("[data-help-body]");
        if (hover instanceof HTMLElement) {
            hover.dataset.tooltip = helper;
        }
        if (body) {
            body.textContent = helper;
        }
    }

    // The button names what the mode acts on, such as "Move 5 Folders (66 Files)", and
    // Folders, which takes the files the filters hide too, is red.
    const submitButton = dialog.querySelector("[data-path-operation-submit]");
    if (submitButton instanceof HTMLButtonElement && selectedOption.dataset.submitLabel) {
        submitButton.textContent = selectedOption.dataset.submitLabel;
        const danger = selectedOption.dataset.submitTone === "danger";
        submitButton.classList.toggle("btn--danger", danger);
        submitButton.classList.toggle("btn--primary", !danger);
    }

    if (clearCollision) {
        const status = dialog.querySelector(".inline-status--error");
        if (status?.textContent?.trim().startsWith("Cannot continue:")) {
            setInlineStatus(status, "");
        }
        // A mode that covers no file of the library is off, and so is the button while it is chosen.
        const submit = dialog.querySelector("[data-path-operation-submit]");
        if (submit instanceof HTMLButtonElement) {
            submit.disabled = selectedOption.disabled;
        }
    }
}

/**
 * Says a refusal that came back in place of a dialog in a toast, and closes the dialog it
 * replaced as Cancel does, focus and all. The anchor sits under the page, where a body that
 * does not scroll hides it.
 *
 * @param {HTMLElement} anchor
 * @returns {boolean} whether the answer was a refusal with no dialog
 */
function reportAnswerWithoutDialog(anchor) {
    const status = anchor.querySelector(".inline-status");
    if (anchor.querySelector(".modal-backdrop") !== null || !(status instanceof HTMLElement)) {
        return false;
    }
    const text = String(status.textContent || "").trim();
    dismissCtxDialog(true);
    if (text !== "") {
        (status.classList.contains("inline-status--error") ? toast.error : toast.info)(text);
    }
    return true;
}

/** A submit button the dialog shows and lets through. The Delete dialog hides other modes' buttons. */
const VISIBLE_SUBMIT = 'button[type="submit"]:not([hidden]):not(:disabled)';

/**
 * The button a ctx dialog's post came from: the clicked one, else the first one it shows.
 *
 * @param {Event} event the `htmx:beforeRequest` of the form
 * @param {HTMLFormElement} form
 * @returns {Element|null}
 */
function ctxSubmitButton(event, form) {
    const submitter = /** @type {*} */ (event).detail?.requestConfig?.triggeringEvent?.submitter;
    if (submitter instanceof HTMLButtonElement && form.contains(submitter)) {
        return submitter;
    }
    return form.querySelector(VISIBLE_SUBMIT) ?? form.querySelector('button[type="submit"]');
}

/**
 * Wires the HTMX event handlers of the ctx-dialog anchor.
 *
 * It focuses the text input, or the Delete dialog's commit, after HTMX swaps a dialog into
 * #ctx-dialog-anchor, marks the clicked submit button busy while a post runs, and handles
 * the ctx:pathRenamed, ctx:pathMoved and ctx:pathCopied events the server fires through
 * HX-Trigger-After-Swap on success.
 */
function wireCtxDialogHtmxEvents() {
    document.body.addEventListener("htmx:beforeRequest", (event) => {
        const form = htmxRequestOrigin(event);
        if (!(form instanceof HTMLFormElement) || !form.matches("#ctx-dialog-anchor form[hx-post]")) {
            return;
        }
        const button = ctxSubmitButton(event, form);
        if (button instanceof HTMLButtonElement && !pendingCtxForms.has(form)) {
            pendingCtxForms.set(form, beginDelayedButtonBusy(button));
        }
    });

    const settleCtxForm = (/** @type {Event} */ event) => {
        const form = htmxRequestOrigin(event);
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        pendingCtxForms.get(form)?.();
        pendingCtxForms.delete(form);
    };
    document.body.addEventListener("htmx:afterRequest", settleCtxForm);
    document.body.addEventListener("htmx:sendError", settleCtxForm);

    document.body.addEventListener("input", (event) => {
        const search = event.target instanceof HTMLInputElement
            && event.target.matches("[data-title-tag-search]")
            ? event.target
            : null;
        if (!search) {
            return;
        }
        const scope = search.closest("form") || search.closest(".modal-content");
        const query = search.value.trim().toLowerCase();
        scope?.querySelectorAll("[data-tag-label]").forEach((row) => {
            if (row instanceof HTMLElement) {
                row.hidden = !String(row.dataset.tagLabel || "").includes(query);
            }
        });
    });

    // A dialog swapped into the anchor goes on the Escape stack at once, before anything
    // inside it can open a layer of its own above it.
    document.body.addEventListener("htmx:afterSwap", (event) => {
        if (event.target instanceof HTMLElement && event.target.id === "ctx-dialog-anchor") {
            if (reportAnswerWithoutDialog(event.target)) {
                return;
            }
            holdCtxDialogEscape(event.target);
        }
    });

    // Focus the first text input once HTMX has loaded a dialog into the anchor.
    document.body.addEventListener("htmx:afterSettle", (/** @type {*} */ e) => {
        const elt = /** @type {HTMLElement | null} */ (e.target instanceof Element ? e.target : null);
        if (elt?.id === "ctx-dialog-anchor") {
            const pathOperationDialog = elt.querySelector("[data-path-operation-dialog]");
            if (pathOperationDialog instanceof Element) {
                updatePathOperationDialog(pathOperationDialog);
            }
            // The bulk-rename dialog wires its own live preview, and focus stays off the
            // first control so the file list stays in view.
            if (elt.querySelector("#bulk-rename-form")) {
                initBulkRenameDialog(elt);
                return;
            }
            const releaseForm = elt.querySelector("#release-info-form");
            if (releaseForm instanceof HTMLFormElement) {
                initReleaseInfoForm(releaseForm);
            }
            elt.querySelectorAll('input[data-effective-state="mixed"]').forEach((input) => {
                if (input instanceof HTMLInputElement) {
                    input.indeterminate = true;
                    input.setAttribute("aria-checked", "mixed");
                }
            });
            // A read-only input is a combobox's face, which a dialog does not open on.
            // A dialog with no text field, such as Delete, keeps the focus modal-focus.js gives
            // the dialog itself, so Enter or Space acts on no button until a person chooses one.
            const input = elt.querySelector('input[type="text"]:not([readonly])');
            if (input instanceof HTMLInputElement) {
                input.focus();
                input.select();
            }
        }
    });

    // ctx:pathRenamed is fired by POST /partials/ctx-dialog/rename on success, from the
    // rename dialog, which handles one item, a file or a folder.
    document.body.addEventListener("ctx:pathRenamed", (e) => {
        const detail = /** @type {*} */ (e).detail || {};
        queueAffectedRowsForTask(String(detail.taskKey || ""), detail.fileId ? [Number(detail.fileId)] : [], detail.folderPath ? [String(detail.folderPath)] : [], String(detail.jobId || ""));
        const newName = String(detail.newName || "");
        if (newName === "") {
            return;
        }
        if (detail.kind === "folder") {
            const folderPath = String(detail.folderPath || "");
            if (folderPath !== "") {
                setActionsStatus("Renaming the folder to " + escapeHtml(newName) + "…", "busy");
                pendRename(detail.jobId || 0, folderPath, newName);
            }
            return;
        }
        const fileId = detail.fileId;
        if (fileId) {
            setActionsStatus("Renaming to " + escapeHtml(newName) + "…", "busy");
            pendRename(detail.jobId || 0, fileId, newName);
        }
    });

    // Mode changes update the destination preview.
    document.body.addEventListener("click", (e) => {
        const target = e.target instanceof Element ? e.target : null;
        if (!target) {
            return;
        }

        const operationModeButton = target.closest("[data-operation-mode]");
        const trashForm = operationModeButton?.closest("[data-trash-dialog]");
        if (operationModeButton instanceof HTMLButtonElement && trashForm) {
            applyTrashMode(trashForm, operationModeButton.getAttribute("data-operation-mode") || "");
            return;
        }
        if (operationModeButton instanceof HTMLButtonElement) {
            const dialog = operationModeButton.closest("[data-path-operation-dialog]");
            const modeInput = dialog?.querySelector('input[name="operation_mode"]');
            const mode = operationModeButton.getAttribute("data-operation-mode") || "";
            if (dialog && modeInput instanceof HTMLInputElement && ["files", "folders", "titles"].includes(mode)) {
                modeInput.value = mode;
                dialog.querySelectorAll("[data-operation-mode]").forEach((button) => {
                    const selected = button === operationModeButton;
                    button.classList.toggle("is-active", selected);
                    button.setAttribute("aria-pressed", selected ? "true" : "false");
                });
                updatePathOperationDialog(dialog, true, true);
            }
            return;
        }
    });

    document.body.addEventListener("input", (e) => {
        const target = e.target instanceof HTMLInputElement ? e.target : null;
        if (target?.name !== "destination_path") {
            return;
        }
        const dialog = target.closest("[data-path-operation-dialog]");
        if (dialog) {
            updatePathOperationDialog(dialog, false, true);
        }
    });

    // ctx:filesRenamed is fired by POST /partials/ctx-dialog/bulk-rename on success.
    document.body.addEventListener("ctx:filesRenamed", (e) => {
        const detail = /** @type {*} */ (e).detail || {};
        const renamed = Array.isArray(detail.renamed) ? detail.renamed : [];
        queueAffectedRowsForTask(String(detail.taskKey || ""), detail.fileIds || [], [], String(detail.jobId || ""));
        renamed.forEach(/** @param {*} item */(item) => {
            const fileId = /** @type {*} */ (item)?.fileId;
            const newFilename = String(/** @type {*} */ (item)?.newFilename || "");
            if (fileId && newFilename) {
                pendRename(detail.jobId || 0, fileId, newFilename);
            }
        });
        const fileIds = Array.isArray(detail.fileIds) ? detail.fileIds : [];
        setActionsStatus(`Renaming ${countText(fileIds.length, "file", "files")}…`, "busy");
    });

    // ctx:pathMoved is fired by POST /partials/ctx-dialog/move once the task is launched,
    // from the move dialog, which handles files, a folder, or both.
    //
    // `succeeded` counts the plan's entries, which are the files that will be acted on, so a
    // folder contributes one per live file it holds rather than one for itself. Nothing has
    // moved when this fires, so the status reads as work in progress and the task's outcome
    // arrives later over its own channel.
    document.body.addEventListener("ctx:pathMoved", (e) => {
        const detail = /** @type {*} */ (e).detail || {};
        const fileIds = Array.isArray(detail.fileIds) ? detail.fileIds : [];
        const folderPaths = Array.isArray(detail.folderPaths) ? detail.folderPaths : [];
        const launched = Number(detail.succeeded ?? 0);
        setActionsStatus(`Moving ${countText(launched, "file", "files")}…`, "busy");
        if (fileIds.length > 0) {
            dropFilesFromSelection(fileIds);
        }
        folderPaths.forEach(/** @param {*} path */(path) => dropFolderFromSelection(String(path)));
        pendRemoval(detail.jobId || 0, fileIds, folderPaths.map(String));
    });

    // ctx:selectionTrashed is fired by POST /partials/ctx-dialog/trash once Move to Trash or
    // Delete Title is launched. `fileIds` and `folderPaths` are the rows that leave, the files
    // and the folders or titles the run empties, and `selectedFolders` the checked folders the
    // selection lets go of, which stay on the table when the filters hide files of them. A
    // title keeps its identity in the database, which docs/MEDIA_IDENTITY.md states.
    document.body.addEventListener("ctx:selectionTrashed", (e) => {
        const detail = /** @type {*} */ (e).detail || {};
        const jobId = Number(detail.jobId || 0);
        // A dry run moves nothing, so every row and the selection stay, and its Task Monitor opens.
        if (detail.dryRun === true) {
            dismissCtxDialog();
            openDryRunMonitor(jobId);
            return;
        }
        const fileIds = (Array.isArray(detail.fileIds) ? detail.fileIds : []).map(Number);
        const folderPaths = (Array.isArray(detail.folderPaths) ? detail.folderPaths : []).map(String);
        const fileCount = Number(detail.fileCount || 0);
        if (fileCount === 0) {
            setActionsStatus("Nothing in this selection went to the trash.", "error");
            return;
        }
        const files = countText(fileCount, "file", "files");
        setActionsStatus(detail.mode === "titles"
            ? `Deleting ${countText(Number(detail.titleCount || 0), "title", "titles")}. Trashing ${files}…`
            : `Trashing ${files}` + (jobId ? ` (#${jobId})` : "") + "…", "busy");
        const selectedFolders = (Array.isArray(detail.selectedFolders) ? detail.selectedFolders : []).map(String);
        dropFilesFromSelection(fileIds);
        new Set([...folderPaths, ...selectedFolders]).forEach((path) => dropFolderFromSelection(path));
        pendRemoval(jobId, fileIds, folderPaths);
    });

    // ctx:pathCopied is fired by POST /partials/ctx-dialog/copy once the task is launched,
    // from the copy dialog, which handles files, a folder, or both.
    document.body.addEventListener("ctx:pathCopied", (e) => {
        const detail = /** @type {*} */ (e).detail || {};
        const launched = Number(detail.succeeded ?? 0);
        setActionsStatus(`Copying ${countText(launched, "file", "files")}…`, "busy");
    });

    document.body.addEventListener("ctx:releaseEdited", (e) => {
        const detail = /** @type {*} */ (e).detail || {};
        const count = Number(detail.count ?? 0);
        const remoteUpdated = Number(detail.remoteUpdated ?? 0);
        const localOnly = Number(detail.localOnly ?? 0);
        const files = (n) => countText(n, "file", "files");
        let message = "Saved release info for " + files(count) + ".";
        if (remoteUpdated > 0) {
            message += " Updated " + files(remoteUpdated) + " in Sonarr or Radarr"
                + (localOnly > 0 ? ", and " + localOnly + " stayed local." : ".");
        }
        if (detail.renameQueued === true) {
            message += " A task renames them to the names Sonarr or Radarr suggests.";
        }
        setActionsStatus(message, "success");
        void import("app/filters").then((mod) => {
            mod.refreshMediaTable("release-edited");
        });
    });
}

// The delegated actions of the ctx dialogs, which the partials name instead of an inline
// onclick. The backdrop of each names `data-modal-dismiss` above, which is the same idea for
// a click that has to land on the backdrop itself rather than on the dialog in front of it.
registerActions({
    "ctx.dismiss": () => dismissCtxDialog(),
    // A subtitle track a run wrote into a video in the library, which the task monitor and Staged
    // Files open in Edit Subtitles on that video.
    // A track of a copy that waits in Staged Files opens Edit Subtitles at the Edit step on the
    // track, and a track of a video in the library opens it on the video.
    "subtitle-output.edit": (element) => loadCtxDialog("/partials/subtitles", element.dataset.stagedId
        ? new URLSearchParams({staged_id: String(element.dataset.stagedId), track: String(element.dataset.track || "0"), ...(element.dataset.step ? {step: String(element.dataset.step)} : {})})
        : new URLSearchParams({"file_ids[]": String(element.dataset.fileId || "")})),
    // The Browse… toggle beside a destination field. The two element ids it works on are
    // rendered per dialog, so they travel on the button rather than in the action name.
    "ctx.browse": (element) => ctxDialogBrowse(
        String(element.dataset.destInput || ""),
        String(element.dataset.destStatus || ""),
    ),
    // The Close button of a modal that owns nothing but itself, such as the task log and the
    // subtitle diff. `data-modal-dismiss="removeModal"` is the same for a backdrop click.
    "modal.remove": (element) => {
        element.closest(".modal-backdrop")?.remove();
        releaseModalScrollLock();
    },
    // The mount of such a modal when it opens over another dialog, as the compare does over
    // File History. Escape then closes it alone, and focus returns to the control that opened it.
    "modal.escape": (element) => {
        pushLayer({
            element,
            dismiss: () => {
                element.remove();
                releaseModalScrollLock();
            },
            returnFocus: focusedOpener(),
        });
    },
});

export {
    activeContextMenu,
    buildMoveResultPath,
    buildPathSelectionParams,
    buildSelectionNoteText,
    buildSelectionPathPrefill,
    clientMounts,
    copyContextValues,
    copyPathEntries,
    pathCopyLines,
    ctxPathCopyMenuRows,
    ctxPathCopyRows,
    copyRowAsJson,
    copyTextToClipboardSimple,
    copyUnifiedValues,
    ctxGroupHeading,
    editTitleRowsHtml,
    loadRowTitles,
    runRowTitleAction,
    ctxDialogBrowse,
    dismissContextMenu,
    dismissCtxDialog,
    setCtxDialogDismissGuard,
    executeModalDismissAction,
    getCommonAncestorDirectory,
    getDirectoryFromPath,
    hasClientMounts,
    getExtensionFromRow,
    getFilenameFromRow,
    getMediaRowById,
    getPathFromRow,
    contextMenuClickedItem,
    ctxFileSubmenu,
    ctxFolderCopyRows,
    ctxFolderCopyToRow,
    ctxFolderEditRows,
    ctxFolderRenameRows,
    ctxFolderTransferRows,
    ctxFolderViewSubmenu,
    ctxItem,
    ctxScanSubmenu,
    ctxRunTaskSubmenu,
    ctxSubmenu,
    handleContextMenuAction,
    runRowMenuItem,
    handleFolderContextMenuAction,
    isContextMenuOpenFor,
    launchFolderScan,
    openBulkRenameDialog,
    openCopyDialog,
    openFolderCopyDialog,
    openFolderMoveDialog,
    openFolderRenameDialog,
    openFolderRow,
    openMoveDialog,
    openTrashDialog,
    openMediaPathInNewTab,
    openRenameDialog,
    parseDirectoryParts,
    presentContextMenu,
    dropFilesFromSelection,
    dropFolderFromSelection,
    showContextMenu,
    showFolderContextMenu,
    showMixedContextMenu,
    toClientPath,
    updatePathOperationDialog,
    wireBackdropDismiss,
    wireContextMenuEvents,
    wireCtxDialogHtmxEvents,
    wireCtxDialogOverlayDismiss,
    wireDeclarativeModalBackdropDismiss,
};
