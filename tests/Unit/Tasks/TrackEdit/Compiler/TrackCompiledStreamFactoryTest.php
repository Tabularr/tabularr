<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStreamFactory;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackSnapshot;
use PHPUnit\Framework\TestCase;

final class TrackCompiledStreamFactoryTest extends TestCase
{
    public function testFromSnapshotWrapsSourceAndSeedsMutableProjection(): void
    {
        $snapshot = new TrackSnapshot(
            uid: 'uid-9',
            streamKind: StreamKind::Audio,
            streamOrder: 2,
            streamKindOrder: 1,
            language: 'eng',
            rawLanguage: 'English',
            title: 'Director Commentary',
            format: 'AC-3',
            channels: 6,
            channelLayout: '5.1',
            serviceKind: 'CM',
            flags: [
                'default' => TrackFlagState::KnownTrue,
                'forced' => TrackFlagState::KnownFalse,
            ],
        );

        $stream = TrackCompiledStreamFactory::fromSnapshot($snapshot);

        self::assertInstanceOf(TrackCompiledStream::class, $stream);
        self::assertSame($snapshot, $stream->source);
        // Projection is seeded from the source snapshot.
        self::assertSame('eng', $stream->language);
        self::assertSame('Director Commentary', $stream->title);
        self::assertFalse($stream->removed);
        // Every source flag is projected as Leave initially.
        self::assertSame(TrackFlagEdit::Leave, $stream->flags['default']);
        self::assertSame(TrackFlagEdit::Leave, $stream->flags['forced']);
        // Leave defers to the source flag value.
        self::assertTrue($stream->projectedFlag('default'));
        self::assertFalse($stream->projectedFlag('forced'));
    }

    public function testFromSnapshotProducesDistinctInstancesPerCall(): void
    {
        $snapshot = new TrackSnapshot(
            uid: null,
            streamKind: StreamKind::Video,
            streamOrder: 0,
            streamKindOrder: 0,
            language: 'und',
            rawLanguage: '',
            title: '',
            format: 'HEVC',
            channels: null,
            channelLayout: '',
            serviceKind: '',
            flags: [],
        );

        $a = TrackCompiledStreamFactory::fromSnapshot($snapshot);
        $b = TrackCompiledStreamFactory::fromSnapshot($snapshot);

        self::assertNotSame($a, $b);
        self::assertSame($snapshot, $a->source);
        self::assertSame($snapshot, $b->source);
    }
}
