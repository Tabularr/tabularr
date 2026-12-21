<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Artwork\TitleAgeRepository;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\OwedTrashRecords;
use App\Library\Identity\FilePlace;
use App\Library\Identity\LeftTitleRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\PeopleRepository;
use App\Library\Identity\TitleMergeRepository;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\TitleHistory\TitleHistoryRepository;
use App\Library\TitleNames\TitleNameRepository;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\MediaInfo\History\MediaInfoSnapshotRepository;
use App\MediaManager\Repositories\MediaManagerConnectionPurge;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckRepository;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRepository;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\MetadataProvider\NextEpisode\NextEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderDetailRepository;
use App\Tasks\Jobs\JobHeldFolderRepository;
use App\Web\Query\GeneralSearchMusicBrainz;
use App\Web\Query\GeneralSearchNames;
use App\Web\Repositories\DistinctFilterValueRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\LiveLibraryStatistics;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * Each index of the `media_` tables that a statement reads is the one SQLite picks for that
 * statement on the statistics of a large library, so removing it fails here, see
 * {@see EveryIndexIsNamedByAPlanTestTest}. A case runs the reader the app runs and plans every
 * statement it ran with EXPLAIN QUERY PLAN, or plans the statement the builder the page uses
 * builds: a search, a filter's key set, or a filter's list of values.
 */
final class MediaIndexPlansTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    protected function setUp(): void
    {
        $this->bootTheApp('media-index-plans');
        LiveLibraryStatistics::installOn($this->appDb());
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    /** @return array<string, array{0: \Closure(self): string, 1: string}> */
    public static function plans(): array
    {
        return [
            'a search by MusicBrainz recording' => [static fn(self $test): string => $test->planOf(GeneralSearchMusicBrainz::entries('1b8f5e4c-0000-4000-8000-000000000001')->sql), 'idx_media_entries_musicbrainz_recording'],
            'a search by MusicBrainz track' => [static fn(self $test): string => $test->planOf(GeneralSearchMusicBrainz::entries('1b8f5e4c-0000-4000-8000-000000000001')->sql), 'idx_media_entries_musicbrainz_track'],
            'a search by MusicBrainz work' => [static fn(self $test): string => $test->planOf(GeneralSearchMusicBrainz::entries('1b8f5e4c-0000-4000-8000-000000000001')->sql), 'idx_media_entries_musicbrainz_work'],
            'the episodes whose name starts with the search' => [static fn(self $test): string => $test->planOf(GeneralSearchNames::entriesStarting('harb', 20)->sql), 'idx_media_entries_search_name'],
            'the titles whose other name starts with the search' => [static fn(self $test): string => $test->planOf(GeneralSearchNames::namesStarting('harb', 20)->sql), 'idx_media_title_names_search_name'],
            'the people with no credit left, by their episodes' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(PeopleRepository::class)->deleteUncreditedPeople([3, 5])->isSuccess()), 'idx_media_entry_people_person'],
            'the people with no credit left, by their titles' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(PeopleRepository::class)->deleteUncreditedPeople([3, 5])->isSuccess()), 'idx_media_title_people_person'],
            'the file that replaced a file' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaFileEventRepository::class)->findForwardReplacement(7)->isSuccess()), 'idx_media_file_events_file'],
            'the fingerprint of the file a task made at a path' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaFileRepository::class)->findProducedFingerprintByPath('/m/Series/Harbor/S01E01.mkv')->isSuccess()), 'idx_media_file_events_new_file'],
            'the streaming services the releases name' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaFileReleaseRepository::class)->streamingServices()->isSuccess()), 'idx_media_file_releases_streaming_service'],
            'the values of the Release Source filter' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(DistinctFilterValueRepository::class)->fetchDistinctFilterValues('release', 'source')->isSuccess()), 'idx_media_file_releases_source'],
            'the values of the Release Quality filter' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(DistinctFilterValueRepository::class)->fetchDistinctFilterValues('release', 'quality_name')->isSuccess()), 'idx_media_file_releases_quality_name'],
            'the values of the Release Group filter' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(DistinctFilterValueRepository::class)->fetchDistinctFilterValues('release', 'release_group')->isSuccess()), 'idx_media_file_releases_release_group'],
            'the MediaInfo snapshots captured before a time' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaInfoSnapshotRepository::class)->deleteCapturedBy('2026-11-01 00:00:00', 500)->isSuccess()), 'idx_media_file_snapshots_captured_at'],
            'the unmonitored items of a Sonarr or Radarr connection' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaManagerConnectionPurge::class)->purgeConnection(2)->isSuccess()), 'idx_media_file_unmonitored_items_item'],
            'the VobSub files New Subtitles still reads for their languages' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(SubtitleCheckRepository::class)->rowsOwingLanguages(0, 10)->isSuccess()), 'idx_media_new_subtitles_owes_languages'],
            'the titles a Sonarr or Radarr connection let go' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaManagerConnectionPurge::class)->purgeConnection(2)->isSuccess()), 'idx_mediamanager_released_titles_connection'],
            // Check 4 is not there, so the move answers a failure once its statements ran.
            'the new subtitles a check followed' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(SubtitleCheckRepository::class)->followCheck(4, 9)->isFailure()), 'idx_media_new_subtitles_check'],
            'the new subtitles of the items to read' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(SubtitleDownloadRepository::class)->rowsToRead([4, 9])->isSuccess()), 'idx_media_new_subtitles_item'],
            'the new subtitles still waiting' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(SubtitleDownloadRepository::class)->owed(3600, 3, 600, 50)->isSuccess()), 'idx_media_new_subtitles_waiting'],
            'the trash records a run owes for a title' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(OwedTrashRecords::class)->releaseTitle(12, '/m/Series/Harbor')->isSuccess()), 'sqlite_autoindex_scan_owed_work_items_1'],
            'the trash record of a trash path' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(OwedTrashRecords::class)->forget('/m/.trash/Harbor/S01E01.mkv')->isSuccess()), 'idx_scan_owed_work_items_path'],
            'the media server reads that are due' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaServerOwedReadRepository::class)->due('2026-12-19 12:00:00')->isSuccess()), 'idx_scan_owed_work_items_due'],
            'whether a media server read waits on a library scan' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaServerOwedReadRepository::class)->anyLibraryWaits()->isSuccess()), 'idx_scan_owed_work_items_server_library'],
            'the titles whose next episode aired' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(NextEpisodeRepository::class)->aired('2026-12-05')->isSuccess()), 'idx_media_title_details_next_episode'],
            'the Title History of a title' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(TitleHistoryRepository::class)->events(7)->isSuccess()), 'idx_media_title_events_title'],
            'the merged titles that hold a file again' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(TitleMergeRepository::class)->findMergedHoldingFiles()->isSuccess()), 'idx_media_titles_merged_into'],
            'the titles that emptied in the last days' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(TitleMergeRepository::class)->findEmptiedSince('2026-12-07 00:00:00')->isSuccess()), 'idx_media_files_deleted_at'],
            'the other names a provider connection holds' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MetadataProviderDetailRepository::class)->countForConnection(2)->isSuccess()), 'idx_media_title_names_connection'],
            'the other names of a title from one connection' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(TitleNameRepository::class)->namesFor(7, 2)->isSuccess()), 'idx_media_title_names_title'],
            'the titles that show a credit' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(PeopleRepository::class)->titleIdsWithCredits([3, 5])->isSuccess()), 'idx_media_title_people_server_credit'],
            'the titles a rule turned its tag on for' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(TitleTagRuleRepository::class)->assignedTitleIds(2)->isSuccess()), 'idx_media_title_tags_source'],
            'the titles, the newest first' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(TitleAgeRepository::class)->newestFirst()->isSuccess()), 'idx_media_titles_added_at'],
            'a file of these bytes a scan replaced' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaFileRepository::class)->findReplacedFileByEdgeHashAndSize('0123456789abcdef', 4200)->isSuccess()), 'idx_media_files_edge_replaced'],
            'the files that left a title' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(LeftTitleRepository::class)->findFilesThatLeft(7)->isSuccess()), 'idx_scan_owed_work_items_subject'],
            'the folders a run is done with' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(JobHeldFolderRepository::class)->release(41)->isSuccess()), 'idx_job_held_folders_job'],
            // A new file of an episode reads the lines of that episode alone, not every line of its series.
            'the lines of an episode' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaIdentityRepository::class)->lineOf(FilePlace::entries(7, [3]), '2026-12-20 12:00:00') instanceof Result), 'sqlite_autoindex_media_entry_items_1'],
            'the season of a title by its number' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaIdentityRepository::class)->findMediaVolume(7, 2)->isSuccess()), 'idx_media_volumes_title'],
        ];
    }

    /**
     * The rows a merge made on the kept title are read from the marks it took before it wrote, so a
     * title that many titles merge into is not read whole after each of them.
     */
    public function testTheRowsAMergeMadeAreReadFromItsMarksOn(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(TitleMergeRepository::class)->identityMadeAfter(7, ['media_items' => 90, 'media_title_extras' => 90, 'media_entries' => 90, 'media_volumes' => 90])->isSuccess());

        foreach (['media_items', 'media_title_extras', 'media_entries', 'media_volumes'] as $table) {
            self::assertMatchesRegularExpression('/SEARCH ' . $table . ' USING [A-Z ]*(INDEX \\w+|PRIMARY KEY) \\((id|rowid)>\\?\\)/', $plans, 'The rows a merge made in ' . $table . ' are read by the title.');
        }
    }

    /** @param \Closure(self): string $plan */
    #[DataProvider('plans')]
    public function testTheStatementReadsItsIndex(\Closure $plan, string $index): void
    {
        self::assertMatchesRegularExpression('/USING (COVERING )?INDEX ' . $index . '\b/', $plan($this));
    }

    private function planOf(string $sql): string
    {
        return $this->explain($this->appDb(), $sql);
    }

    /**
     * Runs `$read` and plans every statement it ran on the app's connection, by its text, one
     * plan after the other.
     *
     * @param callable(): bool $read
     */
    private function plansOfWhatRuns(callable $read): string
    {
        $db = $this->appDb();
        [$ran, $texts] = $db->recordingStatements($read);
        self::assertTrue($ran, 'The read failed: ' . $db->lastErrorMsg());
        $plans = [];
        foreach ($texts as $sql) {
            if (preg_match('/^\s*(SELECT|WITH|UPDATE|DELETE|INSERT)\b/i', $sql) === 1) {
                $plans[] = $sql . "\n  => " . $this->explain($db, $sql);
            }
        }

        return implode("\n", $plans);
    }

    private function explain(SqliteConnection $db, string $sql): string
    {
        $rows = $db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($rows, $db->lastErrorMsg() . ' in ' . $sql);
        $plan = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = RowCast::string($row['detail'] ?? null);
        }

        return implode(' | ', $plan);
    }
}
