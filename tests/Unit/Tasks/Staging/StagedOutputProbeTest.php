<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\Tasks\Staging\StagedOutputProbe;
use App\Tasks\Staging\StagedProbeTrack;
use PHPUnit\Framework\TestCase;

/**
 * The probe a staged output carries: the fields the Changes panel compares, read off a
 * MediaInfo record, and the stored form it survives `outputs_json` in.
 */
final class StagedOutputProbeTest extends TestCase
{
    public function testAProbeKeepsContainerDurationAndEachTracksIdentifyingFields(): void
    {
        $record = new MediaInfoRecord(
            new MediaInfoGeneral(format: 'Matroska', duration: 2702.4),
            [new MediaInfoVideo(format: 'AVC', width: 1280, height: 720)],
            [
                new MediaInfoAudio(format: 'AC-3', channels: 6, title: 'Main', language: 'English', languageNormalized: 'en', default: true),
                new MediaInfoAudio(format: 'MPEG Audio', formatProfile: 'Layer 3', channels: 2, language: 'de'),
            ],
            [new MediaInfoText(format: 'PGS', title: 'Signs', language: 'en', forced: true)],
        );

        $probe = StagedOutputProbe::fromRecord($record);

        self::assertEquals(new StagedOutputProbe(
            'Matroska',
            2702.4,
            [new StagedProbeTrack(format: 'AVC', width: 1280, height: 720, hdr: 'SDR')],
            [
                new StagedProbeTrack(format: 'AC-3', language: 'en', title: 'Main', channels: 6, default: true),
                new StagedProbeTrack(format: 'MPEG Audio', language: 'de', channels: 2, formatProfile: 'Layer 3'),
            ],
            [new StagedProbeTrack(format: 'PGS', language: 'en', title: 'Signs', forced: true)],
        ), $probe);
    }

    public function testAProbeSurvivesItsStoredForm(): void
    {
        $probe = new StagedOutputProbe(
            'MPEG-4',
            61.0,
            [new StagedProbeTrack(format: 'HEVC', width: 3840, height: 2160, hdr: 'Dolby Vision profile 8.1')],
            [new StagedProbeTrack(format: 'MPEG Audio', language: 'ja', channels: 2, default: true, formatProfile: 'Layer 3')],
            [new StagedProbeTrack(format: 'UTF-8', language: 'en', title: 'Full', forced: false)],
        );

        $stored = json_decode((string) json_encode($probe->toArray()), true);

        self::assertEquals($probe, StagedOutputProbe::fromArray($stored));
    }

    public function testAnEntryWithoutAProbeReadsAsNone(): void
    {
        self::assertNull(StagedOutputProbe::fromArray(null));
        self::assertNull(StagedOutputProbe::fromArray('Matroska'));
    }

    public function testAnUnreadableRecordGivesAnEmptyProbe(): void
    {
        self::assertEquals(new StagedOutputProbe(), StagedOutputProbe::fromRecord(new MediaInfoRecord()));
    }

    public function testMultipleTracksKeepTheirOrderAndNormalizedSubtitleLanguage(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [4 => new MediaInfoVideo(format: 'AVC'), 9 => new MediaInfoVideo(format: 'HEVC')],
            audioTracks: [3 => new MediaInfoAudio(format: 'AAC'), 7 => new MediaInfoAudio(format: 'FLAC')],
            textTracks: [2 => new MediaInfoText(format: 'UTF-8', language: 'English', languageNormalized: 'en'), 8 => new MediaInfoText(format: 'PGS', language: 'de')],
        );
        $probe = StagedOutputProbe::fromRecord($record);

        self::assertSame([0, 1], array_keys($probe->video));
        self::assertSame([0, 1], array_keys($probe->audio));
        self::assertSame([0, 1], array_keys($probe->subtitles));
        self::assertSame('en', $probe->subtitles[0]->language);
        self::assertSame('de', $probe->subtitles[1]->language);
        self::assertEquals($probe, StagedOutputProbe::fromArray($probe->toArray()));
        self::assertEquals(new StagedOutputProbe(video: [new StagedProbeTrack(format: 'AVC'), new StagedProbeTrack(format: 'HEVC')]), StagedOutputProbe::fromArray([
            'video' => [null, ['format' => 'AVC'], 'bad', ['format' => 'HEVC']], 'audio' => false, 'subtitles' => null,
        ]));
    }

    public function testStoredTrackFlagsRequireBooleansAndMissingFieldsStayEmpty(): void
    {
        self::assertEquals(new StagedProbeTrack(), StagedProbeTrack::fromArray([]));
        self::assertFalse(StagedProbeTrack::fromArray(['default' => 1, 'forced' => 'true'])->default);
        self::assertFalse(StagedProbeTrack::fromArray(['default' => 1, 'forced' => 'true'])->forced);
        self::assertTrue(StagedProbeTrack::fromArray(['default' => true, 'forced' => true])->forced);
        self::assertEquals(new StagedOutputProbe(), StagedOutputProbe::fromArray([]));
    }

    public function testAVideoTrackKeepsItsHdrFormatAndAStoredTrackWithoutOneReadsAsNotRead(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
            format: 'HEVC',
            hdrFormat: 'SMPTE ST 2094 App 4 / SMPTE ST 2086',
            hdrFormatCompatibility: 'HDR10+ Profile B / HDR10',
        )]);

        self::assertSame('HDR10+', StagedOutputProbe::fromRecord($record)->video[0]->hdr);
        self::assertNull(StagedProbeTrack::fromArray(['format' => 'HEVC'])->hdr);
    }
}
