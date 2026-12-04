/**
 * Smoke test for the window.mediaUi public-API bridge built by main.js.
 *
 * Mirrors: web/assets/js/app/main.js
 *
 * main.js is the ONLY module allowed to touch window.*. A bridge key bound to a
 * removed or renamed implementation is a silent runtime break that no import
 * error would ever surface. Importing main.js here both proves the whole
 * module graph resolves and that every advertised bridge entry is callable.
 */

import {describe, expect, it} from 'vitest';

// Importing main.js executes its top-level wiring (bridge assembly, page-init
// registrations, htmx hooks. All guard-clause based, so sparse jsdom is fine).
import 'app/main';

/**
 * Bridge keys the app relies on. Sampled across every section of the bridge rather than
 * exhaustively, so adding a new key doesn't break this test but removing a required one
 * does.
 *
 * The partials used to name most of these from an inline onclick. They name a data-action
 * now, and what still reaches the bridge is a module, the desktop shell, a console session
 * and the `data-modal-dismiss` attribute, which resolves its value here by name.
 */
const REQUIRED_FUNCTION_KEYS = [
    // Universal confirm + temp filter
    'confirmDialog', 'confirmAsk', 'setTempFilterRules', 'getTempFilterRules', 'clearTempFilter',
    // Edit tracks
    'submitEditTracks', 'openTrackPresetBuilder', 'closeTrackPresetBuilder',
    // Folder picker
    'createFolderPicker', 'getFolderPicker', 'getFolderPickerFromElement',
    // Presets + filters
    'submitFilters', 'goToPage', 'onColumnPresetChange', 'onFilterPresetChange',
    'togglePresetDropdown', 'closePresetDropdown', 'selectColumnPreset', 'selectFilterPreset', 'selectLibraryPreset',
    // Builders
    'openFilterBuilder', 'closeFilterBuilder', 'saveFilterPreset', 'applyFilterBuilderAsTempFilter',
    'openColumnBuilder', 'closeColumnBuilder', 'saveColumnPreset',
    'openStyleBuilder', 'closeStyleBuilder', 'saveStylePreset',
    'setBuilderView', 'toggleBuilderHamburger', 'closeBuilderHamburger',
    // Templates
    'enterTemplatesView', 'leaveTemplatesView', 'importSelectedTemplates', 'customizeSelectedTemplate',
    // Detail panel
    'openDetailForFile', 'closeDetailPanel',
    // Task picker
    'openTaskPicker', 'closeTaskPicker', 'openHistoryModal', 'closeHistoryModal',
    'launchPickerTask',
    // Context menus + path nav
    'dismissContextMenu', 'showContextMenu', 'showMixedContextMenu', 'dismissCtxDialog', 'ctxDialogBrowse',
    'pathNavBack', 'pathNavForward', 'pathNavUp',
    // Preview modals
    'openPreviewModal', 'openTrashPreviewModal', 'closePreviewModal',
    'openCliViewerModal', 'closeCliViewerModal',
    // Row selection + detail shell
    'clearSelection', 'getSelectionCount', 'getUnifiedSelection', 'getSelectedRowIds', 'toggleDetailShell',
    // Task monitor
    'initTaskMonitor', 'taskMonitorCloseModal', 'taskMonitorDestroyModal',
    'taskMonitorSetPage', 'taskMonitorSetPageSize',
    // Settings defaults + clipboard
    'previewDefaults', 'restoreDefaults', 'commitDefaults', 'updateResetButtonState', 'copyTextToClipboard',
    // Dashboard bulk
    'dashboardToggleSelectAll', 'dashboardRowToggle', 'dashboardBulkStatus', 'dashboardBulkDelete',
];

describe('window.mediaUi bridge', () => {
    it('exists after importing main.js', () => {
        expect(window.mediaUi).toBeTypeOf('object');
    });

    it.each(REQUIRED_FUNCTION_KEYS)('bridges "%s" to a function', (key) => {
        expect(window.mediaUi[key], `window.mediaUi.${key} must be a function`).toBeTypeOf('function');
    });

    it('exposes the debug channel API', () => {
        expect(window.mediaUi.debug).toBeTypeOf('object');
        for (const key of ['enable', 'disable', 'list', 'reset']) {
            expect(window.mediaUi.debug[key], `window.mediaUi.debug.${key}`).toBeTypeOf('function');
        }
    });

    /**
     * The bare aliases are gone, and nothing may put them back.
     *
     * Each existed because an inline `onclick` or `hx-on` in a partial named it without a
     * prefix, and an attribute can only reach a global. Those attributes are gone: a control
     * names a `data-action` and the module that owns the partial registers the behavior, so
     * an alias on `window` is a name with no caller. Keeping the assertion inverted is what
     * stops the next handler from reaching for one.
     */
    it('puts none of the retired inline-handler aliases back on window', () => {
        for (const key of ['dismissCtxDialog', 'ctxDialogBrowse', 'previewDefaults', 'restoreDefaults',
            'commitDefaults', 'updateResetButtonState', 'updateSaveButtonState', 'copyTextToClipboard',
            'historyHandleRestore', 'settleSettingsModalForm', 'taskMonitorHandleRestore']) {
            expect(window[key], `window.${key} has no caller; register a data-action instead`).toBeUndefined();
        }
    });
});
