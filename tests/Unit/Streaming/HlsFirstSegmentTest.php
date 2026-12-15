<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\HlsFirstSegment;
use App\Streaming\HlsFirstSegmentState;
use App\Streaming\HlsProcessSupervisor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The fixtures are the start of segments ffmpeg 7.1 wrote: `no-picture.ts` whole, from a copy of
 * an HEVC AVI that holds B-frames, `picture.ts` from the same video without B-frames, and
 * `sound-only.ts` from a file with no video.
 */
final class HlsFirstSegmentTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, bool}> */
    public static function segments(): iterable
    {
        yield 'a copy that ended at its first picture' => ['no-picture', false];
        yield 'a segment with a picture' => ['picture', true];
        yield 'a file with sound alone' => ['sound-only', true];
    }

    #[DataProvider('segments')]
    public function testASegmentIsPlayableWhenItHoldsAPictureOrTheFileHasNone(string $name, bool $playable): void
    {
        self::assertSame($playable, HlsFirstSegment::isPlayable(self::fixture($name)));
    }

    public function testBytesThatAreNoTransportStreamHoldNoPicture(): void
    {
        self::assertFalse(HlsFirstSegment::isPlayable(''));
        self::assertFalse(HlsFirstSegment::isPlayable(str_repeat('x', 188 * 2)));
    }

    public function testAnUnfinishedSegmentWaitsAndAFinishedOneWithNoPictureIsRefused(): void
    {
        $dir = $this->createTemporaryDirectory('hls-first-segment');

        self::assertSame(HlsFirstSegmentState::Waiting, self::reader(false)->state($dir), 'No segment yet.');
        file_put_contents($dir . '/' . HlsFirstSegment::FILE, self::fixture('no-picture'));
        self::assertSame(HlsFirstSegmentState::Waiting, self::reader(false)->state($dir), 'ffmpeg still writes it.');
        self::assertSame(HlsFirstSegmentState::NoPicture, self::reader(true)->state($dir), 'ffmpeg ended.');

        touch($dir . '/seg_00001.ts');
        self::assertSame(HlsFirstSegmentState::NoPicture, self::reader(false)->state($dir), 'ffmpeg is past it.');

        file_put_contents($dir . '/' . HlsFirstSegment::FILE, self::fixture('picture'));
        self::assertSame(HlsFirstSegmentState::Ready, self::reader(true)->state($dir));
    }

    private static function reader(bool $ended): HlsFirstSegment
    {
        return new HlsFirstSegment(self::createConfiguredStub(HlsProcessSupervisor::class, ['hasEnded' => $ended]));
    }

    private static function fixture(string $name): string
    {
        $bytes = file_get_contents(dirname(__DIR__, 2) . '/Fixtures/Hls/' . $name . '.ts');
        self::assertIsString($bytes);

        return $bytes;
    }
}
