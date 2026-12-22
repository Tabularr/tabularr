/**
 * The layout's `#task-keys` map as the server renders it, for the tests of modules that name
 * a task by role. `TaskKeyRolesTest` holds the object below equal to `TaskKeyRoles::map()`,
 * so a test here uses the keys the app ships.
 */

export const TASK_KEYS = {
    "libraryScan": "bb3ab062",
    "scanFamily": [
        "bb3ab062",
        "df67aee3",
        "46b98506",
        "0a44d5f0",
        "7c1de84a",
        "0f412423",
        "035ebe58",
        "73a56416",
        "b299c95a",
        "92a9f0b3",
        "2522e26c",
        "dd26fdf5"
    ],
    "acceptStaged": "484d8c6c",
    "editTracks": "c89a360c",
    "installExternalTools": "34c8eda0",
    "updateCheck": "67c2f357",
    "installUpdate": "a41edb3f",
    "clearConnectionData": "c1ea4d0a",
    "measureFolderSizes": "82ba9f5d",
    "fileCleanup": "aa11a5b7",
    "backUpDatabase": "8edff3d9",
    "databaseOptimize": "a5f0a296",
    "createSupportExport": "a7825133",
    "supportLogsExport": "d1f1d7e4",
    "libraryListExport": "f1a3180f",
    "watchHistorySave": "eaed39c0",
    "watchHistoryRestore": "56b77da5",
    "setEpisodeOrder": "79e7bc1a",
    "deleteTitle": "b03d51b3"
};

/**
 * Puts the map on the page as the layout does, replacing one already there.
 * @param {Record<string, string|string[]>} [map]
 */
export function installTaskKeys(map = TASK_KEYS) {
    document.getElementById("task-keys")?.remove();
    const element = document.createElement("script");
    element.type = "application/json";
    element.id = "task-keys";
    element.textContent = JSON.stringify(map);
    document.head.appendChild(element);
}
