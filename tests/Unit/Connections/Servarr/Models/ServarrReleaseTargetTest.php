<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrQualityChoice;
use App\Connections\Servarr\Models\ServarrReleaseTarget;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use PHPUnit\Framework\TestCase;

/** Verifies release facts and editable fields for a remote file. */
final class ServarrReleaseTargetTest extends TestCase
{
    public function testRemoteQualityRevisionAndFileDetailsBecomeReleaseFacts(): void
    {
        $target = $this->target('radarr', ['quality' => [
            'quality' => ['source' => 'bluray', 'resolution' => 1080, 'name' => 'Bluray-1080p'],
            'revision' => ['version' => 2, 'isRepack' => false, 'real' => 3],
        ], 'releaseGroup' => 'GROUP', 'edition' => 'Extended']);
        $facts = $target->facts();
        self::assertSame('bluray', $facts->source);
        self::assertSame(1080, $facts->resolution);
        self::assertSame('Bluray-1080p', $facts->qualityName);
        self::assertNull($facts->streamingService);
        self::assertSame('GROUP', $facts->releaseGroup);
        self::assertSame('Extended', $facts->edition);
        self::assertTrue($facts->proper);
        self::assertFalse($facts->repack);
        self::assertSame('v2', $facts->version);
        self::assertSame(3, $facts->revisionReal);
    }

    public function testRevisionBoundariesKeepProperAndRepackIndependent(): void
    {
        foreach ([0, 1, 2] as $version) {
            foreach ([false, true] as $repack) {
                $facts = $this->target('sonarr', ['quality' => ['revision' => [
                    'version' => $version, 'isRepack' => $repack,
                ]]])->facts();
                self::assertSame($version > 1 && !$repack, $facts->proper);
                self::assertSame($repack, $facts->repack);
                self::assertSame($version > 1 ? 'v' . $version : null, $facts->version);
            }
        }
    }

    public function testMissingAndMalformedNestedObjectsKeepEmptyFacts(): void
    {
        foreach ([[], ['quality' => ['quality' => 'invalid', 'revision' => 'invalid']],
            ['quality' => ['quality' => [], 'revision' => []]]] as $data) {
            $facts = $this->target('sonarr', $data)->facts();
            self::assertSame('', $facts->source);
            self::assertNull($facts->resolution);
            self::assertSame('', $facts->qualityName);
            self::assertNull($facts->releaseGroup);
            self::assertNull($facts->edition);
            self::assertFalse($facts->proper);
            self::assertFalse($facts->repack);
            self::assertNull($facts->version);
            self::assertSame(0, $facts->revisionReal);
        }
    }

    public function testOnlyRadarrOffersTheEditionField(): void
    {
        $fields = ['quality_name', 'source', 'resolution', 'proper', 'repack', 'version',
            'revision_real', 'release_group'];
        self::assertSame([...$fields, 'edition'], $this->target('radarr', [])->fields());
        self::assertSame($fields, $this->target('sonarr', [])->fields());
        self::assertSame($fields, $this->target('lidarr', [])->fields());
    }

    public function testItOffersItsQualitiesAsReleaseChoicesAndKeysNamesTheSameWay(): void
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $quality = new ServarrQualityChoice('WEB 720p', ['name' => 'WEBDL-720p', 'source' => 'web', 'resolution' => 720]);
        $target = new ServarrReleaseTarget(7, new ServarrContext($meta, '/titles/example', 'http://fake.invalid', ''), ServarrApiFile::fromApiData([], $meta->idField), ['webdl-720p' => $quality]);

        self::assertEquals(['webdl-720p' => $quality->toChoice()], $target->choices());
        self::assertSame(['remux-2160p', 'webdl-720p'], [$target->qualityKey(' Bluray-2160p Remux'), $target->qualityKey('WEBDL-720p')]);
    }

    /** Builds a target from an ingest payload without HTTP.
     * @param array<string, mixed> $data
     */
    private function target(string $type, array $data): ServarrReleaseTarget
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);
        return new ServarrReleaseTarget(
            7,
            new ServarrContext($meta, '/titles/example', 'http://fake.invalid', ''),
            ServarrApiFile::fromApiData($data, $meta->idField),
            [],
        );
    }
}
