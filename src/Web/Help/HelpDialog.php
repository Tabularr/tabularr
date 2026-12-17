<?php

declare(strict_types=1);

namespace App\Web\Help;

/**
 * Every dialog a help page can claim, by the id a page's `help` header names it with.
 *
 * Each dialog draws its help button through `ModalChrome::help()` with its case, or through
 * `modalHelpHtml()` in `app/modal-chrome` with its id for a dialog a script builds.
 * `HelpDialogCoverageTest` holds every dialog to one case and every case to one dialog.
 * `tools/export-site-names.php` writes the ids and titles into `site/data/app-names.json`.
 *
 * A dialog with nothing to choose may have no page, and `noPageReason()` says why.
 * `HelpDialogCoverageTest` holds every other dialog to a page that claims it.
 */
enum HelpDialog: string
{
    case AddToPlex = 'plex-provider-add';
    case AddTrigger = 'trigger-wizard';
    case ApiToken = 'api-token';
    case BulkRename = 'bulk-rename';
    case ColumnPresetBuilder = 'column-preset-builder';
    case Compare = 'compare';
    case ReorderFiles = 'reorder-files';
    case ChooseEpisodes = 'choose-episodes';
    case CompareEpisodes = 'compare-episodes';
    case CompareNfoFile = 'compare-nfo-file';
    case WrittenFile = 'written-file';
    case Connection = 'connection';
    case ConnectionPathMappings = 'connection-path-mappings';
    case CopyToFolder = 'copy-to-folder';
    case Delete = 'delete';
    case DeleteTag = 'delete-tag';
    case DirectoryPicker = 'directory-picker';
    case DismissTaskAlert = 'dismiss-task-alert';
    case DownloadBackup = 'backup-download';
    case DownloadSupportExport = 'support-download';
    case EditSubtitles = 'edit-subtitles';
    case EditTitle = 'edit-title';
    case EditTitleTags = 'title-tags';
    case EditTracks = 'track-editor';
    case ExportBundle = 'bundle-export';
    case ExportLibraryList = 'library-list-export';
    case ExportTagConfiguration = 'tag-export';
    case ExportTagSet = 'tag-set-export';
    case FilePreview = 'file-preview';
    case FilterPresetBuilder = 'filter-preset-builder';
    case History = 'history';
    case ImportBundle = 'bundle-import';
    case ImportReport = 'import-report';
    case ImportTagConfiguration = 'tag-import';
    case ImportTagSet = 'tag-set-import';
    case ImportTagSetFile = 'tag-set-file';
    case ImportTaskPreset = 'task-preset-import';
    case KeyboardShortcuts = 'keyboard-shortcuts';
    case Library = 'library';
    case LibraryPath = 'library-path';
    case LibraryStatsBreakdown = 'library-stats-breakdown';
    case LinkTag = 'tag-link';
    case LogViewer = 'log-viewer';
    case MediaLocation = 'media-location';
    case MergeTag = 'merge-tag';
    case MetadataChoices = 'metadata-choices';
    case MetadataMatches = 'metadata-matches';
    case MoveLibraryPath = 'move-library-path';
    case MoveToFolder = 'move-to-folder';
    case NewTaskPreset = 'task-preset-new';
    case NewTitleTag = 'title-tag-new';
    case NotificationDeliveries = 'notification-deliveries';
    case NotificationTarget = 'notification-target';
    case OpeningRule = 'opening-rule';
    case ReleaseInfo = 'release-info';
    case Rename = 'rename';
    case RenameInSonarr = 'rename-in-sonarr';
    case RestoreReport = 'restore-report';
    case RestoreWatchHistory = 'watch-history-restore';
    case RunTask = 'run-task';
    case PresetCollection = 'preset-collection';
    case SaveTaskPreset = 'task-preset-save';
    case SharePreset = 'preset-share';
    case SaveWatchHistory = 'watch-history-save';
    case Schedule = 'schedule';
    case SetEpisodeOrder = 'set-episode-order';
    case SetupLibrary = 'setup-library';
    case ServerShowsWrong = 'server-shows-wrong';
    case StylePresetBuilder = 'style-preset-builder';
    case TagAppearance = 'tag-appearance';
    case TagEditor = 'tag-editor';
    case TimelineAdjust = 'timeline-adjust';
    case TrimAtTheJoins = 'trim-at-the-joins';
    case ChooseItems = 'choose-items';
    case TagGroup = 'tag-group';
    case TagPolicy = 'tag-policy';
    case TagRule = 'tag-rule';
    case TagRulePreview = 'tag-rule-preview';
    case TagStarters = 'tag-starters';
    case TagSync = 'tag-sync';
    case TagSyncError = 'tag-sync-error';
    case TagSyncPreview = 'tag-sync-preview';
    case TagTitles = 'tag-titles';
    case TagWorkspace = 'tag-workspace';
    case TaskLog = 'task-log';
    case TaskMonitor = 'task-monitor';
    case TaskPreset = 'task-preset';
    case TitleTagsError = 'title-tags-error';
    case ToolOutput = 'tool-output';
    case TracksPresetBuilder = 'tracks-preset-builder';
    case TriggerActivity = 'trigger-activity';
    case TurnOnTabularrMetadataProvider = 'plex-provider-turn-on';
    case UnlinkTag = 'unlink-tag';
    case UploadFiles = 'file-upload';

    /** The kind a `help` topic names a dialog with, as in `dialog:library-path`. */
    public const string TOPIC_KIND = 'dialog';

    /** The topic the dialog's help button and F1 open, which a help page's header claims. */
    public function topic(): string
    {
        return self::TOPIC_KIND . ':' . $this->value;
    }

    /** Why this dialog needs no help page, for one with nothing to choose or fill in, or null. */
    public function noPageReason(): ?string
    {
        return match ($this) {
            self::ImportReport, self::RestoreReport => 'A report of what just happened, with one button that closes it.',
            self::KeyboardShortcuts => 'A list of the keys, with a link to the page that changes them.',
            self::LibraryStatsBreakdown => 'A table of counts, with nothing to choose.',
            self::TagSyncError, self::TitleTagsError => 'An error message, with one button that closes it.',
            self::TagTitles => 'A list of the titles a tag holds, with a link to them in the table.',
            default => null,
        };
    }

    /**
     * The title the dialog shows. A dialog whose title follows what it opens on, such as the
     * task monitor's task, is named by what it is.
     */
    public function title(): string
    {
        return match ($this) {
            self::AddToPlex => 'Add to Plex',
            self::AddTrigger => 'Add Trigger',
            self::ApiToken => 'New API Token',
            self::BulkRename => 'Bulk Rename',
            self::ColumnPresetBuilder => 'Column Preset Builder',
            self::PresetCollection => 'A Collection of Presets',
            self::SharePreset => 'Share a Preset',
            self::Compare => 'Compare',
            self::ReorderFiles => 'Reorder Files',
            self::ChooseEpisodes => 'Choose Episodes',
            self::CompareEpisodes => 'Compare Episodes',
            self::CompareNfoFile => 'Compare NFO File',
            self::WrittenFile => 'Written File',
            self::Connection => 'Add Connection',
            self::ConnectionPathMappings => 'Path Mappings',
            self::CopyToFolder => 'Copy to Folder…',
            self::Delete => 'Delete',
            self::DeleteTag => 'Delete Tag',
            self::DirectoryPicker => 'Choose a Folder',
            self::DismissTaskAlert => 'Dismiss Task Alert',
            self::DownloadBackup => 'Download Backup',
            self::DownloadSupportExport => 'Download Support Export',
            self::EditSubtitles => 'Edit Subtitles',
            self::EditTitle => 'Edit Title',
            self::EditTitleTags => 'Edit Title Tags',
            self::EditTracks => 'Edit Tracks',
            self::ExportBundle => 'Export Settings',
            self::ExportLibraryList => 'Export Library List',
            self::ExportTagConfiguration => 'Export Configuration',
            self::ExportTagSet => 'Export Tag Set',
            self::FilePreview => 'File Preview',
            self::FilterPresetBuilder => 'Filter Preset Builder',
            self::History => 'History',
            self::ImportBundle => 'Import Settings',
            self::ImportReport => 'Import Complete',
            self::ImportTagConfiguration => 'Import Configuration',
            self::ImportTagSet => 'Import Tag Set',
            self::ImportTagSetFile => 'Import from File',
            self::ImportTaskPreset => 'Import Preset',
            self::KeyboardShortcuts => 'Keyboard Shortcuts',
            self::Library => 'Add Library',
            self::LibraryPath => 'Add Library Path',
            self::LibraryStatsBreakdown => 'Library Statistics',
            self::LinkTag => 'Link to a Tag',
            self::LogViewer => 'Log Viewer',
            self::MediaLocation => 'Change Location for All Libraries',
            self::MergeTag => 'Merge Into Another Tag',
            self::MetadataChoices => 'Metadata Choices',
            self::MetadataMatches => 'Metadata Matches',
            self::MoveLibraryPath => 'Move to Library',
            self::MoveToFolder => 'Move to Folder…',
            self::NewTaskPreset => 'New Preset',
            self::NewTitleTag => 'New Tag',
            self::NotificationDeliveries => 'Deliveries',
            self::NotificationTarget => 'Add Target',
            self::OpeningRule => 'Edit Rule',
            self::ReleaseInfo => 'Release Info',
            self::Rename => 'Rename',
            self::RenameInSonarr => 'Rename in Sonarr',
            self::RestoreReport => 'Restore Complete',
            self::RestoreWatchHistory => 'Restore Watch History',
            self::RunTask => 'Run Task',
            self::SaveTaskPreset => 'Save as Preset',
            self::SaveWatchHistory => 'Save Watch History',
            self::Schedule => 'Add Schedule',
            self::SetupLibrary => 'Add Library',
            self::SetEpisodeOrder => 'Set Episode Order in Media Servers',
            self::ServerShowsWrong => 'Files a Media Server Shows Wrong',
            self::StylePresetBuilder => 'Style Preset Builder',
            self::TagAppearance => 'Set Appearance',
            self::TagEditor => 'Edit Tag',
            self::TagGroup => 'Edit Group',
            self::TagPolicy => 'New Safety Policy',
            self::TagRule => 'New Auto Tagging Rule',
            self::TagRulePreview => 'Rule Preview',
            self::TagStarters => 'Starter Rules',
            self::TagSync => 'Sync Settings',
            self::TagSyncError => 'Tag Sync',
            self::TagSyncPreview => 'Sync Preview',
            self::TagTitles => 'Tag Titles',
            self::TagWorkspace => 'Workspace',
            self::TaskLog => 'Task Log',
            self::TimelineAdjust => 'Adjust Cuts',
            self::TrimAtTheJoins => 'Trim at the Joins',
            self::ChooseItems => 'Keep Tracks and Choose Parts',
            self::TaskMonitor => 'Task Monitor',
            self::TaskPreset => 'Task Preset',
            self::TitleTagsError => 'Title Tags',
            self::ToolOutput => 'Tool Output',
            self::TracksPresetBuilder => 'Tracks Preset Builder',
            self::TriggerActivity => 'Activity',
            self::TurnOnTabularrMetadataProvider => 'Turn On Tabularr Metadata Provider',
            self::UnlinkTag => 'Unlink',
            self::UploadFiles => 'Upload Files',
        };
    }
}
