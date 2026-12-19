<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Gives an event the handle its task took when the task catalog was renamed for room to grow, so
 * the Events page shows the events from before the rename under the source the new ones carry. An
 * event's message stays as it was written.
 */
final class R65TaskCatalogHandles implements RuntimeMigrationStep
{
    /** @var array<string, string> */
    public const array HANDLES = [
        'fix-ass-subtitle-playback'           => 'fix-ass-black-screen',
        'fix-incompatible-aac'                => 'fix-aac-5-1-channel-layout',
        'repair-unreadable-containers'        => 'repair-files-missing-audio-or-video',
        'convert-subtitles'                   => 'convert-subtitle-files',
        'title-folder-report'                 => 'find-renamed-title-folders',
        'sync-title-folder-name'              => 'rename-title-folders-to-match-media-manager',
        'sync-embedded-subtitles'             => 'retime-embedded-subtitles',
        'sync-subtitle-files'                 => 'retime-subtitle-files',
        'sync-plex-metadata'                  => 'get-latest-from-all-plex-libraries',
        'sync-jellyfin-metadata'              => 'get-latest-from-all-jellyfin-libraries',
        'sync-emby-metadata'                  => 'get-latest-from-all-emby-libraries',
        'sync-mediainfo'                      => 'read-missing-mediainfo',
        'sync-recent-changes'                 => 'get-recent-changes-from-managers-and-servers',
        'refresh-metadata-providers'          => 'get-recent-changes-from-metadata-providers',
        'update-media-manager-file-languages' => 'set-audio-languages-in-media-manager',
        'remove-non-english-audio'            => 'remove-audio-in-other-languages',
        'remove-non-english-subtitles'        => 'remove-subtitles-in-other-languages',
        'convert-ass-to-srt'                  => 'convert-embedded-ass-to-srt',
        'convert-vtt-to-srt'                  => 'convert-embedded-vtt-to-srt',
        'trim-subtitles-to-video-duration'    => 'trim-embedded-subtitles-to-video-duration',
        'clean-track-titles'                  => 'remove-words-from-track-titles',
        'strip-special-characters'            => 'replace-special-characters-in-filenames',
        'add-locking-tags'                    => 'add-release-group-tags',
        'add-to-media-manager'                => 'add-titles-back-to-media-manager',
        'lock-metadata-in-plex'               => 'lock-episode-titles-and-summaries-in-plex',
        'unlock-metadata-in-plex'             => 'unlock-episode-titles-and-summaries-in-plex',
        'set-episode-order'                   => 'set-episode-order-in-plex',
        'put-watch-history-back'              => 'restore-watch-history-after-renames',
        'restore-file'                        => 'restore-file-version',
        'create-support-export'               => 'export-support-database',
        'export-as-csv'                       => 'export-table-as-csv',
        'file-cleanup'                        => 'clean-up-tabularr-data',
        'list-library-files'                  => 'list-library-file-history',
        'export-artwork'                      => 'write-artwork-files',
        'find-trash-folders'                  => 'record-trash-drives',
        'clean-up-after-upgrades'             => 'clean-up-after-media-manager-upgrades',
        'split-multi-episode-file'            => 'split-multi-episode-files',
        'rename-subtitles'                    => 'rename-subtitle-files',
        'shorten-filenames'                   => 'shorten-long-filenames',
    ];

    public function targetVersion(): int
    {
        return 65;
    }

    public function describe(): string
    {
        return 'Renaming the sources of the events the renamed tasks wrote under their former handles';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->columnExists($main, 'events', 'source_tag')) {
            return Result::success('There is no event source to rename.', LogLevel::Debug)->withCategory($category);
        }
        $statement = $main->prepare('UPDATE "runtime"."events" SET source_tag = :new WHERE source_tag = :old');
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the event source rename: ' . $main->lastErrorMsg())->withCategory($category);
        }
        foreach (self::HANDLES as $old => $new) {
            $statement->reset();
            $statement->bindValue(':old', $old, SQLITE3_TEXT);
            $statement->bindValue(':new', $new, SQLITE3_TEXT);
            if ($statement->execute() === false) {
                $message = $main->lastErrorMsg();
                $statement->close();

                return Result::databaseFailure('Could not rename the event source ' . $old . ': ' . $message)->withCategory($category);
            }
        }
        $statement->close();

        return Result::success('Renamed the event sources of the renamed tasks.', LogLevel::Debug)->withCategory($category);
    }
}
