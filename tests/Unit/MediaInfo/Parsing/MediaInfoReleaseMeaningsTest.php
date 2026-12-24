<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A file read by MediaInfo 26.12 is stored with the values an older release gives, so one filter or
 * one file name template treats every file of a library alike.
 *
 * The answers are those 26.10 and 26.12 gave on Windows for one H.264 picture of 1280x720 that FFmpeg
 * 9.1 wrote as MP4, as MOV, and turned by a quarter.
 */
final class MediaInfoReleaseMeaningsTest extends TestCase
{
    /** @return iterable<string, array{array<string, string>, array<string, string>}> */
    public static function containers(): iterable
    {
        yield 'MP4' => [['Format' => 'MPEG-4', 'Format_Profile' => 'Base Media'], ['Format' => 'MP4', 'Format_Profile' => 'Base Media']];
        yield 'MOV' => [['Format' => 'MPEG-4', 'Format_Profile' => 'QuickTime'], ['Format' => 'QuickTime']];
        yield 'M4A' => [['Format' => 'MPEG-4', 'Format_Profile' => 'Apple audio with iTunes info'], ['Format' => 'MP4', 'Format_Profile' => 'Apple audio with iTunes info']];
        yield 'Matroska' => [['Format' => 'Matroska'], ['Format' => 'Matroska']];
    }

    /**
     * @param array<string, string> $older
     * @param array<string, string> $newer
     */
    #[DataProvider('containers')]
    public function testAContainerIsNamedAsAnOlderReleaseNamesIt(array $older, array $newer): void
    {
        $before = $this->read('26.10', ['@type' => 'General', ...$older])->general;
        $after = $this->read('26.12', ['@type' => 'General', ...$newer])->general;

        self::assertNotNull($before);
        self::assertNotNull($after);
        self::assertSame([$before->format, $before->formatProfile], [$after->format, $after->formatProfile]);
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>}> */
    public static function turnedPictures(): iterable
    {
        yield 'turned counterclockwise' => [
            ['Width' => '1280', 'Height' => '720', 'Sampled_Width' => '1280', 'Sampled_Height' => '720', 'PixelAspectRatio' => '1.000', 'DisplayAspectRatio' => '1.778', 'Rotation' => '270.000'],
            ['Width' => '720', 'Height' => '1280', 'Sampled_Width' => '720', 'Sampled_Height' => '1280', 'PixelAspectRatio' => '1.000', 'DisplayAspectRatio' => '0.562', 'Rotation' => '-90.000'],
        ];
        yield 'turned clockwise' => [
            ['Width' => '1280', 'Height' => '720', 'PixelAspectRatio' => '1.000', 'DisplayAspectRatio' => '1.778', 'Rotation' => '90.000'],
            ['Width' => '720', 'Height' => '1280', 'PixelAspectRatio' => '1.000', 'DisplayAspectRatio' => '0.562', 'Rotation' => '90.000'],
        ];
        yield 'turned upside down, which swaps nothing' => [
            ['Width' => '1280', 'Height' => '720', 'DisplayAspectRatio' => '1.778', 'Rotation' => '180.000'],
            ['Width' => '1280', 'Height' => '720', 'DisplayAspectRatio' => '1.778', 'Rotation' => '180.000'],
        ];
        yield 'not turned' => [
            ['Width' => '1280', 'Height' => '720', 'DisplayAspectRatio' => '1.778'],
            ['Width' => '1280', 'Height' => '720', 'DisplayAspectRatio' => '1.778'],
        ];
        yield 'pixels that are not square' => [
            ['Width' => '720', 'Height' => '576', 'Stored_Width' => '736', 'PixelAspectRatio' => '1.422', 'DisplayAspectRatio' => '1.778', 'Rotation' => '90.000'],
            ['Width' => '576', 'Height' => '720', 'Stored_Height' => '736', 'PixelAspectRatio' => '0.703', 'DisplayAspectRatio' => '0.562', 'Rotation' => '90.000'],
        ];
    }

    /**
     * @param array<string, string> $older
     * @param array<string, string> $newer
     */
    #[DataProvider('turnedPictures')]
    public function testATurnedPictureKeepsTheSizeTheFileStores(array $older, array $newer): void
    {
        $before = $this->read('26.10', ['@type' => 'Video', ...$older])->videoTracks[0];
        $after = $this->read('26.12', ['@type' => 'Video', ...$newer])->videoTracks[0];

        self::assertSame(
            [$before->width, $before->height, $before->sampledWidth, $before->sampledHeight, $before->storedWidth, $before->storedHeight, $before->rotation],
            [$after->width, $after->height, $after->sampledWidth, $after->sampledHeight, $after->storedWidth, $after->storedHeight, $after->rotation],
        );
        self::assertEqualsWithDelta($before->displayAspectRatio, $after->displayAspectRatio, 0.002);
        self::assertEqualsWithDelta($before->pixelAspectRatio, $after->pixelAspectRatio, 0.002);
    }

    /** An answer that gives a display aspect ratio and no size is turned back by the ratio alone. */
    public function testARatioWithNoSizeIsInverted(): void
    {
        $track = $this->read('26.12', ['@type' => 'Video', 'DisplayAspectRatio' => '0.500', 'Rotation' => '90.000'])->videoTracks[0];

        self::assertSame([null, null, 2.0], [$track->width, $track->height, $track->displayAspectRatio]);
    }

    /** @param array<string, string> $track */
    private function read(string $version, array $track): MediaInfoRecord
    {
        return (new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer()))
            ->parse(['creatingLibrary' => ['name' => 'MediaInfoLib', 'version' => $version], 'media' => ['track' => [$track]]], 42, 100, 200);
    }
}
