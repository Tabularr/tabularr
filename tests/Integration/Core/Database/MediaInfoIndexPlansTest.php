<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryRepository;
use App\Web\Query\FilterSetSourceBuilder;
use App\Web\Repositories\DistinctFilterValueRepository;
use App\Web\Repositories\MediaComparisonRepository;
use App\Web\Repositories\NewSubtitleDetailsRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\LiveLibraryStatistics;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * Each index of the `mediainfo_` tables that a statement reads is the one SQLite picks for that
 * statement on the statistics of a large library, so removing it fails here, see
 * {@see EveryIndexIsNamedByAPlanTestTest}. A case runs the reader the app runs and plans every
 * statement it ran with EXPLAIN QUERY PLAN, or plans the key set of the filter rule the table
 * builds. The single-column indexes of a track's format, codec, and language serve the lists of
 * values a filter offers, and the per-file ones the reads of one file's tracks.
 */
final class MediaInfoIndexPlansTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    /** The one live file the comparison reads the tracks of. */
    private const int FILE_ID = 7;

    protected function setUp(): void
    {
        $this->bootTheApp('mediainfo-index-plans');
        $db = $this->appDb();
        LiveLibraryStatistics::installOn($db);
        self::assertTrue($db->exec(
            "INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (" . self::FILE_ID . ", '/m/Series/Harbor/S01E01.mkv', 'S01E01.mkv', 'mkv', 1000, 1764892800, '2026-12-05 00:00:00')",
        ), $db->lastErrorMsg());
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
            'the values of the Audio Format filter' => [static fn(self $test): string => $test->plansOfValues('audio', 'format'), 'idx_mediainfo_audio_tracks_format'],
            'the values of the Audio Language filter' => [static fn(self $test): string => $test->plansOfValues('audio', 'language_normalized'), 'idx_mediainfo_audio_tracks_language_norm'],
            'the Audio Format Count filter' => [static fn(self $test): string => $test->planOfRule('calc_audio', 'format_count', 'gt', ['1']), 'idx_mediainfo_audio_tracks_media_file_format'],
            'the audio tracks a comparison shows' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaComparisonRepository::class)->listFiles([self::FILE_ID])->isSuccess()), 'idx_mediainfo_audio_tracks_media_file_stream_order'],
            'the files read fast that wait for a detailed read' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaInfoRepository::class)->fastReadMediaFileIds()->isSuccess()), 'idx_mediainfo_general_tracks_fast_read'],
            'whether any file waits for a detailed read' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaInfoRepository::class)->hasFastReadFiles()->isSuccess()), 'idx_mediainfo_general_tracks_fast_read'],
            'the values of the General Format filter' => [static fn(self $test): string => $test->plansOfValues('general', 'format'), 'idx_mediainfo_general_tracks_format'],
            'the values of the Text Format filter' => [static fn(self $test): string => $test->plansOfValues('text', 'format'), 'idx_mediainfo_text_tracks_format'],
            'the values of the Text Language filter' => [static fn(self $test): string => $test->plansOfValues('text', 'language_normalized'), 'idx_mediainfo_text_tracks_language_norm'],
            'the Text Format Count filter' => [static fn(self $test): string => $test->planOfRule('calc_text', 'format_count', 'gt', ['1']), 'idx_mediainfo_text_tracks_media_file_format'],
            'the text tracks of one file' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => is_array($test->service(MediaInfoRepository::class)->findTextTrackRowsByMediaFileId(self::FILE_ID))), 'idx_mediainfo_text_tracks_media_file_id'],
            'the text tracks of the files a subtitle inventory reads' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(SubtitleInventoryRepository::class)->findTextTracks([self::FILE_ID])->isSuccess()), 'idx_mediainfo_text_tracks_media_file_stream_order'],
            'the values of the Video Codec ID filter' => [static fn(self $test): string => $test->plansOfValues('video', 'codec_id'), 'idx_mediainfo_video_tracks_codec_id'],
            'the values of the Video Format filter' => [static fn(self $test): string => $test->plansOfValues('video', 'format'), 'idx_mediainfo_video_tracks_format'],
            'the values of the Video Language filter' => [static fn(self $test): string => $test->plansOfValues('video', 'language_normalized'), 'idx_mediainfo_video_tracks_language_norm'],
            'the video tracks of one file' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => is_array($test->service(MediaInfoRepository::class)->findVideoTrackRowsByMediaFileId(self::FILE_ID))), 'idx_mediainfo_video_tracks_media_file_id'],
            'the video tracks a new subtitle is shown against' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(NewSubtitleDetailsRepository::class)->videos([self::FILE_ID], ['mkv'])->isSuccess()), 'idx_mediainfo_video_tracks_media_file_stream_order'],
        ];
    }

    /** @param \Closure(self): string $plan */
    #[DataProvider('plans')]
    public function testTheStatementReadsItsIndex(\Closure $plan, string $index): void
    {
        self::assertMatchesRegularExpression('/USING (COVERING )?INDEX ' . $index . '\b/', $plan($this));
    }

    /** The plans of what the list of values of a filter reads, as the filter's menu asks. */
    private function plansOfValues(string $source, string $field): string
    {
        return $this->plansOfWhatRuns(fn(): bool => $this->service(DistinctFilterValueRepository::class)->fetchDistinctFilterValues($source, $field)->isSuccess());
    }

    /**
     * The plan of the key set a filter rule reads, as the table's filter builds it.
     *
     * @param list<string> $values
     */
    private function planOfRule(string $source, string $field, string $operator, array $values): string
    {
        $set = FilterSetSourceBuilder::filterSetSourceForRule('plan', ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $values], true);
        self::assertNotNull($set, 'The rule on ' . $source . '.' . $field . ' builds no key set.');

        return $this->explain($this->appDb(), $set->keySelectSql);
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
