<?php

declare(strict_types=1);

namespace Tests\Integration\MediaProcessing\Subtitles\Checks;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertRepository;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleFilter;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSettings;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\LiveLibraryStatistics;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * The reads of the kinds of alert of New Subtitles plan as each needs on the statistics of a large
 * library, where List Existing Subtitles can list 450,000 subtitles on the page.
 *
 * The Alerts menu counts every kind in one statement, which reads each row's kept kinds through a
 * join. Read through the scalar subquery the filter uses, SQLite runs the subquery again for each
 * of the nine counts, which took 970 ms over 451,143 rows of a copy of a large library's database,
 * where the join took 374 ms. The duty's look at the newest listing reads the index of the rows
 * that wait, so it costs nothing however many rows the page holds.
 */
final class NewSubtitleAlertPlansTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    protected function setUp(): void
    {
        $this->bootTheApp('new-subtitle-alert-plans');
        LiveLibraryStatistics::installOn($this->appDb());
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    public function testTheAlertsMenuReadsTheKeptKindsOfEachRowOnce(): void
    {
        $plan = $this->plansOfWhatRuns(fn(): bool => $this->service(SubtitleCheckRepository::class)
            ->alertCounts(new NewSubtitleSettings(true, ['EN'], true, true), NewSubtitleFilter::fromInput(['status' => 'waiting']))->isSuccess());

        self::assertStringNotContainsString('SEARCH a USING', $plan, 'The kept kinds are read through the join, never through the filter\'s subquery.');
        self::assertMatchesRegularExpression('/SEARCH ak USING INTEGER PRIMARY KEY/', $plan);
    }

    public function testTheNewestListingReadsTheIndexOfTheRowsThatWait(): void
    {
        $plan = $this->plansOfWhatRuns(fn(): bool => $this->service(NewSubtitleAlertRepository::class)->latestListing()->isSuccess());

        self::assertMatchesRegularExpression('/USING (COVERING )?INDEX idx_media_new_subtitles_waiting\b/', $plan);
    }

    /**
     * Runs `$read` and plans every statement it ran on the app's connection, one plan after the other.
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
            if (preg_match('/^\s*(SELECT|WITH)\b/i', $sql) === 1) {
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
