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
use PHPUnit\Framework\TestCase;

/**
 * The detail sheet's File and Tracks rows, built from a stored MediaInfo record. Added is File
 * Added, the epoch the media table's File Added field reads.
 */
final class MediaDetailFilePanelsTest extends TestCase
{
    public function testTheChipsNameTheVideoAndEachAudioAndSubtitleFormatOnce(): void
    {
        $panels = $this->panels($this->record());

        self::assertSame('HEVC 1080p', $panels->videoLabel);
        self::assertSame(['EAC3', 'AAC'], $panels->audioFormats);
        self::assertSame(['SRT', 'PGS'], $panels->subtitleFormats);
        self::assertSame(1, $panels->videoTrackCount);
        self::assertTrue($panels->hasMediaInfo());
    }

    public function testThePanelsReadAsPlainFacts(): void
    {
        $panels = $this->panels($this->record());

        self::assertSame([
            ['label' => 'Name', 'value' => 'Trese S01E01.mkv'],
            ['label' => 'Size', 'value' => '535.74 MB'],
            ['label' => 'Bytes', 'value' => '561,760,889'],
            ['label' => 'Overall bitrate', 'value' => '2.41 Mb/s'],
            ['label' => 'Modified', 'event' => '1772327348'],
            ['label' => 'Added', 'event' => '1723526400'],
        ], $panels->fileRows);
        self::assertSame([
            ['label' => 'Format', 'value' => 'Matroska, version 4'],
            ['label' => 'Tracks', 'value' => '1 video, 3 audio, 3 subtitles'],
            ['label' => 'Duration', 'value' => '31m 2s'],
            ['label' => 'Muxed with', 'value' => 'mkvmerge v97.0 64-bit'],
        ], $panels->containerRows);
        self::assertSame([
            ['label' => 'Codec', 'value' => 'HEVC Main@L5, Main tier'],
            ['label' => 'Resolution', 'value' => '1920x1080, 16:9'],
            ['label' => 'Frame rate', 'value' => '23.976 fps, constant'],
            ['label' => 'Bit depth', 'value' => '8 bit'],
            ['label' => 'Dynamic range', 'value' => 'SDR'],
            ['label' => 'Color', 'value' => 'YUV 4:2:0, limited range'],
            ['label' => 'Bitrate', 'value' => '1.13 Mb/s'],
            ['label' => 'Encoder', 'value' => 'x265 3.5'],
        ], $panels->videoRows);
    }

    /**
     * A track reads as its number in its kind and its language, then its own title unless a
     * flag badge already says it, so a track titled Forced is not Forced twice.
     */
    public function testEachTrackNamesItsNumberLanguageTitleAndFlags(): void
    {
        $panels = $this->panels($this->record());

        self::assertSame([
            ['label' => '#1 English', 'value' => 'EAC3 5.1, 640 kb/s', 'flags' => []],
            ['label' => '#2 Tagalog', 'value' => 'EAC3 5.1, 640 kb/s', 'flags' => [TrackFlag::Default]],
            ['label' => '#3 English, Commentary', 'value' => 'AAC 2.0', 'flags' => []],
        ], $panels->audioTracks);
        self::assertSame([
            ['label' => '#1 English', 'value' => 'SRT, 11 cues', 'flags' => [TrackFlag::Forced]],
            ['label' => '#2 English', 'value' => 'SRT, 487 cues', 'flags' => [TrackFlag::Default]],
            ['label' => '#3 Tagalog', 'value' => 'PGS', 'flags' => []],
        ], $panels->subtitleTracks);
    }

    /** A second video track, such as a cover image, is a row of its own. */
    public function testEveryVideoTrackIsListed(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(videoCount: 2),
            videoTracks: [
                new MediaInfoVideo(format: 'HEVC', width: 1920, height: 1080, frameRate: 23.976, bitDepth: 8),
                new MediaInfoVideo(format: 'V_MJPEG', width: 600, height: 882),
            ],
        );

        $tracks = $this->panels($record)->videoTracks;

        self::assertSame(['HEVC 1080p', 'MJPEG 576p'], array_column($tracks, 'label'));
        self::assertStringContainsString('1920x1080', $tracks[0]['value']);
        self::assertStringContainsString('600x882', $tracks[1]['value']);
        self::assertSame([], $this->panels(null)->videoTracks);
    }

    /** A file not yet probed still shows its name, size and dates, and nothing else. */
    public function testAFileWithNoRecordKeepsItsOwnFacts(): void
    {
        $panels = $this->panels(null);

        self::assertSame('', $panels->videoLabel);
        self::assertSame([], $panels->audioFormats);
        self::assertSame([], $panels->containerRows);
        self::assertSame('Size', $panels->fileRows[1]['label']);
        self::assertFalse($panels->hasMediaInfo());
    }

    /**
     * MediaInfo names HDR10 by its standard, SMPTE ST 2086, and puts HDR10 in the compatibility,
     * so the Dynamic range row reads the two together, as Edit Tracks and the file name tokens do.
     */
    public function testDynamicRangeReadsTheHdrCompatibility(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(videoCount: 1),
            videoTracks: [new MediaInfoVideo(format: 'HEVC', width: 3840, height: 2160, hdrFormat: 'SMPTE ST 2086', hdrFormatCompatibility: 'HDR10')],
        );

        $rows = array_column($this->panels($record)->videoRows, 'value', 'label');

        self::assertSame('HDR10', $rows['Dynamic range'] ?? null);
    }

    private function panels(?MediaInfoRecord $record): MediaDetailFilePanels
    {
        return MediaDetailFilePanels::fromRecord(
            $record,
            'Trese S01E01.mkv',
            561760889,
            1772327348,
            1723526400,
            new ByteFormatter(),
            new LanguageUtils(),
        );
    }

    private function record(): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(
                videoCount: 1,
                audioCount: 3,
                textCount: 3,
                format: 'Matroska',
                formatVersion: 'Version 4',
                duration: 1862.432,
                overallBitRate: 2413021,
                encodedApplication: "mkvmerge v97.0 ('You Don't Have A Clue') 64-bit",
            ),
            videoTracks: [new MediaInfoVideo(
                format: 'HEVC',
                formatProfile: 'Main',
                formatLevel: '5',
                formatTier: 'Main',
                bitRate: 1130938,
                width: 1920,
                height: 1080,
                displayAspectRatio: 1.778,
                frameRateMode: 'CFR',
                frameRate: 23.976,
                colorSpace: 'YUV',
                chromaSubsampling: '4:2:0',
                bitDepth: 8,
                encodedLibraryName: 'x265',
                encodedLibraryVersion: '3.5+37-07b011400:[Windows][GCC 11.2.0][64 bit] 8bit+10bit+12bit',
                colourRange: 'Limited',
            )],
            audioTracks: [
                new MediaInfoAudio(format: 'E-AC-3', bitRate: 640000, channels: 6, title: 'English', languageNormalized: 'EN'),
                new MediaInfoAudio(format: 'E-AC-3', bitRate: 640000, channels: 6, title: 'Tagalog', languageNormalized: 'TL', default: true),
                new MediaInfoAudio(format: 'AAC', channels: 2, title: 'Commentary', languageNormalized: 'EN'),
            ],
            textTracks: [
                new MediaInfoText(format: 'UTF-8', codecId: 'S_TEXT/UTF8', elementCount: 11, title: 'Forced', languageNormalized: 'EN', forced: true),
                new MediaInfoText(format: 'UTF-8', codecId: 'S_TEXT/UTF8', elementCount: 487, title: 'English', languageNormalized: 'EN', default: true),
                new MediaInfoText(format: 'PGS', codecId: 'S_HDMV/PGS', elementCount: 900, languageNormalized: 'TL'),
            ],
        );
    }
}
