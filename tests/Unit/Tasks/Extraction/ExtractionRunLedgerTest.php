<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Extraction;

use App\Tasks\Extraction\ExtractionRunLedger;
use PHPUnit\Framework\TestCase;

/** Tests that an output name belongs to the first source that claims it in a run. */
final class ExtractionRunLedgerTest extends TestCase
{
    public function testTheFirstSourceKeepsTheNameAndAnotherSourceIsRefused(): void
    {
        $ledger = new ExtractionRunLedger();
        self::assertTrue($ledger->claim('/out/Movie.en.mka', '/tv/Season 1/Movie.mkv'));
        self::assertTrue($ledger->claim('/out/Movie.en.mka', '/tv/Season 1/Movie.mkv'));
        self::assertFalse($ledger->claim('/out/Movie.en.mka', '/tv/Season 2/Movie.mkv'));
        self::assertTrue($ledger->claim('/out/Movie.ja.mka', '/tv/Season 2/Movie.mkv'));
    }

    public function testSeparatorSpellingsOfOnePathAreOneName(): void
    {
        $ledger = new ExtractionRunLedger();
        self::assertTrue($ledger->claim('D:/out/Movie.video.mkv', '/tv/A/Movie.mkv'));
        self::assertFalse($ledger->claim('D:\\out\\Movie.video.mkv', '/tv/B/Movie.mkv'));
    }
}
