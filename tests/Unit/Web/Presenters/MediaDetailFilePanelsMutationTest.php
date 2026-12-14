<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\Web\Presenters\MediaDetailFilePanels;
use App\Web\Presenters\TrackFlag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** File panels retain sparse track order and normalize the facts their chips expose. */
final class MediaDetailFilePanelsMutationTest extends TestCase
{
    /** Container facts retain all available fields after normalization. */
    public function testContainerFactsTrimValuesAndKeepEveryAvailableFact(): void
    {
        $panel = $this->panel(new MediaInfoRecord(general: new MediaInfoGeneral(
            format: ' Matroska ',
            formatVersion: ' VERSION 4 ',
            duration: 3661.6,
            title: ' Title ',
            encodedApplication: ' Mux (release) ',
            encodedLibrary: ' Library ',
            encodedDate: ' 2026-01-02 03:04:05 ',
            videoCount: 2,
            audioCount: 1,
            textCount: 1,
        )));
        self::assertSame([
            ['label' => 'Format', 'value' => 'Matroska, version 4'],
            ['label' => 'Tracks', 'value' => '2 video, 1 audio, 1 subtitle'],
            ['label' => 'Duration', 'value' => '1h 01m 2s'],
            ['label' => 'Title', 'value' => 'Title'],
            ['label' => 'Muxed with', 'value' => 'Mux'],
            ['label' => 'Muxing library', 'value' => 'Library'],
            ['label' => 'Encoded', 'value' => '2026-01-02'],
        ], $panel->containerRows);
        self::assertSame([], $panel->fileRows);
    }

    /** Duration facts round seconds without crossing adjacent unit boundaries. */
    #[DataProvider('durations')]
    public function testDurationsKeepRoundedSeconds(float $seconds, string $expected): void
    {
        $panel = $this->panel(new MediaInfoRecord(general: new MediaInfoGeneral(duration: $seconds)));
        self::assertSame($expected, array_column($panel->containerRows, 'value', 'label')['Duration'] ?? '');
    }

    /** @return iterable<string, array{float, string}> */
    public static function durations(): iterable
    {
        yield 'zero' => [0.0, ''];
        yield 'below half second' => [0.49, ''];
        yield 'half second' => [0.5, '1s'];
        yield 'minute carry' => [59.5, '1m 0s'];
        yield 'whole hour' => [3600.0, '1h 00m 0s'];
    }

    /** Bitrate facts select units at the megabit boundary. */
    #[DataProvider('bitrates')]
    public function testBitrateSwitchesUnitsAtOneMegabit(int $bitrate, string $expected): void
    {
        $panel = $this->panel(new MediaInfoRecord(general: new MediaInfoGeneral(overallBitRate: $bitrate)));
        self::assertSame($expected, array_column($panel->fileRows, 'value', 'label')['Overall bitrate'] ?? '');
    }

    /** @return iterable<string, array{int, string}> */
    public static function bitrates(): iterable
    {
        yield 'zero' => [0, ''];
        yield 'below rounding' => [1499, '1 kb/s'];
        yield 'round half up' => [1500, '2 kb/s'];
        yield 'kilobit ceiling' => [999999, '1000 kb/s'];
        yield 'megabit floor' => [1000000, '1 Mb/s'];
        yield 'megabit precision' => [1234567, '1.23 Mb/s'];
    }

    /** Video facts preserve profile, color, and variable frame rate details. */
    public function testVideoFactsTrimProfileAndColorAndKeepVariableFrameRate(): void
    {
        $panel = $this->panel(new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
            format: ' HEVC ',
            formatProfile: ' Main ',
            formatLevel: ' 4 ',
            formatTier: ' High ',
            width: 1920,
            height: 1080,
            displayAspectRatio: 1.7778,
            frameRate: 23.9764,
            frameRateMode: ' vfr ',
            bitDepth: 10,
            colorSpace: ' YUV ',
            chromaSubsampling: ' 4:2:0 ',
            colourPrimaries: ' BT.709 ',
            colourRange: ' LIMITED ',
            encodedLibraryName: ' x265 ',
            encodedLibraryVersion: ' 3.5+build ',
        )]));
        self::assertSame([
            ['label' => 'Codec', 'value' => 'HEVC Main@L4, High tier'],
            ['label' => 'Resolution', 'value' => '1920x1080, 16:9'],
            ['label' => 'Frame rate', 'value' => '23.976 fps, variable'],
            ['label' => 'Bit depth', 'value' => '10 bit'],
            ['label' => 'Dynamic range', 'value' => 'SDR'],
            ['label' => 'Color', 'value' => 'YUV 4:2:0, BT.709, limited range'],
            ['label' => 'Encoder', 'value' => 'x265 3.5'],
        ], $panel->videoRows);
    }

    /** Incomplete dimensions omit the resolution fact. */
    #[DataProvider('dimensions')]
    public function testIncompleteDimensionsDoNotInventAResolution(?int $width, ?int $height): void
    {
        $panel = $this->panel(new MediaInfoRecord(videoTracks: [new MediaInfoVideo(width: $width, height: $height, frameRate: 0.0, bitDepth: 0)]));
        self::assertSame([['label' => 'Dynamic range', 'value' => 'SDR']], $panel->videoRows);
    }

    /** @return iterable<string, array{?int, ?int}> */
    public static function dimensions(): iterable
    {
        yield 'missing width' => [null, 1080];
        yield 'missing height' => [1920, null];
        yield 'zero width' => [0, 1080];
        yield 'zero height' => [1920, 0];
    }

    /** Sparse tracks preserve order, flags, and distinct titles. */
    public function testSparseTracksRenumberAndSuppressRepeatedTitles(): void
    {
        $languages = self::createStub(LanguageUtils::class);
        $languages->method('displayName')->willReturnMap([['EN', 'English'], ['JA', 'Japanese'], ['', '']]);
        $record = new MediaInfoRecord(audioTracks: [
            4 => new MediaInfoAudio(format: 'AAC', language: ' EN ', title: ' english ', default: true, forced: true),
            7 => new MediaInfoAudio(format: 'AAC', languageNormalized: 'JA', title: ' Commentary '),
        ], textTracks: [
            3 => new MediaInfoText(format: 'ASS', title: ' forced ', forced: true, default: true, elementCount: 1),
            9 => new MediaInfoText(format: 'PGS', elementCount: 5),
            11 => new MediaInfoText(format: 'ASS', elementCount: 0),
        ]);
        $panel = MediaDetailFilePanels::fromRecord($record, '', 0, 0, 0, new ByteFormatter(), $languages);
        self::assertSame([
            ['label' => '#1 English', 'value' => 'AAC', 'flags' => [TrackFlag::Forced, TrackFlag::Default]],
            ['label' => '#2 Japanese, Commentary', 'value' => 'AAC', 'flags' => []],
        ], $panel->audioTracks);
        self::assertSame([
            ['label' => '#1', 'value' => 'ASS, 1 cues', 'flags' => [TrackFlag::Forced, TrackFlag::Default]],
            ['label' => '#2', 'value' => 'PGS', 'flags' => []],
            ['label' => '#3', 'value' => 'ASS', 'flags' => []],
        ], $panel->subtitleTracks);
        self::assertSame(['AAC'], $panel->audioFormats);
        self::assertSame(['ASS', 'PGS'], $panel->subtitleFormats);
        self::assertTrue($panel->hasMediaInfo());
        self::assertFalse($this->panel(new MediaInfoRecord())->hasMediaInfo());
    }

    /** Panel fixtures supply deterministic formatting and metadata collaborators. */
    private function panel(MediaInfoRecord $record): MediaDetailFilePanels
    {
        return MediaDetailFilePanels::fromRecord($record, '', 0, 0, 0, new ByteFormatter(), new LanguageUtils());
    }
}
