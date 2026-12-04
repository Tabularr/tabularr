import {lookupJson, requestJson} from "app/json-request";
import {clearDetailSelectionForTableReload, loadTitleInDetailShell} from "app/detail-panel";
import {pathNavEnterTitle, pathNavGoTo} from "app/path-nav";
import {appState} from "app/state";

/**
 * The tree view's helpers that the canvas grid's folder rows call: whether the table shows a
 * folder or tree view, the title a folder belongs to, and a folder navigated into. The tree
 * itself is app/grid-tree.
 */

/** Whether the table shows the folder or the tree view, whose rows sit under folder rows. */
function isTreeMode() {
    const shell = document.querySelector('#media-table-wrapper .virtual-table-shell[data-tree-mode="true"]');
    return shell !== null;
}

/**
 * Shows the title a folder belongs to in the side panel, or the library panel where the
 * folder is outside every title's path. A later call wins over one still waiting.
 *
 * @param {string} path
 * @param {() => () => void} [holdFocus] runs just before the panel changes, and what it returns
 *     runs right after, which puts a folder row's focus back
 */
function showFolderTitle(path, holdFocus = () => () => {}) {
    const fp = path.trim();
    if (!fp || fp.length < 3) {
        return;
    }

    const lookupRequestSeq = appState.folderLookupRequestSeq + 1;
    appState.folderLookupRequestSeq = lookupRequestSeq;

    requestJson("/ui/title-by-path?path=" + encodeURIComponent(fp), {method: "GET", headers: {"X-Requested-With": "XMLHttpRequest"}}).then(lookupJson)
        .then(/** @param {*} json */(json) => {
            if (lookupRequestSeq !== appState.folderLookupRequestSeq) {
                return;
            }
            const found = json?.ok && Array.isArray(json.data) && json.data.length > 0;
            const titleId = found ? json.data[0].id : null;
            if (found && !titleId) {
                return;
            }
            const restore = holdFocus();
            if (titleId) {
                loadTitleInDetailShell(Number(titleId), fp);
            } else {
                // The folder is outside every title's path, so the library panel returns.
                clearDetailSelectionForTableReload();
            }
            restore();
        })
        .catch(() => {
        });
}

/**
 * Navigates to a folder path through the path nav bar, which a double click asks for.
 * @param {string} folderPath
 */
function navigateToFolderPath(folderPath) {
    pathNavGoTo(folderPath);
}

/**
 * Goes into the title a Posters view card stands for.
 *
 * @param {import("app/grid-blocks").GridRow} row
 */
function enterTitle(row) {
    pathNavEnterTitle(Number(row.attrs.title_id), String(row.attrs.label || ""), String(row.attrs.path ?? row.id));
}

export {
    enterTitle,
    isTreeMode,
    navigateToFolderPath,
    showFolderTitle,
};
