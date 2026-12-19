<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageEvidence;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFactsRepository;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFinding;
use PHPUnit\Framework\TestCase;

final class SubtitleContentFactsRepositoryTest extends TestCase
{
    private SqliteConnection $db;
    private SubtitleContentFactsRepository $facts;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->facts = new SubtitleContentFactsRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testSavedFactsComeBackWhole(): void
    {
        $facts = new SubtitleContentFacts(412, 1_000, 2_520_000, 3, '', '');
        $empty = new SubtitleContentFacts(0, null, null, null, 'The cleaner could not read this subtitle.', 'It is not text.');
        self::assertTrue($this->facts->save('aa', '1:k', $facts, 100)->isSuccess());
        self::assertTrue($this->facts->save('bb', '1:k', $empty, 100)->isSuccess());

        $found = $this->facts->find(['aa', 'bb', 'cc'], '1:k')->getValue();

        self::assertEquals(['aa' => $facts, 'bb' => $empty], $found);
    }

    /** The language a text reads as comes back whole, and a subtitle with no text read keeps none. */
    public function testTheLanguageOfTheTextComesBackWhole(): void
    {
        $read = new SubtitleContentFacts(412, 1_000, 2_520_000, 0, '', '', new LanguageDetection('FR', 0.934, 'IT', 0.21, LanguageEvidence::Sufficient));
        $unsure = new SubtitleContentFacts(1, 0, 1, 0, '', '', new LanguageDetection(null, 0.0, null, 0.0, LanguageEvidence::TooShort));
        $picture = new SubtitleContentFacts(0, null, null, null, 'The cleaner works on SRT and ASS subtitles.', 'It is a picture.');
        self::assertTrue($this->facts->save('aa', '2:k', $read, 100)->isSuccess());
        self::assertTrue($this->facts->save('bb', '2:k', $unsure, 100)->isSuccess());
        self::assertTrue($this->facts->save('cc', '2:k', $picture, 100)->isSuccess());

        $found = $this->facts->find(['aa', 'bb', 'cc'], '2:k')->getValue();

        self::assertEquals(['aa' => $read, 'bb' => $unsure, 'cc' => $picture], $found);
        self::assertEquals(new LanguageDetection('FR', 0.934, 'IT', 0.21, LanguageEvidence::Sufficient), $found['aa']->language);
        self::assertSame(LanguageEvidence::TooShort, $found['bb']->language?->evidence);
        self::assertNull($found['cc']->language);
    }

    /**
     * A finding that holds only for a file whose name claims one language comes back with that
     * language, so the page keeps only the findings of a row's own name, and one that holds for
     * every name comes back with none.
     */
    public function testTheNameAFindingHoldsForComesBackWhole(): void
    {
        $facts = new SubtitleContentFacts(2, 0, 9, 0, '', '', null, [
            new SubtitleContentFinding(SubtitleContentCheck::LongLines, 1, 'A long line.'),
            new SubtitleContentFinding(SubtitleContentCheck::TextErrors, 1, "Wait, l'm coming.", 'eng'),
            new SubtitleContentFinding(SubtitleContentCheck::TextErrors, 2, "Wait, l'm coming.", ''),
        ]);
        self::assertTrue($this->facts->save('aa', '1:k', $facts, 100)->isSuccess());

        $found = $this->facts->find(['aa'], '1:k')->getValue()['aa'];

        self::assertEquals($facts, $found);
        self::assertSame(1, $found->forName('eng')->finding(SubtitleContentCheck::TextErrors)?->count);
        self::assertSame(2, $found->forName('')->finding(SubtitleContentCheck::TextErrors)?->count);
        self::assertNull($found->forName('fra')->finding(SubtitleContentCheck::TextErrors));
        self::assertNotNull($found->forName('fra')->finding(SubtitleContentCheck::LongLines));
    }

    /** A row read under other rules is no answer, so the page reads that subtitle again. */
    public function testARowOfOtherRulesIsNoAnswer(): void
    {
        self::assertTrue($this->facts->save('aa', '1:old', new SubtitleContentFacts(1, 0, 1, 0, '', ''), 100)->isSuccess());

        self::assertSame([], $this->facts->find(['aa'], '1:new')->getValue());
    }

    public function testASecondReadingReplacesTheFirst(): void
    {
        self::assertTrue($this->facts->save('aa', '1:old', new SubtitleContentFacts(1, 0, 1, 5, '', ''), 100)->isSuccess());
        self::assertTrue($this->facts->save('aa', '1:new', new SubtitleContentFacts(2, 0, 9, 0, '', ''), 200)->isSuccess());

        self::assertEquals(['aa' => new SubtitleContentFacts(2, 0, 9, 0, '', '')], $this->facts->find(['aa'], '1:new')->getValue());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_content_facts'));
    }

    /** A page of more rows than one chunk holds reads them all. */
    public function testMoreHashesThanOneChunkHoldsAreAllFound(): void
    {
        $hashes = [];
        for ($i = 0; $i < 1_234; $i++) {
            $hashes[] = 'h' . $i;
            self::assertTrue($this->facts->save('h' . $i, '1:k', new SubtitleContentFacts($i, 0, $i, 0, '', ''), 1)->isSuccess());
        }

        $found = $this->facts->find([...$hashes, ...$hashes], '1:k')->getValue();

        self::assertCount(1_234, $found);
        self::assertSame(1_233, $found['h1233']->cueCount);
    }

    public function testNoHashesFindNothingAndAskNothing(): void
    {
        self::assertSame([], $this->facts->find([], '1:k')->getValue());
    }

    /** A hash with every odd character is bound, never spliced into the query. */
    public function testAnOddHashIsBound(): void
    {
        $hash = "x') OR 1=1; --";
        self::assertTrue($this->facts->save($hash, '1:k', new SubtitleContentFacts(1, 0, 1, 0, '', ''), 1)->isSuccess());
        self::assertTrue($this->facts->save('other', '1:k', new SubtitleContentFacts(1, 0, 1, 0, '', ''), 1)->isSuccess());

        self::assertSame([$hash], array_keys($this->facts->find([$hash], '1:k')->getValue()));
    }

    public function testALostTableIsAFailureAndNotAnEmptyAnswer(): void
    {
        $this->db->exec('DROP TABLE runtime.cache_subtitle_content_facts');

        self::assertTrue($this->facts->find(['aa'], '1:k')->isFailure());
        self::assertTrue($this->facts->save('aa', '1:k', new SubtitleContentFacts(1, 0, 1, 0, '', ''), 1)->isFailure());
    }
}
