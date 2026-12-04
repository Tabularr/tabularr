<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackSnapshot;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see TrackFileSnapshot::streamCount}. How many of the file's tracks are of a given
 * StreamKind. The filter must key off streamKind exactly, so a request for one kind never
 * counts another.
 */
final class TrackFileSnapshotTest extends TestCase
{
    private static function track(StreamKind $kind): TrackSnapshot
    {
        return new TrackSnapshot(
            uid: null,
            streamKind: $kind,
            streamOrder: 0,
            streamKindOrder: 0,
            language: 'en',
            rawLanguage: 'en',
            title: '',
            format: '',
            channels: null,
            channelLayout: '',
            serviceKind: '',
            flags: ['default' => TrackFlagState::Unknown],
        );
    }

    private static function fileWith(StreamKind ...$kinds): TrackFileSnapshot
    {
        return new TrackFileSnapshot(
            mediaFileId: 1,
            path: '/media/x.mkv',
            container: 'matroska',
            originalLanguage: 'en',
            tracks: array_values(
                array_map(static fn(StreamKind $k): TrackSnapshot => self::track($k), $kinds),
            ),
        );
    }

    public function testCountsOnlyTracksOfTheRequestedKind(): void
    {
        $file = self::fileWith(
            StreamKind::Video,
            StreamKind::Audio,
            StreamKind::Audio,
            StreamKind::Text,
        );

        self::assertSame(1, $file->streamCount(StreamKind::Video));
        self::assertSame(2, $file->streamCount(StreamKind::Audio));
        self::assertSame(1, $file->streamCount(StreamKind::Text));
    }

    public function testAKindWithNoTracksCountsZero(): void
    {
        $file = self::fileWith(StreamKind::Audio, StreamKind::Audio);

        self::assertSame(0, $file->streamCount(StreamKind::Text));
    }

    public function testAnEmptyTrackListCountsZero(): void
    {
        $file = self::fileWith();

        self::assertSame(0, $file->streamCount(StreamKind::Video));
    }
}
