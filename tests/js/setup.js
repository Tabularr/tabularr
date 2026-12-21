/**
 * Global test setup. Runs before every test file.
 *
 * Mocks the minimal browser environment that our JS modules expect:
 * - window.mediaUiBootstrap (control registry, bootstrap state)
 * - window.appState (central state object)
 * - document.body.dataset.page (page-init identity)
 */

import {clearUnmarkedTitles, unmarkedTitles} from "./support/native-titles.js";
import previewFormats from "../Fixtures/preview-formats.json";
import editedByFfmpeg from "../Fixtures/edited-by-ffmpeg.json";

// jsdom has no top layer or viewport hit testing.
HTMLElement.prototype.showPopover = function () {};
HTMLElement.prototype.hidePopover = function () {};
document.elementsFromPoint = () => [];

// Provide a minimal mediaUiBootstrap so control-registry and bootstrap
// modules don't crash.
window.mediaUiBootstrap = {
    // The lists the layout writes from PreviewableMedia::forBrowser(), which
    // PreviewableMediaTest holds equal to the server's.
    previewFormats,
    // The list the layout writes from VideoContainers::editedByFfmpeg(), which VideoContainersTest
    // holds equal to the server's.
    editedByFfmpeg,
    controlRegistry: [],
    controlGates: {},
    visibleColumnConfigs: [],
    columnSortKeys: {},
    columnPresets: [],
    filterPresets: [],
    conditionLabels: [],
    filterLookupData: { libraries: [], mediamanager_tags: [], mediamanager_custom_formats: [] },
    stylePresets: [],
    activeStylePresetIds: [],
    taskDefinitions: [],
    currentColumnPresetId: '',
    currentFilterPresetId: '__none__',
    mercureUrl: '',
    csrfToken: 'test-csrf',
    deferInitialTableFetch: false,
    showFilterChipsInPathBar: true,
    jumpKeepsFilterPreset: true,
    jumpKeepsSearch: false,
    jumpKeepsTempFilter: false,
    titleKeepsFilterPreset: false,
    titleKeepsTempFilter: false,
    tagsAllLibraries: true,
    illustrations: {},
    // What layout.php renders from MediaServerTypes::forBrowser() for today's catalog.
    mediaServers: [
        {type: 'plex', label: 'Plex', logo: 'plex', incrementalWalk: false},
        {type: 'jellyfin', label: 'Jellyfin', logo: 'jellyfin', incrementalWalk: true},
        {type: 'emby', label: 'Emby', logo: 'emby', incrementalWalk: true},
    ],
};

// Minimal appState. Individual test files can override as needed.
window.appState = {
    previewFormats,
    editedByFfmpeg,
    templateSearch: {column: '', filter: '', style: '', tag_set: ''},
    templateImportIds: {column: [], filter: [], style: [], tag_set: []},
    templateMultiSelect: {column: false, filter: false, style: false, tag_set: false},
    templateCategories: null,
    mercureUrl: null,
    liveUpdateDebugEnabled: false,
    debugHeaderPanelLoads: false,
    debugDisableMercure: false,
    columnBuilderColumns: [],
    visibleColumnConfigs: [],
    columnSortKeys: {},
    columnMetadata: [],
    columnBuilderGroups: [],
    columnPresets: [],
    currentColumnPresetId: '',
    filterPresets: [],
    currentFilterPresetId: '__none__',
    conditionLabels: [],
    filterBuilderCatalog: [],
    filterLookupData: { libraries: [], mediamanager_tags: [], mediamanager_custom_formats: [] },
    _filterDistinctValuesCache: {},
    _filterDistinctValuesFetching: new Set(),
    stylePresets: [],
    activeStylePresetIds: [],
    styleBuilderRules: [],
    styleBuilderDirty: false,
    styleBuilderDragIndex: null,
    styleBuilderView: 'default',
    styleBuilderCatalog: [],
    libraries: [],
    csrfToken: 'test-csrf',
    columnBuilderMode: 'create',
    columnBuilderDirty: false,
    columnBuilderDragIndex: null,
    columnBuilderView: 'default',
    filterBuilderRules: [],
    filterBuilderMode: 'create',
    filterBuilderDirty: false,
    filterBuilderView: 'default',
    selectedRowIds: new Set(),
    selectedFolderPaths: new Set(),
    selectedFileIdToPath: new Map(),
    folderCoverage: new Map(),
    folderCoverageKey: '',
    selectAllMatching: false,
    selectMode: false,
    lastCheckedRowId: null,
    _lastTopSearchRequestValue: null,
    _topSearchValueOnFocus: '',
    _autoOpenFirstRow: false,
    _pendingFileHighlight: null,
    _pathNavSkipNextBlur: false,
    _pageLoadStart: 0,
    _lastSidebarScanRefreshAt: 0,
    _lastTaskActivityRefreshAt: 0,
    _diag: {
        enabled: false,
        mercureOpenCount: 0,
        mercureMessageCount: 0,
        sidebarRefreshCount: 0,
        sidebarRefreshSkippedCount: 0,
        sidebarLastPayload: null,
        sidebarLastRefreshReason: '',
        sidebarLastRefreshAt: null,
    },
    _nextTableFetchReason: null,
    _historyReplaceNext: false,
    _tablePerfRequestSeq: 0,
    _tablePerfContext: null,
    _tablePerfHistory: [],
    activeDetailRowId: null,
    activeDetailTitleId: null,
    activeDetailRequestId: 0,
    activeDetailAbortController: null,
    folderLookupRequestSeq: 0,
    tableScopeLookupRequestSeq: 0,
    titleByPathCache: new Map(),
    _sidebarPollTimer: null,
    taskDefinitions: [],
    pinnedTaskKeys: [],
    pinnedTaskOrder: 'alphabetical',
    pickerTaskKey: null,
    pickerCategory: 'all',
    pickerFilter: '',
    pickerContextOverride: null,
    pickerFolderSelection: [],
    temporaryColumnWidths: {},
    deferInitialTableFetch: false,
    jumpKeepsFilterPreset: true,
    jumpKeepsSearch: false,
    jumpKeepsTempFilter: false,
    titleKeepsFilterPreset: false,
    titleKeepsTempFilter: false,
    tagsAllLibraries: true,
    showFilterChipsInPathBar: true,
    presetTemplates: { column: [], filter: [], style: [], tag_set: [] },
    columnTemplatesLoaded: false,
    filterTemplatesLoaded: false,
    styleTemplatesLoaded: false,
    tag_setTemplatesLoaded: false,
    _selectedTemplateId: { column: null, filter: null, style: null, tag_set: null },
    _columnBuilderStash: null,
    _filterBuilderStash: null,
    _styleBuilderStash: null,
    virtualScroll: {
        enabled: false,
        windowMode: false,
        isLoading: false,
        currentPage: 1,
        currentStartIndex: 0,
        totalRows: 0,
        loadedRows: 0,
        renderedRows: 0,
        rowHeight: 36,
        batchSize: 200,
        targetPage: null,
        lastScrollTop: 0,
        lastDirection: 'down',
        rafId: null,
        requestSeq: 0,
        windowStartPage: 0,
        windowEndPage: 0,
    },
};

// Minimal document.body for page-init
document.body.setAttribute('data-page', 'media-table');

// Polyfill Element.scrollIntoView, not implemented in jsdom, which throws
// "not a function" instead. Thrown from inside an event listener, jsdom reports
// it as an unhandled error and swallows it, so the test still passes while every
// line AFTER the scrollIntoView call (e.g. the focus() that a keyboard-nav test
// is actually asserting) silently never runs.
if (typeof Element !== 'undefined' && !Element.prototype.scrollIntoView) {
    Element.prototype.scrollIntoView = function () {};
}

// Polyfill CSS.escape, not implemented in jsdom.
if (typeof CSS === 'undefined' || !CSS.escape) {
    const escapeFn = function(value) {
        return String(value).replace(/([^\w-])/g, '\\$1');
    };
    if (typeof CSS === 'undefined') {
        globalThis.CSS = { escape: escapeFn };
    } else {
        CSS.escape = escapeFn;
    }
}

// Report a zero border-width wherever the border-style is none/hidden, the way
// every real browser does.
//
// jsdom 30 began resolving computed lengths to pixels (29 handed back the raw
// keyword). It resolves the initial `border-width: medium` through the
// FONT-SIZE keyword table, so an element with no border at all now reports
// `borderLeftWidth: "16px"`, medium-as-a-font-size, instead of the 3px that
// keyword means for a border, and regardless of the fact that `border-style:
// none` forces a used width of 0 in the first place.
//
// Under jsdom 29 the keyword fell out of `parseFloat("medium") || 0` as 0, so
// our measuring code got the right answer by accident. Under 30 it gets 16 per
// side, which quietly inflated every measured column and combobox width. A
// browser answers "0px" here; so does this.
const nativeGetComputedStyle = window.getComputedStyle.bind(window);

/**
 * @param {CSSStyleDeclaration} declaration
 * @param {string} side lowercase: top | right | bottom | left
 * @returns {boolean} whether that side's border is suppressed entirely
 */
function borderSideIsSuppressed(declaration, side) {
    const style = declaration.getPropertyValue(`border-${side}-style`);
    return style === 'none' || style === 'hidden';
}

window.getComputedStyle = function getComputedStyle(...args) {
    const declaration = nativeGetComputedStyle(...args);
    return new Proxy(declaration, {
        get(target, property) {
            if (typeof property === 'string') {
                const camel = /^border(Top|Right|Bottom|Left)Width$/.exec(property);
                if (camel && borderSideIsSuppressed(target, camel[1].toLowerCase())) {
                    return '0px';
                }
                if (property === 'getPropertyValue') {
                    return function getPropertyValue(name) {
                        const kebab = /^border-(top|right|bottom|left)-width$/.exec(String(name));
                        if (kebab && borderSideIsSuppressed(target, kebab[1])) {
                            return '0px';
                        }
                        return target.getPropertyValue(name);
                    };
                }
            }
            const value = Reflect.get(target, property, target);
            return typeof value === 'function' ? value.bind(target) : value;
        },
    });
};

// A test fails when its document ends with a native title that carries no value mark. Help is
// a data-tooltip, and a native title is only for a clipped value set through app/value-title,
// so a title a module built at run time from a fixture's server message is caught here, where
// the lint rule cannot read it. The titles are taken away once reported, so the next test of
// the file starts clean. tests/js/support/native-titles.js is the check.
afterEach(() => {
    const found = unmarkedTitles(document);
    if (found.length === 0) {
        return;
    }
    clearUnmarkedTitles(document);
    throw new Error(
        "The document ends with a native title outside a clipped value. Move help to a data-tooltip, "
        + "and set a clipped value's title through app/value-title:\n  " + found.join("\n  "),
    );
});
