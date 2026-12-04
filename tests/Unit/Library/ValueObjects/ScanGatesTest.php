<?php

declare(strict_types=1);

namespace Tests\Unit\Library\ValueObjects;

use App\Library\ValueObjects\ScanGates;
use App\MetadataProvider\Models\MetadataProviderPassKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the Plex gates: the presets, the
 * kebab-case name mapping, the scan-family task ids, and the populate/force
 * mutual-exclusion helper stay parallel to the Servarr gates.
 */
final class ScanGatesTest extends TestCase
{
    public function testScanPresetGapFillsBothSources(): void
    {
        $gates = ScanGates::scan();
        self::assertTrue($gates->populateServarr);
        self::assertTrue($gates->populatePlex);
        self::assertFalse($gates->forcesMediaServer('plex'));
        self::assertTrue($gates->shouldPopulatePlex());
    }

    public function testScanAndUpdateForcesBothSources(): void
    {
        $gates = ScanGates::scanAndUpdate();
        self::assertTrue($gates->forcePopulateServarr);
        self::assertTrue($gates->forcesMediaServer('plex'));
        self::assertTrue($gates->forcesMediaServer('jellyfin'));
        self::assertTrue($gates->forcesMediaServer('emby'));
        self::assertTrue($gates->reparseAbsoluteNumbers);
        // Force subsumes the gap-fill. ShouldPopulate* is false when force is on.
        self::assertFalse($gates->shouldPopulatePlex());
    }

    /**
     * Deep Scan & Update is Scan & Update with a full Jellyfin and Emby walk, every metadata
     * provider fetching every title, and the recheck that makes those passes and the NFO read
     * write only what differs.
     */
    public function testDeepScanAndUpdateRechecksEverySourceButMediaInfo(): void
    {
        $regular = ScanGates::scanAndUpdate();
        $deep = ScanGates::deepScanAndUpdate();

        self::assertEquals(
            new ScanGates(
                reconcileFiles: $regular->reconcileFiles,
                populateMediaInfo: $regular->populateMediaInfo,
                forcePopulateMediaInfo: $regular->forcePopulateMediaInfo,
                populateServarr: $regular->populateServarr,
                forcePopulateServarr: $regular->forcePopulateServarr,
                populatePlex: $regular->populatePlex,
                forcedMediaServers: $regular->forcedMediaServers,
                fullMediaServerWalk: true,
                reparseAbsoluteNumbers: true,
                metadataProviderPasses: ScanGates::everyMetadataProvider(MetadataProviderPassKind::Every),
                recheck: true,
            ),
            $deep,
        );
        self::assertFalse($regular->recheck, 'Scan & Update fetches only what is missing from a provider.');
        self::assertFalse($deep->forceReadNfo, 'The recheck reads every NFO file and compares it, which is not Get Latest from NFO Files.');
        self::assertTrue($deep->covers(ScanGates::searchMissingMetadataProvider('themoviedb')));
        self::assertFalse(ScanGates::forcePopulateAll()->covers($deep), 'Only a recheck covers a recheck.');
        self::assertSame('deep-scan-and-update', $deep->presetName());
    }

    public function testForcePopulatePlexPresetIsPlexOnly(): void
    {
        $gates = ScanGates::forcePopulateMediaServer('plex');
        self::assertTrue($gates->forcesMediaServer('plex'));
        self::assertFalse($gates->forcesMediaServer('jellyfin'));
        self::assertFalse($gates->forcesMediaServer('emby'));
        self::assertFalse($gates->reconcileFiles);
        self::assertFalse($gates->forcePopulateServarr);
        self::assertFalse($gates->populateMediaInfo);
        self::assertTrue($gates->hasAnyGateEnabled());
    }

    public function testAbsoluteNumberPresetIsAReconcileGate(): void
    {
        $gates = ScanGates::reparseAbsoluteNumbers();

        self::assertTrue($gates->reconcileFiles);
        self::assertTrue($gates->reparseAbsoluteNumbers);
        self::assertTrue($gates->shouldPopulateMediaInfo(), 'a file the walk adds is queued for the media-info phase');
        self::assertFalse($gates->forcePopulateMediaInfo);
        self::assertFalse($gates->populateServarr);
        self::assertTrue($gates->hasAnyGateEnabled());
        self::assertTrue((new ScanGates(reparseAbsoluteNumbers: true))->hasAnyGateEnabled());
        self::assertSame('force-absolute-numbers', $gates->presetName());
    }

    public function testForcePopulateAllIncludesPlex(): void
    {
        $gates = ScanGates::forcePopulateAll();
        self::assertTrue($gates->forcePopulateMediaInfo);
        self::assertTrue($gates->forcePopulateServarr);
        self::assertTrue($gates->forcesMediaServer('plex'));
        self::assertTrue($gates->forcesMediaServer('jellyfin'));
        self::assertTrue($gates->forcesMediaServer('emby'));
    }

    public function testFromStringResolvesEachMediaServerPresetSeparately(): void
    {
        self::assertTrue(ScanGates::fromString('force-populate-plex')->forcesMediaServer('plex'));
        self::assertTrue(ScanGates::fromString('force-populate-jellyfin')->forcesMediaServer('jellyfin'));
        self::assertTrue(ScanGates::fromString('force-populate-emby')->forcesMediaServer('emby'));
    }

    /**
     * `presetName()` is the inverse of `fromString()`, and it is what puts `scan_gates`
     * back into a launch payload. So a preset that does not survive the round trip
     * silently launches a scan of a DIFFERENT shape than the one the user picked, and
     * reports success. It is a most-specific-first ladder over overlapping flags, which
     * is exactly the shape that breaks when a preset is added in the wrong position.
     *
     * The list is spelled out rather than derived: these strings are the persisted form
     * (schedules, CLI `--option`, task payloads), so a name silently disappearing from
     * the parser has to fail here.
     */
    #[DataProvider('everyPresetName')]
    public function testEveryPresetSurvivesTheGatesRoundTrip(string $preset): void
    {
        self::assertSame($preset, ScanGates::fromString($preset)->presetName());
    }

    /** @return \Generator<string, array{string}> */
    public static function everyPresetName(): \Generator
    {
        yield 'scan' => ['scan'];
        yield 'scan-and-update' => ['scan-and-update'];
        yield 'deep-scan-and-update' => ['deep-scan-and-update'];
        yield 'force-populate-mediainfo' => ['force-populate-mediainfo'];
        yield 'force-absolute-numbers' => ['force-absolute-numbers'];
        yield 'force-populate-servarr' => ['force-populate-servarr'];
        yield 'force-populate-plex' => ['force-populate-plex'];
        yield 'force-populate-jellyfin' => ['force-populate-jellyfin'];
        yield 'force-populate-emby' => ['force-populate-emby'];
        yield 'force-populate-all' => ['force-populate-all'];
        yield 'force-read-nfo' => ['force-read-nfo'];
        yield 'search-missing-themoviedb' => ['search-missing-themoviedb'];
        yield 'search-missing-thetvdb' => ['search-missing-thetvdb'];
        yield 'fetch-owed-themoviedb' => ['fetch-owed-themoviedb'];
        yield 'fetch-owed-thetvdb' => ['fetch-owed-thetvdb'];
    }

    /**
     * Each shipped media server keeps the preset key and gates it had before they came from the
     * catalog. Schedules store the preset, so a change here strands them.
     *
     * @return iterable<string, array{string, string, ScanGates}>
     */
    public static function shippedMediaServers(): iterable
    {
        yield 'plex' => ['plex', 'force-populate-plex', new ScanGates(forcedMediaServers: ['plex'])];
        yield 'jellyfin' => ['jellyfin', 'force-populate-jellyfin', new ScanGates(forcedMediaServers: ['jellyfin'], fullMediaServerWalk: true)];
        yield 'emby' => ['emby', 'force-populate-emby', new ScanGates(forcedMediaServers: ['emby'], fullMediaServerWalk: true)];
    }

    #[DataProvider('shippedMediaServers')]
    public function testEachShippedMediaServerKeepsItsPresetAndGates(string $type, string $preset, ScanGates $gates): void
    {
        self::assertSame($preset, ScanGates::mediaServerPreset($type));
        self::assertEquals($gates, ScanGates::forcePopulateMediaServer($type));
        self::assertEquals($gates, ScanGates::fromString($preset));
        self::assertSame($preset, ScanGates::fromString($preset)->presetName());
    }

    /**
     * A word that a fixed preset already holds in the media server shape is reserved, so no
     * media server type can take its preset.
     */
    public function testEveryWordAFixedPresetHoldsInAMediaServerShapeIsReserved(): void
    {
        $words = [];
        foreach (['force-populate-mediainfo', 'force-populate-servarr', 'force-populate-all'] as $preset) {
            self::assertNotEquals(ScanGates::scanAndUpdate(), ScanGates::fromString($preset), $preset . ' is a fixed preset');
            $words[] = substr($preset, strlen('force-populate-'));
        }

        self::assertSame([], array_values(array_diff($words, \App\Connections\Registry\ConnectionTypes::RESERVED_TYPES)));
    }

    /** A type that is no media server gets no preset and no gates. */
    public function testATypeThatIsNoMediaServerHasNoForcePreset(): void
    {
        self::assertFalse(ScanGates::forcePopulateMediaServer('sonarr')->hasAnyGateEnabled());
        self::assertSame('scan-and-update', ScanGates::fromString('force-populate-sonarr')->presetName());
    }

    /**
     *  The three-tier policy in one assertion.
     *
     * `scan-and-update` and the Jellyfin-family `force-populate-*` presets both raise a
     * force gate, so the ONLY thing separating the daily refresh from the deep re-read is
     * this second flag.
     * Setting it on `scanAndUpdate()` would silently restore the 2 h 39 m walk this whole
     * change exists to remove; clearing it on the explicit Jellyfin or Emby presets would
     * leave the user with no way to distrust the incremental baseline and force a full read.
     */
    public function testOnlyTheDeepTierAsksForAFullMediaServerWalk(): void
    {
        self::assertFalse(
            ScanGates::scanAndUpdate()->fullMediaServerWalk,
            'Scan & Update refreshes metadata incrementally — it must not demand a full re-read',
        );
        self::assertFalse(ScanGates::scan()->fullMediaServerWalk);
        self::assertFalse(ScanGates::forcePopulateMediaServer('plex')->fullMediaServerWalk);
        self::assertTrue(ScanGates::forcePopulateMediaServer('jellyfin')->fullMediaServerWalk);
        self::assertTrue(ScanGates::forcePopulateMediaServer('emby')->fullMediaServerWalk);
        self::assertTrue(ScanGates::forcePopulateAll()->fullMediaServerWalk);
        self::assertTrue(ScanGates::deepScanAndUpdate()->fullMediaServerWalk);
        self::assertTrue(ScanGates::fromString('force-populate-jellyfin')->fullMediaServerWalk);
        self::assertTrue(ScanGates::fromString('force-populate-emby')->fullMediaServerWalk);
        self::assertFalse(ScanGates::fromString('scan-and-update')->fullMediaServerWalk);
    }

    /**
     * `fullMediaServerWalk` is a modifier, not a gate: on its own it schedules a scan
     * with nothing to do, and counting it as a gate would let an empty preset look
     * runnable.
     */
    public function testAFullWalkFlagAloneIsNotAGate(): void
    {
        self::assertFalse((new ScanGates(fullMediaServerWalk: true))->hasAnyGateEnabled());
    }

    public function testDeepScanAndUpdateCoversScanAndUpdateButNotTheReverse(): void
    {
        self::assertTrue(ScanGates::deepScanAndUpdate()->covers(ScanGates::scanAndUpdate()));
        self::assertFalse(ScanGates::scanAndUpdate()->covers(ScanGates::deepScanAndUpdate()));
    }

    public function testEveryPresetCoversItself(): void
    {
        foreach (['scan', 'scan-and-update', 'deep-scan-and-update', 'force-populate-mediainfo', 'force-absolute-numbers', 'force-populate-servarr', 'force-populate-all', 'force-populate-plex', 'force-populate-jellyfin'] as $preset) {
            $gates = ScanGates::fromString($preset);
            self::assertTrue($gates->covers($gates), $preset);
        }
    }

    public function testForcePopulateAllCoversEachSingleSource(): void
    {
        $all = ScanGates::forcePopulateAll();

        self::assertTrue($all->covers(ScanGates::forcePopulateMediaInfo()));
        self::assertTrue($all->covers(ScanGates::forcePopulateServarr()));
        self::assertTrue($all->covers(ScanGates::forcePopulateMediaServer('plex')));
        self::assertTrue($all->covers(ScanGates::forcePopulateMediaServer('jellyfin')));
        self::assertFalse($all->covers(ScanGates::scanAndUpdate()), 'It discovers no files.');
    }

    /** A force gate does what its gap-fill does, so Scan & Update covers a plain scan. */
    public function testAForceGateCoversItsGapFill(): void
    {
        self::assertTrue(ScanGates::scanAndUpdate()->covers(ScanGates::scan()));
        self::assertFalse(ScanGates::scan()->covers(ScanGates::scanAndUpdate()));
    }

    /**
     * Search Missing runs one provider's Missing pass and nothing else, so it reads no disk. Its
     * name must not read back as the provider's Update, which fetches every title again.
     */
    public function testSearchMissingIsOneProvidersMissingPassAndNothingElse(): void
    {
        $gates = ScanGates::searchMissingMetadataProvider('themoviedb');

        self::assertEquals(new ScanGates(metadataProviderPasses: ['themoviedb' => MetadataProviderPassKind::Missing]), $gates);
        self::assertFalse($gates->reconcileFiles);
        self::assertSame('search-missing-themoviedb', $gates->presetName());
        self::assertSame('themoviedb', ScanGates::searchMissingProviderOf('search-missing-themoviedb'));
        self::assertNull(ScanGates::searchMissingProviderOf('search-missing-plex'));
        self::assertSame('scan-and-update', ScanGates::fromString('search-missing-plex')->presetName());
    }

    /** It asks for what is owed and nothing else, and every other pass of the provider does that too. */
    public function testFetchOwedIsOneProvidersOwedPassAlone(): void
    {
        $owed = ScanGates::fetchOwedMetadataProvider('themoviedb');

        self::assertEquals(new ScanGates(metadataProviderPasses: ['themoviedb' => MetadataProviderPassKind::Owed]), $owed);
        self::assertFalse(MetadataProviderPassKind::Owed->searches());
        self::assertNull(ScanGates::fetchOwedProviderOf('fetch-owed-plex'));
        foreach ([ScanGates::scan(), ScanGates::searchMissingMetadataProvider('themoviedb'), ScanGates::forcePopulateMetadataProvider('themoviedb'), ScanGates::refreshMetadataProviders()] as $wider) {
            self::assertTrue($wider->covers($owed), $wider->presetName());
            self::assertFalse($owed->covers($wider), $wider->presetName());
        }
        self::assertFalse(ScanGates::fetchOwedMetadataProvider('thetvdb')->covers($owed));
    }

    /** The provider's Update and Scan & Update each do what Search Missing does, and it does neither. */
    public function testTheWiderPassesCoverSearchMissing(): void
    {
        $missing = ScanGates::searchMissingMetadataProvider('thetvdb');

        self::assertTrue(ScanGates::forcePopulateMetadataProvider('thetvdb')->covers($missing));
        self::assertTrue(ScanGates::scanAndUpdate()->covers($missing));
        self::assertFalse($missing->covers(ScanGates::forcePopulateMetadataProvider('thetvdb')));
        self::assertFalse(ScanGates::searchMissingMetadataProvider('themoviedb')->covers($missing));
    }

    /** A queued forced read is not swallowed by a scan, which reads only what changed. */
    public function testAForcedNfoReadIsCoveredByItselfAlone(): void
    {
        $forced = ScanGates::forceReadNfo();

        self::assertTrue($forced->hasAnyGateEnabled());
        self::assertTrue($forced->covers($forced));
        foreach ([ScanGates::scan(), ScanGates::scanAndUpdate(), ScanGates::deepScanAndUpdate(), ScanGates::forcePopulateAll()] as $other) {
            self::assertFalse($other->covers($forced));
            self::assertFalse($forced->covers($other));
        }
    }

    public function testOneMediaServerDoesNotCoverAnother(): void
    {
        self::assertFalse(ScanGates::forcePopulateMediaServer('plex')->covers(ScanGates::forcePopulateMediaServer('emby')));
        self::assertFalse(ScanGates::forcePopulateServarr()->covers(ScanGates::forcePopulateMediaInfo()));
    }

    /**
     * A scan that leaves MediaInfo unread runs no gap fill, and is still the same scan to
     * everything that compares runs, because a scan the folder watcher queues under the same
     * setting leaves it unread too. A forced read of MediaInfo is a person's request and runs.
     */
    public function testAScanThatLeavesMediaInfoUnreadRunsNoGapFillAndIsStillTheSameScan(): void
    {
        foreach ([ScanGates::scan(), ScanGates::scanAndUpdate(), ScanGates::deepScanAndUpdate(), ScanGates::reparseAbsoluteNumbers()] as $gates) {
            $left = $gates->leavingMediaInfoUnread();

            self::assertTrue($gates->shouldPopulateMediaInfo());
            self::assertFalse($left->shouldPopulateMediaInfo());
            self::assertTrue($left->leavesMediaInfoUnread);
            self::assertSame($gates->presetName(), $left->presetName());
            self::assertTrue($left->covers($gates));
            self::assertTrue($gates->covers($left));
        }

        $forced = ScanGates::forcePopulateMediaInfo()->leavingMediaInfoUnread();
        self::assertTrue($forced->forcePopulateMediaInfo);
        self::assertFalse(ScanGates::forcePopulateMediaInfo()->leavesMediaInfoUnread);
        self::assertTrue(ScanGates::forcePopulateAll()->leavingMediaInfoUnread()->forcePopulateMediaInfo);
    }

    /**
     * Scan & Update and Deep Scan & Update read once more the files whose MediaInfo reads
     * timed out. A plain scan does not, a forced read asks every file anyway, and a scan that
     * leaves MediaInfo unread reads none.
     */
    public function testOnlyScanAndUpdateReadsTheFilesWhoseReadsTimedOutOnceMore(): void
    {
        self::assertTrue(ScanGates::scanAndUpdate()->readsTimedOutFilesOnceMore());
        self::assertTrue(ScanGates::deepScanAndUpdate()->readsTimedOutFilesOnceMore());

        self::assertFalse(ScanGates::scan()->readsTimedOutFilesOnceMore());
        self::assertFalse(ScanGates::forcePopulateAll()->readsTimedOutFilesOnceMore());
        self::assertFalse(ScanGates::forcePopulateMediaInfo()->readsTimedOutFilesOnceMore());
        self::assertFalse(ScanGates::scanAndUpdate()->leavingMediaInfoUnread()->readsTimedOutFilesOnceMore());
        self::assertFalse(ScanGates::reparseAbsoluteNumbers()->readsTimedOutFilesOnceMore());
    }
}
