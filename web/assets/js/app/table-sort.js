/**
 * Reads the values a slow sort of titles or folders orders by, before the table is fetched for it.
 *
 * The server answers a table request for such a sort with no rows, and the table is fetched again
 * once a request of this module's own has read the values. A new request for the table, or leaving
 * the page, ends it, and it waits while the sort of another page is read.
 */

import {postForm} from "app/csrf";
import {refreshMediaTable} from "app/filters";
import {requestJson} from "app/json-request";
import {appState} from "app/state";
import {setMediaTableLoading} from "app/table-layout";
import {toast} from "app/toast";

/** Why a table is fetched when a sort of titles or folders asked. */
export const TABLE_SORT_REASON = "tableSort";

/** How long a sort takes before the table says that it loads. */
export const TABLE_SORT_LOADING_MS = 500;

/** How long until a sort that waits for another page's asks again. */
const RETRY_MS = 400;

/** @type {{ticket: string, stop: AbortController} | null} */
let running = null;

/** @returns {string} */
function newTicket() {
    return Array.from(window.crypto.getRandomValues(new Uint8Array(12)), (byte) => byte.toString(16).padStart(2, "0")).join("");
}

/** Ends the sort being read. The server ends it at its next step. */
export function endTableSort() {
    if (running === null) {
        return;
    }
    const {ticket, stop} = running;
    running = null;
    stop.abort();
    void postForm("/ui/media/table-sort/end", {ticket}, {}, (url, init) => fetch(url, {...init, keepalive: true})).catch(() => {
        // A sort nobody waits for ends by itself.
    });
}

/**
 * Puts the sort on screen back in the fields, or the one every table has, the title and the folders
 * by name, where the table shows no rows.
 */
function putSortBack() {
    const shell = /** @type {HTMLElement | null} */ (document.querySelector("#media-table-wrapper .virtual-table-shell"));
    const drawn = shell !== null && Number(shell.dataset.totalRows || 0) > 0;
    /** @type {Array<[string, string]>} */
    const fields = shell?.dataset.view === "posters"
        ? [["filter-posters-sort", drawn ? shell.dataset.postersSort || "" : "file.filename"], ["filter-posters-dir", drawn ? shell.dataset.postersDir || "asc" : "asc"]]
        : [["filter-folder-sort", drawn ? shell?.dataset.folderSort || "" : ""], ["filter-folder-dir", drawn ? shell?.dataset.folderDir || "asc" : "asc"]];
    for (const [id, value] of fields) {
        const field = document.getElementById(id);
        if (field instanceof HTMLInputElement) {
            field.value = value;
        }
    }
    document.dispatchEvent(new CustomEvent("table-sort-changed"));
    if (!drawn) {
        refreshMediaTable(TABLE_SORT_REASON);
    }
}

/**
 * Reads the values the table's sort orders by and fetches the table again.
 *
 * @param {URLSearchParams} params the table's own, which name the sort
 * @returns {Promise<void>}
 */
export async function prepareTableSort(params) {
    endTableSort();
    const job = {ticket: newTicket(), stop: new AbortController()};
    running = job;
    setMediaTableLoading(true, "Sorting…", TABLE_SORT_LOADING_MS);
    let failure = "";
    while (running === job) {
        const result = await requestJson("/ui/media/table-sort?" + params.toString(), {form: {ticket: job.ticket}, signal: job.stop.signal});
        if (!result.ok) {
            failure = result.message;
            break;
        }
        if (result.data?.state !== "busy") {
            break;
        }
        await new Promise((resolve) => window.setTimeout(resolve, RETRY_MS));
    }
    if (running !== job) {
        return;
    }
    running = null;
    if (failure !== "") {
        setMediaTableLoading(false);
        toast.error(failure);
        putSortBack();
        return;
    }
    appState._historyReplaceNext = true;
    refreshMediaTable(TABLE_SORT_REASON);
}

window.addEventListener("pagehide", endTableSort);
