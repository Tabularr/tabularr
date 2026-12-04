<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\MediaServer\Support\IncrementalWalkTally;
use PHPUnit\Framework\TestCase;

/**
 * The tally is the numerator of the incremental walk's deletion check
 * (`total_now === total_then + additions`), so every way of miscounting it lands
 * somewhere specific: over-count and a healthy library takes a needless full walk;
 * under-count and a DELETION balances the equation and is never noticed. Only the
 * second direction loses data, which is why the "when in doubt, count it" rule below
 * is not arbitrary.
 */
final class IncrementalWalkTallyTest extends TestCase
{
    private const int WATERMARK = 1786000000;

    /** An item created after the watermark is new since the baseline. */
    public function testAnItemCreatedAfterTheWatermarkCountsAsAnAddition(): void
    {
        $tally = new IncrementalWalkTally(self::WATERMARK);

        $tally->record(['DateCreated' => gmdate('Y-m-d\TH:i:s\Z', self::WATERMARK + 60)]);

        self::assertSame(1, $tally->additions());
        self::assertSame(1, $tally->seen());
    }

    /**
     * An item dated at or before the watermark is kept by its id, so the walk can count it as an
     * addition when Tabularr first stored it after the baseline, as an item moved in with an old
     * file time is. A new item, and an item read twice, are not kept again.
     */
    public function testAnOldItemIsKeptByItsIdOnce(): void
    {
        $tally = new IncrementalWalkTally(self::WATERMARK);

        $tally->record(['Id' => 'old', 'DateCreated' => '2024-01-01T00:00:00.0000000Z']);
        $tally->record(['Id' => 'old', 'DateCreated' => '2024-01-01T00:00:00.0000000Z']);
        $tally->record(['Id' => 'new', 'DateCreated' => gmdate('Y-m-d\TH:i:s\Z', self::WATERMARK + 60)]);

        self::assertSame(['old'], $tally->oldItemIds());
        self::assertSame(1, $tally->additions());
    }

    /**
     * The tally says which ids the walk returned, new and old alike, so the count check can tell
     * an item the server has not saved yet from one the walk read.
     */
    public function testTheTallySaysWhichIdsTheWalkReturned(): void
    {
        $tally = new IncrementalWalkTally(self::WATERMARK);

        $tally->record(['Id' => 'old', 'DateCreated' => '2024-01-01T00:00:00.0000000Z']);
        $tally->record(['Id' => 'new', 'DateCreated' => gmdate('Y-m-d\TH:i:s\Z', self::WATERMARK + 60)]);

        self::assertTrue($tally->returned('old'));
        self::assertTrue($tally->returned('new'));
        self::assertFalse($tally->returned('unsaved'));
        self::assertFalse($tally->returned(''));
    }

    /** Past the cap the walk keeps no old item, so none counts as moved in and the check errs toward a full walk. */
    public function testTooManyOldItemsKeepNone(): void
    {
        $tally = new IncrementalWalkTally(self::WATERMARK);

        for ($n = 0; $n <= 2000; $n++) {
            $tally->record(['Id' => 'old-' . $n, 'DateCreated' => '2024-01-01T00:00:00.0000000Z']);
        }

        self::assertSame([], $tally->oldItemIds());
    }

    /**
     * An item created at or before the watermark is an EDIT, not an addition. It was
     * already counted in the stored total.
     *
     * This is the case the overlap margin creates deliberately: the walk is sent
     * `watermark − 5 min`, so items saved inside that window come back even though they
     * are not new. Counting them would inflate the expected total by exactly the number
     * of recently-edited items and fail the reconciliation on a healthy library.
     */
    public function testAnItemCreatedBeforeTheWatermarkIsAnEditNotAnAddition(): void
    {
        $tally = new IncrementalWalkTally(self::WATERMARK);

        $tally->record(['DateCreated' => gmdate('Y-m-d\TH:i:s\Z', self::WATERMARK - 60)]);
        // Exactly at the watermark: the probe that produced it had already counted this
        // item, so the boundary belongs on the "already known" side.
        $tally->record(['DateCreated' => gmdate('Y-m-d\TH:i:s\Z', self::WATERMARK)]);

        self::assertSame(0, $tally->additions());
        self::assertSame(2, $tally->seen());
    }

    /**
     * An unreadable `DateCreated` counts as an addition. The direction that FAILS the
     * reconciliation rather than the one that hides a deletion.
     *
     * Guessing "edit" here would be the quiet choice and the dangerous one: an item
     * whose date we cannot read is an item we cannot classify, and the only safe
     * response to "I don't know" is the answer that triggers a full walk.
     */
    public function testAnUnreadableDateCountsAsAnAdditionSoTheCheckFailsLoudly(): void
    {
        $tally = new IncrementalWalkTally(self::WATERMARK);

        $tally->record([]);
        $tally->record(['DateCreated' => '']);
        $tally->record(['DateCreated' => 'not a date at all']);

        self::assertSame(3, $tally->additions());
        self::assertSame(3, $tally->seen());
    }

    /**
     * An item the walk read twice counts once, as an item seen and as an addition, because a
     * walk that read one item twice and passed over another would otherwise count as many items
     * as the server holds and pass the count check. An item with no id counts each time, which
     * the pager refuses as a move anyway.
     */
    public function testAnItemReadTwiceCountsOnce(): void
    {
        $tally = new IncrementalWalkTally(self::WATERMARK);
        $new = gmdate('Y-m-d\TH:i:s\Z', self::WATERMARK + 60);

        $tally->record(['Id' => 'a', 'DateCreated' => $new]);
        $tally->record(['Id' => 'b', 'DateCreated' => $new]);
        $tally->record(['Id' => 'a', 'DateCreated' => $new]);
        $tally->record(['DateCreated' => $new]);
        $tally->record(['DateCreated' => $new]);

        self::assertSame(4, $tally->seen());
        self::assertSame(4, $tally->additions());
    }

    /** A fresh tally reconciles a library where nothing changed. */
    public function testAnUntouchedTallyReportsNothing(): void
    {
        $tally = new IncrementalWalkTally(self::WATERMARK);

        self::assertSame(0, $tally->additions());
        self::assertSame(0, $tally->seen());
    }

    /**
     * A filtered walk's tally turns down a listing longer than one page that holds more than half
     * of the library, and only that one, and says afterwards that it did.
     */
    public function testATallyGivenTheLibraryTotalTurnsDownAListingOfMostOfIt(): void
    {
        $tally = new IncrementalWalkTally(self::WATERMARK, 1000, 100);
        self::assertTrue($tally->acceptsListingOf(500), 'Half of the library is read as a filtered walk.');
        self::assertFalse($tally->turnedDownTheListing());
        self::assertFalse($tally->acceptsListingOf(501), 'More than half goes to the full walk.');
        self::assertTrue($tally->turnedDownTheListing());

        $small = new IncrementalWalkTally(self::WATERMARK, 150, 100);
        self::assertTrue($small->acceptsListingOf(100), 'A listing that fits on its first page is read whatever its share.');

        $full = new IncrementalWalkTally(0);
        self::assertTrue($full->acceptsListingOf(1_000_000), 'A tally without the library total turns nothing down.');
        self::assertFalse($full->turnedDownTheListing());
    }
}
