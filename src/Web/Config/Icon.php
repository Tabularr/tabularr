<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;

/**
 * The single vocabulary for every icon that names a shared action, modal or status in the
 * web UI. There is one case per meaning, and this is the only place a FontAwesome glyph is
 * spelled out.
 *
 * A hand-typed class string at each call site ties no two drawings of the same action
 * together, so changing an icon means a repo-wide hunt and a missed site produces a second
 * glyph for one action rather than an error.
 *
 * `IconCatalogConsistencyTest` closes both directions. It regenerates
 * `web/assets/js/app/icons.js` from these cases and byte-compares it, so the JS copy cannot
 * drift from this one, and it fails on any raw occurrence of a glyph this catalog owns
 * anywhere in the scanned tree, so a new call site cannot re-type the literal.
 *
 * Keys are meanings and glyphs are rendering. Several cases share a glyph, and
 * {@see self::ViewLog} and {@see self::CopyFilename} are both `fa-file-lines`. They are
 * separate decisions, and one can move without dragging the other along. Never reuse a case
 * because its glyph matches. Add the case that says what the icon means.
 *
 * Icons that are data owned by another domain are not here:
 *
 *  - the file-extension to icon and color map in `App\Config\SettingsRegistry`, which is
 *    developer-curated per-extension taste, and the filename-column `i.fa-*` rules in
 *    `table.css` that style what it emits;
 *  - the per-task `#[Task] icon:` declarations under `App\Tasks`, because a task's icon is
 *    part of its stored identity and ships in job rows and the API;
 *  - `App\Core\Files\FileTypeService`'s category icons, because Core may not depend on
 *    the Web layer and those describe file types rather than actions.
 *
 * Each is excluded from the gate's scan for the reason above rather than overlooked.
 */
enum Icon: string
{
    /** The case value is the key in the generated JS map, so PHP and JS share one vocabulary. */

    // Tasks, monitoring and logs

    /** The tasks feature itself: sidebar nav, task-activity header, task-results dropdown. */
    case Tasks = 'tasks';

    /** An unknown or unregistered task where no task-owned icon is available. */
    case TaskFallback = 'task-fallback';

    /** A task invocation summarized outside the task picker. */
    case TaskActivity = 'task-activity';

    /** The per-file activity monitor: "Task Monitor", "Monitor", "Run & Monitor". */
    case TaskMonitor = 'task-monitor';

    /** The task log viewer, opened from a task row or a monitored file. */
    case ViewLog = 'view-log';

    /** Media history, the folder History action in the Media Table context menu. */
    case History = 'history';

    // Title Tags

    /** The title-tag feature: the settings nav, the tag catalog, the bulk edit dialogs. */
    case TitleTags = 'title-tags';

    // File operations

    /** Move files or a folder to another location. */
    case MoveTo = 'move-to';

    /** Rename many files at once through the bulk-rename dialog. */
    case BulkRename = 'bulk-rename';

    /** History's account of a file that was renamed in place. */
    case RenamedFile = 'renamed-file';

    /** Put a finished rename task's files back under their previous names. */
    case UndoRename = 'undo-rename';

    /** Unlock what a finished lock task locked in a media server. */
    case UndoLock = 'undo-lock';

    /** Read Detailed MediaInfo and Run Again, on a finished run whose files wait for their Detailed MediaInfo. */
    case ReadDetailedAndRetry = 'read-detailed-retry';

    /** The app's locks of a title's fields on a media server. */
    case MetadataLock = 'metadata-lock';

    // Clipboard

    /** Copy a file's name to the clipboard (with or without extension). */
    case CopyFilename = 'copy-filename';

    /** Copy the value of the clicked table cell. */
    case CopyCellValue = 'copy-cell-value';

    /** Copy a media row as a JSON object. */
    case CopyRowJson = 'copy-row-json';
    case CopyRowsText = 'copy-rows-text';

    /** Copy a row's title, its year, or its episode or track. */
    case CopyTitle = 'copy-title';

    /** Copy an album's or a track's MusicBrainz link. */
    case CopyExternalLink = 'copy-external-link';

    // Developer-facing views

    /** A file's internal mediainfo XML. */
    case InternalXml = 'internal-xml';

    /** The Developer settings page. */
    case DeveloperSettings = 'developer-settings';

    // Media identity

    /** A title, meaning a movie or a show, as an entity: the `title` column group and library counts. */
    case Title = 'title';

    /** The "movie" entity type, in search filters and a library's kind. */
    case MovieType = 'movie-type';

    /** A series entity in the global title search, and a series library's media type. */
    case SeriesType = 'series-type';

    /** An episode entity in the global title search. */
    case EpisodeType = 'episode-type';

    /** An artist entity in the global title search. */
    case ArtistType = 'artist-type';

    /** An album entity in the global title search. */
    case AlbumType = 'album-type';

    /** A music library media type. */
    case MusicLibraryType = 'music-library-type';

    /** A library whose paths hold more than one media type. */
    case MixedLibraryType = 'mixed-library-type';

    /** A library path of the media type Other, which holds media of no kind. */
    case OtherLibraryType = 'other-library-type';

    /** A disc number and its track range in album details. */
    case Disc = 'disc';

    /** A track entity in the global title search. */
    case TrackType = 'track-type';

    /** A person entity in the global title search. */
    case PersonType = 'person-type';

    /** A file in the global search. */
    case FileType = 'file-type';

    // Settings pages and recurring page features

    /** The Media Table settings page. */
    case MediaTablePage = 'media-table-page';

    /** The Libraries settings page. */
    case LibrariesPage = 'libraries-page';

    /** Every library at once, on the Libraries settings page. */
    case AllLibraries = 'all-libraries';

    /** The empty state of the Libraries settings page, shown while no library exists. */
    case NoLibraries = 'no-libraries';

    /** The Scanning settings page. */
    case ScanningPage = 'scanning-page';

    /** The Connections settings page. */
    case ConnectionsPage = 'connections-page';

    /** The Metadata settings page. */
    case MetadataPage = 'metadata-page';

    /** The File Naming settings page. */
    case FileNamingPage = 'file-naming-page';

    /** The Task Presets settings page. */
    case TaskPresetsPage = 'task-presets-page';

    /** The Script Tasks settings page. */
    case ScriptTasksPage = 'script-tasks-page';

    /** New Task Key on the Script Tasks page, which prints a key for a new script. */
    case NewTaskKey = 'new-task-key';

    /** The Schedules settings page. */
    case SchedulesPage = 'schedules-page';

    /** The System Schedules settings page. */
    case SystemSchedulesPage = 'system-schedules-page';

    /** The Triggers settings page. */
    case TriggersPage = 'triggers-page';

    /** The Notifications settings page. */
    case NotificationsPage = 'notifications-page';

    /** A notification target's Test button and its row's Send Test. */
    case SendTest = 'send-test';

    /** The Scanning page's Media Server Rescans section. */
    case MediaServerRescans = 'media-server-rescans';

    /** A trigger fired by a web request from any app, on its source tile in Add Trigger. */
    case CustomWebhookSource = 'custom-webhook-source';

    /** The trigger wizard's Add to Sonarr, Radarr, or Lidarr, which adds the trigger's webhook to the app itself. */
    case AddWebhookToApp = 'add-webhook-to-app';

    /** The address a connection opens at in a browser, beside it in the Connections table. */
    case ConnectionWebUrl = 'connection-web-url';

    /** A trigger fired by a command any app runs, on its source tile in Add Trigger. */
    case CustomCommandSource = 'custom-command-source';

    /** The Media Tools settings page. */
    case MediaToolsPage = 'media-tools-page';

    /** A viewer backed by a command-line media tool. */
    case ToolViewer = 'tool-viewer';

    /** The Database settings page. */
    case DatabasePage = 'database-page';

    /** The Backups settings page. */
    case BackupsPage = 'backups-page';

    /** The library lists written on Settings, Backups, each a list of every title and file. */
    case LibraryLists = 'library-lists';

    /** The Security settings page. */
    case SecurityPage = 'security-page';

    /** The Desktop settings page. */
    case DesktopPage = 'desktop-page';

    /** The desktop app's title bar, on the Desktop settings page. */
    case TitleBar = 'title-bar';

    /** Your Apps on the Desktop settings page: the programs a Default Apps rule can name. */
    case YourApps = 'your-apps';

    /** The Keyboard settings page. */
    case KeyboardPage = 'keyboard-page';

    /** Search input and search results. */
    case Search = 'search';

    /** A service connection or integration. */
    case Connection = 'connection';

    /** A time, age or recent-history value. */
    case Time = 'time';

    /** The outlined time mark used beside secondary metadata. */
    case TimeOutline = 'time-outline';

    /** A saved title-tag workspace. */
    case Workspace = 'workspace';

    /** A collection, version count or grouped view. */
    case GroupedItems = 'grouped-items';

    /** The Posters view of the Media page, which draws each title as a poster card. */
    case PostersView = 'posters-view';

    /** Showing or hiding a selector that picks several items for one action. */
    case BulkSelect = 'bulk-select';

    /** A rule or suggestion applied automatically. */
    case AutomaticRule = 'automatic-rule';

    /** Tags a person assigned by hand, heading their section of the title tag editor. */
    case ManualTags = 'manual-tags';

    /** A value the user cannot change here, such as a read-only setting or an app's tags on a title. */
    case Locked = 'locked';

    /** The column builder. */
    case BuilderColumns = 'builder-columns';

    /** The Columns menu over a comparison table in the media panel's sheet, apart from the column builder. */
    case ComparisonColumns = 'comparison-columns';

    /** The filter builder. */
    case BuilderFilter = 'builder-filter';

    /** A file the table's filter matches, in the status lane and in a folder's match total. */
    case FilterMatch = 'filter-match';

    /** The Also Show mode menu, which shows the files around a filter's matches. */
    case AdditionalFiles = 'additional-files';

    /** The toggle that shows or hides a dialog's side panel, as in the task monitor. */
    case SidePanel = 'side-panel';

    /** The menu of the files one task run produced or set aside for a file. */
    case RunFiles = 'run-files';

    /** A .plexmatch or NFO file a task run wrote, which the task monitor opens read only. */
    case WrittenFile = 'written-file';

    /** The style builder. */
    case BuilderStyle = 'builder-style';

    /** The button beside a date rule's value in the preset builders, which opens the date and time picker. */
    case DatePicker = 'date-picker';

    /** The button of a date field's calendar that shows the month before. */
    case PreviousMonth = 'previous-month';

    /** The button of a date field's calendar that shows the month after. */
    case NextMonth = 'next-month';

    /** A shipped preset template in any builder. */
    case BuilderTemplate = 'builder-template';

    /** The icon-color control in the style builder and tag editor. */
    case StyleColor = 'style-color';

    /** The empty icon choice in the style builder. */
    case StyleIcon = 'style-icon';

    /** The Show As control in the style builder. */
    case StyleDisplay = 'style-display';

    /** The icon-only control in the style builder. */
    case StyleIconOnly = 'style-icon-only';

    /** A saved library selection preset. */
    case LibraryPreset = 'library-preset';

    /** A library on the folder picker's Libraries level, whose check box checks every path it holds. */
    case FolderPickerLibrary = 'folder-picker-library';

    /** An unselected favorite control, drawn with an outline. */
    case Favorite = 'favorite';

    /** A selected favorite or favorites section. */
    case FavoriteSelected = 'favorite-selected';

    /** A track marked as the default. */
    case DefaultTrack = 'default-track';

    /** A commentary track. */
    case CommentaryTrack = 'commentary-track';

    /** Pin a column, tag or task in place. */
    case Pin = 'pin';

    /** Highlight a column of the media table. */
    case HighlightColumn = 'highlight-column';

    /** Take a column off the media table, which its preset keeps. */
    case RemoveColumn = 'remove-column';

    /** A column preset column that does not sort the table. */
    case ColumnSortNone = 'column-sort-none';

    /** A column preset column that sorts the table ascending. */
    case ColumnSortAsc = 'column-sort-asc';

    /** A column preset column that sorts the table descending. */
    case ColumnSortDesc = 'column-sort-desc';

    /** Music or audio content where the note is the subject. */
    case Music = 'music';

    /** A title tag as an entity. */
    case Tag = 'tag';

    /** Stored data or metadata. */
    case Database = 'database';

    /** Fallback for an unknown metadata-source group. */
    case SourceFallback = 'source-fallback';

    /** Archived content and backup retention. */
    case Archive = 'archive';

    /** The General metadata-source group. */
    case SourceGeneral = 'source-general';

    /** The Extra metadata-source group. */
    case SourceOther = 'source-other';

    /** More content exists than is currently shown. */
    case MoreContent = 'more-content';

    /** Security or safety as a feature. */
    case Security = 'security';

    /** The filename version tag. */
    case VersionTag = 'version-tag';

    // Track kinds
    //
    // These three are the one map of track kinds. ctx-dialog-edit-tracks.php,
    // track-editor-selector.js and the Tracks Preset Builder's menu all read them.

    /** A video track inside a container. */
    case TrackVideo = 'track-video';

    /** An audio track inside a container. */
    case TrackAudio = 'track-audio';

    /** A subtitle (text) track, and the subtitle controls in the preview player. */
    case TrackText = 'track-text';

    /** The title format of an Edit Tracks row, which writes its title from a template. */
    case TitleFormat = 'title-format';

    /** The language of the tracks selected in Edit Tracks, on its action bar. */
    case TrackLanguage = 'track-language';

    /** The title of the tracks selected in Edit Tracks, on its action bar. */
    case TrackTitle = 'track-title';

    /** The flags of the tracks selected in Edit Tracks, on its action bar. */
    case TrackProperties = 'track-properties';

    /** Takes back the removal of the tracks selected in Edit Tracks. */
    case RestoreTrack = 'restore-track';

    /** Empties a selection of several items, at the end of a bulk action bar. */
    case ClearSelection = 'clear-selection';

    /** Selects every row the media table holds, from its options menu. */
    case SelectAll = 'select-all';

    /** Selects the filter's matches among the rows an Also Show mode shows, from the same menu. */
    case SelectMatching = 'select-matching';

    /** Fits the right-clicked column to its content, from a column header's menu. */
    case FitColumn = 'fit-column';

    /** Fits every column of the media table to its content, from the table options menu. */
    case FitAllColumns = 'fit-all-columns';

    /** Moves the tracks selected in Edit Tracks within their type, on its action bar. */
    case TrackMove = 'track-move';

    /** Makes the selected tracks the first of their type. */
    case MoveFirst = 'move-first';

    /** Moves the selected tracks up one place within their type. */
    case MoveUp = 'move-up';

    /** Moves the selected tracks down one place within their type. */
    case MoveDown = 'move-down';

    /** Makes the selected tracks the last of their type. */
    case MoveLast = 'move-last';

    /** Trades the places of two selected tracks of one type. */
    case SwapPlaces = 'swap-places';

    /** A track's place among the tracks of its type, as in "2nd audio track". */
    case TrackPosition = 'track-position';

    /** A track's codec, as in "AAC 2.0 audio". */
    case TrackCodec = 'track-codec';

    /** The Custom Rules section of the Tracks Preset Builder. */
    case CustomRule = 'custom-rule';

    // Column-source groups (the filter / column / style builders)

    /** The `audio` source group, meaning audio track metadata rather than an audio file. */
    case SourceAudio = 'source-audio';

    /** The `text` source group, meaning subtitle track metadata. */
    case SourceText = 'source-text';

    // Player controls

    /** Audible volume, on the audio player's mute toggle. */
    case VolumeHigh = 'volume-high';

    // Task categories

    /** The audio task category in the task picker's sidebar. */
    case TaskCategoryAudio = 'task-category-audio';

    /** The "subtitles" task category in the task picker's sidebar. */
    case TaskCategorySubtitles = 'task-category-subtitles';

    /** The "manage" task category in the task picker's sidebar. */
    case TaskCategoryManage = 'task-category-manage';

    /** The "connections" task category in the task picker's sidebar. */
    case TaskCategoryConnections = 'task-category-connections';

    /** The "general" task category in the task picker's sidebar. */
    case TaskCategoryGeneral = 'task-category-general';

    /** The "check" task category in the task picker's sidebar. */
    case TaskCategoryCheck = 'task-category-check';

    /** The "convert" task category in the task picker's sidebar. */
    case TaskCategoryConvert = 'task-category-convert';

    /** The "edit" task category in the task picker's sidebar. */
    case TaskCategoryEdit = 'task-category-edit';

    /** The "find" task category in the task picker's sidebar. */
    case TaskCategoryFind = 'task-category-find';

    /** The "export" task category in the task picker's sidebar. */
    case TaskCategoryExport = 'task-category-export';

    /** The "fix" task category in the task picker's sidebar. */
    case TaskCategoryFix = 'task-category-fix';

    /** The "rename" task category in the task picker's sidebar. */
    case TaskCategoryRename = 'task-category-rename';

    /** The "report" task category in the task picker's sidebar. */
    case TaskCategoryReport = 'task-category-report';

    /** The "system" task category in the task picker's sidebar. */
    case TaskCategorySystem = 'task-category-system';

    /** The Metadata task category. */
    case TaskCategoryMetadata = 'task-category-metadata';

    // Status
    //
    // `toast.js` and `confirm.js` both read these for their variant icons.
    //
    // The app draws an error two ways, and the split is deliberate.
    //
    //  - Circles are the inline status family. A toast or a status strip picks from a
    //    matched set of `fa-circle-check`, `fa-circle-info`, `fa-circle-exclamation` and
    //    `fa-circle-question`, which reads as one row of siblings. Swapping the error
    //    member for a triangle puts an odd shape in the middle of that set.
    //  - The triangle is the standalone alert glyph, used where the icon is the whole
    //    signal rather than one of four: error panels, warning notes, failed badges.
    //    `docs/STYLE_GUIDELINES.md` fixes `failed` to `fa-triangle-exclamation` and says
    //    to keep the status-to-icon mapping stable.
    //
    // So {@see self::StatusError} and {@see self::ErrorAlert} are both an error and both
    // correct. They are separate cases so the shared glyph is not mistaken for an
    // accident. Pick by where the icon sits, not by what went wrong.

    /** An operation succeeded; a check that passed. */
    case StatusSuccess = 'status-success';

    /**
     * An error in a toast or an inline status strip, a member of the circle family.
     *
     * An error drawn as a standalone alert is {@see self::ErrorAlert}; see the note above
     * for why both exist.
     */
    case StatusError = 'status-error';

    /**
     * An error drawn as a standalone alert: modal status lines, empty-state panels, the
     * detail panel's load failure, the track editor's status bar.
     *
     * It is named for the register rather than a widget, because several of these sites are
     * one inline line rather than a panel. The inline status family's spelling is
     * {@see self::StatusError}.
     */
    case ErrorAlert = 'error-alert';

    /** Caution that is not a failure: field-help notes, stale leases, playback fallbacks. */
    case StatusWarning = 'status-warning';

    /** A file a task could not do its work on, apart from one that needed nothing and one that failed. */
    case StatusBlocked = 'status-blocked';

    /**
     * A file a task looked at and left as it was, because it needed nothing: a gray check, which
     * says the run is done with the file without the accent of a change made.
     */
    case StatusUnchanged = 'status-unchanged';

    /** A file a run left out, for a reason such as an earlier run having done it already. */
    case StatusSkipped = 'status-skipped';

    /** A file a run put off because another program was using it, which a retry can take. */
    case StatusDeferred = 'status-deferred';

    /** A task or job that ended in failure, in the `failed` and `errored` status vocabulary. */
    case StatusFailed = 'status-failed';

    /**
     * A task or job that finished without failing, covering `success`, `changed`,
     * `completed` and the "Mark Completed" control that sets them. It is the counterpart to
     * {@see self::StatusFailed}.
     *
     * It is a bare check rather than the circle of {@see self::StatusSuccess}, because this
     * is a badge in a row of badges rather than a member of the inline status family.
     */
    case StatusCompleted = 'status-completed';

    /**
     * A cross used as a value rather than a control: an invalid setting, a copy that
     * failed, the "Mark Failed" control.
     *
     * It differs from {@see self::StatusFailed}, which is the task-status vocabulary drawn
     * as an alert triangle. This is the negative mark and it never dismisses anything. The
     * cross-shaped controls are {@see self::Close}, {@see self::ActionCancel} and
     * {@see self::RemoveItem}.
     */
    case StatusNegative = 'status-negative';

    /** Neutral information: hints and notes. */
    case StatusInfo = 'status-info';

    /** A check that could not read what it looks at, so nobody knows whether its fault is there. */
    case StatusNotChecked = 'status-not-checked';

    /** The help of one control, a thin ring that {@see \App\Web\Presenters\HelpIcon} draws. */
    case ControlHelp = 'control-help';

    /** Mark a failed task run reviewed: the outlined circle check on its review button. */
    case ReviewMark = 'review-mark';

    /** A failed task run that is reviewed: the filled circle check on its badge and review button. */
    case Reviewed = 'reviewed';

    /** An instruction about the control beside it, which leads a `callout--guide`. */
    case Guide = 'guide';

    /** Help: the Settings, Help page, and the question-mark button that opens a help page. */
    case Help = 'help';

    /** The help panel's Open Full Page, which goes to the page it shows in the same tab. */
    case OpenFullPage = 'open-full-page';

    /** The button of the help panel that lists every help page. */
    case AllHelpPages = 'all-help-pages';

    /** Settings, About: the projects the app is built on and the third-party notices. */
    case AboutPage = 'about-page';

    /** The Licenses section of Settings, About, which lists the terms Tabularr and what it bundles are shared under. */
    case AboutLicenses = 'about-licenses';

    /** The project's website: the system menu's Website and the Online section of Settings, Help. */
    case Website = 'website';

    /** The system menu's Send Feedback, which opens the website's feedback form. */
    case Feedback = 'feedback';

    /** Start here on Settings, Help, and the API section's first group. */
    case HelpStartHere = 'help-start-here';

    /** The Getting started group of the help guides. */
    case HelpGettingStarted = 'help-getting-started';

    /** The Reference group of the help manual. */
    case HelpReference = 'help-reference';

    /** A quiet line that points to a guide in the help, such as the one below the Metadata Matches overview. */
    case HelpGuideLine = 'help-guide-line';

    /** The Status settings page, in the sidebar nav. */
    case StatusPage = 'status-page';

    /** The Events settings page, in the sidebar nav. */
    case EventsPage = 'events-page';

    /** The Logs settings page, in the sidebar nav. */
    case LogsPage = 'logs-page';

    /**
     * The health feature: the Settings, Status "Health" section heading and the library's
     * health-coverage chip. It is not a verdict, because the verdict icons stay with the
     * per-issue callouts and this one names the feature.
     */
    case Health = 'health';

    /** A confirm dialog asking a plain question, the `primary` variant. */
    case ConfirmPrompt = 'confirm-prompt';

    /** A confirm dialog for a destructive action, the `danger` variant. */
    case ConfirmDanger = 'confirm-danger';

    /** An entity whose type could not be determined. */
    case UnknownType = 'unknown-type';

    // Controls
    //
    // A check and a cross each carry several unrelated jobs, which is why neither is one
    // case. The cross in a modal header dismisses a surface, the cross on a filter chip
    // removes one entry from a list, and the cross next to "Must be between 1 and 9" is
    // not a control. Splitting them means a re-skin of one does not drag the other two
    // along.

    /** An affirmative button: Import, Apply, Create, and the transient "Copied!" state. */
    case ActionApply = 'action-apply';

    /** A negative button that abandons the dialog: Cancel, and a footer Close. */
    case ActionCancel = 'action-cancel';

    /** An action reported as having succeeded, in a status line or a directory check. */
    case ActionSucceeded = 'action-succeeded';

    /** The icon-only dismiss affordance on a modal header, a toast, or a preview strip. */
    case Close = 'close';

    /** Remove one entry from a list: a filter chip, a path mapping, a clear-filters control. */
    case RemoveItem = 'remove-item';

    /** The check mark marking the currently selected option in a combobox, multiselect or picker. */
    case SelectedCheck = 'selected-check';

    /** Copy something: the context menu's Copy family, Copy to…, Duplicate Preset. */
    case CopyAction = 'copy-action';

    /**
     * The outlined copy mark, on the media panel's copy slots and the task dashboard's
     * not-yet-built "Copy error" control.
     *
     * It is a separate case rather than an `extra` on {@see self::CopyAction}, because the
     * style family is part of an icon's identity. See {@see self::style()}.
     */
    case CopyOutline = 'copy-outline';

    /** Delete or trash something: Delete Preset, Move to Trash, remove a connection. */
    case DeleteItem = 'delete-item';

    /** Edit or rename something: Edit tag/rule/connection, Rename, Change Folders. */
    case EditItem = 'edit-item';

    /** Add or create an item in a collection. */
    case AddItem = 'add-item';

    /** Link a tag here to an app tag: Link an App Tag in the tag editor. */
    case LinkAppTag = 'link-app-tag';

    /** Unlink a tag here from an app tag, in the tag editor and on an app's tag rows. */
    case UnlinkAppTag = 'unlink-app-tag';

    /** Save settings, a schedule, a tag or a preset. */
    case Save = 'save';

    /** Reset a form or preset to its defaults. */
    case Reset = 'reset';

    /** Reset track edits to the state when the dialog opened. */
    case ResetChanges = 'reset-changes';

    /** Undo the latest track-editor change. */
    case Undo = 'undo';

    /** Skip backward in audio playback. */
    case SkipBack = 'skip-back';

    /**
     * Skip forward, as the timeline dialog's preview steps five seconds on. It is Skip Back's arrow
     * turned the other way, because the arrow that turns right means Run Again and Retry elsewhere.
     */
    case SkipForward = 'skip-forward';

    /** Import settings, files or a preset. */
    case Import = 'import';

    /** Upload files from the browser into a library folder. */
    case Upload = 'upload';

    /** Export settings, tags or a preset. */
    case Export = 'export';

    /** Download a file from the app. */
    case Download = 'download';

    /** The app's own updates: the Updates section of Settings → Status. */
    case AppUpdates = 'app-updates';

    // What a settings file leaves out, in the Export Settings dialog

    /** The sign-in account and API tokens. */
    case LeftOutAccount = 'left-out-account';

    /** Connection API keys. */
    case LeftOutApiKeys = 'left-out-api-keys';

    /** Notification target addresses. */
    case LeftOutAddresses = 'left-out-addresses';

    /** Folders and tool paths. */
    case LeftOutFolders = 'left-out-folders';

    /** Server settings. */
    case LeftOutServer = 'left-out-server';

    /** Sign-in and network rules. */
    case LeftOutRules = 'left-out-rules';

    /** Hub keys and data folders. */
    case LeftOutHub = 'left-out-hub';

    /** Settings changed only in config.json. */
    case LeftOutHandEdited = 'left-out-hand-edited';

    /** Migration markers and run history. */
    case LeftOutRunState = 'left-out-run-state';

    /** The library itself. */
    case LeftOutLibrary = 'left-out-library';

    /** Open the action menu for one row. */
    case MoreActions = 'more-actions';

    /** Navigate to the previous page, path or wizard step. */
    case Back = 'back';

    /** Navigate to the next page, path or wizard step. */
    case Forward = 'forward';

    /** Load the page again at the same address. */
    case Reload = 'reload';

    /** The settings feature itself in global navigation. */
    case Settings = 'settings';

    /** The arrow on a context-menu or combobox entry that opens a submenu. */
    case SubmenuArrow = 'submenu-arrow';

    /** The chevron after the name of a button that opens a menu under it, as each order's name in an Episode Matching card does. */
    case OpensMenu = 'opens-menu';

    /** The chevron that descends into a folder, on folder rows and the folder picker. */
    case ExpandFolder = 'expand-folder';

    /**
     * The chevron on a row that opens its own detail underneath, as the Events table does.
     *
     * It is its own case rather than a reuse of {@see SubmenuArrow} or
     * {@see ExpandFolder}, because this one neither opens a menu nor navigates anywhere.
     * The three sharing a glyph is a fact about FontAwesome rather than about what they
     * mean.
     */
    case ExpandRow = 'expand-row';

    /**
     * The chevron between the folders of a location read as crumbs, on the media panel's
     * detail band. It only separates two names; clicking it does nothing.
     */
    case PathSeparator = 'path-separator';

    /** The arrow that scrolls a sideways row back to its start, on the library band's shelf. */
    case ScrollBack = 'scroll-back';

    /** The arrow that scrolls a sideways row on toward its end, on the library band's shelf. */
    case ScrollNext = 'scroll-next';

    /** The chevron after the link on the Help page that opens a group's page of its pages. */
    case GroupPage = 'group-page';

    // History and time

    /**
     * Media or file history.
     *
     * It draws the same glyph as {@see self::History}, `fa-clock-rotate-left`, so the file
     * context menu and the folder context menu show one glyph for one feature.
     */
    case FileHistory = 'file-history';

    /** Recently used things: recent destination paths, the last-run settings banner. */
    case RecentItems = 'recent-items';

    /** Put a previous version back: the Restore control and the "Restored" event. */
    case RestoreVersion = 'restore-version';

    /** Compare two versions of one file: the Compare controls and the compare dialog. */
    case CompareVersions = 'compare-versions';

    /** The detail panel's Where They Differ, the fields its metadata sources disagree on. */
    case SourcesDiffer = 'sources-differ';

    /** The "Rolled back" fate in a file's history timeline. */
    case RolledBack = 'rolled-back';

    /** The "Missing" fate in a file's history timeline: a scan found the path gone from disk. */
    case MissingFromDisk = 'missing-from-disk';

    /** The "Live" badge on the version currently on disk, in a file's history timeline. */
    case LiveVersion = 'live-version';

    /** A file the library lists and the disk does not hold, in a file row's status lane. */
    case LaneMissing = 'lane-missing';

    /** A file that changed on disk after the scan, in a file row's status lane. */
    case LaneStale = 'lane-stale';

    /** A file on disk that the library does not hold yet, in a placeholder row's status lane. */
    case LaneAwaitingScan = 'lane-awaiting-scan';

    /** A file row whose task is queued and not yet running, in its status lane. */
    case LaneQueued = 'lane-queued';

    // Viewing and revealing

    /** Open or preview a file, and a tag rule's dry run. */
    case Preview = 'preview';

    /** Reveal something masked or collapsed: a token, a password, the revoked-keys list. */
    case RevealHidden = 'reveal-hidden';

    /** The paired "hide it again" state of {@see self::RevealHidden}. */
    case HideHidden = 'hide-hidden';

    /** Tags shown in the media detail panel. */
    case PanelTagShown = 'panel-tag-shown';

    /** Tags hidden in the media detail panel. */
    case PanelTagHidden = 'panel-tag-hidden';

    /** A kind chip of a Clean or Fix result whose rows show. */
    case DiffKindShown = 'diff-kind-shown';

    /** A kind chip of a Clean or Fix result whose rows are hidden. */
    case DiffKindHidden = 'diff-kind-hidden';

    /** Merge several saved presets into one. */
    case PresetMerge = 'preset-merge';

    /** Leave a saved preset out of the toolbar's menu. */
    case PresetHide = 'preset-hide';

    /** List a hidden preset in the toolbar's menu again. */
    case PresetShow = 'preset-show';

    /** Preview is impossible: the outlined crossed eye on a trashed file's disabled control. */
    case PreviewUnavailable = 'preview-unavailable';

    // The outlined preview-control pair. A task row's or history version's preview button
    // is drawn in the `fa-regular` family alongside {@see self::PreviewUnavailable}, and
    // which member it shows depends on how the preview modal will open the file. Playing
    // media gets the play circle and everything else the eye.
    // {@see self::previewControl()} is the one place that dispatch lives, and
    // `App\Web\Presenters\PreviewableMedia` answers only the capability question.

    /** The outlined preview control for a file the modal reads or views rather than plays. */
    case PreviewOutline = 'preview-outline';

    /** The outlined preview control for a file the modal plays, meaning video or audio. */
    case PlayOutline = 'play-outline';

    // Running things

    /** Start a task or a scheduled job: Run Task, Run, Run Now. */
    case RunTask = 'run-task';

    /** The Live choice of the Run Task panel's run mode, where the run changes files. */
    case RunLive = 'run-live';

    /**
     * A run that changes nothing: the Run Task panel's Dry Run, and the track preset
     * builder's Preview in editor, which runs a draft without saving it.
     */
    case RunDry = 'run-dry';

    /** The files and folders a task is about to run over, on the Run Task panel's target chip. */
    case RunTarget = 'run-target';

    /** Resume something that runs, such as audio playback or a suspended schedule. */
    case TransportPlay = 'transport-play';

    /** Suspend something that runs, the paired state of {@see self::TransportPlay}. */
    case TransportPause = 'transport-pause';

    /** Turn on every item a list shows, such as Enable All on the Auto Tagging rules. */
    case SwitchAllOn = 'switch-all-on';

    /** Turn off every item a list shows, the paired action of {@see self::SwitchAllOn}. */
    case SwitchAllOff = 'switch-all-off';

    // Folders

    /** Open a folder: the context menu's Open, a favorite, a history folder link. */
    case FolderOpen = 'folder-open';

    /** A folder row that is currently expanded. */
    case FolderExpanded = 'folder-expanded';

    /** Pick a folder from disk, from a Browse… control or a destination-picker group. */
    case BrowseFolder = 'browse-folder';

    /**
     * A folder's path as the subject of an action, in the file context menu's
     * Copy submenu.
     *
     * The folder context menu draws its identically labeled Folder Path with
     * {@see self::CopyAction}. The same words carry two icons in one menu system, which is
     * the unresolved split {@see self::FileHistory} also has, recorded rather than decided
     * because either answer changes pixels.
     */
    case FolderPath = 'folder-path';

    /** Point the indexed library at the folder that holds it now: Change Location. */
    case MediaLocation = 'media-location';

    /** A library path's Get Latest Data submenu, which reads one source again. */
    case GetLatestData = 'get-latest-data';

    /** A library path's Re-read MediaInfo, which reads every file from scratch. */
    case RereadMediaInfo = 'reread-mediainfo';

    /** A library path's Re-read Names, which reads the title of each folder and file name again. */
    case RereadNames = 'reread-names';

    /** Get Latest Data's NFO Files row. */
    case NfoFiles = 'nfo-files';

    /** Ask Connections to Rescan, which asks the media managers and media servers to look again. */
    case AskConnections = 'ask-connections';

    /** The Libraries menus' Advanced submenu, which holds the rare repairs. */
    case AdvancedActions = 'advanced-actions';

    // Options and scanning

    /** The General settings page, in the settings nav. */
    case SettingsGeneral = 'settings-general';

    /** The track editor, the Tracks item in the Edit submenu. */
    case EditTracks = 'edit-tracks';

    /** Filename-derived release facts, the Release Info item in the Edit submenu. */
    case ReleaseInfo = 'release-info';
    case MetadataChoices = 'metadata-choices';

    /** The title details panel, behind the icon after a title's name in the detail panel. */
    case TitleDetails = 'title-details';

    /** A title's other names, behind the icon after its name on the detail band. */
    case AlternateTitles = 'alternate-titles';
    case TitleCast = 'title-cast';

    /** The subtitle manager, the Subtitles item in the Edit submenu and the Edit Subtitles title. */
    case EditSubtitles = 'edit-subtitles';

    /** A subtitle track stored inside the video. */
    case SubtitleEmbedded = 'subtitle-embedded';

    /**
     * A subtitle file beside the video, in the chip where a track shows its number, in New
     * Subtitles and Edit Subtitles, and before a split part's own subtitle in Staged Files.
     */
    case SubtitleFile = 'subtitle-file';

    /** A subtitle whose cues are pictures rather than text, such as a PGS or VobSub subtitle. */
    case SubtitleImageBased = 'subtitle-image-based';

    /** A line the subtitle cleaner kept with a warning, which its step 2 diff flags. */
    case SubtitleDiffWarning = 'subtitle-diff-warning';

    /** A subtitle file dropped on the subtitle manager and not saved yet. */
    case SubtitleReceived = 'subtitle-received';

    /** List Existing Subtitles in the New Subtitles section of the Scanning settings page. */
    case ListExistingSubtitles = 'list-existing-subtitles';

    /** A Cover row whose gap the bridge closed, in the subtitle manager's diff. */
    case SubtitleBridged = 'subtitle-bridged';

    /** A subtitle file no video claims, which needs one before an action can use it. */
    case SubtitleUnmatched = 'subtitle-unmatched';

    /** The subtitle manager's Label action. */
    case SubtitleLabel = 'subtitle-label';

    /** The subtitle manager's Fix action. */
    case SubtitleFix = 'subtitle-fix';

    /** The subtitle manager's Spelling action, which shows each cue's image over its text. */
    case SubtitleSpelling = 'subtitle-spelling';

    /** A cue whose text the text corrections of a clean or a conversion repair. */
    case SubtitleCorrected = 'subtitle-corrected';

    /** The subtitle manager's Convert action, which changes the format of a subtitle. */
    case SubtitleConvert = 'subtitle-convert';

    /** The subtitle manager's Extract action. */
    case SubtitleExtract = 'subtitle-extract';

    /** The subtitle manager's Embed into the video action. */
    case SubtitleEmbed = 'subtitle-embed';

    /** A cue whose tags a conversion rewrote in the target format. */
    case SubtitleTagsConverted = 'subtitle-tags-converted';

    /** A cue a conversion left out, such as a comment no player shows. */
    case SubtitleCueDropped = 'subtitle-cue-dropped';

    /** A cue the cleaner kept for its line of dialogue after it removed the cue's ad line. */
    case SubtitleTrimmed = 'subtitle-trimmed';

    /** Move the video into the picked cue, where a burned-in line shows. */
    case SubtitleJumpToCue = 'subtitle-jump-to-cue';

    /** Open every row of a tree at once. */
    case ExpandAll = 'expand-all';

    /** Close every row of a tree at once. */
    case CollapseAll = 'collapse-all';

    /** The Table Options menu's Display submenu, the settings that change how the table looks. */
    case TableDisplay = 'table-display';

    /** Fold a side column to a rail at the edge. */
    case ColumnHide = 'column-hide';

    /** Open a side column folded to a rail. */
    case ColumnShow = 'column-show';

    /** The Performance section of Media Table settings. */
    case Performance = 'performance';

    /** The forced disposition of a media track. */
    case ForcedTrack = 'forced-track';

    /** A set of tunable options: the Table options menu, preset dropdowns, Default Run Options, the Details toggle. */
    case Options = 'options';

    /** Explore Library, which opens the library band's drawer of statistics. */
    case ExploreLibrary = 'explore-library';

    /** The Sources section of the library drawer, how far each connection covers the library. */
    case LibrarySources = 'library-sources';

    /** The Overview section of the library drawer, its growth and its leading formats. */
    case LibraryOverview = 'library-overview';

    /** Open a title in the media table, from a card about it. */
    case OpenInTable = 'open-in-table';

    /** A rating score beside its value. */
    case Rating = 'rating';

    /** A star of a rating that is not reached. */
    case RatingEmpty = 'rating-empty';

    /** A star of a rating that is half reached. */
    case RatingHalf = 'rating-half';

    /** The preset browser's view of large cards, each mostly the preset. */
    case PresetCardsExpanded = 'preset-cards-expanded';

    /** The preset browser's view of small cards. */
    case PresetCardsCompact = 'preset-cards-compact';

    /** The preset browser's view of one row a preset. */
    case PresetRows = 'preset-rows';

    /** Scan a library or a folder for new files. */
    case Rescan = 'rescan';

    /** Scan a library or folder and fill its missing metadata. */
    case ScanAndUpdate = 'scan-and-update';

    /** Scan every nested folder and fill its missing metadata. */
    case DeepScanAndUpdate = 'deep-scan-and-update';

    /** Work is in flight. It is always rendered spinning, alongside `fa-spin`. */
    case BusySpinner = 'busy-spinner';

    // Task-result file kinds

    /** A subtitle extracted from a container, listed among a task's produced files. */
    case ExtractedSubtitle = 'extracted-subtitle';

    // Metadata Matches

    /** Titles a metadata provider's matcher could not decide: the top bar link and the page. */
    case ReviewMatches = 'review-matches';

    /** The step of Metadata Matches that the overview suggests working on first. */
    case MatchesSuggested = 'matches-suggested';

    /**
     * A title of Title Matching that waits for a person to weigh its candidates, on No Match's
     * heading and on each of its titles that has candidates, and No Match of each area in the
     * Matches list, the page to start with there: a person with a check mark, because a
     * person decides these titles. It is not a magnifying glass, which means Search Match, and not a
     * crosshair, which looks like Suggested's arrow.
     */
    case MatchesToDecide = 'matches-to-decide';

    /** A title a provider has matched, on the heading of a Matched view and on each of its titles. */
    case MatchesMatched = 'matches-matched';

    /** A candidate's own Details toggle on Metadata Matches, which turns to point up while they are open. */
    case CandidateDetails = 'candidate-details';

    /** Compare Providers, the area of Metadata Matches that lists where TMDB and TheTVDB disagree. */
    case CompareProviders = 'compare-providers';

    /** A button that searches TMDB or TheTVDB for a title on the site itself. */
    case ProviderSiteSearch = 'provider-site-search';

    /** A button that opens the page of TMDB or TheTVDB for adding a title. */
    case ProviderSiteAdd = 'provider-site-add';

    /** A button that opens the page of TMDB or TheTVDB for editing a title's record. */
    case ProviderSiteEdit = 'provider-site-edit';

    /** The button between the two orders of Episodes' comparison picker, which swaps them. */
    case SwapOrders = 'swap-orders';

    /** A link or button that opens a page on another site in a new tab, such as TMDB from Metadata Matches. */
    case OpenOnSite = 'open-on-site';

    /** The episode order a series follows in a media server. */
    case EpisodeOrder = 'episode-order';

    /** The .plexmatch Files panel of an Episode Matching card, which writes .plexmatch files beside a series' episodes. */
    case EpisodePlexmatchFiles = 'episode-plexmatch-files';

    /** The Files on Disk panel of an Episode Matching card, and a file with no episode number on it, which a rename gives the order's numbers. */
    case EpisodeFilesOnDisk = 'episode-files-on-disk';

    /** A file of Reorder Files set to another episode than the one it is on, between its two columns. */
    case ReorderMoves = 'reorder-moves';

    /** A file of Reorder Files set to the episode it is on, between its two columns. */
    case ReorderStays = 'reorder-stays';

    /** Auto Match by Title in Reorder Files, which sets each file to the episode its file name gives. */
    case ReorderAutoMatch = 'reorder-auto-match';

    /** Confirm a candidate as the title's match on a metadata provider. */
    case MatchConfirm = 'match-confirm';

    /** Mark a title as not on a metadata provider. */
    case MatchNotOnProvider = 'match-not-on-provider';

    /** The metadata source order of a title field that does not follow Metadata Priority. */
    case MetadataFieldOrder = 'metadata-field-order';

    /** What the metadata providers are asked in and what Metadata Matches asks about. */
    case MetadataProviderSettings = 'metadata-provider-settings';

    /** Search a metadata provider again for a title's match. */
    case SearchMatch = 'search-match';

    /** This title's side and the provider's side of one match signal, read as a comparison. */
    case SignalSides = 'signal-sides';

    /** What one match signal's two sides scored. */
    case SignalScore = 'signal-score';

    // New Subtitles

    /** Subtitles nobody has marked as checked for sync: the top bar link and the page. */
    case NewSubtitles = 'new-subtitles';

    /** Mark a subtitle as checked for sync with its video. */
    case SubtitleMarkChecked = 'subtitle-mark-checked';

    /** Keep a subtitle's check on a video that changed, because it still fits the video. */
    case SubtitleStillInSync = 'subtitle-still-in-sync';

    /** Open Edit Subtitles on a subtitle of New Subtitles, to play it with its video. */
    case SubtitleReview = 'subtitle-review';

    /** Leave Edit Subtitles for the list of New Subtitles it was opened from. */
    case BackToNewSubtitles = 'back-to-new-subtitles';

    /** Take a subtitle off Waiting without checking it. */
    case SubtitleIgnore = 'subtitle-ignore';

    /** List an ignored subtitle on Waiting again. */
    case SubtitleStopIgnoring = 'subtitle-stop-ignoring';

    /** Open Edit Subtitles on Basic Sync with the speed a frame rate alert names. */
    case SubtitleBasicSync = 'subtitle-basic-sync';

    /** Ask a subtitle manager to delete a subtitle, blacklist it, and search for another: Delete and Blacklist. */
    case SubtitleBlacklist = 'subtitle-blacklist';

    /** Ask a subtitle manager to sync a subtitle with the sound of its video: Ask Bazarr to Sync. */
    case SubtitleAskSync = 'subtitle-ask-sync';

    /** What a check against the speech of the video found, on an alert of New Subtitles, and the buttons Check Against Audio and Sync to Audio. */
    case SubtitleSpeech = 'subtitle-speech';

    /** The waveform of a video's sound above the cues of the Edit step of Edit Subtitles, on Show Waveform. */
    case SubtitleWaveform = 'subtitle-waveform';

    /** Zooms a view in, such as the waveform of the Edit step, so it shows less time larger. */
    case ZoomIn = 'zoom-in';

    /** Zooms a view out, such as the waveform of the Edit step, so it shows more time smaller. */
    case ZoomOut = 'zoom-out';

    /** The search box's suggestion to scan the path a person typed. */
    case ScanThisPath = 'scan-this-path';

    /** A subtitle whose measures ask for no look, in the Alerts column. */
    case SubtitleNothingToSay = 'subtitle-nothing-to-say';

    /** A subtitle that Bazarr downloaded, in the Source column. */
    case SubtitleFromBazarr = 'subtitle-from-bazarr';

    /**
     * A subtitle whose subtitle manager's history Tabularr has not read yet, before the manager's
     * name in the Source column.
     */
    case SubtitleDownloadWaiting = 'subtitle-download-waiting';

    /** A subtitle that a library scan found, in the Source column. */
    case SubtitleFromScan = 'subtitle-from-scan';

    /** A subtitle that a person uploaded, in the Source column. */
    case SubtitleFromUpload = 'subtitle-from-upload';

    /** A subtitle extracted from a track inside its video, in the Source column. */
    case SubtitleFromExtraction = 'subtitle-from-extraction';

    /** A subtitle flagged for the deaf and hard of hearing, in the Flags column. */
    case HearingImpairedTrack = 'hearing-impaired-track';

    // Staged Files

    /** Files waiting for Accept or Reject: the top bar badge and the run menu. */
    case StagedFiles = 'staged-files';

    // The top bar

    /** The top bar's More Pages button, which holds the alerts that fold into it when the bar is short of room. */
    case MorePages = 'more-pages';

    /** A staged row's Outputs panel, which previews what Accept would install. */
    case StagedOutputs = 'staged-outputs';

    /** A staged row's Changes panel, which lists what differs from the original. */
    case StagedChanges = 'staged-changes';

    /** Accept a staged output, installing it over its original. */
    case StagedAccept = 'staged-accept';

    /** Reject a staged output, deleting it and keeping the original. */
    case StagedReject = 'staged-reject';

    /** A split into parts, on a staged row's tag and its timeline. */
    case StagedSplit = 'staged-split';

    /** Play a staged output or its original. */
    case StagedPlay = 'staged-play';

    /** Play the last seconds of a part, up to the cut that ends it. */
    case StagedPlayEnd = 'staged-play-end';

    /** A staged output its task was unsure of: the Needs a look pill, chip and reason. */
    case StagedNeedsLook = 'staged-needs-look';

    /** The adjustment a task offers on its staged output, such as Adjust Cuts on a split. */
    case StagedAdjust = 'staged-adjust';

    /** Go to Cut in the timeline dialog, which puts the playhead on the selected mark. */
    case TimelineGoToMark = 'timeline-go-to-mark';

    /** Move Cut Here in the timeline dialog, which puts the selected mark on the playhead. */
    case TimelineMoveMark = 'timeline-move-mark';

    /** Run Again with Other Options, which runs a staged output's task again for its file. */
    case StagedRunAgain = 'staged-run-again';

    /** An old value becoming a new one, in a size or a changed setting. */
    case ChangedTo = 'changed-to';

    /** A title tag link whose assignments go to its app and come back from it. */
    case TagLinkBothWays = 'tag-link-both-ways';

    /** A path on the server mapped to the root a client reaches it by, and its settings. */
    case PathMapping = 'path-mapping';

    /** The change from the order a media server shows a series in now to the new order, in Set Episode Order. */
    case OrderChange = 'order-change';

    /** A provider's record that names a record of the other provider, which does not name it back, on Unlinked Records. */
    case RecordLinkOneWay = 'record-link-one-way';

    /** Two providers' records that name each other, on Unlinked Records. */
    case RecordLinkBothWays = 'record-link-both-ways';

    /** A title tag link whose assignments go to its app and none come back. */
    case TagLinkPushes = 'tag-link-pushes';

    /** Something an output has that the original did not. */
    case AddedItem = 'added-item';

    // Subtitle preview

    /** Show a subtitle as the text its file holds. */
    case RawSubtitleText = 'raw-subtitle-text';

    /** Open a video in the full preview player. */
    case OpenInPlayer = 'open-in-player';

    /** The detail panel's Links chip, whose panel lists a title's external sites. */
    case ExternalLinks = 'external-links';

    /** Collapse a side column to a rail. */
    case CollapseColumn = 'collapse-column';

    /** Show a side column that is collapsed to a rail. */
    case ExpandColumn = 'expand-column';

    /** Collapse a side column at the left to a rail. */
    case CollapseLeftColumn = 'collapse-left-column';

    /** Show a side column at the left that is collapsed to a rail. */
    case ExpandLeftColumn = 'expand-left-column';

    /** Move Basic Sync's offset one step later. */
    case SyncOffsetLater = 'sync-offset-later';

    // App tag actions on the Title Tags page

    /** Import an app's tag now: a review row, or a tag a filter leaves out. */
    case ImportAppTag = 'import-app-tag';

    /** Bring back an app's tag that was unlinked or skipped. */
    case RestoreAppTag = 'restore-app-tag';

    // The guided setup

    /** The guided setup itself, in the settings sidebar and on the Media Table's Get Started. */
    case Setup = 'setup';

    /** The setup's Welcome, which opens it. */
    case SetupWelcome = 'setup-welcome';

    /** The setup's Summary, the checklist of every part. */
    case SetupSummary = 'setup-summary';

    /** A checklist line that is set in a way worth a look. */
    case SetupAttention = 'setup-attention';

    /** Setup's address check, which asks each media manager to send this app a test message. */
    case SetupAddressCheck = 'setup-address-check';

    /** Leave the setup for the page it was opened from. */
    case ExitSetup = 'exit-setup';

    /** Who Can Connect's This Computer Only, which answers a browser on this computer alone. */
    case ReachThisComputer = 'reach-this-computer';

    /** Who Can Connect's Local Network Only, which answers the devices on the home network. */
    case ReachLocalNetwork = 'reach-local-network';

    /** Who Can Connect's Anywhere, which answers a device on any network. */
    case ReachAnywhere = 'reach-anywhere';

    /** Library Access's Read Only, under which nothing changes a file in a library. */
    case LibraryReadOnly = 'library-read-only';

    /** Library Access's Read and Write, under which tasks may change the files in a library. */
    case LibraryReadWrite = 'library-read-write';

    /** Move to Library on a library path's menu, which moves the path to another library. */
    case MoveToLibrary = 'move-to-library';

    /** Tasks Outside Libraries' Refused, which keeps every task inside the libraries. */
    case OutsideLibrariesRefused = 'outside-libraries-refused';

    /** Tasks Outside Libraries' Allowed, which lets a task run on another folder. */
    case OutsideLibrariesAllowed = 'outside-libraries-allowed';

    /** A preset builder's Share..., which takes a preset to the preset website's form. */
    case SharePreset = 'share-preset';

    /** Update, which takes the newer version of a preset that came from the preset website. */
    case UpdatePreset = 'update-preset';

    /** What stays in the person's own browser and is never sent. */
    case StaysPrivate = 'stays-private';

    /** A collection of presets on the preset website. */
    case PresetCollection = 'preset-collection';

    /**
     * The bare FontAwesome glyph, with no style prefix.
     *
     * It is needed on its own wherever a glyph is stored or validated rather than
     * rendered. A job icon round-trips through the database as a bare token and is checked
     * against `^[\w-]+$`, which the space in {@see self::classes()} would fail.
     */
    public function glyph(): string
    {
        return match ($this) {
            self::Tasks             => 'fa-list-check',
            self::TaskFallback      => 'fa-bolt',
            self::TaskActivity      => 'fa-bolt',
            self::TaskMonitor       => 'fa-chart-line',
            self::ViewLog           => 'fa-file-lines',
            self::History           => 'fa-clock-rotate-left',
            self::TitleTags         => 'fa-tags',
            self::MoveTo            => 'fa-scissors',
            self::BulkRename        => 'fa-i-cursor',
            self::RenamedFile       => 'fa-i-cursor',
            self::UndoRename        => 'fa-rotate-left',
            self::UndoLock          => 'fa-rotate-left',
            self::ReadDetailedAndRetry => 'fa-file-waveform',
            self::MetadataLock      => 'fa-lock',
            self::Title             => 'fa-film',
            self::MovieType         => 'fa-film',
            self::SeriesType        => 'fa-tv',
            self::EpisodeType       => 'fa-list-ol',
            self::ArtistType        => 'fa-microphone',
            self::AlbumType         => 'fa-compact-disc',
            self::MusicLibraryType  => 'fa-compact-disc',
            self::MixedLibraryType  => 'fa-photo-film',
            self::OtherLibraryType  => 'fa-shapes',
            self::Disc              => 'fa-compact-disc',
            self::TrackType         => 'fa-music',
            self::PersonType        => 'fa-user',
            self::FileType          => 'fa-file-lines',
            self::MediaTablePage  => 'fa-table-list',
            self::LibrariesPage     => 'fa-book',
            self::AllLibraries      => 'fa-layer-group',
            self::NoLibraries       => 'fa-book-open',
            self::ScanningPage      => 'fa-binoculars',
            self::MetadataPage      => 'fa-id-card',
            self::ConnectionsPage   => 'fa-plug',
            self::FileNamingPage    => 'fa-file-signature',
            self::TaskPresetsPage   => 'fa-bookmark',
            self::ScriptTasksPage   => 'fa-scroll',
            self::NewTaskKey        => 'fa-hashtag',
            self::SchedulesPage     => 'fa-clock',
            self::SystemSchedulesPage => 'fa-calendar-check',
            self::TriggersPage      => 'fa-tower-broadcast',
            self::NotificationsPage => 'fa-bell',
            self::SendTest          => 'fa-paper-plane',
            self::MediaServerRescans => 'fa-satellite-dish',
            self::CustomWebhookSource => 'fa-globe',
            self::AddWebhookToApp   => 'fa-wand-magic-sparkles',
            self::ConnectionWebUrl  => 'fa-globe',
            self::CustomCommandSource => 'fa-terminal',
            self::MediaToolsPage    => 'fa-screwdriver-wrench',
            self::ToolViewer        => 'fa-terminal',
            self::DatabasePage      => 'fa-database',
            self::BackupsPage       => 'fa-box-archive',
            self::LibraryLists      => 'fa-table-list',
            self::SecurityPage      => 'fa-shield-halved',
            self::DesktopPage       => 'fa-window-maximize',
            self::TitleBar          => 'fa-window-restore',
            self::YourApps          => 'fa-table-cells-large',
            self::KeyboardPage      => 'fa-keyboard',
            self::Search            => 'fa-magnifying-glass',
            self::Connection        => 'fa-plug',
            self::Time              => 'fa-clock',
            self::TimeOutline       => 'fa-clock',
            self::Workspace         => 'fa-layer-group',
            self::GroupedItems      => 'fa-layer-group',
            self::PostersView        => 'fa-image',
            self::BulkSelect        => 'fa-square-check',
            self::AutomaticRule     => 'fa-wand-magic-sparkles',
            self::ManualTags        => 'fa-user-pen',
            self::Locked            => 'fa-lock',
            self::BuilderColumns    => 'fa-table-columns',
            self::ComparisonColumns => 'fa-table-columns',
            self::BuilderFilter     => 'fa-filter',
            self::FilterMatch       => 'fa-filter',
            self::AdditionalFiles     => 'fa-expand',
            self::SidePanel         => 'fa-table-columns',
            self::RunFiles          => 'fa-folder-open',
            self::WrittenFile       => 'fa-file-lines',
            self::BuilderStyle      => 'fa-paintbrush',
            self::DatePicker        => 'fa-calendar',
            self::PreviousMonth     => 'fa-chevron-left',
            self::NextMonth         => 'fa-chevron-right',
            self::BuilderTemplate   => 'fa-object-ungroup',
            self::StyleColor        => 'fa-fill-drip',
            self::StyleIcon         => 'fa-star',
            self::StyleDisplay      => 'fa-chart-simple',
            self::StyleIconOnly     => 'fa-text-slash',
            self::LibraryPreset     => 'fa-book',
            self::FolderPickerLibrary => 'fa-book',
            self::Favorite          => 'fa-star',
            self::FavoriteSelected  => 'fa-star',
            self::DefaultTrack      => 'fa-star',
            self::CommentaryTrack   => 'fa-comments',
            self::Pin               => 'fa-thumbtack',
            self::HighlightColumn   => 'fa-highlighter',
            self::RemoveColumn      => 'fa-eye-slash',
            self::ColumnSortNone    => 'fa-sort',
            self::ColumnSortAsc     => 'fa-sort-up',
            self::ColumnSortDesc    => 'fa-sort-down',
            self::Music             => 'fa-music',
            self::Tag               => 'fa-tag',
            self::Database          => 'fa-database',
            self::SourceFallback    => 'fa-database',
            self::Archive           => 'fa-box-archive',
            self::SourceGeneral     => 'fa-box-archive',
            self::SourceOther       => 'fa-ellipsis',
            self::MoreContent       => 'fa-ellipsis',
            self::Security          => 'fa-shield-halved',
            self::VersionTag        => 'fa-tag',
            self::TrackVideo        => 'fa-video',
            self::TrackAudio        => 'fa-volume-high',
            self::TrackText         => 'fa-closed-captioning',
            self::TitleFormat       => 'fa-wand-magic-sparkles',
            self::TrackLanguage     => 'fa-language',
            self::TrackTitle        => 'fa-heading',
            self::TrackProperties   => 'fa-star',
            self::RestoreTrack      => 'fa-trash-arrow-up',
            self::ClearSelection    => 'fa-xmark',
            self::SelectAll         => 'fa-check-double',
            self::SelectMatching    => 'fa-filter',
            self::FitColumn         => 'fa-arrows-left-right-to-line',
            self::FitAllColumns     => 'fa-text-width',
            self::TrackMove         => 'fa-arrow-up-wide-short',
            self::MoveFirst         => 'fa-angles-up',
            self::MoveUp            => 'fa-angle-up',
            self::MoveDown          => 'fa-angle-down',
            self::MoveLast          => 'fa-angles-down',
            self::SwapPlaces        => 'fa-arrows-up-down',
            self::TrackPosition     => 'fa-list-ol',
            self::TrackCodec        => 'fa-cube',
            self::CustomRule        => 'fa-code-branch',
            self::SourceAudio       => 'fa-volume-high',
            self::SourceText        => 'fa-closed-captioning',
            self::VolumeHigh        => 'fa-volume-high',

            self::TaskCategoryAudio     => 'fa-volume-high',
            self::TaskCategorySubtitles => 'fa-closed-captioning',
            self::TaskCategoryManage    => 'fa-folder-open',
            self::TaskCategoryConnections => 'fa-plug',
            self::TaskCategoryGeneral   => 'fa-bolt',
            self::TaskCategoryCheck     => 'fa-stethoscope',
            self::TaskCategoryConvert   => 'fa-repeat',
            self::TaskCategoryEdit      => 'fa-sliders',
            self::TaskCategoryExport    => 'fa-file-export',
            self::TaskCategoryFind      => 'fa-magnifying-glass',
            self::TaskCategoryFix       => 'fa-wrench',
            self::TaskCategoryRename    => 'fa-i-cursor',
            self::TaskCategoryReport    => 'fa-list-ul',
            self::TaskCategorySystem    => 'fa-toolbox',
            self::TaskCategoryMetadata  => 'fa-tags',

            self::StatusSuccess     => 'fa-circle-check',
            self::ReviewMark        => 'fa-circle-check',
            self::Reviewed          => 'fa-circle-check',
            self::StatusError       => 'fa-circle-exclamation',
            self::StatusInfo        => 'fa-circle-info',
            self::ControlHelp       => 'app-icon--control-help',
            self::Guide             => 'fa-hand-pointer',
            self::Help              => 'fa-circle-question',
            self::OpenFullPage      => 'fa-maximize',
            self::AllHelpPages      => 'fa-list-ul',
            self::AboutPage         => 'fa-hand-holding-heart',
            self::AboutLicenses     => 'fa-scale-balanced',
            self::Website           => 'fa-globe',
            self::Feedback          => 'fa-comment-dots',
            self::HelpStartHere     => 'fa-flag-checkered',
            self::HelpGettingStarted => 'fa-rocket',
            self::HelpReference     => 'fa-book-atlas',
            self::HelpGuideLine     => 'fa-book-open',
            self::StatusPage        => 'fa-circle-info',
            self::EventsPage        => 'fa-timeline',
            self::LogsPage          => 'fa-file-lines',
            self::ConfirmPrompt     => 'fa-circle-question',
            self::UnknownType       => 'fa-circle-question',
            self::StatusNotChecked  => 'fa-circle-question',

            self::Health            => 'fa-heart-pulse',

            self::ErrorAlert        => 'fa-triangle-exclamation',
            self::StatusWarning     => 'fa-triangle-exclamation',
            self::StatusBlocked     => 'fa-road-barrier',
            self::StatusUnchanged   => 'fa-check',
            self::StatusSkipped     => 'fa-forward',
            self::StatusDeferred    => 'fa-hourglass-half',
            self::StatusFailed      => 'fa-circle-xmark',
            self::ConfirmDanger     => 'fa-triangle-exclamation',

            self::ActionApply       => 'fa-check',
            self::ActionSucceeded   => 'fa-check',
            self::SelectedCheck      => 'fa-check',
            self::StatusCompleted   => 'fa-check',

            self::ActionCancel      => 'fa-xmark',
            self::Close             => 'fa-xmark',
            self::RemoveItem        => 'fa-xmark',
            self::StatusNegative    => 'fa-xmark',

            self::CopyAction        => 'fa-copy',
            self::CopyOutline       => 'fa-copy',
            self::DeleteItem        => 'fa-trash',
            self::EditItem          => 'fa-pen',
            self::AddItem           => 'fa-plus',
            self::LinkAppTag        => 'fa-link',
            self::UnlinkAppTag      => 'fa-link-slash',
            self::Save              => 'fa-floppy-disk',
            self::Reset             => 'fa-rotate-left',
            self::ResetChanges      => 'fa-clock-rotate-left',
            self::Undo              => 'fa-rotate-left',
            self::SkipBack          => 'fa-rotate-left',
            self::SkipForward       => 'fa-rotate-left',
            self::Import            => 'fa-file-import',
            self::Upload            => 'fa-upload',
            self::Export            => 'fa-file-export',
            self::Download          => 'fa-download',
            self::AppUpdates        => 'fa-cloud-arrow-down',
            self::LeftOutAccount    => 'fa-user-lock',
            self::LeftOutApiKeys    => 'fa-plug',
            self::LeftOutAddresses  => 'fa-bell',
            self::LeftOutFolders    => 'fa-folder-open',
            self::LeftOutServer     => 'fa-gauge',
            self::LeftOutRules      => 'fa-shield-halved',
            self::LeftOutHub        => 'fa-database',
            self::LeftOutHandEdited => 'fa-file-pen',
            self::LeftOutRunState   => 'fa-clock-rotate-left',
            self::LeftOutLibrary    => 'fa-film',
            self::MoreActions       => 'fa-ellipsis-vertical',
            self::Back              => 'fa-arrow-left',
            self::Forward           => 'fa-arrow-right',
            self::Reload            => 'fa-arrow-rotate-right',
            self::Settings          => 'fa-gear',
            self::SubmenuArrow      => 'fa-chevron-right',
            self::OpensMenu         => 'fa-angle-down',
            self::ExpandFolder      => 'fa-chevron-right',
            self::ExpandRow         => 'fa-chevron-right',
            self::PathSeparator     => 'fa-chevron-right',
            self::ScrollBack        => 'fa-chevron-left',
            self::ScrollNext        => 'fa-chevron-right',
            self::GroupPage         => 'fa-chevron-right',

            self::FileHistory       => 'fa-clock-rotate-left',
            self::RecentItems       => 'fa-clock-rotate-left',
            self::RestoreVersion    => 'fa-clock-rotate-left',
            self::CompareVersions   => 'fa-code-compare',
            self::SourcesDiffer     => 'fa-code-compare',
            self::RolledBack        => 'fa-clock-rotate-left',
            self::MissingFromDisk   => 'fa-file-circle-question',
            self::LaneMissing       => 'fa-file-circle-question',
            self::LaneStale         => 'fa-clock',
            self::LaneAwaitingScan  => 'fa-hourglass-half',
            self::LaneQueued        => 'fa-circle-notch',

            self::Preview           => 'fa-eye',
            self::RevealHidden      => 'fa-eye',
            self::PreviewOutline    => 'fa-eye',
            self::HideHidden        => 'fa-eye-slash',
            self::PanelTagShown     => 'fa-eye',
            self::PanelTagHidden    => 'fa-eye-slash',
            self::DiffKindShown     => 'fa-eye',
            self::DiffKindHidden    => 'fa-eye-slash',
            self::PresetMerge       => 'fa-object-group',
            self::PresetHide        => 'fa-eye-slash',
            self::PresetShow        => 'fa-eye',
            self::PreviewUnavailable => 'fa-eye-slash',

            self::RunTask           => 'fa-play',
            self::RunLive           => 'fa-bolt',
            self::RunDry            => 'fa-flask',
            self::RunTarget         => 'fa-bullseye',
            self::TransportPlay     => 'fa-play',
            self::TransportPause    => 'fa-pause',
            self::SwitchAllOn       => 'fa-circle-check',
            self::SwitchAllOff      => 'fa-circle-xmark',
            self::PlayOutline       => 'fa-circle-play',
            self::LiveVersion       => 'fa-circle-play',

            self::FolderOpen        => 'fa-folder-open',
            self::FolderExpanded    => 'fa-folder-open',
            self::BrowseFolder      => 'fa-folder-open',
            self::FolderPath        => 'fa-folder-open',
            self::MediaLocation     => 'fa-signs-post',
            self::GetLatestData => 'fa-cloud-arrow-down',
            self::RereadMediaInfo => 'fa-file-lines',
            self::RereadNames => 'fa-spell-check',
            self::NfoFiles        => 'fa-file-code',
            self::AskConnections => 'fa-satellite-dish',
            self::AdvancedActions   => 'fa-screwdriver-wrench',

            self::SettingsGeneral   => 'fa-sliders',
            self::EditTracks        => 'fa-sliders',
            self::ReleaseInfo       => 'fa-circle-info',
            self::MetadataChoices   => 'fa-signature',
            self::TitleDetails      => 'fa-circle-info',
            self::AlternateTitles   => 'fa-language',
            self::TitleCast         => 'fa-user',
            self::EditSubtitles     => 'fa-closed-captioning',
            self::SubtitleEmbedded  => 'fa-closed-captioning',
            self::SubtitleFile      => 'fa-file-lines',
            self::SubtitleImageBased => 'fa-image',
            self::SubtitleDiffWarning => 'fa-flag',
            self::SubtitleReceived  => 'fa-file-arrow-up',
            self::ListExistingSubtitles => 'fa-list-ul',
            self::SubtitleBridged   => 'fa-arrows-left-right-to-line',
            self::SubtitleUnmatched => 'fa-circle-question',
            self::SubtitleLabel => 'fa-language',
            self::SubtitleFix       => 'fa-wand-magic-sparkles',
            self::SubtitleExtract   => 'fa-file-export',
            self::SubtitleEmbed     => 'fa-file-import',
            self::SubtitleTagsConverted => 'fa-code',
            self::SubtitleCueDropped => 'fa-eye-slash',
            self::SubtitleTrimmed   => 'fa-scissors',
            self::SubtitleJumpToCue => 'fa-forward-step',
            self::ExpandAll         => 'fa-square-plus',
            self::CollapseAll       => 'fa-square-minus',
            self::TableDisplay      => 'fa-circle-half-stroke',
            self::ColumnHide        => 'fa-angles-right',
            self::ColumnShow        => 'fa-angles-left',
            self::Performance       => 'fa-gauge-high',
            self::ForcedTrack       => 'fa-bolt',
            self::Options           => 'fa-sliders',
            self::ExploreLibrary    => 'fa-chart-simple',
            self::LibrarySources    => 'fa-plug',
            self::LibraryOverview   => 'fa-gauge',
            self::OpenInTable       => 'fa-table-list',
            self::Rating            => 'fa-star',
            self::RatingEmpty       => 'fa-star',
            self::RatingHalf        => 'fa-star-half-stroke',
            self::PresetCardsExpanded => 'fa-table-cells-large',
            self::PresetCardsCompact => 'fa-grip',
            self::PresetRows        => 'fa-list-ul',
            self::Rescan            => 'fa-arrows-rotate',
            self::ScanAndUpdate     => 'fa-arrows-spin',
            self::DeepScanAndUpdate => 'fa-sitemap',
            self::BusySpinner       => 'fa-circle-notch',

            self::CopyFilename      => 'fa-file-lines',
            self::CopyCellValue     => 'fa-table-cells',
            self::CopyRowJson       => 'fa-code',
            self::CopyRowsText      => 'fa-table-list',
            self::CopyTitle         => 'fa-film',
            self::CopyExternalLink  => 'fa-link',
            self::InternalXml       => 'fa-code',
            self::DeveloperSettings => 'fa-code',
            self::ExtractedSubtitle => 'fa-file-lines',

            self::ReviewMatches     => 'fa-clipboard-question',
            self::CandidateDetails  => 'fa-angles-down',
            self::MatchesSuggested  => 'fa-location-arrow',
            self::MatchesToDecide   => 'fa-user-check',
            self::MatchesMatched    => 'fa-check',
            self::CompareProviders  => 'fa-code-compare',
            self::ProviderSiteSearch => 'fa-magnifying-glass',
            self::ProviderSiteAdd   => 'fa-plus',
            self::ProviderSiteEdit  => 'fa-pen',
            self::SwapOrders        => 'fa-right-left',
            self::SubtitleConvert   => 'fa-right-left',
            self::TagLinkBothWays   => 'fa-right-left',
            self::PathMapping       => 'fa-right-left',
            self::OrderChange       => 'fa-arrow-right',
            self::RecordLinkOneWay  => 'fa-arrow-right',
            self::RecordLinkBothWays => 'fa-right-left',
            self::OpenOnSite        => 'fa-up-right-from-square',
            self::MatchConfirm      => 'fa-check',
            self::MatchNotOnProvider => 'fa-link-slash',
            self::EpisodeOrder => 'fa-list-ol',
            self::EpisodePlexmatchFiles => 'fa-file-code',
            self::EpisodeFilesOnDisk => 'fa-i-cursor',
            self::ReorderMoves      => 'fa-arrow-right',
            self::ReorderStays      => 'fa-equals',
            self::ReorderAutoMatch  => 'fa-wand-magic-sparkles',
            self::MetadataFieldOrder => 'fa-arrow-down-1-9',
            self::MetadataProviderSettings => 'fa-language',
            self::SearchMatch       => 'fa-magnifying-glass-arrow-right',
            self::SignalSides       => 'fa-arrows-left-right',
            self::SignalScore       => 'fa-equals',

            self::NewSubtitles      => 'fa-closed-captioning',
            self::SubtitleMarkChecked => 'fa-check',
            self::SubtitleStillInSync => 'fa-check-double',
            self::SubtitleReview    => 'fa-closed-captioning',
            self::BackToNewSubtitles => 'fa-list-ul',
            self::SubtitleIgnore    => 'fa-eye-slash',
            self::SubtitleStopIgnoring => 'fa-rotate-left',
            self::SubtitleBasicSync => 'fa-gauge-high',
            self::SubtitleBlacklist => 'fa-thumbs-down',
            self::SubtitleAskSync   => 'fa-wave-square',
            self::SubtitleSpeech    => 'fa-wave-square',
            self::SubtitleSpelling  => 'fa-spell-check',
            self::SubtitleCorrected => 'fa-spell-check',
            self::SubtitleWaveform  => 'fa-wave-square',
            self::ZoomIn            => 'fa-magnifying-glass-plus',
            self::ZoomOut           => 'fa-magnifying-glass-minus',
            self::ScanThisPath      => 'fa-magnifying-glass-plus',
            self::SubtitleNothingToSay => 'fa-circle-check',
            self::SubtitleFromBazarr => 'fa-cloud-arrow-down',
            self::SubtitleDownloadWaiting => 'fa-hourglass-half',
            self::SubtitleFromScan  => 'fa-magnifying-glass',
            self::SubtitleFromUpload => 'fa-upload',
            self::SubtitleFromExtraction => 'fa-file-export',
            self::HearingImpairedTrack => 'fa-ear-listen',

            self::StagedFiles       => 'fa-box-open',
            self::MorePages         => 'fa-ellipsis',
            self::StagedOutputs     => 'fa-film',
            self::StagedChanges     => 'fa-list-check',
            self::StagedAccept      => 'fa-check',
            self::StagedReject      => 'fa-xmark',
            self::StagedSplit       => 'fa-scissors',
            self::StagedPlay        => 'fa-play',
            self::StagedPlayEnd     => 'fa-forward-step',
            self::StagedNeedsLook   => 'fa-glasses',
            self::StagedAdjust      => 'fa-sliders',
            self::TimelineGoToMark  => 'fa-location-crosshairs',
            self::TimelineMoveMark  => 'fa-arrows-to-circle',
            self::StagedRunAgain    => 'fa-repeat',
            self::ChangedTo         => 'fa-arrow-right',
            self::TagLinkPushes     => 'fa-arrow-right',
            self::AddedItem         => 'fa-plus',

            self::RawSubtitleText   => 'fa-file-code',
            self::OpenInPlayer      => 'fa-up-right-from-square',
            self::ExternalLinks     => 'fa-link',
            self::CollapseColumn    => 'fa-angles-right',
            self::ExpandColumn      => 'fa-angles-left',
            self::CollapseLeftColumn => 'fa-angles-left',
            self::ExpandLeftColumn  => 'fa-angles-right',
            self::SyncOffsetLater   => 'fa-plus',
            self::ImportAppTag      => 'fa-download',
            self::RestoreAppTag     => 'fa-rotate-left',
            self::Setup             => 'fa-wand-magic-sparkles',
            self::SetupWelcome      => 'fa-hand-sparkles',
            self::SetupSummary      => 'fa-list-check',
            self::SetupAttention    => 'fa-exclamation',
            self::SetupAddressCheck => 'fa-satellite-dish',
            self::ExitSetup         => 'fa-arrow-right-from-bracket',
            self::ReachThisComputer => 'fa-desktop',
            self::ReachLocalNetwork => 'fa-house-signal',
            self::ReachAnywhere     => 'fa-globe',
            self::LibraryReadOnly   => 'fa-lock',
            self::LibraryReadWrite  => 'fa-pen',
            self::MoveToLibrary     => 'fa-arrows-turn-right',
            self::OutsideLibrariesRefused => 'fa-circle-xmark',
            self::OutsideLibrariesAllowed => 'fa-folder-open',
            self::SharePreset       => 'fa-share-from-square',
            self::UpdatePreset      => 'fa-circle-up',
            self::StaysPrivate      => 'fa-lock',
            self::PresetCollection  => 'fa-layer-group',
        };
    }

    /**
     * The FontAwesome style family. It is part of an icon's identity rather than a
     * constant, because the app uses `fa-regular` in a few places, such as an outlined
     * square or a hollow copy. `app-icon` is an icon the free set has no glyph for, which
     * base.css draws as a mask in the current text color.
     */
    public function style(): string
    {
        return match ($this) {
            self::CopyOutline, self::PreviewUnavailable, self::Favorite, self::StyleIcon, self::TimeOutline,
            self::PreviewOutline, self::PlayOutline, self::ReviewMark, self::RatingEmpty, self::PostersView, self::SubtitleFile => 'fa-regular',
            self::ControlHelp                       => 'app-icon',
            default                                 => 'fa-solid',
        };
    }

    /**
     * The outlined preview control matching how the preview modal will open a file.
     *
     * The caller answers whether the file is playable, usually through
     * `App\Web\Presenters\PreviewableMedia::isPlayable()`. This method owns which glyph each
     * answer draws.
     */
    public static function previewControl(bool $playable): self
    {
        return $playable ? self::PlayOutline : self::PreviewOutline;
    }

    /** The full class string, ready for a `class` attribute. */
    public function classes(): string
    {
        $tone = $this->tone();

        $mirror = $this === self::SkipForward ? ' fa-flip-horizontal' : '';

        return $this->style() . ' ' . $this->glyph() . $mirror . ($tone === '' ? '' : ' ' . $tone);
    }

    /**
     * The class that gives an icon a color of its own wherever it is drawn, or an empty string for
     * an icon that takes the color of the text around it. The NFO Files icon takes the color the
     * media table gives an .nfo file, so the source of NFO files reads as that file on every page.
     */
    private function tone(): string
    {
        return $this === self::NfoFiles ? 'file-icon--nfo' : '';
    }

    /** The icon beside the words of New Subtitles' Source column, which says how a subtitle arrived. */
    public static function ofSubtitleSource(NewSubtitleSource $source): self
    {
        return match ($source) {
            NewSubtitleSource::Bazarr => self::SubtitleFromBazarr,
            NewSubtitleSource::Scan, NewSubtitleSource::Embedded => self::SubtitleFromScan,
            NewSubtitleSource::Upload => self::SubtitleFromUpload,
            NewSubtitleSource::Extraction => self::SubtitleFromExtraction,
            NewSubtitleSource::Task, NewSubtitleSource::Script => self::Tasks,
            NewSubtitleSource::Library => self::ListExistingSubtitles,
            NewSubtitleSource::Checked => self::SubtitleMarkChecked,
        };
    }

    /** What stands for a title with no poster, and for an album with no cover. */
    public static function ofNoPoster(bool $isAlbum): self
    {
        return $isAlbum ? self::AlbumType : self::Title;
    }

    /**
     * Ready-to-echo markup for a decorative icon.
     *
     * `$extra` is appended to the class list for a call site that also carries a layout or
     * theming class such as `button-icon` or `media-panel-icon`. Icons rendered this way
     * are always `aria-hidden`, because every one sits beside a visible label or inside a
     * control that carries its own accessible name.
     */
    public function html(string $extra = ''): string
    {
        $classes = $this->classes() . ($extra === '' ? '' : ' ' . $extra);

        return '<i class="' . $classes . '" aria-hidden="true"></i>';
    }
}
