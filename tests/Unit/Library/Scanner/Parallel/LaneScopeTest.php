<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Parallel;

use App\Library\Scanner\Parallel\LaneScope;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;

/**
 * The parent-to-child handoff (docs/LIBRARY_SCAN_CONTRACT.md "Running phases in parallel").
 *
 * This is a process boundary, so a decode that quietly returns something plausible is
 * worse than one that fails: a lane child with the wrong scope enriches the wrong
 * titles and reports success.
 */
final class LaneScopeTest extends TestCase
{
    private function sampleScope(): LaneScope
    {
        return new LaneScope(
            ScanPhases::lane('sonarr'),
            ['/media/Series/Show', '/media/Movies/Film (2001)'],
            ['/media/Series', '/media/Movies'],
            27_667,
            9_912,
            '/tmp/lane_sonarr_progress.ndjson',
        );
    }

    public function testItSurvivesTheRoundTripThroughTheFile(): void
    {
        $encoded = $this->sampleScope()->encode();
        self::assertTrue($encoded->isSuccess());

        $decoded = LaneScope::decode($encoded->getValue());
        self::assertTrue($decoded->isSuccess());

        $scope = $decoded->getValue();
        self::assertSame(ScanPhases::lane('sonarr'), $scope->lane);
        self::assertSame(['/media/Series/Show', '/media/Movies/Film (2001)'], $scope->titlePaths);
        self::assertSame(['/media/Series', '/media/Movies'], $scope->scanDirectories);
        self::assertSame(27_667, $scope->cancelJobId);
        // The child exits when this process is gone; losing it would orphan the lane.
        self::assertSame(9_912, $scope->parentPid);
        self::assertSame('/tmp/lane_sonarr_progress.ndjson', $scope->progressFile);
    }

    public function testAnUnknownLaneIsRejectedRatherThanDefaulted(): void
    {
        $decoded = LaneScope::decode('{"lane":"servarr","titlePaths":[]}');

        self::assertTrue($decoded->isFailure());
        self::assertStringContainsString('unknown lane', $decoded->getMessage());
    }

    public function testMalformedJsonIsAFailureNotAnEmptyScope(): void
    {
        // An empty scope would look exactly like "nothing changed" and the lane would
        // report success having done nothing.
        $decoded = LaneScope::decode('{"lane":');

        self::assertTrue($decoded->isFailure());
    }

    public function testNonStringPathEntriesAreDroppedRatherThanCoerced(): void
    {
        $decoded = LaneScope::decode('{"lane":"sonarr","titlePaths":["/a",null,"","/b"],"scanDirectories":[]}');

        self::assertTrue($decoded->isSuccess());
        self::assertSame(['/a', '/b'], $decoded->getValue()->titlePaths);
    }

    // Lane shapes

    public function testAForceShapeSurvivesTheRoundTrip(): void
    {
        $scope = new LaneScope(
            ScanPhases::lane('jellyfin'),
            [],
            ['/media/Series', '/media/Music'],
            27_667,
            9_912,
            '/tmp/lane_mediaserver_progress.ndjson',
            force: true,
            fullWalk: true,
            preferBulkPathLookup: true,
            skipTitleIds: [11, 22, 33],
            skipMusicSections: true,
        );

        $encoded = $scope->encode();
        self::assertTrue($encoded->isSuccess());

        $decoded = LaneScope::decode($encoded->getValue());
        self::assertTrue($decoded->isSuccess());

        $result = $decoded->getValue();
        self::assertTrue($result->force);
        self::assertTrue($result->fullWalk);
        self::assertTrue($result->preferBulkPathLookup);
        self::assertSame([11, 22, 33], $result->skipTitleIds);
        self::assertTrue($result->skipMusicSections);
    }

    /**
     *  The mid-upgrade property. A payload with no shape fields is what a parent from
     * before this feature writes; it must decode as the QUICK shape, never as a force
     * pass. Reading it as force would turn a scoped gap-fill into a whole-library sweep.
     */
    public function testAPayloadWithoutShapeFieldsDecodesAsTheQuickShape(): void
    {
        $decoded = LaneScope::decode(
            '{"lane":"sonarr","titlePaths":["/a"],"scanDirectories":["/media"],'
            . '"cancelJobId":5,"parentPid":6,"progressFile":"/tmp/p.ndjson"}',
        );

        self::assertTrue($decoded->isSuccess());
        $scope = $decoded->getValue();
        self::assertFalse($scope->force);
        self::assertFalse($scope->fullWalk);
        self::assertFalse($scope->preferBulkPathLookup);
        self::assertSame([], $scope->skipTitleIds);
        self::assertFalse($scope->skipMusicSections);
    }

    public function testNonPositiveSkipIdsAreDroppedRatherThanCoerced(): void
    {
        // A 0 in the skip set would match no title but a NEGATIVE one could collide with
        // nothing either. Both are corruption, and carrying them would hide it.
        $decoded = LaneScope::decode('{"lane":"lidarr","skipTitleIds":[7,0,-3,null,"12"]}');

        self::assertTrue($decoded->isSuccess());
        self::assertSame([7, 12], $decoded->getValue()->skipTitleIds);
    }

    /** A lane enriches the titles its scope names, so a path that is not UTF-8 keeps its bytes. */
    public function testAPathThatIsNotUtf8KeepsItsBytes(): void
    {
        $scope = new LaneScope(ScanPhases::lane('sonarr'), ["/media/Show \xE9", "/media/Show \xE8"], ["/media/\xFF"], 1, 2, '/tmp/p.ndjson');
        $encoded = $scope->encode();
        self::assertTrue($encoded->isSuccess(), $encoded->getMessage());

        $decoded = LaneScope::decode($encoded->getValue())->getValue();

        self::assertSame(["/media/Show \xE9", "/media/Show \xE8"], $decoded->titlePaths);
        self::assertSame(["/media/\xFF"], $decoded->scanDirectories);
    }
}
