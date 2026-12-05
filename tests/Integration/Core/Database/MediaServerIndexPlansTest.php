<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\MediaServer\MetadataLocks\FieldLockRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MediaServer\Repositories\MediaServerTargetRepository;
use App\MediaServer\SeriesWriters\SeriesTwins;
use App\Web\Repositories\DistinctFilterValueRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\LiveLibraryStatistics;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * Each index of the `mediaserver_` tables that a statement reads is the one SQLite picks for that
 * statement on the statistics of a large library, so removing it fails here, see
 * {@see EveryIndexIsNamedByAPlanTestTest}. A case runs the reader the app runs and plans every
 * statement it ran with EXPLAIN QUERY PLAN.
 */
final class MediaServerIndexPlansTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    protected function setUp(): void
    {
        $this->bootTheApp('mediaserver-index-plans');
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
            'the titles whose fields a run locked' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(FieldLockRepository::class)->titlePathsOfRun(12)->isSuccess()), 'idx_mediaserver_field_locks_job'],
            'the field locks of the shows of a title' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(FieldLockRepository::class)->ofTitle(7)->isSuccess()), 'idx_mediaserver_field_locks_show'],
            'the media server rows of a title' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(FieldLockRepository::class)->ofTitle(7)->isSuccess()), 'idx_mediaserver_titles_media_title'],
            // The reader answers null when it finds no show, which this empty database holds.
            'the episode files of a show on one media server' => [static fn(self $test): string => $test->plansOfWhatRuns(static function () use ($test): bool {
                $test->service(MediaServerTargetRepository::class)->showEpisodeRows(2, '3');

                return true;
            }), 'idx_mediaserver_files_conn_remote'],
            'the media server rows of removed files' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MediaServerFileRepository::class)->deleteFilesByMediaFileIds([7, 8])->isSuccess()), 'idx_mediaserver_files_media_file'],
            'the values of the Plex Edition filter' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(DistinctFilterValueRepository::class)->fetchDistinctFilterValues('plex_file', 'edition_title')->isSuccess()), 'idx_mediaserver_files_service'],
            'the series a media server holds under the same guid' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(SeriesTwins::class)->with(['/m/Series/Harbor'])->isSuccess()), 'idx_mediaserver_titles_guid'],
            // A sweep reads its stale rows only once its pass is open, as a media server's walk opens it.
            'the seasons a refresh of one title did not see' => [static fn(self $test): string => $test->plansOfWhatRuns(static function () use ($test): bool {
                $sweep = $test->service(MediaServerSweepRepository::class);

                return $sweep->openSeenRows(2, '2026-12-05 00:00:00')->isSuccess()
                    && $sweep->sweepStaleForTitleLibraries(2, '2026-12-05 00:00:00', [['media_title_id' => 7, 'remote_library_id' => '3']])->isSuccess();
            }), 'idx_mediaserver_volumes_media_volume'],
        ];
    }

    /** @param \Closure(self): string $plan */
    #[DataProvider('plans')]
    public function testTheStatementReadsItsIndex(\Closure $plan, string $index): void
    {
        self::assertMatchesRegularExpression('/USING (COVERING )?INDEX ' . $index . '\b/', $plan($this));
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
