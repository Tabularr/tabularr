<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\Compiler\TrackSafetyValidator;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\TestCase;

final class TrackSafetyValidatorTest extends TestCase
{
    public function testKeepOneVideoAndAudioKeepsEveryTrackOfATypeThatWouldLoseThemAll(): void
    {
        $video = $this->stream('v', StreamKind::Video, removed: false);
        $first = $this->stream('a1', StreamKind::Audio, removed: true);
        $second = $this->stream('a2', StreamKind::Audio, removed: true);
        $first->provenance['disposition'] = 'custom:rule';

        $kept = (new TrackSafetyValidator())->keepOneVideoAndAudio([$video, $first, $second]);

        self::assertSame([StreamKind::Audio], $kept);
        self::assertFalse($first->removed);
        self::assertFalse($second->removed);
        self::assertArrayNotHasKey('disposition', $first->provenance);
    }

    public function testKeepOneVideoAndAudioLeavesSubtitlesAndSurvivingTypesAlone(): void
    {
        $audio = $this->stream('a', StreamKind::Audio, removed: false);
        $removedAudio = $this->stream('a2', StreamKind::Audio, removed: true);
        $subtitle = $this->stream('t', StreamKind::Text, removed: true);

        $kept = (new TrackSafetyValidator())->keepOneVideoAndAudio([$audio, $removedAudio, $subtitle]);

        self::assertSame([], $kept);
        self::assertTrue($removedAudio->removed);
        self::assertTrue($subtitle->removed);
    }

    public function testKeepOneVideoAndAudioKeepsTheVideoOfAFileThatWouldLoseIt(): void
    {
        $video = $this->stream('v', StreamKind::Video, removed: true);
        $audio = $this->stream('a', StreamKind::Audio, removed: false);

        $kept = (new TrackSafetyValidator())->keepOneVideoAndAudio([$video, $audio]);

        self::assertSame([StreamKind::Video], $kept);
        self::assertFalse($video->removed);
    }

    public function testATypeTheFileDoesNotHaveIsNeverKept(): void
    {
        $audio = $this->stream('a', StreamKind::Audio, removed: false);

        self::assertSame([], (new TrackSafetyValidator())->keepOneVideoAndAudio([$audio]));
    }

    // --- helpers -----------------------------------------------------------

    private function stream(string $uid, StreamKind $kind, bool $removed): TrackCompiledStream
    {
        $snapshot = TrackSnapshotFactory::create($uid, $kind, 0, 0, 'en', 'en', '', 'AAC', 2, 'stereo', '', []);
        $track = new TrackCompiledStream($snapshot);
        $track->removed = $removed;
        return $track;
    }
}
