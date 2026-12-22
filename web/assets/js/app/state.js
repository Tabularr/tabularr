/**
 * The central `appState` object, which holds typed fields and no logic.
 *
 * This module owns the canonical object. It adopts an existing `window.appState` where one
 * is already set and otherwise builds it from the defaults below, then publishes it on
 * `window` so an inline handler and the debug console reach the same object every import
 * does.
 */

// Adopt a canonical appState that is already set, or fall back to the defaults below.
const _existing = window.appState;

const _fallback = {
    mercureUrl: null,
    columnBuilderColumns: [],
    visibleColumnConfigs: [],
    columnSortKeys: {},
    columnMetadata: [],
    columnBuilderGroups: [],
    /**
     * The extensions the preview renders, by family, as `App\Web\Presenters\PreviewableMedia`
     * states them on the page, so the preview offers what the server offers and holds no copy.
     *
     * @type {{image: string[], video: string[], audio: string[], text: string[]}}
     */
    previewFormats: {image: [], video: [], audio: [], text: []},
    /**
     * The containers Edit Tracks writes again whole with ffmpeg, as
     * `App\MediaProcessing\Formats\VideoContainers::editedByFfmpeg()` states them on the page. Such a
     * video needs a Default track of each kind it keeps.
     *
     * @type {string[]}
     */
    editedByFfmpeg: [],
    /**
     * What a video of the MP4 family cannot hold of a track edit, as
     * `App\MediaProcessing\Pipeline\Services\MovTrackLimits::forBrowser()` states it on the page:
     * the containers whose languages and flags are QuickTime's, the language tags a MOV holds, what
     * each tag it does not hold is called, what each flag a MOV cannot hold is called, the containers
     * of the MP4 family, what each flag none of them holds is called, and how a refusal names a file
     * of each container.
     *
     * @type {{containers: string[], held: string[], unheld: Object<string, string>, flags: Object<string, string>, family: string[], familyFlags: Object<string, string>, files: Object<string, string>}}
     */
    movTrackLimits: {containers: [], held: [], unheld: {}, flags: {}, family: [], familyFlags: {}, files: {}},
    /**
     * The metadata sources this install can reach, as the server states them in
     * App\Config\Registry\ProviderAvailability. The scan menus filter their
     * provider entries on it.
     *
     * It is stated rather than inferred. Reading it out of `columnBuilderGroups` reads a
     * filtered view of the same fact, which is empty until the column catalog arrives, so a
     * menu built before then offers no provider action and one built after offers them all.
     *
     * @type {string[]}
     */
    availableProviders: [],
    columnPresets: [],
    currentColumnPresetId: "",
    activeDetailRowId: null,
    activeDetailTitleId: null,
    libraries: [],
    csrfToken: "",
    /**
     * The saved default sort from Settings, which a column preset that sets no sort falls
     * back to when the user switches to it. Null until the page bootstrap arrives.
     *
     * @type {{sort: string, dir: "asc" | "desc"} | null}
     */
    defaultSort: null,
    columnBuilderMode: "create",
    columnBuilderDirty: false,
    columnBuilderDragIndex: null,
    columnBuilderView: "default",
    filterAutoApplyTimerId: null,
    filterPresets: [],
    filterBuilderRules: [],
    currentFilterPresetId: "",
    filterBuilderMode: "create",
    filterBuilderDirty: false,
    filterBuilderView: "default",
    conditionLabels: [],
    filterBuilderCatalog: [],
    filterLookupData: {libraries: [], title_tags: [], mediamanager_tags: [], mediamanager_custom_formats: []},
    // The style presets.
    stylePresets: [],
    activeStylePresetIds: [],
    styleBuilderRules: [],
    styleBuilderDirty: false,
    styleBuilderDragIndex: null,
    styleBuilderView: "default",
    styleBuilderCatalog: [],
    // The field-population hints, which are the empty-field markers in the builders. Each
    // "group.field" carries whether it has data, merged per group from the lazy
    // /ui/media/field-population endpoint. It lives for the page and persists nothing.
    // It is the only field-population state, and nothing here is hydrated from the page
    // payload, because none of it may cost anything at render time.
    /** @type {Record<string, boolean>} */
    fieldPopulation: {},
    /** @type {Set<string>} in-flight guard so concurrent rows don't double-fetch a group */
    _fieldPopulationFetching: new Set(),
    // The preset templates, which are the read-only presets the app ships.
    presetTemplates: {column: [], filter: [], style: [], tag_set: []},
    templateSearch: {column: "", filter: "", style: "", tag_set: ""},
    /** @type {Record<string, string[]>} */
    templateImportIds: {column: [], filter: [], style: [], tag_set: []},
    templateMultiSelect: {column: false, filter: false, style: false, tag_set: false},
    /** @type {boolean|null} */
    templateCategories: null,
    columnTemplatesLoaded: false,
    filterTemplatesLoaded: false,
    styleTemplatesLoaded: false,
    tag_setTemplatesLoaded: false,
    /** @type {Record<string, string|null>} */
    _selectedTemplateId: {column: null, filter: null, style: null, tag_set: null},
    /** @type {*|null} stashed builder rules before entering templates view */
    _columnBuilderStash: null,
    /** @type {*|null} */
    _filterBuilderStash: null,
    /** @type {*|null} */
    _styleBuilderStash: null,
    deferInitialTableFetch: false,
    jumpKeepsFilterPreset: true,
    jumpKeepsSearch: false,
    jumpKeepsTempFilter: false,
    titleKeepsFilterPreset: false,
    titleKeepsTempFilter: false,
    tagsAllLibraries: true,
    showFilterChipsInPathBar: true,
    temporaryColumnWidths: {},
    selectedRowIds: new Set(),
    /** @type {Set<string>} Fully-selected folder paths, normalized with no trailing slash. A folder is a unit, and descendants are resolved server-side at action time rather than expanded into selectedRowIds. */
    selectedFolderPaths: new Set(),
    /** @type {Map<number, string>} file id -> file path, recorded whenever a held file row is toggled. A folder's tri-state is derived from it for files the grid no longer holds. */
    selectedFileIdToPath: new Map(),
    /**
     * @type {Map<string, {whole: boolean, shown: Map<number, string>}>} What the server said of
     * each folder checked while the table was narrowed: whether the table shows every file it
     * holds, and otherwise the files of it the table shows, by id with their paths. A folder the
     * table does not show whole stands for those files. It holds the answers for the filters in
     * `folderCoverageKey` alone, and a change of filters drops them.
     */
    folderCoverage: new Map(),
    /** The filters `folderCoverage` was asked under, as their query string. */
    folderCoverageKey: "",
    /** True after the master checkbox's eager fetch of everything matching the filters. It lets the count readout show the filtered total the server knows without a summary round trip, and any single deselect clears it. */
    selectAllMatching: false,
    selectMode: false,
    lastCheckedRowId: null,
    _lastTopSearchRequestValue: null,
    _topSearchValueOnFocus: "",
    /** True while an edited top-search query is staged, which means the text changed and focus is still inside the search area, usually in its type filter, so the table search waits for focus to leave. */
    _topSearchCommitPending: false,
    /** @type {{filename: string, fullPath: string}|null} File to highlight after the next table load. */
    _pendingFileHighlight: null,
    _pathNavSkipNextBlur: false,
    _pageLoadStart: performance.now(),
    _lastSidebarScanRefreshAt: 0,
    _lastTaskActivityRefreshAt: 0,
    _taskActivityRefreshTrailingTimer: null,
    /** The wait until Active Now's next card shows or leaves, which task-activity-refresh keeps one of. */
    _activeNowChangeTimer: null,
    /** @type {string} The `data-task-next-change-ms` the pending wait was set from. */
    _activeNowChangeFor: "",
    _taskDashboardRegionRefreshTimer: null,
    /** True while a read of the task dashboard's regions waits for the dashboard's first answer to settle. */
    _taskDashboardReadAfterLoad: false,
    /** @type {number|null} Interval id for the active-card staleness sweep. */
    _taskStalenessTimer: null,
    _taskElapsedTimer: null,
    _diag: {
        enabled: false,
        mercureOpenCount: 0,
        mercureMessageCount: 0,
        sidebarRefreshCount: 0,
        sidebarRefreshSkippedCount: 0,
        sidebarLastPayload: null,
        sidebarLastRefreshReason: "",
        sidebarLastRefreshAt: null,
    },
    liveUpdateDebugEnabled: false,
    debugDisableMercure: false,
    debugHeaderPanelLoads: false,
    _nextTableFetchReason: null,
    /** The column the next table points out, which Add Column brought, or "". */
    flashColumnKey: "",
    _historyReplaceNext: false,
    _tablePerfRequestSeq: 0,
    _tablePerfContext: null,
    _tablePerfHistory: [],
    activeDetailRequestId: 0,
    activeDetailAbortController: null,
    folderLookupRequestSeq: 0,
    tableScopeLookupRequestSeq: 0,
    titleByPathCache: new Map(),
    _sidebarPollTimer: null,
    taskDefinitions: [],
    /** @type {string[]} The pinned task ids in display order. app/task-pins owns it. */
    pinnedTaskKeys: [],
    /** @type {"alphabetical" | "custom"} */
    pinnedTaskOrder: "alphabetical",
    pickerTaskKey: null,
    pickerCategory: "all",
    pickerFilter: "",
    /** @type {Array<{type:'file'|'folder', id?: number, path: string, name: string}>|null} */
    pickerContextOverride: null,
    /** @type {string[]} Folders chosen in the task-dashboard's folder-selection step (no media-table selection to fall back on). */
    pickerFolderSelection: [],
};

/** @type {typeof window.appState} */
export const appState = _existing || _fallback;

window.appState = appState;
