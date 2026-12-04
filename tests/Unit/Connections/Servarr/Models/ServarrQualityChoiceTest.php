<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrQualityChoice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verifies quality matching and release facts from remote quality definitions. */
final class ServarrQualityChoiceTest extends TestCase
{
    public function testQualityKeysNormalizeNamesAndRemuxAliases(): void
    {
        self::assertSame('remux-1080p', ServarrQualityChoice::keyForName('  BLURAY-1080p REMUX  '));
        self::assertSame('remux-2160p', ServarrQualityChoice::keyForName('Bluray-2160p Remux'));
        self::assertSame('webdl-720p', ServarrQualityChoice::keyForName(' WEBDL-720p '));
        self::assertSame('prefix bluray-1080p remux', ServarrQualityChoice::keyForName('Prefix Bluray-1080p Remux'));
        self::assertSame('bluray-1080p remux suffix', ServarrQualityChoice::keyForName('Bluray-1080p Remux Suffix'));
        self::assertSame('bluray-1080 remux', ServarrQualityChoice::keyForName('Bluray-1080 Remux'));
        self::assertSame('remux-1080p', (new ServarrQualityChoice('Label', ['name' => 'Bluray-1080p Remux']))->key());
        self::assertSame('', (new ServarrQualityChoice('Label', []))->key());
    }

    #[DataProvider('sourceCases')]
    public function testReleaseSourcesAndResolutionBoundaries(string $source, int $resolution, string $modifier, ?string $expected): void
    {
        $choice = new ServarrQualityChoice('Label', ['source' => $source, 'resolution' => $resolution,
            'modifier' => $modifier, 'name' => 'Quality']);
        self::assertSame(['source' => $expected, 'resolution' => $resolution > 0 ? $resolution : null,
            'quality_name' => 'Quality'], $choice->releasePatch());
    }

    /** @return iterable<string, array{string, int, string, ?string}> */
    public static function sourceCases(): iterable
    {
        yield 'web' => ['WEB', 1080, '', 'webdl'];
        yield 'webdl' => ['webdl', 720, '', 'webdl'];
        yield 'webrip' => ['webrip', 1080, '', 'webrip'];
        yield 'television boundary' => ['television', 480, '', 'sdtv'];
        yield 'television above boundary' => ['television', 481, '', 'hdtv'];
        yield 'tv below boundary' => ['tv', 479, '', 'sdtv'];
        yield 'tv above boundary' => ['tv', 1080, '', 'hdtv'];
        yield 'raw television' => ['televisionraw', 1080, '', 'rawhd'];
        yield 'raw bluray' => ['blurayraw', 2160, '', 'remux'];
        yield 'unknown' => ['unknown', 0, '', null];
        yield 'custom source' => ['DVD', -1, '', 'dvd'];
        yield 'remux modifier' => ['bluray', 1080, 'remux', 'remux'];
        yield 'remux on web' => ['web', 1080, 'remux', 'webdl'];
        yield 'raw modifier' => ['web', 1080, 'rawhd', 'rawhd'];
        yield 'plain bluray' => ['bluray', 1080, '', 'bluray'];
        yield 'small positive resolution' => ['tv', 1, '', 'sdtv'];
    }

    public function testTheReleaseChoiceCarriesTheKeyLabelAndReleasePatchWorkedOut(): void
    {
        $servarr = new ServarrQualityChoice('Remux 1080p', ['name' => 'Bluray-1080p Remux', 'source' => 'bluray', 'modifier' => 'remux', 'resolution' => 1080]);

        $choice = $servarr->toChoice();

        self::assertSame(['remux-1080p', 'Remux 1080p'], [$choice->key, $choice->label]);
        self::assertSame($servarr->releasePatch(), $choice->releasePatch());
    }

    public function testAbsentAndMalformedFieldsUseTheIngestDefaults(): void
    {
        self::assertSame(
            ['source' => '', 'resolution' => null, 'quality_name' => ''],
            (new ServarrQualityChoice('Label', []))->releasePatch(),
        );
        self::assertSame(
            ['source' => '', 'resolution' => null, 'quality_name' => ''],
            (new ServarrQualityChoice('Label', ['source' => [], 'resolution' => [], 'name' => []]))->releasePatch(),
        );
    }
}
