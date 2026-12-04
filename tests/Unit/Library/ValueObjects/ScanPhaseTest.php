<?php

declare(strict_types=1);

namespace Tests\Unit\Library\ValueObjects;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionScanWeights;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\Scanner\Parallel\EnrichmentLane;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Scanner\ScanPhases;

/**
 * The scan's phases come from the connection catalog: two fixed phases, then one per media
 * manager, media server and metadata provider type, each named by its type string.
 */
final class ScanPhaseTest extends TestCase
{
    protected function tearDown(): void
    {
        FakeConnectionModule::$descriptors = [];
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
    }

    public function testThePhasesFollowTheCatalogsOrderBetweenTheFixedOnes(): void
    {
        self::assertSame(
            [
                'reconcile',
                'companions',
                'nfo',
                'mediainfo',
                ...ConnectionRole::MediaManager->types(),
                ...ConnectionRole::MediaServer->types(),
                'unlisted',
                ...ConnectionRole::MetadataProvider->types(),
                'merge',
            ],
            array_map(static fn(ScanPhase $phase): string => $phase->value, ScanPhase::ordered()),
        );
    }

    /** The tail phases count what they walk, and a media server's row counts items in its note. */
    public function testTheTailPhasesKeepTheirOwnWordsAndUnits(): void
    {
        self::assertSame(
            [
                ['Matching companion files', 'Companion files', 'titles'],
                ['Reading NFO files', 'NFO files', 'files'],
                ['Checking unlisted files', 'Unlisted files', 'files'],
                ['Merging metadata', 'Metadata merge', 'titles'],
            ],
            array_map(
                static fn(ScanPhase $phase): array => [$phase->label(), $phase->shortLabel(), $phase->unit()],
                [ScanPhase::companions(), ScanPhase::nfo(), ScanPhase::unlisted(), ScanPhase::merge()],
            ),
        );
        self::assertSame(
            [true, true, false],
            [ScanPhase::merge()->showsUnitCount(), ScanPhases::of('sonarr')->showsUnitCount(), ScanPhases::of('emby')->showsUnitCount()],
        );
        self::assertSame(
            [false, false, true, true],
            [ScanPhase::merge()->isLaneable(), ScanPhase::mediaInfo()->isLaneable(), ScanPhases::of('sonarr')->isLaneable(), ScanPhases::of('plex')->isLaneable()],
        );
    }

    /** One instance per value, so `===` and `in_array(..., true)` compare phases. */
    /**
     * A changed file enters the ledger with its category when some source names it, and with
     * none, which every source reads, when no source does.
     */
    public function testAChangedFileOfAKindNoSourceNamesIsEverySourcesChange(): void
    {
        self::assertSame('video', ScanPhase::changedFileCategory('MKV'));
        self::assertSame('text', ScanPhase::changedFileCategory('nfo'));
        self::assertSame('image', ScanPhase::changedFileCategory('jpg'));
        self::assertNull(ScanPhase::changedFileCategory('iso'));
        self::assertNull(ScanPhase::changedFileCategory('strm'));
        self::assertNull(ScanPhase::changedFileCategory(''));
        self::assertTrue(ScanPhase::mediaManagersRead(null));
        self::assertFalse(ScanPhase::mediaManagersRead('text'));
    }

    public function testEachValueHasOneInstance(): void
    {
        self::assertSame(ScanPhase::reconcile(), ScanPhase::tryFrom('reconcile'));
        self::assertSame(ScanPhase::mediaInfo(), ScanPhase::tryFrom('mediainfo'));
        self::assertSame(ScanPhase::forType('plex'), ScanPhase::tryFrom('plex'));
        self::assertSame(ScanPhase::mediaManagers()[0], ScanPhase::forType(ConnectionRole::MediaManager->types()[0]));
    }

    /** A processing type and an unknown value have no phase. */
    public function testOnlyMediaManagersAndMediaServersHaveAPhase(): void
    {
        self::assertNull(ScanPhase::forType('tdarr'));
        self::assertNull(ScanPhase::tryFrom('nonesuch'));
        self::assertNull(ScanPhase::tryFrom(''));
    }

    public function testAConnectionPhaseTakesItsWordsAndWeightsFromItsDescriptor(): void
    {
        $plex = ScanPhase::forType('plex');
        $lidarr = ScanPhase::forType('lidarr');
        self::assertNotNull($plex);
        self::assertNotNull($lidarr);

        self::assertSame('Updating Plex data', $plex->label());
        self::assertSame('Plex', $plex->shortLabel());
        self::assertSame('libraries', $plex->unit());
        self::assertSame(6, $plex->weight());
        self::assertSame('albums', $lidarr->unit());
        self::assertSame('plex', $plex->mediaServerType());
        self::assertNull($plex->mediaManagerType());
        self::assertSame('lidarr', $lidarr->mediaManagerType());
    }

    /**
     * A scan lane goes by its type's short name where it has one, and by its label otherwise.
     * Every other place keeps the label, so TheTVDB is still credited by its full name.
     */
    public function testALaneGoesByItsTypesShortName(): void
    {
        $tvdb = ScanPhase::forType('thetvdb');
        $tmdb = ScanPhase::forType('themoviedb');
        $plex = ScanPhase::forType('plex');
        self::assertNotNull($tvdb);
        self::assertNotNull($tmdb);
        self::assertNotNull($plex);

        self::assertSame('TVDB', $tvdb->laneLabel());
        self::assertSame('TVDB', $tvdb->shortLabel());
        self::assertSame('Updating TVDB data', $tvdb->label());
        self::assertSame('TMDB', $tmdb->laneLabel());
        self::assertSame('Plex', $plex->laneLabel());
        self::assertSame('MediaInfo', ScanPhase::mediaInfo()->laneLabel());
    }

    public function testTheFixedPhasesKeepTheirOwnWords(): void
    {
        self::assertSame('Scanning files', ScanPhase::reconcile()->label());
        self::assertSame('Files', ScanPhase::reconcile()->shortLabel());
        self::assertSame('Reading MediaInfo', ScanPhase::mediaInfo()->label());
        self::assertSame('MediaInfo', ScanPhase::mediaInfo()->shortLabel());
        self::assertSame('files', ScanPhase::mediaInfo()->unit());
        self::assertSame(45, ScanPhase::reconcile()->weight());
        self::assertSame(30, ScanPhase::mediaInfo()->weight());
        self::assertNull(ScanPhase::reconcile()->mediaManagerType());
        self::assertNull(ScanPhase::mediaInfo()->mediaServerType());
    }

    /** A connection type can never take a fixed phase's value, which would make the two one phase. */
    public function testTheFixedPhaseValuesAreReservedTypes(): void
    {
        foreach ([ScanPhase::reconcile(), ScanPhase::companions(), ScanPhase::mediaInfo(), ScanPhase::unlisted(), ScanPhase::merge()] as $phase) {
            self::assertContains($phase->value, ConnectionTypes::RESERVED_TYPES);
        }
    }

    /** The media manager whose library holds music is the one whose albums a scan may defer. */
    public function testOnlyTheMusicMediaManagerSyncsMusicAlbums(): void
    {
        $music = array_values(array_filter(
            ScanPhase::ordered(),
            static fn(ScanPhase $phase): bool => $phase->syncsMusicAlbums(),
        ));

        self::assertSame([ScanPhase::forType('lidarr')], $music);
    }

    /**
     * A type added to the catalog gets its phase, its lane, a place in the plan and Scan &
     * Update coverage, with the default weights when it calibrates none.
     */
    public function testANewMediaServerTypeGetsItsPhaseLaneAndScanAndUpdateCoverage(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'FakeServer', 9100, null, ScanRequests::Off, scanUnit: 'libraries'),
        ];
        ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);

        $phase = ScanPhase::forType('fakeserver');
        self::assertNotNull($phase);
        $mediaServers = ScanPhase::mediaServers();
        self::assertSame($phase, end($mediaServers));
        self::assertSame('Updating FakeServer data', $phase->label());
        self::assertSame((new ConnectionScanWeights())->baseline, $phase->weight());

        $lane = EnrichmentLane::forPhase($phase);
        self::assertNotNull($lane);
        self::assertSame('fakeserver', $lane->value);
        self::assertSame($lane, EnrichmentLane::tryFrom('fakeserver'));

        $gates = ScanGates::scanAndUpdate();
        self::assertTrue($gates->forcesMediaServer('fakeserver'));
        self::assertTrue(ScanPlan::fromGates($gates, ['fakeserver'])->includes($phase));
        self::assertTrue(ScanPlan::fromGates(ScanGates::scan(), ['fakeserver'])->includes($phase));
        self::assertFalse(ScanPlan::fromGates(ScanGates::forcePopulateMediaServer('plex'), ['fakeserver'])->includes($phase));
    }

    /** No lane runs the two fixed phases. */
    public function testTheFixedPhasesHaveNoLane(): void
    {
        self::assertNull(EnrichmentLane::forPhase(ScanPhase::reconcile()));
        self::assertNull(EnrichmentLane::forPhase(ScanPhase::mediaInfo()));
        self::assertNull(EnrichmentLane::forPhase(ScanPhase::companions()));
        self::assertNull(EnrichmentLane::forPhase(ScanPhase::unlisted()));
        self::assertNull(EnrichmentLane::forPhase(ScanPhase::merge()));
        self::assertNull(EnrichmentLane::tryFrom('mediainfo'));
        self::assertNull(EnrichmentLane::tryFrom('tdarr'));
    }
}
