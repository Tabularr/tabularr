/**
 * The lists whose rows open a menu on a right-click, each one declaration for app/row-menus.
 *
 * A row names its list in `data-row-menu` and marks each control its menu offers with
 * `data-row-action`. The groups follow the Media Table's menu: what opens first, then what
 * changes, then Copy, then what destroys.
 */

import {declareRowMenu} from "app/row-menus";

// Schedules, Triggers, Notifications and Task Presets: the row's three-dot menu.
declareRowMenu("actions", {combo: true});

// The Tasks page: a history row and an Active Now card.
declareRowMenu("task-run", {
    groups: [
        [
            {action: "monitor", label: "Open Task Monitor", icon: "task-monitor"},
            {action: "log", label: "View Log", icon: "view-log"},
        ],
        [
            {action: "run-again", label: "Run Again"},
            {action: "retry-failed", label: "Retry Failed Files"},
            {action: "retry-deferred", label: "Retry Deferred Files"},
            {action: "read-detailed-retry", label: "Read Detailed MediaInfo and Run Again", icon: "read-detailed-retry"},
            {action: "undo-rename", label: "Undo Rename", icon: "undo-rename"},
            {action: "undo-lock", label: "Undo Lock", icon: "undo-lock"},
            {action: "review"},
            {action: "staged", label: "View Staged Files", icon: "staged-files"},
        ],
        "copy",
        [{action: "cancel", label: "Cancel Task", danger: true}],
    ],
});

// The Task Monitor: a file's path, which offers only its copy rows.
declareRowMenu("task-path", {groups: ["copy"]});

// Staged Files.
declareRowMenu("staged-file", {
    groups: [
        [
            {action: "outputs", label: "Outputs", icon: "staged-outputs"},
            {action: "changes", label: "Changes", icon: "staged-changes"},
        ],
        [{action: "accept", label: "Accept", icon: "staged-accept"}],
        "copy",
        [{action: "reject", label: "Reject", icon: "staged-reject", danger: true}],
    ],
});

// New Subtitles.
declareRowMenu("new-subtitle", {
    groups: [
        [{action: "review", label: "Review", icon: "subtitle-review"}],
        [
            {action: "mark-checked", label: "Checked", icon: "subtitle-mark-checked"},
            {action: "still-in-sync", label: "Still Fits the Video", icon: "subtitle-still-in-sync"},
            {action: "stop-ignoring", label: "Stop Ignoring", icon: "subtitle-stop-ignoring"},
        ],
        [
            {action: "ask-sync", label: "Ask Bazarr to Sync", icon: "subtitle-ask-sync"},
            {action: "compare-sync", label: "Compare", icon: "compare-versions"},
        ],
        "copy",
        [
            {action: "trash", label: "Move to Trash", icon: "delete-item", danger: true},
            {action: "blacklist", label: "Delete and Blacklist", icon: "subtitle-blacklist", danger: true},
        ],
    ],
});

// Settings, Trash.
declareRowMenu("trashed-file", {
    groups: [
        [{action: "preview"}, {action: "log", label: "View Log", icon: "view-log"}],
        [{action: "restore", icon: "restore-version"}],
        "copy",
        [{action: "delete", label: "Delete This Copy", icon: "delete-item", danger: true}],
    ],
});

// Metadata Matches: a title, a moved title, an episode order, and a file a media server shows wrong.
declareRowMenu("review-title", {
    groups: [
        [
            {action: "details", label: "Details", icon: "status-info"},
            {action: "compare", label: "Compare Episodes", icon: "compare-versions"},
            {action: "open", icon: "open-in-player"},
        ],
        [
            {action: "keep-one", label: "Keep as One Title", icon: "match-confirm"},
            {action: "keep-both", label: "Keep Both", icon: "grouped-items"},
            {action: "use-order", icon: "episode-order"},
            {action: "set-in-plex", label: "Set Episode Order…", icon: "episode-order"},
            {action: "clear-decision", label: "Clear Decision", icon: "reset"},
            {action: "not-on-provider"},
            {action: "hide"},
        ],
        "copy",
    ],
});
