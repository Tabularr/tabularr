<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Covers {@see EmbeddedTextTrack}: the manifest row and what a row may name. */
final class EmbeddedTextTrackTest extends TestCase
{
    public function testARowRoundTrips(): void
    {
        $track = new EmbeddedTextTrack(5, '17362043294275834054', 'S_HDMV/PGS', EmbeddedTextTrackKind::Timing, 't5.timing.json', 'sup', 't5.sup');

        $row = $track->toArray();
        $again = EmbeddedTextTrack::fromArray($row);

        self::assertSame([
            'stream_order' => 5,
            'unique_id'    => '17362043294275834054',
            'codec'        => 'S_HDMV/PGS',
            'kind'         => 'timing',
            'file'         => 't5.timing.json',
            'format'       => 'sup',
            'image'        => 't5.sup',
        ], $row);
        self::assertEquals($track, $again);
    }

    public function testAnUnsupportedTrackNeedsNoFile(): void
    {
        $track = EmbeddedTextTrack::fromArray(['stream_order' => 3, 'unique_id' => null, 'codec' => 'S_VOBSUB', 'kind' => 'unsupported', 'file' => '']);

        self::assertNotNull($track);
        self::assertSame(EmbeddedTextTrackKind::Unsupported, $track->kind);
        self::assertNull($track->uniqueId);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidRows(): iterable
    {
        $valid = ['stream_order' => 2, 'unique_id' => '9', 'codec' => 'S_TEXT/UTF8', 'kind' => 'text', 'file' => 't2.srt', 'format' => 'srt'];

        yield 'unknown kind' => [['kind' => 'video'] + $valid];
        yield 'negative stream order' => [['stream_order' => -1] + $valid];
        yield 'string stream order' => [['stream_order' => '2'] + $valid];
        yield 'text without a file' => [['file' => ''] + $valid];
        yield 'file in a subdirectory' => [['file' => 'sub/t2.srt'] + $valid];
        yield 'file outside the entry' => [['file' => '../t2.srt'] + $valid];
        yield 'image in a subdirectory' => [['image' => 'sub/t2.sup'] + $valid];
        yield 'image outside the entry' => [['image' => '../t2.sup'] + $valid];
    }

    /** @param array<string, mixed> $row */
    #[DataProvider('invalidRows')]
    public function testARowThatIsNotATrackIsRefused(array $row): void
    {
        self::assertNull(EmbeddedTextTrack::fromArray($row));
    }
}
