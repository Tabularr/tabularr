/**
 * The tasks pinned in the Run Task modal, held in `appState` in the order they are shown.
 *
 * The server owns the list and its order. The page receives it in
 * `window.mediaUiBootstrap.pinnedTasks`, and every change posts to `/ui/task-pins/*`, which
 * answers with the whole list again. `appState.pinnedTaskKeys` is therefore always in display
 * order, and the task panel header, the context menu and the modal list it as given.
 */

import {requestJson} from "app/json-request";
import {extractErrorMessage} from "app/core";
import {appState} from "app/state";
import {toast} from "app/toast";

/** @typedef {"alphabetical" | "custom"} PinnedTaskOrder */

/** @type {Array<() => void>} */
const listeners = [];

/**
 * Stores a list the server sent and tells every listener when it changed.
 *
 * The list is also written back into `window.mediaUiBootstrap`, because `parseBootstrap()`
 * runs again on every table swap and would otherwise restore the list the page loaded with.
 *
 * @param {unknown} data
 */
function applyPinnedTasks(data) {
    const value = data && typeof data === "object" ? /** @type {Record<string, unknown>} */ (data) : {};
    const ids = Array.isArray(value.task_keys) ? value.task_keys.filter((id) => typeof id === "string") : [];
    /** @type {PinnedTaskOrder} */
    const order = value.order === "custom" ? "custom" : "alphabetical";
    if (window.mediaUiBootstrap) {
        window.mediaUiBootstrap.pinnedTasks = {order, task_keys: [...ids]};
    }

    const changed = order !== appState.pinnedTaskOrder || ids.join("\n") !== appState.pinnedTaskKeys.join("\n");
    appState.pinnedTaskKeys = ids;
    appState.pinnedTaskOrder = order;
    if (changed) {
        listeners.forEach((listener) => listener());
    }
}

/** Reads the list the page was rendered with. */
function loadPinnedTasksFromBootstrap() {
    applyPinnedTasks(window.mediaUiBootstrap?.pinnedTasks);
}

/**
 * Runs `listener` after every change to the pinned tasks.
 * @param {() => void} listener
 */
function onPinnedTasksChange(listener) {
    listeners.push(listener);
}

/** @param {string} taskKey */
function isTaskPinned(taskKey) {
    return appState.pinnedTaskKeys.includes(taskKey);
}

/**
 * Posts one change and applies the list the server answers with.
 * @param {string} path
 * @param {Record<string, string>} fields
 * @param {string} failure
 * @returns {Promise<boolean>}
 */
async function postPinChange(path, fields, failure) {
    const response = await requestJson(path, {form: fields});
    const json = response.data;
    if (!response.ok || !json?.ok) {
        toast.error(extractErrorMessage(json, failure));
        return false;
    }
    try {
        applyPinnedTasks(json.data);
        return true;
    } catch {
        toast.error(failure);
        return false;
    }
}

/** @param {string} taskKey */
function pinTask(taskKey) {
    return postPinChange("/ui/task-pins/pin", {task_key: taskKey}, "The task could not be pinned.");
}

/** @param {string} taskKey */
function unpinTask(taskKey) {
    return postPinChange("/ui/task-pins/unpin", {task_key: taskKey}, "The task could not be unpinned.");
}

/** @param {string} taskKey */
function togglePinnedTask(taskKey) {
    return isTaskPinned(taskKey) ? unpinTask(taskKey) : pinTask(taskKey);
}

/**
 * Saves a dragged order, which switches the list to a custom order.
 *
 * The new order is applied before the request goes out, so the row stays where it was
 * dropped. A failed save puts the previous order back.
 *
 * @param {string[]} taskKeys
 */
async function reorderPinnedTasks(taskKeys) {
    const previous = {order: appState.pinnedTaskOrder, task_keys: appState.pinnedTaskKeys};
    applyPinnedTasks({order: "custom", task_keys: taskKeys});
    const saved = await postPinChange(
        "/ui/task-pins/reorder",
        {task_keys: JSON.stringify(taskKeys)},
        "The new order could not be saved.",
    );
    if (!saved) {
        applyPinnedTasks(previous);
    }
    return saved;
}

function sortPinnedTasksAlphabetically() {
    return postPinChange("/ui/task-pins/sort-alphabetically", {}, "The pinned tasks could not be sorted.");
}

/** Fetches the list again, for a tab that may have missed a change made in another one. */
async function refreshPinnedTasks() {
    const response = await requestJson("/ui/task-pins");
    const json = response.data;
    try {
        if (response.ok && json?.ok) {
            applyPinnedTasks(json.data);
        }
    } catch { /* the page keeps the list it has */
    }
}

export {
    applyPinnedTasks,
    isTaskPinned,
    loadPinnedTasksFromBootstrap,
    onPinnedTasksChange,
    pinTask,
    refreshPinnedTasks,
    reorderPinnedTasks,
    sortPinnedTasksAlphabetically,
    togglePinnedTask,
    unpinTask,
};
