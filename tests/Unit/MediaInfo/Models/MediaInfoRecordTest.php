<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Models;

use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoRecordBuilder;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use PHPUnit\Framework\TestCase;

final class MediaInfoRecordTest extends TestCase
{
    public function testEmptyRecordHasNullGeneral(): void
    {
        $record = new MediaInfoRecord();
        self::assertNull($record->general);
        self::assertSame([], $record->videoTracks);
        self::assertSame([], $record->audioTracks);
        self::assertSame([], $record->textTracks);
    }

    public function testRecordWithGeneralOnly(): void
    {
        $general = new MediaInfoGeneral(format: 'Matroska', duration: 3600.0);
        $record = new MediaInfoRecord(general: $general);

        self::assertSame($general, $record->general);
        self::assertSame('Matroska', $record->general->format);
        self::assertSame(3600.0, $record->general->duration);
        self::assertSame([], $record->videoTracks);
    }

    public function testRecordWithTracks(): void
    {
        $general = new MediaInfoGeneral(format: 'Matroska');
        $video = new MediaInfoVideo(format: 'HEVC', width: 1920, height: 1080);
        $audio = new MediaInfoAudio(format: 'FLAC', channels: 2);
        $text = new MediaInfoText(format: 'ASS');

        $record = new MediaInfoRecord(
            general    : $general,
            videoTracks: [$video],
            audioTracks: [$audio],
            textTracks : [$text],
        );

        self::assertCount(1, $record->videoTracks);
        self::assertCount(1, $record->audioTracks);
        self::assertCount(1, $record->textTracks);

        self::assertSame('HEVC', $record->videoTracks[0]->format);
        self::assertSame('FLAC', $record->audioTracks[0]->format);
        self::assertSame('ASS', $record->textTracks[0]->format);
    }

    public function testRecordWithMultipleVideoTracks(): void
    {
        $v1 = new MediaInfoVideo(format: 'HEVC', width: 1920);
        $v2 = new MediaInfoVideo(format: 'AVC', width: 1280);

        $record = new MediaInfoRecord(videoTracks: [$v1, $v2]);

        self::assertCount(2, $record->videoTracks);
        self::assertSame('HEVC', $record->videoTracks[0]->format);
        self::assertSame('AVC', $record->videoTracks[1]->format);
    }
}

final class MediaInfoRecordBuilderTest extends TestCase
{
    public function testBuilderStartsEmpty(): void
    {
        $builder = new MediaInfoRecordBuilder();
        self::assertNull($builder->general);
        self::assertSame([], $builder->videoTracks);
        self::assertSame([], $builder->audioTracks);
        self::assertSame([], $builder->textTracks);
    }

    public function testBuilderBuildsEmptyRecord(): void
    {
        $builder = new MediaInfoRecordBuilder();
        $record = $builder->build();

        self::assertNull($record->general);
        self::assertSame([], $record->videoTracks);
    }

    public function testBuilderSetGeneral(): void
    {
        $general = new MediaInfoGeneral(format: 'Matroska');
        $builder = new MediaInfoRecordBuilder();
        $result = $builder->setGeneral($general);

        self::assertSame($builder, $result); // fluent
        self::assertSame($general, $builder->general);

        $record = $builder->build();
        self::assertSame($general, $record->general);
    }

    public function testBuilderSetVideoTracks(): void
    {
        $v1 = new MediaInfoVideo(format: 'HEVC');
        $v2 = new MediaInfoVideo(format: 'AVC');

        $builder = new MediaInfoRecordBuilder();
        $builder->setVideoTracks([$v1, $v2]);

        $record = $builder->build();
        self::assertCount(2, $record->videoTracks);
    }

    public function testBuilderAddVideoTrack(): void
    {
        $builder = new MediaInfoRecordBuilder();
        $builder->addVideoTrack(new MediaInfoVideo(format: 'HEVC'));
        $builder->addVideoTrack(new MediaInfoVideo(format: 'AVC'));

        $record = $builder->build();
        self::assertCount(2, $record->videoTracks);
        self::assertSame('HEVC', $record->videoTracks[0]->format);
        self::assertSame('AVC', $record->videoTracks[1]->format);
    }

    public function testBuilderAddAudioTrack(): void
    {
        $builder = new MediaInfoRecordBuilder();
        $builder->addAudioTrack(new MediaInfoAudio(format: 'FLAC', channels: 2));

        $record = $builder->build();
        self::assertCount(1, $record->audioTracks);
        self::assertSame(2, $record->audioTracks[0]->channels);
    }

    public function testBuilderAddTextTrack(): void
    {
        $builder = new MediaInfoRecordBuilder();
        $builder->addTextTrack(new MediaInfoText(format: 'ASS'));

        $record = $builder->build();
        self::assertCount(1, $record->textTracks);
        self::assertSame('ASS', $record->textTracks[0]->format);
    }

    public function testBuilderFullWorkflow(): void
    {
        $builder = new MediaInfoRecordBuilder();
        $builder->setGeneral(new MediaInfoGeneral(format: 'Matroska'));
        $builder->addVideoTrack(new MediaInfoVideo(format: 'HEVC'));
        $builder->addAudioTrack(new MediaInfoAudio(format: 'FLAC'));
        $builder->addAudioTrack(new MediaInfoAudio(format: 'AAC'));
        $builder->addTextTrack(new MediaInfoText(format: 'ASS'));

        $record = $builder->build();

        self::assertSame('Matroska', $record->general?->format);
        self::assertCount(1, $record->videoTracks);
        self::assertCount(2, $record->audioTracks);
        self::assertCount(1, $record->textTracks);
    }

    public function testBuilderSetNullGeneral(): void
    {
        $builder = new MediaInfoRecordBuilder();
        $builder->setGeneral(new MediaInfoGeneral(format: 'Matroska'));
        self::assertNotNull($builder->general);

        $builder->setGeneral(null);
        self::assertNull($builder->general);
    }
}
