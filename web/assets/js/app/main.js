import "app/task-options-editor";
import "app/task-preset-dialog";
import "app/json-payload";
import "app/dialog-removal";
import "app/json-request";
import "app/builder-catalogs";
import {initDestinationFields} from "app/destination-field";
import {installShareNotes} from "app/share-note";
import {initJumpLists} from "app/jump-list";
import {initPathLists} from "app/path-lists";
/**
 * The entry point. It imports every domain module, wires the DOMContentLoaded and htmx
 * global hooks, installs the delegated action dispatcher, and builds the `window.mediaUi`
 * bridge.
 *
 * `window.mediaUi` is the app's public API, assembled here and nowhere else. It was the
 * surface a partial's inline `onclick` called; a control now names a `data-action` and the
 * module that owns the partial registers the behavior, so what remains here is the handle a
 * console session, the desktop shell and `data-modal-dismiss` reach the app through. Every
 * other module is handed what it needs as a parameter, which is what keeps each branch
 * testable with a fake. The globals outside this bridge are `window.appState` in app/state
 * and the diagnostics handles in app/core and app/global-events.
 */

// The Escape authority installs its listener first, ahead of every module that opens a layer.
import "app/escape-layers";
import {installShortcuts} from "app/shortcuts";
import {installTableKeys} from "app/table-keys";
import {installShortcutHelp} from "app/shortcut-help";
import {initSettingsRail} from "app/settings-rail";
import {initHelpBody, installHelpBody, loadHelpShots, showCurrentHelpPage} from "app/help-body";
import {installHelpPanel} from "app/help-panel";
// The outside-click authority records each press before any module can stop it.
import "app/outside-click";
// The menu controller closes one menu when another opens, and every menu on an outside click.
import "app/menu-controller";
import "app/growth-chart";
import "app/stacked-modal";
import "app/library-band";
// A dialog's art header hides a poster that fails to load.
import "app/modal-art";
import "app/selection-band";
import "app/combobox";
import "app/live-morph";
import "app/region-refresh";
import "app/service-icons";
import "app/service-icon-catalog";
import {getCombobox, initComboboxAuto} from "app/combobox";
import {installDateFields} from "app/date-field";
import "app/settings-extension-groups";
import {installDefaultApps} from "app/default-apps";
import "app/opening-rule-dialog";
import {installYourApps} from "app/your-apps";
import {initTokenFieldsAuto} from "app/token-field";
import {initSettingsSuggestions} from "app/settings-suggestion";
import {syncControlAffixUnits} from "app/control-affix";
import {copyTextToClipboard} from "app/clipboard";
import {dashboardBulkDelete, dashboardBulkStatus, dashboardRowToggle, dashboardToggleSelectAll, installDashboardBulk} from "app/task-dashboard-bulk";
import "app/task-dashboard-choices";
import {installStagedFiles} from "app/staged-files";
import {installSubtitleArrivalToast} from "app/subtitle-arrival-toast";
import {installSubtitleRequestToast} from "app/subtitle-request-toast";
import {installStartTimeReads, installTaskDashboardResync, installTaskStalenessWatch, openDashboardJobFromQuery} from "app/task-activity-refresh";

import {installActionDelegation} from "app/actions";
import {installPictureFailure} from "app/picture-failure";
// Self-registering action modules. Each calls registerActions for the partials it owns, so
// importing it is the whole of the wiring. Every other module that registers an action is
// imported below for something else; these four are imported for the registration alone,
// and settings-editor-core is named here rather than left to the three settings pages that
// happen to pull it in, because a dialog that cannot settle is not a page-scoped failure.
import "app/builder-actions";
import "app/builder-keys";
import "app/template-import";
import "app/template-list";
import "app/removes-tracks";
import "app/task-monitor-actions";
import "app/task-log";
import "app/log-tail";
import "app/log-lines";
import "app/settings-editor-core";
import "app/subtitle-manager";
import "app/title-folder-choices";
// It holds the commit of every dialog marked `data-commit-when-changed` as HTMX swaps one in.
import "app/dialog-commit";
import "app/help-tips";
// The fold of an option list, which any page or dialog may draw.
import "app/option-lines";

import "app/count-formatter";
import "app/core";
import {installFetchGuard} from "app/core";
import {installPageSentRequests, markFetch} from "app/page-sent-requests";
import {installCompactionRefusal, installHtmxCsrfRecovery, recoverStaleCsrfRefusal} from "app/csrf-recovery";
import {installHtmxJsonBody, installHtmxTriggerBody} from "app/htmx-json-body";
import {installHtmxFreshGets} from "app/fresh-requests";
import "app/state";
import "app/dom";
import {confirmAsk, confirmDialog} from "app/confirm";
import {createFolderPicker, getFolderPicker, getFolderPickerFromElement, initFolderPickersAuto, loadFolderPicker} from "app/folder-picker";
import {disableDebugChannel, enableDebugChannel, listDebugChannels, resetDebugChannels} from "app/debug";
import {
    addColumnBuilderRow,
    closeColumnBuilder,
    deleteSelectedColumnPreset,
    duplicateSelectedColumnPreset,
    importColumnPreset,
    onColumnPresetChange,
    openColumnBuilder,
    openColumnExport,
    openColumnImport,
    saveColumnPreset,
    startNewColumnPreset,
} from "app/column-builder";
import {ctxDialogBrowse, dismissContextMenu, dismissCtxDialog, loadCtxDialog, showContextMenu, showMixedContextMenu} from "app/context-menus";
import {submitEditTracks} from "app/track-editor";
import {installEditTracksReload} from "app/track-editor-reload";
import "app/track-editor-issues";
import {closeTrackPresetBuilder, openTrackPresetBuilder} from "app/track-preset-builder";
import "app/track-editor-selector";
import "app/track-editor-actions";
import "app/track-editor-title-panel";
import "app/track-editor-row-menu";
import "app/row-menu-lists";
import {installTrackPresetTokens} from "app/track-preset-tokens";
import {installTrackPresetRank} from "app/track-preset-rank";
import {closeDetailPanel, openDetailForFile, reloadDetailPanel} from "app/detail-panel";
import {
    addFilterBuilderRow,
    applyFilterBuilderAsTempFilter,
    closeFilterBuilder,
    deleteSelectedFilterPreset,
    duplicateSelectedFilterPreset,
    importFilterPreset,
    onFilterBuilderAdditionalFilesChange,
    onFilterBuilderPresetSelectChange,
    openFilterBuilder,
    openFilterExport,
    openFilterImport,
    saveFilterPreset,
    startNewFilterPreset,
} from "app/filter-builder";
import {goToPage, onFilterPresetChange, submitFilters} from "app/filters";
import {
    closeStyleBuilder,
    deleteSelectedStylePreset,
    duplicateSelectedStylePreset,
    importStylePreset,
    onStyleBuilderPresetSelectChange,
    openStyleBuilder,
    openStyleExport,
    openStyleImport,
    saveStylePreset,
    startNewStylePreset,
} from "app/style-builder";
import {initApp, initHtmxHooks} from "app/global-events";
import "app/events-page";
import "app/provider-match-credits";
import "app/review-matches-details";
import "app/review-matches-refill";
import "app/pinned-focus";
import "app/review-matches-search";
import "app/review-matches-seasons";
import "app/new-subtitles";
import "app/episode-compare";
// Self-registering page modules. Each calls registerPageInit for its own page id.
import "app/settings-trash";
import "app/settings-storage";
import "app/settings-watch-history";
import "app/set-episode-order";
import "app/settings-plex-provider";
import "app/settings-health";
import "app/setup-automation";
import {installDesktopSettings} from "app/desktop-settings";
import {installDesktopServer} from "app/desktop-server";
import {installOpeningRules} from "app/opening-rules";
import {initSettingsDirectoryPickers} from "app/settings-directory-picker";
import {installDesktopShell, openPath, openWith, revealPath} from "app/desktop-shell";
import {installTabClipboard} from "app/tab-clipboard";
import {initHtmxConfirm} from "app/htmx-confirm";
import {installRecheckButtons} from "app/recheck-button";
import {installAfterOptions} from "app/after-options";
import {initSystemMenu} from "app/system-menu";
import {initTopbarPages} from "app/topbar-pages";
import {closeBuilderHamburger, setBuilderView, toggleBuilderHamburger} from "app/builder-modes";
import {chooseBuilderImportFile, downloadBuilderExport} from "app/builder-io";
import {customizeSelectedTemplate, enterTemplatesView, importSelectedTemplates, leaveTemplatesView} from "app/templates";
import {registerPageInit, runPageInit} from "app/page-init";
import {clearTempFilter, getTempFilterRules, initTempFilter, setTempFilterRules} from "app/temp-filter";
import {commitDefaults, previewDefaults, restoreDefaults, updateResetButtonState} from "app/settings-defaults";
import {registerSettingsPageInitializers} from "app/settings-page-catalog";
import {installToggleMirror} from "app/settings-form";
import {initLibraryAccessIndicator} from "app/library-access";
import {initThemeSwitch, rememberTheme} from "app/theme-switch";
import {initSettingsNavigation} from "app/settings-navigation";
import {initIconNames} from "app/icon-names";
import {followMovedSettings} from "app/settings-moves";
import {initDeveloperSettings} from "app/settings-developer";
import {initConnectionsPage} from "app/settings-connections";
import {initMetadataPriority} from "app/settings-metadata-priority";
import {initLibrariesPage} from "app/settings-libraries";
import {initVersionTagSettings} from "app/settings-version-tag";
import {handleDatabaseTaskProgressEvent, initDatabasePage, initSupportExports, rereadDatabaseActions} from "app/settings-database";
import {initPathTranslation} from "app/settings-path-translation";
import {handleToolInstallProgressEvent, initToolsCard, initWorkingDirectory, rereadToolInstall} from "app/settings-tools";
import {initTaskOptionValues} from "app/settings-task-option-values";
import {handleUpdateProgressEvent, initUpdateCard, rereadUpdateRun} from "app/settings-update";
import {initApiTokensPage} from "app/settings-api-tokens";
import {initSecurityPage} from "app/settings-security";
import {initSchedulesPage} from "app/settings-schedules";
import {initTaskPresetsPage} from "app/settings-task-presets";
import {initScriptTasksPage} from "app/settings-script-tasks";
import {initTriggersPage} from "app/settings-triggers";
import {initSetupPage} from "app/setup";
import "app/setup-libraries";
import {initSetupConnections} from "app/setup-connections";
import {openDialogOnArrival} from "app/open-on-arrival";
import {reviewArrivalOnLoad} from "app/preset-check";
import {reviewSentTagSetOnArrival} from "app/tag-set-arrival";
import {initNotificationsPage} from "app/settings-notifications";
import {initLogsPage} from "app/settings-logs";
import {initKeyboardSettings} from "app/settings-keyboard";
import {initScanningSettings} from "app/settings-scanning";
import {initTitleTagDialogs} from "app/settings-title-tags-dialogs";
import {initTitleTagDefinitions} from "app/settings-title-tags-definitions";
import {initTitleTagMenu} from "app/settings-title-tags-tag-menu";
import {initTitleTagTransfer} from "app/settings-title-tags-transfer";
import {initTitleTagSets} from "app/settings-title-tags-sets";
import {initTitleTagNav} from "app/settings-title-tags-page";
import {initTitleTagSync} from "app/settings-title-tags-sync";
// Registers the tag editor's and the group dialog's actions.
import "app/title-tag-editor";
import {initTitleTagSelection} from "app/settings-title-tags-selection";
import {initAutomaticResolvedLabels, initResolvedChoiceRows} from "app/settings-automatic";
import {initTitleTagPanel} from "app/title-tag-panel";
import {initMetadataChoices} from "app/metadata-choices";
import {initMetadataMatches} from "app/metadata-matches";
import {initTitleEditModal} from "app/title-edit-modal";
import {initTitleTagFit} from "app/title-tag-fit";
import {toggleDetailShell} from "app/bootstrap";
import {closePresetDropdown, onModalPresetChange, selectColumnPreset, selectFilterPreset, selectLibraryPreset, togglePresetDropdown} from "app/presets";
import {clearSelection, getSelectedRowIds, getUnifiedSelection} from "app/row-selection";
import {getSelectionCount} from "app/selection-model";
import "app/row-status";
import "app/tooltip-edge";
import {initTooltips} from "app/tooltip";
import {closeHistoryModal, openHistoryModal} from "app/history-modal";
import {
    changeSelectedFolders,
    closeTaskPicker,
    filterTaskPicker,
    launchPickerTask,
    launchPickerTaskMonitor,
    openTaskPicker,
    resetPickerToDefaults,
    taskPickerBack,
    useSelectedFoldersForTaskPicker,
} from "app/task-picker";
import {pathNavBack, pathNavForward, pathNavUp} from "app/path-nav";
import "app/tree-view";
import "app/header-columns";
import "app/table-options";
import "app/disk-check";
import "app/filter-options";
import {closeCliViewerModal, closePreviewModal, openCliViewerModal, openPreviewModal, openTrashedVersionPreviewModal, openTrashPreviewModal} from "app/preview-modals";
import "app/subtitle-preview";
import "app/widgets";
import {initModalInteractions} from "app/modal-resize";
import {initTopSearchPlaceholder} from "app/top-search";
import {installModalHold} from "app/modal-hold";
import {installPageRestoreReload} from "app/page-restore";
import {
    destroyTaskMonitorModal,
    initTaskMonitor,
    initUnitNameFit,
    setPage as taskMonitorSetPage,
    setPageSize as taskMonitorSetPageSize,
} from "app/task-monitor";
import {closeTaskMonitor} from "app/task-monitor-actions";
import {initTaskStageMonitor} from "app/task-stage-monitor";

// The delegated `data-action` listeners, installed before anything else can be clicked.
// They sit on `document`, so a partial HTMX swaps in later is live the moment it lands.
installActionDelegation();
// A picture whose load fails, anywhere on the page, is hidden rather than drawn as the browser's
// broken picture icon, and shows again once a try or a fallback loads at it.
installPictureFailure();
// A switch's hidden field is current before a form that saves on `change` reads it.
installToggleMirror();
// The Tracks Preset Builder's token fields and ranked lists listen on `document` the same way.
installTrackPresetTokens();
installTrackPresetRank();
installDefaultApps();

// --- Public API bridge ---
window.mediaUi = window.mediaUi || {};

// The confirm dialog, for an inline or HTMX handler. `confirmDialog(options)` resolves with
// a boolean and `confirmAsk(options)` with the full result.
window.mediaUi.confirmDialog = confirmDialog;
window.mediaUi.confirmAsk = confirmAsk;

// The desktop shell's actions, for the row context menu's onclick handlers. They are present
// in a browser too, where they reject and the menu items that call them are hidden.
window.mediaUi.openPath = openPath;
window.mediaUi.openWith = openWith;
window.mediaUi.revealPath = revealPath;
// The temporary filter, exposed so a partial's inline handler applies one without importing.
window.mediaUi.setTempFilterRules = setTempFilterRules;
window.mediaUi.getTempFilterRules = getTempFilterRules;
window.mediaUi.clearTempFilter = clearTempFilter;

// The Edit Tracks modal builds its plan from the dialog's DOM and launches edit-tracks.
window.mediaUi.submitEditTracks = submitEditTracks;
window.mediaUi.openTrackPresetBuilder = openTrackPresetBuilder;
window.mediaUi.closeTrackPresetBuilder = closeTrackPresetBuilder;

// The folder-selection screen, sandboxed to one of the server's named root policies.
// `loadFolderPicker(config)` renders one and `getFolderPicker(id)` finds an existing one.
window.mediaUi.createFolderPicker = createFolderPicker;
window.mediaUi.loadFolderPicker = loadFolderPicker;
window.mediaUi.getFolderPicker = getFolderPicker;
window.mediaUi.getFolderPickerFromElement = getFolderPickerFromElement;

// Debug logging, driven from the console as mediaUi.debug.enable(channel).
window.mediaUi.debug = {
    enable: enableDebugChannel,
    disable: disableDebugChannel,
    list: listDebugChannels,
    reset: resetDebugChannels,
};

// Presets
window.mediaUi.submitFilters = submitFilters;
window.mediaUi.goToPage = goToPage;
window.mediaUi.onColumnPresetChange = onColumnPresetChange;
window.mediaUi.onFilterPresetChange = onFilterPresetChange;
window.mediaUi.togglePresetDropdown = togglePresetDropdown;
window.mediaUi.closePresetDropdown = closePresetDropdown;
window.mediaUi.selectColumnPreset = selectColumnPreset;
window.mediaUi.selectFilterPreset = selectFilterPreset;
window.mediaUi.selectLibraryPreset = selectLibraryPreset;

// Filter builder
window.mediaUi.openFilterBuilder = openFilterBuilder;
window.mediaUi.closeFilterBuilder = closeFilterBuilder;
window.mediaUi.addFilterBuilderRow = addFilterBuilderRow;
window.mediaUi.saveFilterPreset = saveFilterPreset;
window.mediaUi.applyFilterBuilderAsTempFilter = applyFilterBuilderAsTempFilter;
window.mediaUi.duplicateSelectedFilterPreset = duplicateSelectedFilterPreset;
window.mediaUi.deleteSelectedFilterPreset = deleteSelectedFilterPreset;
window.mediaUi.startNewFilterPreset = startNewFilterPreset;
window.mediaUi.openFilterExport = openFilterExport;
window.mediaUi.openFilterImport = openFilterImport;
window.mediaUi.importFilterPreset = importFilterPreset;

// Column builder
window.mediaUi.openColumnBuilder = openColumnBuilder;
window.mediaUi.duplicateSelectedColumnPreset = duplicateSelectedColumnPreset;
window.mediaUi.deleteSelectedColumnPreset = deleteSelectedColumnPreset;
window.mediaUi.closeColumnBuilder = closeColumnBuilder;
window.mediaUi.addColumnBuilderRow = addColumnBuilderRow;
window.mediaUi.saveColumnPreset = saveColumnPreset;
window.mediaUi.openColumnExport = openColumnExport;
window.mediaUi.openColumnImport = openColumnImport;
window.mediaUi.importColumnPreset = importColumnPreset;
window.mediaUi.startNewColumnPreset = startNewColumnPreset;
// Style builder
window.mediaUi.openStyleBuilder = openStyleBuilder;
window.mediaUi.closeStyleBuilder = closeStyleBuilder;
window.mediaUi.saveStylePreset = saveStylePreset;
window.mediaUi.duplicateSelectedStylePreset = duplicateSelectedStylePreset;
window.mediaUi.deleteSelectedStylePreset = deleteSelectedStylePreset;
window.mediaUi.startNewStylePreset = startNewStylePreset;
window.mediaUi.openStyleExport = openStyleExport;
window.mediaUi.openStyleImport = openStyleImport;
window.mediaUi.importStylePreset = importStylePreset;

// Shared builder mode switching
window.mediaUi.setBuilderView = setBuilderView;
window.mediaUi.toggleBuilderHamburger = toggleBuilderHamburger;
window.mediaUi.closeBuilderHamburger = closeBuilderHamburger;

// Shared builder file import / export
window.mediaUi.downloadBuilderExport = downloadBuilderExport;
window.mediaUi.chooseBuilderImportFile = chooseBuilderImportFile;

// Templates
window.mediaUi.enterTemplatesView = enterTemplatesView;
window.mediaUi.leaveTemplatesView = leaveTemplatesView;
window.mediaUi.importSelectedTemplates = importSelectedTemplates;
window.mediaUi.customizeSelectedTemplate = customizeSelectedTemplate;

// Detail panel
window.mediaUi.openDetailForFile = openDetailForFile;
window.mediaUi.closeDetailPanel = closeDetailPanel;

// Task picker
window.mediaUi.openTaskPicker = openTaskPicker;
window.mediaUi.closeTaskPicker = closeTaskPicker;
window.mediaUi.openHistoryModal = openHistoryModal;
window.mediaUi.closeHistoryModal = closeHistoryModal;
window.mediaUi.launchPickerTask = launchPickerTask;
window.mediaUi.launchPickerTaskMonitor = launchPickerTaskMonitor;
window.mediaUi.taskPickerBack = taskPickerBack;
window.mediaUi.filterTaskPicker = filterTaskPicker;
window.mediaUi.resetPickerToDefaults = resetPickerToDefaults;
window.mediaUi.useSelectedFoldersForTaskPicker = useSelectedFoldersForTaskPicker;
window.mediaUi.changeSelectedFolders = changeSelectedFolders;

// Context menus
window.mediaUi.dismissContextMenu = dismissContextMenu;
window.mediaUi.showContextMenu = showContextMenu;
window.mediaUi.showMixedContextMenu = showMixedContextMenu;
window.mediaUi.dismissCtxDialog = dismissCtxDialog;
window.mediaUi.ctxDialogBrowse = ctxDialogBrowse;

// Path nav
window.mediaUi.pathNavBack = pathNavBack;
window.mediaUi.pathNavForward = pathNavForward;
window.mediaUi.pathNavUp = pathNavUp;

// Preview modals
window.mediaUi.openPreviewModal = openPreviewModal;
window.mediaUi.openTrashPreviewModal = openTrashPreviewModal;
window.mediaUi.openTrashedVersionPreviewModal = openTrashedVersionPreviewModal;
window.mediaUi.closePreviewModal = closePreviewModal;
window.mediaUi.openCliViewerModal = openCliViewerModal;
window.mediaUi.closeCliViewerModal = closeCliViewerModal;

// Row selection
window.mediaUi.clearSelection = clearSelection;
window.mediaUi.getSelectionCount = getSelectionCount;
window.mediaUi.getUnifiedSelection = getUnifiedSelection;
window.mediaUi.getSelectedRowIds = getSelectedRowIds;

// Detail shell toggle
window.mediaUi.toggleDetailShell = toggleDetailShell;

// The task monitor's bridge for the modal partial's inline onclick handlers. A caller inside
// a module imports the functions directly.
window.mediaUi.initTaskMonitor = initTaskMonitor;
// The stage-checklist body, for a task that touches no file. It shares the modal shell and
// the close bridge and differs only in its contents, so the partial picks its own init and
// the rest of the modal is unchanged.
window.mediaUi.initTaskStageMonitor = initTaskStageMonitor;
// Both bodies close through one bridge, which the backdrop of each names through
// `data-modal-dismiss`. The composite lives in app/task-monitor-actions, which owns the
// close and registers it as a delegated action for the Close button too.
window.mediaUi.taskMonitorCloseModal = closeTaskMonitor;
window.mediaUi.taskMonitorDestroyModal = destroyTaskMonitorModal;
window.mediaUi.taskMonitorSetPage = taskMonitorSetPage;
window.mediaUi.taskMonitorSetPageSize = taskMonitorSetPageSize;

// Reset to defaults, on the bridge for a console session and for the desktop shell. The
// button itself names the three actions app/settings-defaults registers.
window.mediaUi.previewDefaults = previewDefaults;
window.mediaUi.restoreDefaults = restoreDefaults;
window.mediaUi.commitDefaults = commitDefaults;
window.mediaUi.updateResetButtonState = updateResetButtonState;

// The read-only path copy buttons on the general, database and backups settings pages, which
// name the `clipboard.copy` action; this is the bridge's copy of the same helper.
window.mediaUi.copyTextToClipboard = copyTextToClipboard;

// The keyboard shortcut bindings, which the layout publishes from KeyboardShortcutBindings.
installShortcuts(window.mediaUiBootstrap?.keyboardShortcuts || {});
installTableKeys();
installShortcutHelp();

// The help topics the shipped help pages claim, which the layout publishes from HelpTopics.
installHelpPanel(window.mediaUiBootstrap?.helpTopics || []);
installHelpBody();

// The layout publishes page ids from SettingsDestination before this module runs.
registerSettingsPageInitializers(window.mediaUiBootstrap?.settingsPageIds || []);

// The choice-field form of the same idea, which is a combobox with an automatic entry whose
// resolved value is shown beside the control. The general page's timezone picker and the
// File Naming page's Long Name Handling choice are the two.
registerPageInit("help", initSettingsRail);
registerPageInit("help", () => initHelpBody());
registerPageInit("help", () => showCurrentHelpPage());
registerPageInit("help", () => loadHelpShots());
registerPageInit("general", initAutomaticResolvedLabels);
registerPageInit("file-naming", initAutomaticResolvedLabels);
registerPageInit("file-naming", initResolvedChoiceRows);

// The body attribute every module reads library access from, kept in step with the topbar
// indicator the General save swaps in. That page owns the setting, so it is the one page
// where the answer can change without a navigation.
registerPageInit("general", initLibraryAccessIndicator);

// The theme of the page in view, which the General save publishes out of band the same
// way and for the same reason: a response may carry no script the browser would run.
registerPageInit("general", initThemeSwitch);

// The editor pages, which manage the connections and the libraries.
registerPageInit("connections", initConnectionsPage);
registerPageInit("metadata", initMetadataPriority);
registerPageInit("libraries", initLibrariesPage);
registerPageInit("file-naming", initVersionTagSettings);
registerPageInit("database", initDatabasePage);
registerPageInit("backups", initDatabasePage);
window.addEventListener("task-progress-event", handleDatabaseTaskProgressEvent);
// The Security settings page hosts the auth form and the API-token manager, so one page id
// initializes both modules.
registerPageInit("security", initApiTokensPage);
registerPageInit("security", initSecurityPage);
registerPageInit("schedules", initSchedulesPage);
registerPageInit("system-schedules", initSchedulesPage);
registerPageInit("task-presets", initTaskPresetsPage);
registerPageInit("script-tasks", initScriptTasksPage);
registerPageInit("triggers", initTriggersPage);
registerPageInit("setup", initSetupPage);
registerPageInit("setup", initSetupConnections);
registerPageInit("notifications", initNotificationsPage);
registerPageInit("logs", initLogsPage);
registerPageInit("logs", initSupportExports);
registerPageInit("keyboard", initKeyboardSettings);
registerPageInit("scanning", initScanningSettings);
registerPageInit("dashboard", openDashboardJobFromQuery);
registerPageInit("title-tags", initTitleTagDialogs);
registerPageInit("title-tags", initTitleTagDefinitions);
registerPageInit("title-tags", initTitleTagMenu);
registerPageInit("title-tags", initTitleTagTransfer);
registerPageInit("title-tags", initTitleTagSets);
// The guided setup opens a page's Add dialog through `?add=1`, after the page's own init has
// wired the button.
registerPageInit("connections", () => openDialogOnArrival("add-connection-btn"));
registerPageInit("libraries", () => openDialogOnArrival("add-library-btn"));
registerPageInit("triggers", () => openDialogOnArrival("webhook-setup-open"));
registerPageInit("title-tags", initTitleTagNav);
registerPageInit("title-tags", initTitleTagSync);
registerPageInit("title-tags", initTitleTagSelection);
// Domain-owned infrastructure editors.
registerPageInit("media-table-settings", initPathTranslation);
registerPageInit("tools", initToolsCard);
registerPageInit("task-config", initWorkingDirectory);
registerPageInit("task-config", initTaskOptionValues);
registerPageInit("general", initTaskOptionValues);
window.addEventListener("task-progress-event", handleToolInstallProgressEvent);

// The update card lives on the Status settings page, whose activeNav is "status".
registerPageInit("status", initUpdateCard);
window.addEventListener("task-progress-event", handleUpdateProgressEvent);

// The three cards above follow a job through its task events, and an event sent while live updates
// were down reached nobody, so each reads its job again when they open.
document.addEventListener("live-updates-opened", () => {
    void rereadDatabaseActions();
    rereadToolInstall();
    rereadUpdateRun();
});

// The temporary filter's delegated [data-temp-filter] link handler. path-nav.js renders the
// chip itself with the other filter chips.
registerPageInit("media-table", initTempFilter);
// Send to My Tabularr and Send All open the media table with an id after a `#`.
registerPageInit("media-table", () => void reviewArrivalOnLoad());
// The media table hands a sent tag set to the Title Tags page's own review.
registerPageInit("title-tags", () => void reviewSentTagSetOnArrival());

// A page WebKit restores on Back loads again, so it never shows settings changed since.
installPageRestoreReload();

// Initialize the comboboxes on page load and after an HTMX swap.
initComboboxAuto();

// The date and time fields open Tabularr's own calendar and list of times, wherever a page draws one.
installDateFields();

// The one-click suggested value on a settings field. It fills the field and saves nothing.
initSettingsSuggestions();

// The unit chips inside a number field, whose text varies between "MB" and "seconds".
syncControlAffixUnits();

// Initialize the folder pickers on page load and after an HTMX swap.
initFolderPickersAuto();
initJumpLists();
initPathLists();
initDestinationFields();
installShareNotes();

// Build the token fields on page load and after an HTMX swap.
initTokenFieldsAuto();

// Delegated edge resizing and header dragging, for the large dialogs on the page and for
// those HTMX inserts later.
initModalInteractions();

// A dialog keeps its top edge while a closed list inside it opens, so it grows downward.
installModalHold();

// The dashboard's bulk selection and its actions.
installDashboardBulk();

// The Staged Files page's filters and selection, applied to the content it was served with.
installStagedFiles();

// The toast with a Review button for each subtitle Bazarr downloads, on every page.
installSubtitleArrivalToast();
installSubtitleRequestToast();

// Reports an active card that stops receiving progress events, whether the task went quiet,
// the EventSource died or the worker was killed.
installTaskStalenessWatch();
// Reads a region that leaves out a run waiting for its start time again when that run starts.
installStartTimeReads();
installTaskDashboardResync();

window.mediaUi.dashboardToggleSelectAll = dashboardToggleSelectAll;
window.mediaUi.dashboardRowToggle = dashboardRowToggle;
window.mediaUi.dashboardBulkStatus = dashboardBulkStatus;
window.mediaUi.dashboardBulkDelete = dashboardBulkDelete;

// Wire the preset combo subscribers.
getCombobox("column-builder-preset-combo")?.subscribe((value) => {
    void onModalPresetChange(value);
});
getCombobox("filter-builder-preset-combo")?.subscribe((value) => {
    void onFilterBuilderPresetSelectChange(value);
});
getCombobox("filter-builder-additional-files-combo")?.subscribe(onFilterBuilderAdditionalFilesChange);
getCombobox("style-builder-preset-combo")?.subscribe((value) => {
    void onStyleBuilderPresetSelectChange(value);
});
// A combobox is built at afterSwap, so it never shows empty while the swap settles. Settling
// puts the server's class back on an element with a matching id, so the settle pass marks it
// `.combo-initialized` again.
document.addEventListener("htmx:afterSwap", initComboboxAuto);
document.addEventListener("htmx:afterSettle", function () {
    if (document.querySelector("[data-combo]:not(.combo-initialized)")) {
        initComboboxAuto();
    }
    if (document.querySelector("[data-folder-picker]:not(.fp-initialized)")) {
        initFolderPickersAuto();
    }
    // A swapped-in folder field, such as the Libraries step's path mapping box.
    if (document.querySelector("[data-directory-picker]:not(.directory-picker-initialized)")) {
        initSettingsDirectoryPickers(/** @type {any} */ (window).__TAURI__);
    }
    initTokenFieldsAuto();
    initSettingsSuggestions();
    syncControlAffixUnits();
});

// Installed before anything can fire a request, so a stale CSRF token is renewed and an
// expired session reaches /login from any fetch() call site rather than from the ones that
// remembered to check. installHtmxCsrfRecovery() and the htmx:responseError hook in
// global-events.js cover an HTMX request.
//
// A request the page sends by itself carries a mark, so a page left open with nobody at it does
// not keep the web workers from their idle release. See app/page-sent-requests.
const personClock = installPageSentRequests(document);
installFetchGuard(recoverStaleCsrfRefusal, (args) => markFetch(personClock, args, window.location.origin, window.location.href));
installHtmxCsrfRecovery();
installCompactionRefusal();
// Every GET HTMX sends goes past the browser's cache, so tabs that load one page at once are
// answered together. See app/fresh-requests.
installHtmxFreshGets(document);
// A request that carries a selection of many files sends it as a JSON body. See app/htmx-json-body.
if (window.htmx) {
    installHtmxJsonBody(window.htmx);
}
// An answer that names many files carries them in its body, and its event's detail gets them. See
// app/htmx-json-body.
installHtmxTriggerBody(document);
initHtmxHooks();
// Route every hx-confirm through the styled dialog. A native confirm() is kept for a
// beforeunload page-leave guard alone.
initHtmxConfirm();
// A Check Again, Refresh, or Try Again button stays busy for a second at the least, so a check
// that answers at once still shows it ran. See app/recheck-button.
installRecheckButtons(document);
// The Options popover of a dialog footer, which is delegated handlers alone, so it is
// registered for every page that can open a file operation dialog.
installAfterOptions();
// The topbar system menu, holding sign out and the power actions. It is registered here
// rather than through the page registry, because the topbar is on every page.
initSystemMenu();
initTopbarPages();
// The title-tag dialog's wiring, which is delegated handlers alone, so it is registered for
// every page rather than through the page registry. The detail panel that opens it is on the
// Media Table and on the tree view alike.
initTitleTagPanel();
// The Edit Title dialog's wiring, registered for every page for the same reason. A Save the
// app accepted reloads the detail panel, whose media manager chip no event reaches.
initMetadataChoices({
    load: loadCtxDialog,
    close: dismissCtxDialog,
    refreshDetail: reloadDetailPanel,
});
// The Metadata Matches dialog, opened from the Edit submenus and the panel's Overview.
initMetadataMatches({load: loadCtxDialog, refreshDetail: reloadDetailPanel});
initTitleEditModal({refreshDetail: reloadDetailPanel});
// The Automatic title tag lane, refit whenever its room changes. Registered for every page
// for the same reason as the dialog wiring above.
initTitleTagFit();
initUnitNameFit();
// Help tooltips and the pinned help popover. Delegated handlers alone, so they cover every
// page and every element an HTMX swap brings in after this ran.
initTooltips();
document.addEventListener("DOMContentLoaded", () => {
    // The search field's placeholder goes first, because it needs nothing else, and an error in
    // a later step then cannot leave the field without its measure.
    initTopSearchPlaceholder();
    // This runs before initApp(), and this file is the only module that reads
    // `window.__TAURI__`. The layout's inline script reads it earlier, for the first paint.
    //
    // The handle is passed in rather than read where it is used, so every branch of the
    // desktop bridge is testable with a fake, the browser branch included, where the handle
    // is absent and every desktop action stays inert. It goes first because it adds the
    // `is-desktop-shell` class the desktop-only menu items are keyed on, and the page must
    // not paint them and then take them away.
    installDesktopShell(/** @type {any} */ (window).__TAURI__);
    // What opening a file does. It goes right after installDesktopShell(), because resolving
    // a rule's user-app choice needs to know whether this host has a shell to ask.
    void installOpeningRules();
    // The overlay that says the Server has gone, which the shell's watcher raises.
    installDesktopServer(/** @type {any} */ (window).__TAURI__);
    // Copy Files, Cut Files and Paste Files in a browser tab, which the shell's own clipboard
    // replaces in the desktop app.
    installTabClipboard(/** @type {any} */ (window).__TAURI__);
    initSettingsDirectoryPickers(/** @type {any} */ (window).__TAURI__);
    // The theme this page was served with, kept for the pages drawn while the database that
    // holds it cannot be read, such as Updating the Database.
    rememberTheme();

    initApp();
    // Opens Edit Tracks again when the tab was reloaded over unsaved edits.
    installEditTracksReload();
    initSettingsNavigation();
    initIconNames();
    followMovedSettings();
    initDeveloperSettings();
    runPageInit();

    // The Desktop settings page, when that is the page on screen. It runs after runPageInit()
    // because its markup is server-rendered like any other page's, and it is handed the same
    // handle for the same reason: this file is the only module that reads `window.__TAURI__`.
    installDesktopSettings(/** @type {any} */ (window).__TAURI__);
    // Your Apps on the same page, filled from the shell once it is known.
    installYourApps();
});
