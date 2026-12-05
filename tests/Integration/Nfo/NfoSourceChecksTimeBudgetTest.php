<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Nfo\Source\NfoSource;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * The checks the media panel and the title page make of whether any NFO file was written or filled
 * end in a few milliseconds on a library whose `nfo_files` holds as many rows as a large library's,
 * none of them filled, because each reads the partial index of its own files. Every click on a row
 * makes them two or three times.
 *
 * A time is held here because the plan alone, which HotQueryPlansOnLiveStatisticsTest holds, does not
 * say what the check costs. The budget is far above what the index takes, a few hundredths of a
 * millisecond, and far below what reading the table takes, 30 ms or more for 400,000 rows on a fast
 * computer, so a loaded machine passes and a check that reads the table again fails.
 */
final class NfoSourceChecksTimeBudgetTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    /** About the 383,871 NFO files of the large library SPEED-HUNT measured. */
    private const int NFO_FILES = 400_000;

    /** The most milliseconds the checks may take together, for the three a media panel makes. */
    private const float BUDGET_MILLISECONDS = 10.0;

    protected function setUp(): void
    {
        $this->bootTheApp('nfo-checks');
        $db = $this->appDb();
        self::assertTrue($db->exec(
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < " . self::NFO_FILES . ")
             INSERT INTO nfo_files (file_path, role_kind, file_size, file_mtime, created_at, updated_at)
             SELECT '/media/Shows/Show ' || i || '/tvshow.nfo', 'series', 1024, 1, 'now', 'now' FROM n",
        ), $db->lastErrorMsg());
        self::assertTrue($db->exec("UPDATE nfo_files SET written_hash = x'01', content_hash = x'01' WHERE id <= 14"), $db->lastErrorMsg());
        self::assertTrue($db->exec('ANALYZE'), $db->lastErrorMsg());
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    public function testTheChecksOfAMediaPanelEndWithinTheirBudgetOnALargeNfoTable(): void
    {
        $source = $this->service(NfoSource::class);
        self::assertSame(self::NFO_FILES, (int) $this->appDb()->querySingle('SELECT COUNT(*) FROM nfo_files'));
        // The first read loads the pages of the two indexes, which a server holds after its first page.
        $warm = [$source->isWritten(), $source->isFilled()];

        $started = hrtime(true);
        $written = $source->isWritten();
        $filled = $source->isFilled();
        $filledAgain = $source->isFilled();
        $milliseconds = (hrtime(true) - $started) / 1e6;

        self::assertSame([true, false], $warm, 'Fourteen files are written and none is filled.');
        self::assertSame([true, false, false], [$written, $filled, $filledAgain], 'The checks answer the same when the pages are held.');
        self::assertLessThan(self::BUDGET_MILLISECONDS, $milliseconds, sprintf('The three NFO checks of a media panel took %.1f ms on %d NFO files.', $milliseconds, self::NFO_FILES));
    }
}
