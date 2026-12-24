<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\PartTimecode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The timecode a later part of a split starts at is the file's own plus the frames before the part. */
final class PartTimecodeTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, float, string}> The file's timecode, its rate, the video's, where the part starts, and the part's timecode. */
    public static function parts(): iterable
    {
        yield '24 frames a second' => ['01:00:00:00', '12288/512', '24/1', 50.0, '01:00:50:00'];
        yield 'a part that starts inside a second' => ['10:59:58:05', '25/1', '25/1', 2.48, '11:00:00:17'];
        yield '23.976, whose numbers fall behind the clock' => ['01:00:00:00', '24000/1001', '24000/1001', 3600 * 1.001, '02:00:00:00'];
        yield 'a time rounded to just below its frame' => ['00:00:00:00', '24000/1001', '24000/1001', 1001 / 24000 * 48 - 0.000001, '00:00:02:00'];
        yield '29.97 that drops numbers, over the start of a minute' => ['01:00:59;28', '30000/1001', '30000/1001', 1001 / 30000 * 2, '01:01:00;02'];
        yield 'the same over a tenth minute, which drops none' => ['01:09:59;28', '30000/1001', '30000/1001', 1001 / 30000 * 2, '01:10:00;00'];
        yield 'the same over ten hours, where it is one frame off the clock' => ['00:00:00;00', '30000/1001', '30000/1001', 36000.0, '10:00:00;01'];
        yield '29.97 that drops none' => ['01:00:59:28', '30000/1001', '30000/1001', 1001 / 30000 * 2, '01:01:00:00'];
        yield '59.94 that drops four' => ['00:09:58;59', '60000/1001', '60000/1001', 1001 / 60000 * (61 + 17982 * 2), '00:20:00;00'];
        yield 'a camera that counts 25 beside 50 pictures' => ['01:00:00:10', '25/1', '50/1', 50.02, '01:00:50:10'];
        yield 'past midnight' => ['23:59:59:00', '25/1', '25/1', 2.0, '00:00:01:00'];
    }

    #[DataProvider('parts')]
    public function testAPartStartsAtTheTimecodeOfItsFirstPicture(string $timecode, string $rate, string $video, float $seconds, string $expected): void
    {
        $read = PartTimecode::of(self::streams($timecode, $rate, $video));

        self::assertNotNull($read);
        self::assertSame($expected, $read->at($seconds));
        self::assertSame(['-metadata:s:v:0', 'timecode=' . $expected, ...$rate === '25/1' && $video === '50/1' ? ['-r:v:0', '25/1'] : []], $read->options($seconds));
    }

    /** A track that starts half a second after the video counts from there. */
    public function testATrackThatStartsLaterThanTheVideoCountsFromItsOwnStart(): void
    {
        $streams = self::streams('01:00:00:00', '24/1', '24/1');
        $streams[1]['start_time'] = '0.500000';

        self::assertSame('01:00:49:12', PartTimecode::of($streams)?->at(50.0));
    }

    public function testAFileWithoutATimecodeThatReadsHasNone(): void
    {
        self::assertNull(PartTimecode::of([['codec_type' => 'video', 'avg_frame_rate' => '24/1']]));
        self::assertNull(PartTimecode::of(self::streams('', '24/1', '24/1')));
        self::assertNull(PartTimecode::of(self::streams('-01:00:00:00', '24/1', '24/1')));
        self::assertNull(PartTimecode::of(self::streams('01:00:00:00', '0/0', '24/1')));
    }

    /** @return list<array<string, mixed>> */
    private static function streams(string $timecode, string $rate, string $video): array
    {
        return [
            ['codec_type' => 'video', 'codec_tag_string' => 'avc1', 'avg_frame_rate' => $video, 'start_time' => '0.000000', 'tags' => ['timecode' => $timecode]],
            ['codec_type' => 'data', 'codec_tag_string' => 'tmcd', 'avg_frame_rate' => $rate, 'start_time' => '0.000000', 'tags' => ['timecode' => $timecode]],
        ];
    }
}
