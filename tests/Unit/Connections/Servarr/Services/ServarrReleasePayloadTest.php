<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Servarr\Services\ServarrReleasePayload;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\ReleaseEditFixtureFactory;

final class ServarrReleasePayloadTest extends TestCase
{
    public function testSourceDerivationDistinguishesDiscAndRawTvModifiers(): void
    {
        foreach ([['dvd', 'remux', 'dvd'], ['bluray', 'remux', 'remux'], ['tv', 'rawhd', 'rawhd'],
            ['webRip', 'none', 'webrip'], ['blurayRaw', 'none', 'remux']] as [$source, $modifier, $expected]) {
            $choice = new \App\Connections\Servarr\Models\ServarrQualityChoice('Test', ['source' => $source, 'modifier' => $modifier, 'resolution' => 1080]);
            self::assertSame($expected, $choice->releasePatch()['source']);
        }
    }
    public function testQualityUsesEachServicesNestedIdAndPreservesRevision(): void
    {
        $builder = new ServarrReleasePayload();
        foreach (['sonarr' => 20, 'radarr' => 30] as $type => $expectedId) {
            $target = ReleaseEditFixtureFactory::target($type, version: 3, repack: true);
            $result = $builder->build($target, $target->facts()->withChanged(['quality_name' => 'remux-1080p']), ['quality_name']);
            self::assertTrue($result->isSuccess());
            $payload = $result->getValue();
            self::assertIsArray($payload['quality']);
            self::assertIsArray($payload['quality']['quality']);
            self::assertSame($expectedId, $payload['quality']['quality']['id']);
            self::assertSame($target->file->quality['revision'], $payload['quality']['revision']);
        }
    }

    public function testClearsStringsAndKeepsSonarrEditionAndNotesLocal(): void
    {
        $builder = new ServarrReleasePayload();
        $sonarr = ReleaseEditFixtureFactory::target();
        $facts = $sonarr->facts()->withChanged(['release_group' => null, 'edition' => null, 'notes' => 'private']);
        $result = $builder->build($sonarr, $facts, ['release_group', 'edition', 'notes']);
        self::assertSame(['releaseGroup' => ''], $result->getValue());
        $result = $builder->build(ReleaseEditFixtureFactory::target('radarr'), $facts, ['edition']);
        self::assertSame(['edition' => ''], $result->getValue());
    }

    public function testUnsupportedQualityAndInvalidVersionAreRejected(): void
    {
        $builder = new ServarrReleasePayload();
        $target = ReleaseEditFixtureFactory::target();
        self::assertTrue($builder->build($target, $target->facts()->withChanged(['quality_name' => 'invented']), ['quality_name'])->isFailure());
        foreach (['-1', 'v0', '2.5', 'v9999999999'] as $version) {
            self::assertTrue($builder->build($target, $target->facts()->withChanged(['version' => $version]), ['version'])->isFailure());
        }
    }

    public function testProperAndRepackProduceValidDerivedLocalRevisionFields(): void
    {
        $builder = new ServarrReleasePayload();
        $target = ReleaseEditFixtureFactory::target();
        foreach (['proper', 'repack'] as $flag) {
            $facts = $target->facts()->withChanged([$flag => true]);
            $fields = $builder->build($target, $facts, [$flag])->getValue();
            self::assertIsArray($fields['quality']);
            self::assertSame(['version' => 2, 'real' => 4, 'isRepack' => $flag === 'repack'], $fields['quality']['revision']);
            $local = $builder->normalizeRevision($facts, $fields, [$flag]);
            self::assertSame('v2', $local->version);
            self::assertSame($flag === 'proper', $local->proper);
            self::assertSame($flag === 'repack', $local->repack);
        }
    }

    public function testClearingRepackReturnsToTheFirstVersionInsteadOfProper(): void
    {
        $builder = new ServarrReleasePayload();
        $target = ReleaseEditFixtureFactory::target(version: 2, repack: true);
        $facts = $target->facts()->withChanged(['repack' => false]);
        $fields = $builder->build($target, $facts, ['repack'])->getValue();
        self::assertIsArray($fields['quality']);
        self::assertSame(['version' => 1, 'real' => 4, 'isRepack' => false], $fields['quality']['revision']);
        $local = $builder->normalizeRevision($facts, $fields, ['repack']);
        self::assertFalse($local->proper);
        self::assertFalse($local->repack);
        self::assertNull($local->version);
    }

    public function testSwitchingRepackToProperKeepsTheRevisionVersion(): void
    {
        $builder = new ServarrReleasePayload();
        $target = ReleaseEditFixtureFactory::target(version: 3, repack: true);
        $facts = $target->facts()->withChanged(['repack' => false, 'proper' => true]);
        $fields = $builder->build($target, $facts, ['repack', 'proper'])->getValue();
        self::assertIsArray($fields['quality']);
        self::assertSame(['version' => 3, 'real' => 4, 'isRepack' => false], $fields['quality']['revision']);
    }

    public function testPushedFieldsNameOnlyWhatThePayloadCarries(): void
    {
        $builder = new ServarrReleasePayload();
        $sonarr = ReleaseEditFixtureFactory::target();
        self::assertSame(['release_group'], $builder->pushedFields($sonarr, ['release_group', 'edition', 'notes', 'streaming_service']));
        self::assertSame(['edition'], $builder->pushedFields(ReleaseEditFixtureFactory::target('radarr'), ['edition', 'source']));
        self::assertSame(['quality_name', 'source', 'resolution'], $builder->pushedFields($sonarr, ['quality_name', 'source', 'resolution']));
        self::assertSame(['proper', 'repack', 'version', 'revision_real'], $builder->pushedFields($sonarr, ['proper']));
    }

    public function testContradictoryRevisionChoicesAreRejected(): void
    {
        $builder = new ServarrReleasePayload();
        $target = ReleaseEditFixtureFactory::target();
        foreach ([['proper' => true, 'repack' => true], ['proper' => false, 'version' => 'v2'],
            ['repack' => true, 'version' => 'v1']] as $patch) {
            self::assertTrue($builder->build($target, $target->facts()->withChanged($patch), array_keys($patch))->isFailure());
        }
    }
}
