/** The shared barrel. It reexports everything from app/core, app/state and app/bootstrap. */
export {
    SHOW_ALL_FILTER_PRESET_ID,
    SIMPLE_COLUMN_PRESET_ID,
    UNSAVED_COLUMN_PRESET_ID,
    DETAIL_REQUEST_TIMEOUT_MS,
    VIRTUAL_SCROLL_MAX_CONTENT_PX,
    escapeHtml,
    formatSystemPresetLabel,
    extractErrorMessage,
    liveUpdateLog,
    headerPanelDebugLog,
    initDiagnosticsBridge,
} from "app/core";
export {appState} from "app/state";
export {parseBootstrap, saveRememberedState, syncColumnPresetsBootstrap, syncFilterPresetsBootstrap} from "app/bootstrap";
