<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Facts;

use App\Config\SettingsRegistry;
use App\Library\Release\ReleaseFactsParser;
use App\Tasks\Facts\ReleaseNames;
use PHPUnit\Framework\TestCase;

/** ReleaseNames answers the parser's facts for a file name as an array of scalars. */
final class ReleaseNamesTest extends TestCase
{
    public function testTheDefaultPlatformsAreTheRegistrysValue(): void
    {
        self::assertSame(SettingsRegistry::RELEASE_STREAMING_SERVICES, ReleaseNames::DEFAULT_STREAMING_PLATFORMS);
    }

    public function testANameYieldsTheFourFactsTheParserReads(): void
    {
        $names = new ReleaseNames(new ReleaseFactsParser());
        $fileName = 'Show S01E01 1080p NF WEB-DL DDP5.1 H.264-NTb.mkv';
        $facts = (new ReleaseFactsParser())->parse($fileName);

        $answer = $names->parse($fileName);

        self::assertSame([
            'release_group'     => $facts->releaseGroup,
            'streaming_service' => $facts->streamingService,
            'resolution'        => $facts->resolution,
            'quality_name'      => $facts->qualityName,
        ], $answer);
        self::assertSame(['release_group' => 'NTb', 'streaming_service' => 'nf', 'resolution' => 1080, 'quality_name' => 'WEBDL-1080p'], $answer);
    }

    public function testOnlyTheNamedPlatformsAreRead(): void
    {
        $names = new ReleaseNames(new ReleaseFactsParser());

        self::assertNull($names->parse('Show S01E01 1080p NF WEB-DL-NTb.mkv', ['amzn'])['streaming_service']);
    }

    public function testANameWithNoFactsAnswersNulls(): void
    {
        self::assertSame(
            ['release_group' => null, 'streaming_service' => null, 'resolution' => null, 'quality_name' => null],
            (new ReleaseNames(new ReleaseFactsParser()))->parse('home video.mkv'),
        );
    }

    public function testAPictureSizeFillsInTheResolutionOfABareSource(): void
    {
        $names = new ReleaseNames(new ReleaseFactsParser());

        self::assertSame('WEBDL', $names->parse('Show S01E04 WEB-DL.mkv')['quality_name']);
        self::assertSame(['resolution' => 1080, 'quality_name' => 'WEBDL-1080p'], array_intersect_key(
            $names->parse('Show S01E04 WEB-DL.mkv', ReleaseNames::DEFAULT_STREAMING_PLATFORMS, 1920, 800),
            ['resolution' => true, 'quality_name' => true],
        ));
    }

    public function testAPictureSizeNeverOverridesTheNameOrInventsAQuality(): void
    {
        $names = new ReleaseNames(new ReleaseFactsParser());

        self::assertSame('WEBDL-720p', $names->parse('Show S01E04 WEBDL-720p.mkv', ReleaseNames::DEFAULT_STREAMING_PLATFORMS, 1920, 1080)['quality_name']);
        self::assertNull($names->parse('Show S01E04.mkv', ReleaseNames::DEFAULT_STREAMING_PLATFORMS, 1920, 1080)['quality_name']);
        self::assertNull($names->parse('Show S01E04.mkv', ReleaseNames::DEFAULT_STREAMING_PLATFORMS, 1920, 1080)['resolution']);
        self::assertSame('DVD', $names->parse('Show S01E04 DVD.mkv', ReleaseNames::DEFAULT_STREAMING_PLATFORMS, 1920, 1080)['quality_name']);
    }
}
