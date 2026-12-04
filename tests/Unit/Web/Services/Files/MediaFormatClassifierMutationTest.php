<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Files;

use App\Web\Services\Files\MediaFormatClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the bit depth and legacy codec spellings sent to browser capability probes. */
final class MediaFormatClassifierMutationTest extends TestCase
{
    #[DataProvider('videoFormats')]
    public function testTheProbeNamesTheActualCodecProfile(string $format, ?int $depth, string $mime): void
    {
        self::assertSame($mime, (new MediaFormatClassifier())->browserVideoMimeType($format, null, $depth));
    }

    /** @return iterable<string, array{string, ?int, string}> */
    public static function videoFormats(): iterable
    {
        yield 'AV1 ten bit' => ['AV1', 10, 'video/mp4; codecs="av01.0.05M.10"'];
        yield 'VP9 ten bit' => ['VP9', 10, 'video/mp4; codecs="vp09.02.10.10"'];
        yield 'MPEG one' => ['MPEG-1', null, 'video/mp4; codecs="mp4v.61"'];
        yield 'MPEG two' => ['MPEG-2', null, 'video/mp4; codecs="mp4v.61"'];
    }
}
