<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRepository;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRequest;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineCounts;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineGap;
use PHPUnit\Framework\TestCase;

/**
 * Prune History and Logs deletes the timing comparisons New Subtitles made more than 30 days
 * ago, because every subtitle file Basic Sync rewrites keeps a row under its new key, and keeps
 * every newer one, which the page would otherwise compare again.
 */
final class SubtitleComparisonRepositoryTest extends TestCase
{
    private const int NOW = 1_800_000_000;
    private const int DAY = 86_400;

    private SqliteConnection $db;
    private SubtitleComparisonRepository $comparisons;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $this->db->exec('CREATE TABLE media_new_subtitles (id INTEGER PRIMARY KEY, subtitle_hash TEXT NOT NULL)');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->comparisons = new SubtitleComparisonRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testComparisonsOlderThanThirtyDaysAreDeletedAndNewerOnesKept(): void
    {
        $this->keep('old', self::NOW - 31 * self::DAY);
        $this->keep('edge', self::NOW - SubtitleComparisonRepository::KEEP_DAYS * self::DAY);
        $this->keep('new', self::NOW - 2 * self::DAY);

        $deleted = $this->comparisons->prune(self::NOW);

        self::assertTrue($deleted->isSuccess());
        self::assertSame(1, $deleted->getValue());
        self::assertSame(['edge', 'new'], $this->keys());
    }

    /** A subtitle New Subtitles still lists keeps its answer however old it is, because only a change of the subtitle or the video ends one. */
    public function testTheComparisonOfASubtitleStillListedIsKept(): void
    {
        $this->keep('listed', self::NOW - 90 * self::DAY);
        $this->keep('gone', self::NOW - 90 * self::DAY);
        $this->db->exec("INSERT INTO media_new_subtitles (subtitle_hash) VALUES ('listed')");

        self::assertSame(1, $this->comparisons->prune(self::NOW)->getValue());
        self::assertSame(['listed'], $this->keys());
    }

    public function testNothingOldDeletesNothing(): void
    {
        $this->keep('new', self::NOW);

        self::assertSame(0, $this->comparisons->prune(self::NOW)->getValue());
        self::assertSame(['new'], $this->keys());
    }

    public function testALostTableIsAFailure(): void
    {
        $this->db->exec('DROP TABLE runtime.cache_subtitle_timing_comparisons');

        self::assertTrue($this->comparisons->prune(self::NOW)->isFailure());
    }

    /**
     * The comparison stopped calling an offset of more than two minutes sure, so an answer kept
     * under the rules before that, which may name a wrong speed change, is not read again and
     * its row is compared anew.
     */
    public function testAnAnswerKeptBeforeTheTwoMinuteLimitIsNotReadAgain(): void
    {
        $request = new SubtitleComparisonRequest('kept', 7, '1:1', 'en', null);
        self::assertTrue($this->comparisons->save($request, '2', SubtitleComparison::noReference(self::NOW))->isSuccess());

        $found = $this->comparisons->find([$request], SubtitleComparisonService::RULES_KEY);

        self::assertTrue($found->isSuccess());
        self::assertSame([], $found->getValue());
    }

    /**
     * What the comparison counted of a subtitle's lines comes back as it was kept: the spoken
     * lines, the sibling's, none for a sibling not counted, and every stretch without lines.
     */
    public function testTheLineCountsAreKeptWithTheAnswer(): void
    {
        $counted = new SubtitleComparisonRequest('counted', 7, '1:1', 'en', null);
        $alone = new SubtitleComparisonRequest('alone', 7, '1:1', 'en', null);
        $before = new SubtitleComparisonRequest('before', 7, '1:1', 'en', null);
        $gaps = [new SubtitleLineGap(0, 61_000, 20), new SubtitleLineGap(2_470_000, 2_692_000, 38)];
        self::assertTrue($this->comparisons->save($counted, SubtitleComparisonService::RULES_KEY, SubtitleComparison::noReference(self::NOW)->withLines(new SubtitleLineCounts(31, 812, $gaps)))->isSuccess());
        self::assertTrue($this->comparisons->save($alone, SubtitleComparisonService::RULES_KEY, SubtitleComparison::noReference(self::NOW)->withLines(new SubtitleLineCounts(0)))->isSuccess());
        self::assertTrue($this->comparisons->save($before, SubtitleComparisonService::RULES_KEY, SubtitleComparison::noReference(self::NOW))->isSuccess());

        $found = $this->comparisons->find([$counted, $alone, $before], SubtitleComparisonService::RULES_KEY)->getValue();

        self::assertEquals(new SubtitleLineCounts(31, 812, $gaps), $found[$counted->key()]->lines);
        self::assertEquals(new SubtitleLineCounts(0), $found[$alone->key()]->lines);
        self::assertNull($found[$before->key()]->lines, 'A comparison that counted nothing keeps no counts.');
    }

    private function keep(string $key, int $comparedAt): void
    {
        self::assertTrue($this->comparisons->save(new SubtitleComparisonRequest($key, 7, '1:1', 'en', null), '1:k', SubtitleComparison::noReference($comparedAt))->isSuccess());
    }

    /** @return list<string> */
    private function keys(): array
    {
        $keys = [];
        $rows = $this->db->query('SELECT subtitle_key FROM runtime.cache_subtitle_timing_comparisons ORDER BY subtitle_key');
        self::assertNotFalse($rows);
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $keys[] = RowCast::string($row['subtitle_key']);
        }
        $rows->finalize();

        return $keys;
    }
}
