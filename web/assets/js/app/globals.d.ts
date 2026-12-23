/**
 * The global type augmentations for the media UI.
 *
 * These types mirror the PHP bootstrapping in App\\Web\\Views\\layout.php and the shape of
 * `appState` in app/state.js.
 */

// mediaUiBootstrap, which is the bootstrap payload the server pushes.

interface MediaUiBootstrapMercureEvents {
    TASK_PROGRESS: string;
    TASK_FILE_UPDATED: string;
    TASK_FILES_DISCOVERED: string;
    FILE_SCANNING: string;
    ROW_MUTATION: string;
    FILE_STATUS: string;
    LIBRARY_STATS_READY: string;
    TITLE_TAGS_CHANGED: string;
    MEM_SUMMARY: string;
}

interface MediaUiBootstrapMercureTopics {
    TASKS: string;
    MEM: string;
    TITLE_TAGS: string;
}

interface MediaUiBootstrapMercure {
    events: MediaUiBootstrapMercureEvents;
    topics: MediaUiBootstrapMercureTopics;
}

interface MediaUiBootstrap {
    csrfToken: string;
    mercureUrl: string;
    theme: string;
    showFilterChipsInPathBar: boolean;
    mercure: MediaUiBootstrapMercure;
    illustrations: Record<string, string[]>;
    /** Video-player runtime URLs, loaded on first preview open by app/player-runtime. */
    playerAssets: {styles: string[], scripts: string[], jassub?: Record<string, string>};
    /**
     * Player preferences, from WebRuntimeBootstrapper. layout.php emits all four,
     * but preview-modals re-seeds the object as `player || {}` before remembering a
     * choice, so a member is not guaranteed to be there.
     */
    player: {
        videoTranscode?: string;
        defaultVolume?: number;
        transcodeResolution?: string;
        bitmapSubtitleMode?: string;
    };
    jumpKeepsFilterPreset: boolean;
    jumpKeepsSearch: boolean;
    jumpKeepsTempFilter: boolean;
    titleKeepsFilterPreset: boolean;
    titleKeepsTempFilter: boolean;
    tagsAllLibraries: boolean;
    controlRegistry: Array<{ key: string, domId: string, queryParam: string, settingKey: string | null, scope: string, gate: string | null, multiValue: boolean, inShareableUrl: boolean, default: string }>;
    controlGates: Record<string, string>;
    /** The saved default sort, for a column preset that sets no sort. */
    defaultSort?: { sort: string, dir: string } | null;

    visibleColumnConfigs: Record<string, unknown>[];
    columnSortKeys: Record<string, string>;
    /** The built-in column presets' columns and names, by preset id. */
    builtInColumns?: Record<string, Array<{key: string; pinned?: boolean; enabled?: boolean; highlight?: boolean}>>;
    /** Whether the page opened on titles, which have a column preset of their own. */
    showsTitles?: boolean;
    builtInColumnPresets?: Record<string, string>;
    /** ProviderAvailability::sourceKeys(), which is what the scan menus may offer. */
    enabledProviders: string[];
    columnPresets: Record<string, unknown>[];
    currentColumnPresetId: string;
    filterPresets: Record<string, unknown>[];
    currentFilterPresetId: string;
    conditionLabels: Array<{group: string, label: string, multi_track: boolean, fields: Array<{field: string, label: string}>}>;
    filterLookupData: {
        libraries: unknown[];
        mediamanager_tags: unknown[];
        mediamanager_custom_formats: unknown[];
    };
    stylePresets: Record<string, unknown>[];
    activeStylePresetIds: string[];
    deferInitialTableFetch: boolean;
    taskDefinitions: Record<string, unknown>[];
    /** The pinned tasks in display order, from PinnedTaskService. */
    pinnedTasks?: { order: 'alphabetical' | 'custom'; task_keys: string[] };
    pendingFileHighlight: { filename: string; fullPath: string; dirPath: string; fileId?: number } | null;
    /** True when the URL named a title that no longer exists. */
    titleGone?: boolean;
}

// appState, which is the central state in the browser, mirrored from app/state.js.

export interface AppState {
    mercureUrl: string | null;
    columnBuilderColumns: Record<string, unknown>[];
    visibleColumnConfigs: Record<string, unknown>[];
    columnSortKeys: Record<string, string>;
    columnMetadata: Record<string, unknown>[];
    columnBuilderGroups: Record<string, unknown>[];
    /** mediaUiBootstrap.enabledProviders, mirrored. The server states it and nothing infers it. */
    availableProviders: string[];
    columnPresets: Record<string, unknown>[];
    currentColumnPresetId: string;
    activeDetailRowId: number | null;
    activeDetailTitleId: number | null;
    libraries: unknown[];
    csrfToken: string;
    /** mediaUiBootstrap.defaultSort, normalized. */
    defaultSort: { sort: string, dir: "asc" | "desc" } | null;
    columnBuilderMode: string;
    columnBuilderDirty: boolean;
    columnBuilderDragIndex: number | null;
    columnBuilderView: string;
    columnBuilderPreCreatePresetId: string | null;
    filterAutoApplyTimerId: number | null;
    filterPresets: Record<string, unknown>[];
    filterBuilderRules: Array<{ id: string, source: string, field: string, operator: string, values: string[], value?: string, enabled?: boolean, connector?: string }>;
    currentFilterPresetId: string;
    filterBuilderMode: string;
    filterBuilderDirty: boolean;
    filterBuilderView: string;
    filterBuilderPreCreatePresetId: string | null;
    conditionLabels: Array<{group: string, label: string, multi_track: boolean, fields: Array<{field: string, label: string}>}>;
    filterBuilderCatalog: Array<{ group: string, label: string, fields: Array<{ field: string, label: string, type?: string, value_type?: string, lookup_type?: string, operators?: string[], static_values?: string[] }> }>;
    stylePresets: Record<string, unknown>[];
    activeStylePresetIds: string[];
    styleBuilderRules: Array<{ id: string, source: string, field: string, operator: string, values: string[], enabled?: boolean, decoration: { icon: string, iconColor: string, borderColor: string, textColor: string, iconOnly: boolean } }>;
    styleBuilderDirty: boolean;
    styleBuilderDragIndex: number | null;
    styleBuilderView: string;
    styleBuilderPreCreatePresetId: string | null;
    styleBuilderCatalog: Array<{ group: string, label: string, fields: Array<{ field: string, label: string, type?: string, value_type?: string, operators?: string[] }> }>;
    // The preset templates, which are the read-only presets the app ships.
    presetTemplates: Record<string, Array<{ id: string, name: string, preset_type: string, config: any }>>;
    columnTemplatesLoaded: boolean;
    filterTemplatesLoaded: boolean;
    styleTemplatesLoaded: boolean;
    _selectedTemplateId: Record<string, string | null>;
    _columnBuilderStash: any;
    _filterBuilderStash: any;
    _styleBuilderStash: any;
    filterLookupData: {
        libraries: unknown[];
        mediamanager_tags: unknown[];
        mediamanager_custom_formats: unknown[];
    };
    _filterDistinctValuesCache: Record<string, { items: Array<{ value: string, label: string }>, overLimit: boolean }>;
    _filterDistinctValuesFetching: Set<string>;
    deferInitialTableFetch: boolean;
    temporaryColumnWidths: Record<string, string>;
    _lastPinnedKeys: string[];
    selectedRowIds: Set<number | string>;
    selectMode: boolean;
    lastCheckedRowId: number | string | null;
    _lastTopSearchRequestValue: string | null;
    _topSearchValueOnFocus: string;
    _topSearchCommitPending: boolean;
    _pendingFileHighlight: { filename: string; fullPath: string; dirPath: string; fileId?: number } | null;
    _pathNavSkipNextBlur: boolean;
    _pendingScanPath: string | null;
    _pendingScanError: { path: string; message: string } | null;
    _pageLoadStart: number;
    _lastSidebarScanRefreshAt: number;
    _lastTaskActivityRefreshAt: number;
    _taskActivityRefreshTrailingTimer: number | null;
    _lastDetailTaskLiveRefreshAt: number;
    _diag: Record<string, any>;
    liveUpdateDebugEnabled: boolean;
    debugDisableMercure: boolean;
    debugHeaderPanelLoads: boolean;
    _nextTableFetchReason: string | null;
    flashColumnKey: string;
    _historyReplaceNext: boolean;
    _tablePerfRequestSeq: number;
    _tablePerfContext: Record<string, any> | null;
    _tablePerfHistory: Record<string, any>[];
    _tablePerfTiming: Record<string, any>;
    _tableFetchStart: number;
    activeDetailRequestId: number;
    activeDetailAbortController: AbortController | null;
    folderLookupRequestSeq: number;
    tableScopeLookupRequestSeq: number;
    titleByPathCache: Map<string, unknown>;
    _sidebarPollTimer: number | null;
    taskDefinitions: Record<string, unknown>[];
    pinnedTaskKeys: string[];
    pinnedTaskOrder: 'alphabetical' | 'custom';
    pickerTaskKey: string | null;
    pickerCategory: string;
    pickerFilter: string;
    pickerContextOverride: { type: 'file' | 'folder'; id?: number; path: string; name: string }[] | null;
    showFilterChipsInPathBar?: boolean;
    jumpKeepsFilterPreset?: boolean;
    jumpKeepsSearch?: boolean;
    jumpKeepsTempFilter?: boolean;
    titleKeepsFilterPreset?: boolean;
    titleKeepsTempFilter?: boolean;
    tagsAllLibraries?: boolean;
    selectedFileIdToPath: Map<number, string>;
    selectedFolderPaths: Set<string>;
    selectAllMatching: boolean;
    fieldPopulation: Record<string, boolean>;
    _fieldPopulationFetching: Set<string>;
    _tableFetchAbortController: AbortController | undefined;
    pickerFolderSelection: string[];
}

// The augmentations to window, to the DOM and to the third-party types.

declare global {
    interface Window {
        mediaUiBootstrap: MediaUiBootstrap;
        appState: AppState;
        mediaUi: Record<string, unknown>;
        mediaUiLiveLogs: Array<{ ts: string; level: string; message: string; data: unknown }>;
        mediaUiDiagnostics: {
            getSnapshot(): Record<string, unknown>;
            getTablePerfRuns(): unknown[];
        };
        mediaUiTablePerf: Record<string, unknown>;
        BitmapSubtitleRendererFactory: {
            create(opts: Record<string, unknown>): Promise<{ destroy(): void }>;
        };
        htmx: {
            trigger(el: Element, event: string): void;
            find(el: Element, selector: string): Element[];
            ajax(method: string, url: string, opts: Record<string, unknown>): void;
            on(event: string, callback: (evt: unknown) => void): void;
            remove(el: Element): void;
            process(el: Element): void;
        };
        taskMonitorHandleRestore(event: { detail?: { successful?: boolean; xhr?: { responseText: string } } }, fileId: string | number): void;
        settleSettingsModalForm(event: Event, formId: string, modalId: string, messageId: string): boolean;
        /** The window a page can fill with a player, which only Edge and Chrome have, and only on a secure page. */
        documentPictureInPicture?: EventTarget & { readonly window: Window | null };
    }

    interface HTMLVideoElement {
        _sessionAbort: AbortController | null;
        _hlsStop: (() => void) | null;
        _shakaUi: { destroy(): void } | null;
        _shaka: { destroy(): void } | null;
        _jassub: JASSubModule | null;
        _bitmapSubRenderer: { destroy(): void; resize?(): void } | null;
        _activeBurnProfile: string | null;
        _bitmapRuntimeErrorMessage: string | null;
    }

    interface HTMLAudioElement {
        /** Teardown handle parked by app/audio-player so closePreviewModal can reach it. */
        _audioPlayer: { destroy(): void } | null;
    }

    interface HTMLInputElement {
        _fbAutocompleteRelayoutBound: boolean | undefined;
        _fbAutocompleteRelayoutCleanup: (() => void) | null;
    }

    interface HTMLElement {
        _escHandler: ((e: KeyboardEvent) => void) | null;
        _mediaFilterBound: boolean | undefined;
    }

    class JASSubModule {
        constructor(opts: Record<string, unknown>);

        static default: typeof JASSubModule;

        destroy(): Promise<void>;

        setTrack(track: unknown): void;

        free(): void;

        _canvas?: HTMLCanvasElement;
        ready: Promise<void>;
    }

    namespace shaka {
        namespace ui {
            class Overlay {
                constructor(player: unknown, video: HTMLVideoElement, container: HTMLElement);

                configure(opts: Record<string, unknown>): void;

                destroy(): void;
            }
        }

        class Player {
            constructor(video?: HTMLVideoElement);

            attach(video: HTMLVideoElement): Promise<void>;

            destroy(): Promise<void>;

            load(assetUri: string, startTime?: number, mimeType?: string): Promise<void>;

            configure(opts: Record<string, unknown>): void;

            getTracks(): unknown[];

            getTextTracks(): unknown[];

            selectTrack(track: unknown): void;

            selectTextTrack(track: unknown): void;

            addTextTrackAsync(url: string, lang: string, kind: string, mime: string, codec: string, label: string, forced: boolean): Promise<void>;

            unload(): Promise<void>;

            addEventListener(event: string, cb: (...args: unknown[]) => void): void;

            removeEventListener(event: string, cb: (...args: unknown[]) => void): void;

            retryStreaming(): void;
            getNetworkingEngine(): { registerResponseFilter(cb: (type: number, response: { uri?: string; data?: Uint8Array }) => void): void };
            getConfiguration(): Record<string, unknown>;
            getStats?(): Record<string, unknown>;
            seekRange(): { start: number; end: number };
        }

        namespace Player {
            function isBrowserSupported(): boolean;
            const version: string | undefined;
        }
        namespace polyfill {
            function installAll(): void;
        }
        namespace net {
            namespace NetworkingEngine {
                enum RequestType {
                    MANIFEST,
                    SEGMENT
                }
            }
        }
        namespace util {
            class Error extends globalThis.Error {
                code: number;
                severity: number;
                data: unknown[];
            }
            namespace Error {
                enum Severity {
                    CRITICAL
                }
                enum Category {
                    NETWORK
                }
            }
        }
    }
}

export {};
