<?php

declare(strict_types=1);

namespace App\Web\Help;

use App\Core\Notices\NoticeKind;

/**
 * Every tip a page or a dialog can show and a person can hide for good, each the one spelling of
 * its key after `help.`.
 *
 * A tip is a callout that teaches how to use what is beside it, and its X stores the version the
 * person saw as the dismissal's fingerprint. Raising a case's version shows the rewritten tip again
 * to everyone who hid the old one. Every case is rendered by at least one view, which HelpTipTest
 * enforces. See docs/HEALTH.md "Notices".
 */
enum HelpTip: string
{
    /** How Scan, Scan & Update and Deep Scan & Update differ, on Settings → Libraries. */
    case LibraryScanKinds = 'libraries.scan-kinds';

    /** How the chips of Edit Tracks' selector strip add up and narrow each other. */
    case EditTracksSelector = 'edit-tracks.selector';

    /** How to select a subtitle for an action in Edit Subtitles. */
    case SubtitlesSelect = 'subtitles.select';

    /** How to select several rows in Edit Subtitles' Upload step. */
    case SubtitlesUploadSelect = 'subtitles.upload-select';

    /** How to move the box that covers burned-in subtitles in Edit Subtitles. */
    case SubtitlesCoverBox = 'subtitles.cover-box';

    /** How to play a cue and compare it in Fix Subtitles. */
    case SubtitlesFixCues = 'subtitles.fix-cues';

    /** How the arrow keys change a cue's start and end in Edit Cues. */
    case SubtitlesEditTimes = 'subtitles.edit-times';

    /** How AND and OR group the conditions of the Filter Preset Builder. */
    case FilterBuilderGroups = 'filter-builder.groups';

    /** Where a custom rule of the Tracks Preset Builder runs. */
    case TrackPresetCustomRules = 'track-presets.custom-rules';

    /** How to use a token of Bulk Rename's token builder. */
    case BulkRenameTokens = 'bulk-rename.tokens';

    /** Which button opens the help of a dialog and of a page, on the Help page. */
    case HelpPageButtons = 'help-page.buttons';

    /** How to start a task from Sonarr, Radarr, or another app, on Settings → Tasks. */
    case TasksTriggers = 'tasks.triggers';

    /** That an order's name in an Episode Matching card shows what the order would do, before the card's season table on Metadata Matches. */
    case EpisodeOrderNames = 'review-matches.order-names';

    /** That schedules run only while someone is signed in to Windows, above the schedule lists of the Desktop install. */
    case SchedulesDesktopSignedIn = 'schedules.desktop-signed-in';

    /** Why the trash folder belongs on the drive of the files it holds, on Settings → Trash. */
    case TrashFolderDrive = 'trash.folder-drive';

    /** Where the external tools come from on a platform without private copies, on Settings → Media Tools. */
    case ToolsPlatformCopies = 'tools.platform-copies';

    /** Where the files of Export Library List go and where its run shows, in that dialog on Settings → Backups. */
    case BackupsLibraryListFiles = 'backups.library-list-files';

    /** That access to other people's watch history is asked for one run and forgotten, in Save Watch History. */
    case BackupsWatchHistoryAccess = 'backups.watch-history-access';

    /** The key its dismissal is stored under in `notices`, which the X of the tip posts. */
    public function noticeKey(): string
    {
        return NoticeKind::Help->storedKey($this->value);
    }

    /** The text a dismissal stores, compared with the stored fingerprint. */
    public function version(): string
    {
        return match ($this) {
            self::LibraryScanKinds => '1',
            self::EditTracksSelector,
            self::SubtitlesSelect,
            self::SubtitlesUploadSelect,
            self::SubtitlesCoverBox,
            self::SubtitlesFixCues,
            self::SubtitlesEditTimes,
            self::FilterBuilderGroups,
            self::TrackPresetCustomRules,
            self::BulkRenameTokens,
            self::HelpPageButtons,
            self::TasksTriggers,
            self::EpisodeOrderNames,
            self::SchedulesDesktopSignedIn,
            self::TrashFolderDrive,
            self::ToolsPlatformCopies,
            self::BackupsLibraryListFiles,
            self::BackupsWatchHistoryAccess => '1',
        };
    }
}
