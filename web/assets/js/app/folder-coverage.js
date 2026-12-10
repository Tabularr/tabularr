/**
 * Makes a checked folder of the Media Table stand for the files of it the table shows while a
 * filter, a search, or a run's results hide some of its files.
 *
 * A folder row checked by its own box, by a Ctrl click, by a Shift range, or by the header's
 * Select All goes into the selection as a unit at once. While the table may be narrowed, this
 * module then asks the server, for every folder checked in the same moment together, which of
 * them the table shows whole. A folder the table does not show whole leaves the selection, and
 * the files of it the table shows take its place, so its box reads as partly checked and every
 * action on the selection takes those files and no file the table hides. The answers are kept in
 * appState.folderCoverage for the filters they were asked under, which also draws a folder partly
 * checked under a select all of the filter's matches.
 *
 * A failed request leaves a folder as it was, because every action on rows asks the server the
 * same question again before it names a folder.
 */

import {requestJson} from "app/json-request";
import {updatePanelLayout} from "app/panel-layout";
import {collectFilterParams} from "app/presets";
import {applyModelToDom, isPathWithin, normalizePath, selectFile, setFolderCheckedListener} from "app/selection-model";
import {appState} from "app/state";
import {tableMayNarrow} from "app/table-narrowing";

/** @type {Set<string>} The folders checked since the last request, asked about together. */
const waiting = new Set();

let scheduled = false;

/** Hears of every folder checked as a unit from now on. */
export function installFolderCoverage() {
    setFolderCheckedListener(askFolderCoverage);
}

/**
 * Asks, with every other folder checked in the same moment, whether the table shows these
 * folders whole, and puts the shown files in place of a checked folder it does not.
 *
 * @param {string[]} paths
 */
export function askFolderCoverage(paths) {
    paths.map(normalizePath).filter((path) => path !== "").forEach((path) => waiting.add(path));
    if (scheduled || waiting.size === 0) {
        return;
    }
    scheduled = true;
    queueMicrotask(() => {
        scheduled = false;
        const asked = [...waiting];
        waiting.clear();
        void cover(asked);
    });
}

/** Forgets every answer and every waiting folder, for the tests. */
export function resetFolderCoverageForTests() {
    waiting.clear();
    scheduled = false;
    appState.folderCoverage.clear();
    appState.folderCoverageKey = "";
    setFolderCheckedListener(null);
}

/**
 * @param {string[]} folders
 * @returns {Promise<void>}
 */
async function cover(folders) {
    if (!tableMayNarrow()) {
        return;
    }
    const params = collectFilterParams();
    params.delete("sort");
    params.delete("dir");
    const key = params.toString();
    if (appState.folderCoverageKey !== key) {
        appState.folderCoverage.clear();
        appState.folderCoverageKey = key;
    }

    const response = await requestJson("/ui/media/selection/task-files" + (key !== "" ? "?" + key : ""), {json: {files: [], folders}});
    const data = response.ok ? response.data : null;
    // An answer for filters that changed meanwhile, or no answer, leaves the folders as they are.
    if (!data?.ok || appState.folderCoverageKey !== key) {
        return;
    }
    record(folders, data);
    if (convertPartialFolders(folders) || appState.selectAllMatching) {
        applyModelToDom();
        updatePanelLayout();
    }
}

/**
 * Keeps what the server said of each folder.
 *
 * @param {string[]} folders
 * @param {{narrows?: unknown, folders?: unknown, paths?: unknown}} data
 */
function record(folders, data) {
    const whole = new Set(Array.isArray(data.folders) ? data.folders.map((path) => normalizePath(String(path))) : []);
    const paths = data.paths !== null && typeof data.paths === "object" ? Object.entries(data.paths) : [];
    for (const folder of folders) {
        if (data.narrows !== true || whole.has(folder)) {
            appState.folderCoverage.set(folder, {whole: true, shown: new Map()});
            continue;
        }
        /** @type {Map<number, string>} */
        const shown = new Map();
        for (const [id, path] of paths) {
            if (typeof path === "string" && isPathWithin(path, folder)) {
                shown.set(Number(id), path);
            }
        }
        appState.folderCoverage.set(folder, {whole: false, shown});
    }
}

/**
 * Puts the shown files in place of each of these folders that is still checked as a unit and
 * that the table does not show whole.
 *
 * @param {string[]} folders
 * @returns {boolean} whether the selection changed
 */
function convertPartialFolders(folders) {
    let changed = false;
    for (const folder of folders) {
        const coverage = appState.folderCoverage.get(folder);
        if (coverage === undefined || coverage.whole || !appState.selectedFolderPaths.has(folder)) {
            continue;
        }
        appState.selectedFolderPaths.delete(folder);
        coverage.shown.forEach((path, id) => selectFile(id, path));
        changed = true;
    }
    return changed;
}
