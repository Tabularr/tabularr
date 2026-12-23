<?php

declare(strict_types=1);

namespace Tests\Integration\MediaProcessing\Subtitles\Checks;

use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertKind;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertRepository;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertRow;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleFilter;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleRow;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSelection;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSettings;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckRepository;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * An install that ran 0.2.0-beta holds rows that Tabularr's own work put on New Subtitles. The page
 * and the count in the top bar leave out each one the database can tell apart, and keep every row
 * that arrived from outside, that a person checked or ignored, or that nothing tells apart.
 */
final class RowsTabularrMadeLeaveThePageTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    private const string FILE_CAME = '2026-12-08 13:33:19';

    /** A key no built-in task has. */
    private const string TASK = 'a-task-key';

    private int $title = 0;

    protected function setUp(): void
    {
        $this->bootTheApp('rows-tabularr-made');
        $this->appDb()->exec("INSERT INTO libraries (id, name, kind) VALUES (2, 'Series', 'library')");
        $this->title = $this->titleRow('Show');
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    public function testARowOnlyTabularrPutThereLeavesThePageAndTheCount(): void
    {
        $this->row('a track of a part a split cut', 'task', 'video_cut', track: 2);
        $this->row('a track a task added', 'task', 'new', track: 3);
        $this->row('an extracted subtitle', 'extraction', 'new');
        $this->row('an extracted subtitle a task retimed after a person checked it', 'extraction', 'timing_changed');
        $this->row('a subtitle a task wrote', 'task', 'new', madeByATask: true);

        self::assertSame([], $this->shown());
        self::assertSame(0, $this->waiting());
    }

    /** A file whose date was set, or that another task rewrote, has a newer row at its path, and the run's event names the first one. */
    public function testASubtitleATaskWroteLeavesThePageAfterItsFileGotANewRow(): void
    {
        $row = $this->row('a subtitle a task wrote', 'task', 'new', madeByATask: true);
        $db = $this->appDb();
        self::assertTrue($db->exec("UPDATE media_files SET deleted_at = '2026-12-10 10:00:00', deleted_reason = 'changed'"));
        self::assertTrue($db->exec("INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            SELECT media_item_id, library_id, file_path, filename, file_extension, 12, 2, '2026-12-10 10:00:00' FROM media_files"));
        self::assertTrue($db->exec('UPDATE media_new_subtitles SET media_file_id = ' . $db->lastInsertRowID() . ' WHERE id = ' . $row));
        $this->row('a track of a part a split cut', 'task', 'video_cut', track: 2);

        self::assertSame([], $this->shown());
    }

    public function testEveryOtherRowStays(): void
    {
        $stay = [
            $this->row('a scan found it', 'scan', 'new'),
            $this->row('Bazarr downloaded it and a task cut its video after a person checked it', 'bazarr', 'video_cut'),
            $this->row('a scan found it and a task retimed it after a person checked it', 'scan', 'timing_changed'),
            $this->row('a run was the first to see it', 'task', 'new'),
            $this->row('a part of a subtitle that waited from an earlier day', 'task', 'new', madeByATask: true, listedAt: '2026-12-01 10:00:00'),
            $this->row('a rename was the first to see it', 'task', 'new', madeByATask: false),
            $this->row('an extracted subtitle a person checked, whose video was then replaced', 'extraction', 'video_changed'),
            $this->row('a task retimed the track after a person checked it', 'task', 'timing_changed', track: 2),
            $this->row('a file from outside embedded later', 'task', 'new', track: 2, listedAt: '2026-12-01 10:00:00'),
            $this->row('an extracted subtitle a person checked', 'extraction', 'new', checked: true),
            $this->row('an extracted subtitle a person ignored', 'extraction', 'new', ignored: true),
        ];

        self::assertSame($stay, $this->shown());
        self::assertSame(count($stay) - 2, $this->waiting());
    }

    /** A track of a cut video can be a later part of one that arrived from outside, which a title that holds such a track cannot tell. */
    public function testATrackOfACutVideoStaysWhereTheTitleHoldsATrackFromOutside(): void
    {
        $arrived = $this->row('another episode a scan found', 'embedded', 'new', track: 2);
        $this->row('a part whose original the page did not hold', 'task', 'video_cut', track: 2);
        self::assertSame([$arrived], $this->shown(), 'A track of a video no task made says nothing about a cut one.');

        $this->title = $this->titleRow('Split');
        $first = $this->row('the first part', 'embedded', 'video_cut', track: 2, madeByATask: true);
        $second = $this->row('the second part', 'task', 'video_cut', track: 2);
        $this->title = $this->titleRow('Other');
        $this->row('a part of another title', 'task', 'video_cut', track: 2);

        self::assertSame([$arrived, $first, $second], $this->shown());
    }

    /** The reason such a track stays by is one 0.2.0-beta stored, and a move of its video keeps it, so the track does not leave the page unchecked. */
    public function testATrackKeptOnThePageStaysWhenItsVideoIsRenamed(): void
    {
        $first = $this->row('the first part', 'embedded', 'video_cut', track: 2, madeByATask: true);
        $second = $this->row('the second part', 'task', 'video_cut', track: 2);
        $retimed = $this->row('a task retimed the track after a person checked it', 'task', 'timing_changed', track: 2);
        $db = $this->appDb();
        foreach ([$second, $retimed] as $row) {
            $old = RowCast::int($db->querySingle('SELECT media_file_id FROM media_new_subtitles WHERE id = ' . $row));
            self::assertTrue($db->exec("UPDATE media_files SET deleted_at = '2026-12-10 10:00:00', deleted_reason = 'renamed' WHERE id = {$old}"));
            self::assertTrue($db->exec("INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                SELECT media_item_id, library_id, '/tv/renamed {$row}.mkv', 'renamed {$row}.mkv', 'mkv', 10, 1, '2026-12-10 10:00:00' FROM media_files WHERE id = {$old}"));
            self::assertSame(1, $this->service(SubtitleChecks::class)->tracksFollowed($old, $db->lastInsertRowID())->getValue());
        }

        self::assertSame([$first, $second, $retimed], $this->shown());
        self::assertSame(3, $this->waiting());
    }

    /** A person's script that rewrote an extracted subtitle a person had checked put it back on the list, as a video from outside does. */
    public function testAnExtractedSubtitleReplacedFromOutsideAfterACheckWaits(): void
    {
        $row = $this->row('an extracted subtitle a script rewrote', 'extraction', 'subtitle_replaced');

        self::assertSame([$row], $this->shown());
        self::assertSame(1, $this->waiting());
    }

    /** A script task is a person's own, so the track of a video it made stays. */
    public function testATrackOfAVideoAScriptMadeStays(): void
    {
        self::assertTrue($this->appDb()->exec("INSERT INTO script_tasks (file_name, task_key, state) VALUES ('MyScript.php', '" . self::TASK . "', 'on')"));
        $track = $this->row('a track of a script', 'task', 'new', track: 2, madeByATask: true);
        $file = $this->row('a subtitle of a script', 'task', 'new', madeByATask: true);

        self::assertSame([$track, $file], $this->shown());
    }

    /** A row that left the page is as if it was never there, so a listing of the library can list its subtitle. */
    public function testAListingTakesARowThatIsNotOnThePage(): void
    {
        $extracted = $this->row('an extracted subtitle', 'extraction', 'new');
        $repository = $this->service(SubtitleCheckRepository::class);
        self::assertSame([], $repository->listingsByIds([$extracted])->getValue(), 'No other read of the page finds it.');
        $file = RowCast::int($this->appDb()->querySingle('SELECT media_file_id FROM media_new_subtitles WHERE id = ' . $extracted));
        self::assertSame([], $repository->newSubtitlesOfFile($file)->getValue());

        $unlisted = $repository->unlistedSubtitleFiles(2, ['srt'], 0, 10);
        self::assertSame([$file], array_column($unlisted->getValue(), 'id'));
        self::assertTrue($this->appDb()->exec("UPDATE media_new_subtitles SET source_kind = 'extraction'"));
        $found = $repository->newSubtitlesOfItem(1)->getValue();
        self::assertSame([], $found);
        $row = $unlisted->getValue()[0];
        $added = $repository->addNewSubtitles([new NewSubtitleRow($row['mediaItemId'], $row['id'], null, 'edge:1', NewSubtitleSource::Library, NewSubtitleReason::New, self::FILE_CAME, null, null, 'EN')]);

        self::assertSame(1, $added->getValue());
        self::assertSame([$extracted], $this->shown());
        self::assertSame(0, $repository->addNewSubtitles([new NewSubtitleRow($row['mediaItemId'], $row['id'], null, 'edge:2', NewSubtitleSource::Library, NewSubtitleReason::New, self::FILE_CAME, null, null, 'EN')])->getValue(), 'A row on the page stays as it is.');
    }

    /** Stop Ignoring promises that the subtitle waits, so an extracted one a person had ignored is on the page after it. */
    public function testAnExtractedSubtitleAPersonStopsIgnoringWaits(): void
    {
        $row = $this->row('an extracted subtitle', 'extraction', 'new', ignored: true);

        self::assertSame(1, $this->service(SubtitleCheckRepository::class)->stopIgnoring(self::settings(), NewSubtitleSelection::ids([$row]))->getValue());

        self::assertSame([$row], $this->shown());
        self::assertSame(1, $this->waiting());
    }

    /**
     * A reason of 0.2.0-beta that no row gets now reads as a new subtitle, and the alert kinds kept
     * with Video Changed for it hold no more, so the row is read again and then holds.
     */
    public function testAnEarlierReasonReadsAsNewAndIsReadOnceMore(): void
    {
        $row = $this->row('a scan found it', 'scan', 'timing_changed');
        $changed = $this->row('its video changed', 'scan', 'video_changed');
        $repository = $this->service(SubtitleCheckRepository::class);
        $alerts = $this->service(NewSubtitleAlertRepository::class);
        $videoChanged = NewSubtitleAlertKind::VideoChanged->bit();
        self::assertTrue($alerts->save([$this->kinds($row, $videoChanged), $this->kinds($changed, $videoChanged)], 'rules')->isSuccess());

        self::assertSame([NewSubtitleReason::New, NewSubtitleReason::VideoChanged], array_map(static fn(NewSubtitleListing $listing): NewSubtitleReason => $listing->reason, $repository->listingsByIds([$row, $changed])->getValue()));
        self::assertSame([$row], $alerts->owedIds(self::settings(), 'rules', true, PHP_INT_MAX, 10)->getValue());
        self::assertSame(1, $alerts->owedCount(self::settings(), 'rules')->getValue());
        $counts = $repository->alertCounts(self::settings(), NewSubtitleFilter::fromInput([]))->getValue();
        self::assertSame([1, 1], [$counts['video_changed'], $counts['not_read']]);
        self::assertSame(1, $repository->count(self::settings(), NewSubtitleFilter::fromInput(['alert' => 'video_changed']))->getValue());

        self::assertTrue($alerts->save([$this->kinds($row, NewSubtitleAlertKind::NoAlerts->bit())], 'rules')->isSuccess());
        self::assertFalse($alerts->anyOwed(self::settings(), 'rules')->getValue());
    }

    private function kinds(int $id, int $kinds): NewSubtitleAlertRow
    {
        $row = $this->appDb()->querySingle('SELECT subtitle_hash, listed_at FROM media_new_subtitles WHERE id = ' . $id, true);
        self::assertIsArray($row);

        return new NewSubtitleAlertRow($id, RowCast::string($row['subtitle_hash'] ?? null), RowCast::string($row['listed_at'] ?? null), $kinds);
    }

    private static function settings(): NewSubtitleSettings
    {
        return new NewSubtitleSettings(true, ['EN'], true, false);
    }

    /** @return list<int> The rows the page shows on All, by id. */
    private function shown(): array
    {
        $listed = $this->service(SubtitleCheckRepository::class)->listings(self::settings(), NewSubtitleFilter::fromInput(['status' => 'all']), 100, 0);
        self::assertTrue($listed->isSuccess(), $listed->getMessage());
        $ids = array_map(static fn(NewSubtitleListing $listing): int => $listing->id, $listed->getValue());
        sort($ids);

        return $ids;
    }

    private function waiting(): int
    {
        return RowCast::int($this->service(SubtitleCheckRepository::class)->waitingCount(self::settings())->getValue());
    }

    private function titleRow(string $title): int
    {
        self::assertTrue($this->appDb()->exec("INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES ('{$title}', '/tv/{$title}', 'series', '2026-11-01 10:00:00', '2026-11-01 10:00:00')"));

        return $this->appDb()->lastInsertRowID();
    }

    /**
     * Adds a file of its own episode with its row on the page, and returns the row's id. A run added
     * the file when `$madeByATask` is given, and made it from a file of its own when it is true.
     */
    private function row(string $what, string $source, string $reason, ?int $track = null, ?bool $madeByATask = null, string $listedAt = self::FILE_CAME, bool $checked = false, bool $ignored = false): int
    {
        $db = $this->appDb();
        self::assertTrue($db->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES ({$this->title}, 'media', '2026-11-01 10:00:00', '2026-11-01 10:00:00')"));
        $item = $db->lastInsertRowID();
        $extension = $track === null ? 'srt' : 'mkv';
        self::assertTrue($db->exec("INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$item}, 2, '/tv/{$what}.{$extension}', '{$what}.{$extension}', '{$extension}', 10, 1, '" . self::FILE_CAME . "')"), $db->lastErrorMsg());
        $file = $db->lastInsertRowID();
        if ($madeByATask !== null) {
            $details = $madeByATask ? "'{\"made_from\":1}'" : 'NULL';
            self::assertTrue($db->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, task_key, kind, details_json) VALUES ({$file}, {$file}, '" . self::TASK . "', 'added', {$details})"));
        }
        $hash = $track === null ? 'content of ' . $file : 'track:' . $file . ':uid:7';
        $number = $track ?? 'NULL';
        $checkedAt = $checked ? "'2026-12-09 10:00:00'" : 'NULL';
        $ignoredAt = $ignored ? "'2026-12-09 10:00:00'" : 'NULL';
        self::assertTrue($db->exec("INSERT INTO media_new_subtitles (media_item_id, media_file_id, track_number, subtitle_hash, source_kind, reason_kind, listed_at, checked_at, ignored_at, language)
            VALUES ({$item}, {$file}, {$number}, '{$hash}', '{$source}', '{$reason}', '{$listedAt}', {$checkedAt}, {$ignoredAt}, 'EN')"), $db->lastErrorMsg());

        return $db->lastInsertRowID();
    }
}
