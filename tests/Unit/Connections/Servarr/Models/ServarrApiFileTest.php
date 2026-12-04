<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrApiFile;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see ServarrApiFile::fromApiData()}. The single build path for the *arr
 * file DTO. The conversions sat in ServarrFilesClient's private
 * intValue()/stringValue()/arrayValue() helpers and were only reachable through an
 * HTTP double; they are asserted directly here.
 */
final class ServarrApiFileTest extends TestCase
{
    public function testArrayFieldsPreserveEveryEntryAndKey(): void
    {
        $languages = [2 => ['name' => 'English'], 7 => ['name' => 'French']];
        $formats = [3 => ['id' => 3, 'name' => 'HDR'], 8 => ['id' => 8, 'name' => 'Audio']];
        $quality = ['quality' => ['name' => 'Bluray'], 'revision' => ['version' => 2]];
        $mediaInfo = ['videoCodec' => 'h264', 'audioCodec' => 'AAC'];
        $file = ServarrApiFile::fromApiData(['languages' => $languages, 'customFormats' => $formats,
            'quality' => $quality, 'mediaInfo' => $mediaInfo], 'seriesId');
        self::assertSame($languages, $file->languages);
        self::assertSame($formats, $file->customFormats);
        self::assertSame($quality, $file->quality);
        self::assertSame($mediaInfo, $file->mediaInfo);
    }

    /** @return array<string, mixed> */
    private function sonarrPayload(): array
    {
        return [
            'seriesId'            => 9522,
            'seasonNumber'        => 1,
            'relativePath'        => 'Season 01/example.mkv',
            'path'                => '/media/Series/example.mkv',
            'size'                => 1234567890,
            'dateAdded'           => '2026-07-07T00:00:00Z',
            'sceneName'           => 'Example.S01E01.1080p',
            'releaseGroup'        => 'cLT',
            'edition'             => 'Director\'s Cut',
            'languages'           => [['id' => 1, 'name' => 'English']],
            'quality'             => ['quality' => ['id' => 7, 'name' => 'Bluray-1080p']],
            'customFormats'       => [['id' => 3, 'name' => 'HDR']],
            'customFormatScore'   => 5100,
            'indexerFlags'        => 2,
            'releaseType'         => 'singleEpisode',
            'mediaInfo'           => ['videoCodec' => 'h264'],
            'originalFilePath'    => 'Season 01/original.mkv',
            'qualityCutoffNotMet' => true,
            'id'                  => 4242,
        ];
    }

    public function testMapsEveryFieldFromASonarrPayload(): void
    {
        $file = ServarrApiFile::fromApiData($this->sonarrPayload(), 'seriesId');

        self::assertSame(9522, $file->titleId);
        self::assertSame(1, $file->seasonNumber);
        self::assertSame('Season 01/example.mkv', $file->relativePath);
        self::assertSame('/media/Series/example.mkv', $file->path);
        self::assertSame(1234567890, $file->size);
        self::assertSame('2026-07-07T00:00:00Z', $file->dateAdded);
        self::assertSame('Example.S01E01.1080p', $file->sceneName);
        self::assertSame('cLT', $file->releaseGroup);
        self::assertSame('Director\'s Cut', $file->edition);
        self::assertSame([['id' => 1, 'name' => 'English']], $file->languages);
        self::assertSame(['quality' => ['id' => 7, 'name' => 'Bluray-1080p']], $file->quality);
        self::assertSame([['id' => 3, 'name' => 'HDR']], $file->customFormats);
        self::assertSame(5100, $file->customFormatScore);
        self::assertSame(2, $file->indexerFlags);
        self::assertSame('singleEpisode', $file->releaseType);
        self::assertSame(['videoCodec' => 'h264'], $file->mediaInfo);
        self::assertSame('Season 01/original.mkv', $file->originalFilePath);
        self::assertTrue($file->qualityCutoffNotMet);
        self::assertSame(4242, $file->id);
    }

    /**
     * The parent id is the one field whose key differs per *arr product; the whole
     * point of the $titleIdField argument is that it lands in the same property.
     */
    public function testTitleIdIsReadFromThePerProductIdField(): void
    {
        self::assertSame(77, ServarrApiFile::fromApiData(['movieId' => 77], 'movieId')->titleId);
        self::assertSame(88, ServarrApiFile::fromApiData(['artistId' => 88], 'artistId')->titleId);
    }

    public function testTitleIdIsZeroWhenTheRequestedIdFieldIsAbsent(): void
    {
        // A Radarr payload read with Sonarr's key must not silently borrow another field.
        self::assertSame(0, ServarrApiFile::fromApiData(['movieId' => 77], 'seriesId')->titleId);
    }

    public function testAnEmptyPayloadYieldsZeroAndEmptyDefaults(): void
    {
        $file = ServarrApiFile::fromApiData([], 'seriesId');

        self::assertSame(0, $file->titleId);
        self::assertSame(0, $file->seasonNumber);
        self::assertSame(0, $file->size);
        self::assertSame(0, $file->customFormatScore);
        self::assertSame(0, $file->indexerFlags);
        self::assertSame(0, $file->id);
        self::assertSame('', $file->relativePath);
        self::assertSame('', $file->path);
        self::assertSame('', $file->dateAdded);
        self::assertSame('', $file->sceneName);
        self::assertSame('', $file->releaseGroup);
        self::assertSame('', $file->edition);
        self::assertSame('', $file->releaseType);
        self::assertSame('', $file->originalFilePath);
        self::assertFalse($file->qualityCutoffNotMet);
        self::assertSame([], $file->languages);
        self::assertSame([], $file->quality);
        self::assertSame([], $file->customFormats);
        self::assertSame([], $file->mediaInfo);
    }

    public function testNumericStringsAreCoercedToInt(): void
    {
        $file = ServarrApiFile::fromApiData(['seriesId' => '9522', 'size' => '4096', 'id' => '7'], 'seriesId');

        self::assertSame(9522, $file->titleId);
        self::assertSame(4096, $file->size);
        self::assertSame(7, $file->id);
    }

    public function testEmptyAndNonScalarValuesFallBackToTheIntDefault(): void
    {
        $file = ServarrApiFile::fromApiData(
            ['seriesId' => '', 'size' => null, 'customFormatScore' => ['nope'], 'id' => true],
            'seriesId',
        );

        self::assertSame(0, $file->titleId);
        self::assertSame(0, $file->size);
        self::assertSame(0, $file->customFormatScore);
        self::assertSame(0, $file->id);
    }

    /**
     * A float truncates rather than collapsing to the default. The private helper this
     * mapping used before 2026-08-31 tested only `is_int()` and `is_string()`, so any JSON
     * number that decoded as a float - json_decode() produces one for a decimal point or
     * for a value past PHP's int range - silently read as 0.
     */
    public function testFloatValuesAreTruncatedRatherThanDiscarded(): void
    {
        $file = ServarrApiFile::fromApiData(['seriesId' => 1.9, 'size' => 4096.0], 'seriesId');

        self::assertSame(1, $file->titleId);
        self::assertSame(4096, $file->size);
    }

    /**
     * The other half of that trade: a string only converts when it is *entirely* numeric.
     * The old helper ran a bare `(int)` over any non-empty string, so `"12abc"` became the
     * id 12 - a number the payload never contained.
     */
    public function testPartlyNumericStringsAreRejectedRatherThanTruncated(): void
    {
        $file = ServarrApiFile::fromApiData(['seriesId' => '12abc', 'id' => 'none'], 'seriesId');

        self::assertSame(0, $file->titleId);
        self::assertSame(0, $file->id);
    }

    public function testNonStringScalarsAreStringifiedAndOthersFallBack(): void
    {
        $file = ServarrApiFile::fromApiData(
            ['path' => 12345, 'sceneName' => null, 'releaseGroup' => ['nope']],
            'seriesId',
        );

        self::assertSame('12345', $file->path);
        self::assertSame('', $file->sceneName);
        self::assertSame('', $file->releaseGroup);
    }

    public function testNonArrayValuesForArrayFieldsBecomeEmptyArrays(): void
    {
        $file = ServarrApiFile::fromApiData(
            ['languages' => 'English', 'quality' => null, 'customFormats' => 5, 'mediaInfo' => false],
            'seriesId',
        );

        self::assertSame([], $file->languages);
        self::assertSame([], $file->quality);
        self::assertSame([], $file->customFormats);
        self::assertSame([], $file->mediaInfo);
    }

    public function testQualityCutoffNotMetIsCoercedFromTruthyPayloadValues(): void
    {
        self::assertTrue(ServarrApiFile::fromApiData(['qualityCutoffNotMet' => 1], 'seriesId')->qualityCutoffNotMet);
        self::assertFalse(ServarrApiFile::fromApiData(['qualityCutoffNotMet' => 0], 'seriesId')->qualityCutoffNotMet);
        self::assertFalse(ServarrApiFile::fromApiData(['qualityCutoffNotMet' => null], 'seriesId')->qualityCutoffNotMet);
    }

    /**
     * The field is read with Cast rather than a bare `(bool)`, which read the *string*
     * `"false"` as true - the exact inversion of what the payload said. Sonarr and
     * Radarr send a real JSON boolean, so only a malformed response reaches this, but the
     * flag decides whether a file counts as upgradable and a silent inversion is the worst
     * available failure. The sibling DTO reads `upgradeAllowed` the same way.
     */
    public function testQualityCutoffNotMetReadsStringBooleans(): void
    {
        foreach ([true, 1, '1', 'true', 'yes', 'on'] as $truthy) {
            self::assertTrue(
                ServarrApiFile::fromApiData(['qualityCutoffNotMet' => $truthy], 'seriesId')->qualityCutoffNotMet,
                var_export($truthy, true) . ' should be true',
            );
        }

        foreach ([false, 0, '0', 'false', 'no', 'off'] as $falsy) {
            self::assertFalse(
                ServarrApiFile::fromApiData(['qualityCutoffNotMet' => $falsy], 'seriesId')->qualityCutoffNotMet,
                var_export($falsy, true) . ' should be false',
            );
        }
    }

    /**
     * Unmapped keys are inert. The client reports API shape drift separately and
     * ingests the file anyway, so an added *arr field must not disturb the mapping.
     */
    public function testUnknownKeysAreIgnored(): void
    {
        $payload = $this->sonarrPayload() + ['someNewArrField' => 'surprise'];

        self::assertEquals(
            ServarrApiFile::fromApiData($this->sonarrPayload(), 'seriesId'),
            ServarrApiFile::fromApiData($payload, 'seriesId'),
        );
    }
}
