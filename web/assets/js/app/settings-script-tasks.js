/**
 * The Script Tasks settings page: the switches and their confirmation, Remove, Check Again,
 * New Task Key, the refresh of `#script-tasks-list`, and the Folder and Volume steps of the page
 * while script tasks are off. It exports `initScriptTasksPage`,
 * which the page-init registry calls for the script-tasks page.
 *
 * Switching on asks once per fingerprint. A row whose current version the user never switched
 * on carries `data-script-confirm="1"`, and the switch posts the fingerprint the row shows, so
 * a file that changed since the page rendered stays off. The list is read again after every
 * write and on every `script-tasks-updated` event, which `app/mercure` raises for
 * `script_tasks.updated`, rather than patching rows. It is also read each time the live updates
 * connect, because a stream that opens replays nothing: a check that ends while they are down,
 * as the check Tabularr runs as it starts after a restart does, would leave a row at Checking
 * or at the state it had until the page was loaded again.
 */

import {isolate} from "app/core";
import {registerActions} from "app/actions";
import {confirmAsk} from "app/confirm";
import {onMercureOpen} from "app/mercure-stream";
import {requestJson} from "app/json-request";
import {toast} from "app/toast";

const LIST_ID = "script-tasks-list";

registerActions({
    "script-tasks.toggle": (element) => void toggleScriptTask(/** @type {HTMLInputElement} */ (element)),
    "script-tasks.remove": (element) => void removeScriptTask(element),
    "script-tasks.check-again": () => void checkAgain(),
    "script-tasks.new-key": () => void showNewKey(),
    "script-tasks.show-steps": (element) => showSteps(/** @type {HTMLInputElement} */ (element).value),
});

/** Asks the server for the list again. */
export function refreshScriptTaskList() {
    const list = document.getElementById(LIST_ID);
    if (list && window.htmx && typeof window.htmx.trigger === "function") {
        window.htmx.trigger(list, "script-tasks-refresh");
    }
}

/**
 * The file, label, fingerprint and confirmation flag a row carries.
 * @param {Element} element any element inside the row
 * @returns {{row: HTMLElement, fileName: string, label: string, sha256: string, confirm: boolean}|null}
 */
function rowOf(element) {
    const row = /** @type {HTMLElement|null} */ (element.closest(".script-tasks-row"));
    if (!row || !row.dataset.scriptFile) {
        return null;
    }
    return {
        row,
        fileName: row.dataset.scriptFile,
        label: row.dataset.scriptLabel || row.dataset.scriptFile,
        sha256: row.dataset.scriptSha256 || "",
        confirm: row.dataset.scriptConfirm === "1",
    };
}

/**
 * Switches a script on or off from its switch, confirming a version the user never switched
 * on, and puts the switch back on a refusal.
 * @param {HTMLInputElement} input
 * @returns {Promise<void>}
 */
export async function toggleScriptTask(input) {
    const fields = rowOf(input);
    if (!fields) {
        return;
    }
    const on = input.checked;
    if (on && fields.confirm) {
        const answer = await confirmAsk({
            title: "Switch on Script Task",
            message: `The code in ${isolate(fields.fileName)} then runs as Tabularr's own account whenever ${fields.label} runs, and can read, change, or delete anything Tabularr can.`,
            variant: "warning",
            okLabel: "Switch On",
            cancelLabel: "Cancel",
        });
        if (!answer.confirmed) {
            input.checked = false;
            return;
        }
    }
    const response = await requestJson("/ui/settings/script-tasks/switch", {
        json: {file_name: fields.fileName, on, sha256: fields.sha256},
    });
    if (!response.ok) {
        input.checked = !on;
        toast.error(response.message || "The script task could not be switched.");
    }
    refreshScriptTaskList();
}

/**
 * Confirms in red and removes the record of a file that left the folder, which no later check
 * writes back.
 * @param {Element} element the row's Remove button
 * @returns {Promise<boolean>} whether the record was removed
 */
export async function removeScriptTask(element) {
    const fields = rowOf(element);
    if (!fields) {
        return false;
    }
    const answer = await confirmAsk({
        title: "Remove Script Task",
        message: `This removes the record of ${isolate(fields.fileName)}, and its past runs show its key in place of its name.`
            + " If the file comes back, it is New and waits to be switched on again.",
        variant: "danger",
        okLabel: "Remove",
        task: {
            submit: async () => {
                const response = await requestJson("/ui/settings/script-tasks/remove", {json: {file_name: fields.fileName}});
                return response.ok ? {ok: true} : {ok: false, error: response.message || "Could not remove the script task."};
            },
        },
    });
    if (answer.confirmed) {
        refreshScriptTaskList();
    }
    return answer.confirmed;
}

/**
 * Starts a check of every file, answered or not. A check that already runs takes the request
 * and checks again before it ends. The answers arrive as events.
 * @returns {Promise<void>}
 */
export async function checkAgain() {
    const response = await requestJson("/ui/settings/script-tasks/check", {json: {}});
    if (!response.ok) {
        toast.error(response.message || "The check could not start.");
        return;
    }
    if (response.data?.data?.running === true) {
        toast.info("A check is already running, and it checks every file again before it ends.");
        return;
    }
    toast.info("Checking every script task file again.");
}

/**
 * Asks for a fresh task key and shows it with its copy button.
 * @returns {Promise<void>}
 */
export async function showNewKey() {
    const response = await requestJson("/ui/settings/script-tasks/new-key", {json: {}});
    const key = String(response.data?.data?.key || "");
    if (!response.ok || key === "") {
        toast.error(response.message || "A new task key could not be made.");
        return;
    }
    const box = document.getElementById("script-tasks-new-key");
    const value = document.getElementById("script-tasks-new-key-value");
    const copy = document.getElementById("script-tasks-new-key-copy");
    if (!box || !value || !copy) {
        return;
    }
    value.textContent = key;
    copy.dataset.copyText = key;
    box.hidden = false;
}

/**
 * Shows the steps for the kind of place a Docker container's data root is kept in, which the
 * page asks because the app cannot tell a folder from a volume.
 * @param {string} kind the `data-script-tasks-steps` value of the list to show
 */
export function showSteps(kind) {
    document.querySelectorAll("[data-script-tasks-steps]").forEach((steps) => {
        /** @type {HTMLElement} */ (steps).hidden = /** @type {HTMLElement} */ (steps).dataset.scriptTasksSteps !== kind;
    });
}

/** Removes the open listener the page added last, so a page drawn again keeps one. */
let removeOpenListener = () => {};

/**
 * @param {(handler: () => void) => (() => void)} onOpen the live updates' open event, for a test
 */
export function initScriptTasksPage(onOpen = onMercureOpen) {
    if (!document.getElementById(LIST_ID)) {
        return;
    }
    document.body.addEventListener("script-tasks-updated", refreshScriptTaskList);
    removeOpenListener();
    removeOpenListener = onOpen(refreshScriptTaskList);
}
