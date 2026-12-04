<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\ValueObjects;

use App\MediaServer\ValueObjects\MediaServerLibraryState;
use PHPUnit\Framework\TestCase;

final class MediaServerLibraryStateTest extends TestCase
{
    public function testFromPlexSectionParsesAttributes(): void
    {
        $state = MediaServerLibraryState::fromPlexSection([
            'key' => '3', 'uuid' => 'abc', 'title' => 'Movies', 'type' => 'movie',
            'updatedAt' => 1700, 'scannedAt' => 1600, 'contentChangedAt' => 1500,
        ]);

        self::assertNotNull($state);
        // TEXT, not int: the same column also holds Jellyfin's 32-hex library ids.
        self::assertSame('3', $state->libraryId);
        self::assertSame('abc', $state->uuid);
        self::assertSame('Movies', $state->title);
        self::assertSame('movie', $state->libraryType);
        self::assertSame(1700, $state->remoteUpdatedAt);
        self::assertSame(1600, $state->remoteScannedAt);
        self::assertSame(1500, $state->remoteContentChangedAt);
    }

    public function testFromPlexSectionReturnsNullWithoutUsableKey(): void
    {
        self::assertNull(MediaServerLibraryState::fromPlexSection(['type' => 'movie']));
        self::assertNull(MediaServerLibraryState::fromPlexSection(['key' => '0']));
        self::assertNull(MediaServerLibraryState::fromPlexSection(['key' => 'not-a-number']));
    }

    public function testFromPlexSectionCoercesMissingAndNonPositiveEpochsToNull(): void
    {
        $state = MediaServerLibraryState::fromPlexSection(['key' => '1', 'updatedAt' => 0]);

        self::assertNotNull($state);
        self::assertNull($state->uuid);
        self::assertNull($state->title);
        self::assertNull($state->remoteUpdatedAt); // 0 is not a real watermark
        self::assertNull($state->remoteScannedAt);
        self::assertNull($state->remoteContentChangedAt);
    }

    // Jellyfin/Emby

    public function testFromJellyfinLibraryUsesItemIdAndTheProbeStamp(): void
    {
        $state = MediaServerLibraryState::fromJellyfinFamilyLibrary([
            'ItemId'         => 'b0b6c93c185f583dbfc39c45b4e17951',
            'Name'           => 'Movies',
            'CollectionType' => 'movies',
            'Guid'           => null,
        ], 1770000000);

        self::assertNotNull($state);
        self::assertSame('b0b6c93c185f583dbfc39c45b4e17951', $state->libraryId);
        self::assertSame('Movies', $state->title);
        self::assertSame('movies', $state->libraryType);
        // The newest DateCreated is the ONLY signal these servers offer; the other two
        // stamps have no Jellyfin equivalent and must stay null rather than be faked.
        self::assertSame(1770000000, $state->remoteContentChangedAt);
        self::assertNull($state->remoteUpdatedAt);
        self::assertNull($state->remoteScannedAt);
        // /Library/VirtualFolders returns Guid: null on Jellyfin 10.11.11, and ItemId is
        // already the library_id. Restating it as the uuid would not be a second check.
        self::assertNull($state->uuid);
    }

    public function testFromJellyfinLibraryReturnsNullWithoutAnItemId(): void
    {
        self::assertNull(MediaServerLibraryState::fromJellyfinFamilyLibrary(['ItemId' => 'a'], 1)?->readsNfo, 'A server that lists no options does not say.');
        foreach ([[[], true], [['Nfo'], false], [['Emby Xml'], true]] as [$disabled, $reads]) {
            self::assertSame($reads, MediaServerLibraryState::fromJellyfinFamilyLibrary(['ItemId' => 'a', 'LibraryOptions' => ['DisabledLocalMetadataReaders' => $disabled]], 1)?->readsNfo);
        }
        self::assertNull(MediaServerLibraryState::fromJellyfinFamilyLibrary(['Name' => 'Movies'], 1));
        self::assertNull(MediaServerLibraryState::fromJellyfinFamilyLibrary(['ItemId' => '   '], 1));
    }

    /**
     * A failed or empty probe must not manufacture a stamp. See
     * {@see testAStateWithNoStampsNeverReadsAsFresh} for why that matters.
     */
    public function testFromJellyfinLibraryTreatsAMissingProbeAsNoStamp(): void
    {
        foreach ([null, 0, -5] as $probe) {
            $state = MediaServerLibraryState::fromJellyfinFamilyLibrary(['ItemId' => 'abc'], $probe);
            self::assertNotNull($state);
            self::assertNull($state->remoteContentChangedAt);
            self::assertFalse($state->hasFreshnessSignal());
        }
    }

    /**
     * The guard that keeps a no-signal library walkable. Two all-null tuples ARE equal,
     * so `isFreshAgainst()` alone would report "fresh" and skip the walk on every scan
     * forever. A library that could then never gain satellite rows. Callers gate on
     * `hasFreshnessSignal()` first, so no signal always means walk.
     */
    public function testAStateWithNoStampsNeverReadsAsFresh(): void
    {
        $blank = new MediaServerLibraryState('abc', null, 'Movies', 'movies', null, null, null);

        self::assertFalse($blank->hasFreshnessSignal());
        // The equality itself still holds, which is exactly why the separate guard exists.
        self::assertTrue($blank->isFreshAgainst(new MediaServerLibraryState('abc', null, 'Movies', 'movies', null, null, null)));
    }

    public function testHasFreshnessSignalIsTrueWhenAnySingleStampIsSet(): void
    {
        // Plex fills all three; Jellyfin fills only the third. Both must gate open.
        self::assertTrue((new MediaServerLibraryState('1', null, null, null, 100, 90, 80))->hasFreshnessSignal());
        self::assertTrue((new MediaServerLibraryState('a', null, null, null, null, null, 80))->hasFreshnessSignal());
        self::assertTrue((new MediaServerLibraryState('a', null, null, null, 100, null, null))->hasFreshnessSignal());
    }

    // Freshness comparison (service-neutral)

    public function testIsFreshWhenTupleAndUuidMatch(): void
    {
        $stored = new MediaServerLibraryState('1', 'u', 'T', 'movie', 100, 90, 80);
        $reported = new MediaServerLibraryState('1', 'u', 'RENAMED', 'movie', 100, 90, 80);

        // title drift is ignored. Only uuid + the stamp tuple matter.
        self::assertTrue($stored->isFreshAgainst($reported));
    }

    public function testIsStaleWhenAnyStampDiffers(): void
    {
        $stored = new MediaServerLibraryState('1', 'u', 'T', 'movie', 100, 90, 80);

        self::assertFalse($stored->isFreshAgainst(new MediaServerLibraryState('1', 'u', 'T', 'movie', 101, 90, 80)));
        self::assertFalse($stored->isFreshAgainst(new MediaServerLibraryState('1', 'u', 'T', 'movie', 100, 91, 80)));
        self::assertFalse($stored->isFreshAgainst(new MediaServerLibraryState('1', 'u', 'T', 'movie', 100, 90, 81)));
    }

    /** A Jellyfin library gains an item → its newest DateCreated advances → stale. */
    public function testAJellyfinLibraryGoesStaleWhenItsNewestItemAdvances(): void
    {
        $stored = new MediaServerLibraryState('abc', null, 'Music', 'music', null, null, 1770000000);
        $reported = new MediaServerLibraryState('abc', null, 'Music', 'music', null, null, 1770000900);

        self::assertFalse($stored->isFreshAgainst($reported));
        self::assertTrue($stored->isFreshAgainst(new MediaServerLibraryState('abc', null, 'Music', 'music', null, null, 1770000000)));
    }

    public function testIsStaleWhenStampMovesBackwards(): void
    {
        // A server restore/rebuild can lower the stamp; any difference is stale.
        $stored = new MediaServerLibraryState('1', 'u', 'T', 'movie', 100, 90, 80);
        self::assertFalse($stored->isFreshAgainst(new MediaServerLibraryState('1', 'u', 'T', 'movie', 50, 90, 80)));
    }

    public function testIsStaleWhenUuidDiffers(): void
    {
        $stored = new MediaServerLibraryState('1', 'u-old', 'T', 'movie', 100, 90, 80);
        self::assertFalse($stored->isFreshAgainst(new MediaServerLibraryState('1', 'u-new', 'T', 'movie', 100, 90, 80)));
    }

    public function testNullUuidsCompareEqual(): void
    {
        $stored = new MediaServerLibraryState('1', null, 'T', 'movie', 100, 90, 80);
        $reported = new MediaServerLibraryState('1', null, 'T', 'movie', 100, 90, 80);
        self::assertTrue($stored->isFreshAgainst($reported));
    }

    /** A server scan stamp permits freshness checks without the other two stamps. */
    public function testAScannedStampAloneIsAUsableFreshnessSignal(): void
    {
        self::assertTrue((new MediaServerLibraryState('1', null, null, null, null, 10, null))->hasFreshnessSignal());
    }

    /** The first section is valid while nonpositive remote stamps carry no freshness signal. */
    public function testPlexSectionOneAndZeroStampsHaveDistinctMeaning(): void
    {
        $state = MediaServerLibraryState::fromPlexSection(['key' => 1, 'updatedAt' => 1, 'scannedAt' => 0, 'contentChangedAt' => -1]);
        self::assertNotNull($state);
        self::assertSame('1', $state->libraryId);
        self::assertSame(1, $state->remoteUpdatedAt);
        self::assertNull($state->remoteScannedAt);
        self::assertNull($state->remoteContentChangedAt);
    }
}
