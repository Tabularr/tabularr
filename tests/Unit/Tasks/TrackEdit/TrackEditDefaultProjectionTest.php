<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackSpec;
use App\Tasks\Plans\TrackTitleEdit;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackEditDefaultProjection;
use App\Tasks\TrackEdit\TrackFlagEdit;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\PlanSource;

final class TrackEditDefaultProjectionTest extends TestCase
{
    public function testProjectionUsesRetainedOrderAndPreservesUnknowns(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0)],
            audioTracks: [new MediaInfoAudio(streamOrder: 1, default: true), new MediaInfoAudio(trackId: 7, default: false)],
            textTracks: [new MediaInfoText(streamOrder: 8, default: true)],
        );
        $spec = static fn(int $id, StreamKind $kind, TrackFlagEdit $edit): TrackSpec => new TrackSpec($id, null, $kind, null, new TrackTitleEdit('leave'), ['default' => $edit]);
        $entry = new TrackEditEntry(1, '/movie.mp4', 'mp4', [
            $spec(0, StreamKind::Video, TrackFlagEdit::Leave),
            $spec(7, StreamKind::Audio, TrackFlagEdit::On),
            $spec(1, StreamKind::Audio, TrackFlagEdit::Off),
            $spec(8, StreamKind::Text, TrackFlagEdit::Leave),
        ], PlanSource::of($record));
        self::assertSame([
            ['kind' => 'video', 'default' => null],
            ['kind' => 'audio', 'default' => true],
            ['kind' => 'audio', 'default' => false],
            ['kind' => 'text', 'default' => true],
        ], TrackEditDefaultProjection::streams($entry, $record));
    }

    public function testEverySourceDefaultUsesStreamOrderBeforeTrackId(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 99, default: true), new MediaInfoVideo(streamOrder: 2, default: false)],
            audioTracks: [new MediaInfoAudio(streamOrder: 3, default: true), new MediaInfoAudio(streamOrder: 4, default: false)],
            textTracks: [new MediaInfoText(streamOrder: 5, default: true), new MediaInfoText(streamOrder: 6, default: false)],
        );
        $tracks = [];
        foreach ([0 => StreamKind::Video, 2 => StreamKind::Video, 3 => StreamKind::Audio, 4 => StreamKind::Audio, 5 => StreamKind::Text, 6 => StreamKind::Text] as $id => $kind) {
            $tracks[] = new TrackSpec($id, null, $kind, null, new TrackTitleEdit('leave'), []);
        }
        self::assertSame([
            ['kind' => 'video', 'default' => true], ['kind' => 'video', 'default' => false],
            ['kind' => 'audio', 'default' => true], ['kind' => 'audio', 'default' => false],
            ['kind' => 'text', 'default' => true], ['kind' => 'text', 'default' => false],
        ], TrackEditDefaultProjection::streams(new TrackEditEntry(1, 'movie.mp4', 'mp4', $tracks, PlanSource::of($record)), $record));
    }

    public function testMissingStreamIdentitiesUseTheSameZeroFallbackAsTheApplier(): void
    {
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(default: true)]);
        $entry = new TrackEditEntry(1, 'movie.mp4', 'mp4', [new TrackSpec(0, null, StreamKind::Audio, null, new TrackTitleEdit('leave'), [])], PlanSource::of($record));
        self::assertSame([['kind' => 'audio', 'default' => true]], TrackEditDefaultProjection::streams($entry, $record));
    }
}
