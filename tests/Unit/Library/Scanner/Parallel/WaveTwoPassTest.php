<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Parallel;

use App\Core\Utils\Json;
use App\Library\Scanner\Parallel\LaneScope;
use App\Library\Scanner\Parallel\WaveTwoPass;
use App\Library\Scanner\Parallel\WaveTwoPassKind;
use App\Library\Scanner\Parallel\WaveTwoPassResult;
use App\MediaManager\HeldBackAlbums;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerFeedTitles;
use App\MediaServer\Sync\MediaServerWalkCover;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;

/**
 * A wave 2 lane makes its passes in its own process, so every value the scanning process decided
 * for a pass reaches the lane through the scope file, and every count and set the pass wrote
 * comes back through the summary. See docs/LIBRARY_SCAN_CONTRACT.md "Wave 2 reads its sources
 * side by side".
 */
final class WaveTwoPassTest extends TestCase
{
    /** A pass reads back as it was saved. */
    public function testAPassReadsBackAsItWasSaved(): void
    {
        $pass = new WaveTwoPass(
            WaveTwoPassKind::ServerGrowth,
            'titles read during the scan',
            1,
            false,
            ['/media/TV/Show', '/media/Music/Artist/Album'],
            force: true,
            preferBulkPathLookup: true,
            respectWatermark: false,
            fullWalk: true,
            musicSections: MusicSectionMode::Exclude,
            pendingTitlePaths: ['emby_2' => ['/media/TV/Show'], 'jellyfin_main' => ['/media/Movies/Film (2001)']],
            feedTitles: ['emby_2' => new MediaServerFeedTitles(['/media/TV/Show'], ['/media/TV/Show' => ['a1', 'a2']])],
            walkCovers: ['emby_2' => new MediaServerWalkCover(['/media/TV/Show'], ['/media/TV/Other'], ['/media/TV'])],
            heldBack: new HeldBackAlbums([11, 12], [3]),
        );

        $read = WaveTwoPass::fromSaved(Json::decodeStored((string) Json::encodeStored($pass->toSaved()), $error));

        self::assertNull($error);
        self::assertNotNull($read);
        self::assertSame($pass->toSaved(), $read->toSaved());
        self::assertSame(['emby_2', 'jellyfin_main'], array_keys($read->pendingTitlePaths));
        self::assertSame(MusicSectionMode::Exclude, $read->musicSections);
        self::assertTrue($read->walkCovers['emby_2']->counts('/media/TV/Other/Season 1/e1.mkv'));
        self::assertTrue($read->walkCovers['emby_2']->fills('/media/TV'));
        self::assertSame([11, 12], $read->heldBack?->titleIds);
        self::assertTrue($read->heldBack->completeFullSyncOf(3));
        self::assertFalse($read->heldBack->completeFullSyncOf(4));
    }

    /** A value of another shape reads as no pass, and the scope then carries none. */
    public function testAValueOfAnotherShapeIsNoPass(): void
    {
        self::assertNull(WaveTwoPass::fromSaved(['kind' => 'nothing']));
        self::assertNull(WaveTwoPass::fromSaved('music'));
    }

    /** A lane's scope file carries its passes in order, and a wave 1 lane's carries none. */
    public function testALaneScopeCarriesItsPassesInOrder(): void
    {
        $lane = ScanPhases::lane('jellyfin');
        $scope = new LaneScope($lane, [], [], 7, 99, '/tmp/progress.ndjson', waveTwoPasses: [
            new WaveTwoPass(WaveTwoPassKind::ServerMusic, 'music', 2, true, ['/media/Music/Album'], musicSections: MusicSectionMode::Only),
            new WaveTwoPass(WaveTwoPassKind::ServerGrowth, 'titles read during the scan', 1, false, ['/media/TV/Show']),
        ]);

        $read = LaneScope::decode($scope->encode()->getValue())->getValue();

        self::assertTrue($read->isWaveTwo());
        self::assertSame([WaveTwoPassKind::ServerMusic, WaveTwoPassKind::ServerGrowth], array_map(static fn(WaveTwoPass $pass): WaveTwoPassKind => $pass->kind, $read->waveTwoPasses));
        self::assertFalse(LaneScope::decode((new LaneScope($lane, ['/a'], [], 0, 1, ''))->encode()->getValue())->getValue()->isWaveTwo());
    }

    /** Every count and set of a media server's stats comes back from the lane's summary. */
    public function testAMediaServerPassResultKeepsEveryCountAndSet(): void
    {
        $counts = [];
        foreach (['titles', 'groups', 'members', 'files', 'unmatchedFiles', 'filesOutsidePaths', 'swept', 'peopleLinks', 'pagesFailed', 'listingsMoved', 'sectionsSkipped', 'sectionsFresh', 'sectionsOutOfScope', 'titlesEnriched', 'entriesEnriched', 'filesEnriched', 'entriesUnplaced', 'placedFailures'] as $index => $name) {
            $counts[$name] = $index + 1;
        }
        $summary = [
            'counts' => $counts,
            'paused' => 'the server asked Tabularr to wait',
            'stoppedEarly' => true,
            'touchedTitleIds' => [3, 4],
            'tagsReadTitleIds' => [4],
            'goneTitleIds' => [[5, ['r1', '22']]],
            'renumberedAlbumIds' => [6],
            'failedFolders' => ['/media/Music'],
            'readFolders' => ['/media/TV', '/media/Movies'],
            'changedRows' => ['titles' => [3], 'volumes' => [8], 'entries' => [9], 'files' => [10, 11]],
        ];
        $result = new WaveTwoPassResult(WaveTwoPassKind::ServerMusic, serverStats: ['emby_2' => MediaServerSyncStats::fromSummary($summary)]);

        $read = WaveTwoPassResult::fromSaved(json_decode((string) json_encode($result->toSaved()), true));

        self::assertNotNull($read);
        self::assertNotNull($read->serverStats);
        self::assertSame(['emby_2'], array_keys($read->serverStats));
        self::assertSame($summary, $read->serverStats['emby_2']->toSummary());
    }

    /** A media server's pass that threw comes back without stats, which reads as every connection failed. */
    public function testAPassThatThrewComesBackWithoutStats(): void
    {
        $read = WaveTwoPassResult::fromSaved((new WaveTwoPassResult(WaveTwoPassKind::ServerGrowth))->toSaved());

        self::assertNotNull($read);
        self::assertNull($read->serverStats);
        self::assertNull($read->managerStats);
    }

    /** Every count and set of a media manager's stats comes back from the lane's summary. */
    public function testAMediaManagerPassResultKeepsEveryCountAndSet(): void
    {
        $summary = [
            'skipped' => 2,
            'failed' => 1,
            'firstFailures' => [['title' => 'Album', 'reason' => 'Lidarr did not answer.']],
            'unlisted' => ['notListed:["Lidarr","/media/Music"]' => 2, 'listsNothing:["Lidarr"]' => 1, 'listsOthers:["Lidarr"]' => 1, 'folder:["Lidarr","/media/Music"]' => 1, 'elsewhere:["Lidarr","/media/Music","/music"]' => 2],
            'firstNotListed' => ['Lidarr' => ['Another Album', 'A Third Album']],
            'leftOpen' => 1,
            'syncedTitleIds' => [3, 4],
            'changedTitleIds' => [4],
            'upsertedFileIds' => [7, 8],
            'changedRows' => ['titles' => [4], 'volumes' => [], 'entries' => [], 'files' => [7]],
            'renamedTags' => [[12, [1, 2]]],
            'renamedCustomFormats' => [[12, [5]]],
            'filesFetched' => 40,
            'filesStale' => 3,
            'unplacedTitleIds' => [9],
            'fullSyncs' => [12],
        ];
        $result = new WaveTwoPassResult(WaveTwoPassKind::ManagerScoped, managerStats: MediaManagerSyncStats::fromSummary($summary));

        $read = WaveTwoPassResult::fromSaved(json_decode((string) json_encode($result->toSaved()), true));

        self::assertNotNull($read?->managerStats);
        self::assertSame($summary, $read->managerStats->toSummary());
        self::assertSame(2, $read->managerStats->getSkipped());
    }
}
