<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\ExactCutPoint;
use App\MediaProcessing\Splitting\TimelineKeyframes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the timeline dialog draws near a cut, from the video packets there in decoding order. */
final class TimelineKeyframesTest extends TestCase
{
    public function testTheKeyframesAreThoseShownWithinReachInOrder(): void
    {
        $packets = [[-0.2, true], [4.0, true], [4.2, false], [12.0, true], [8.0, true], [8.0, true], [20.0, true]];

        self::assertSame([4.0, 8.0, 12.0], TimelineKeyframes::times($packets, -5.0, 15.0));
    }

    /**
     * The dialog draws what the cut re-encodes, so at every frame the answer is the cut's own, as
     * {@see ExactCutPoint::at()} works it out for the run.
     *
     * @param list<array{float, bool}> $packets
     */
    #[DataProvider('streams')]
    public function testEveryFrameAnswersAsTheExactCutThereDoes(array $packets, int $withFramesBefore): void
    {
        $answers = TimelineKeyframes::reencodedFrom($packets, 5.0, 14.9);

        $before = 0;
        foreach ($answers as [$frame, $first]) {
            $point = ExactCutPoint::at($frame, $packets, true);
            self::assertNotNull($point);
            self::assertSame($point->frame, $frame);
            self::assertSame($point->tailFrom, $first, 'a cut at ' . $frame);
            $before += $first < $frame ? 1 : 0;
        }
        // Frames 125 to 372, each once.
        self::assertCount(248, $answers);
        self::assertSame($withFramesBefore, $before);
    }

    /** @return iterable<string, array{list<array{float, bool}>, int}> */
    public static function streams(): iterable
    {
        yield 'closed groups with three B-frames between two P-frames' => [self::packetsOf(false), 171];
        yield 'open groups, whose keyframe is decoded before pictures shown before it' => [self::packetsOf(true), 186];
        yield 'no B-frames' => [array_map(static fn(int $frame): array => [round($frame * 0.04, 3), $frame % 50 === 0], range(0, 499)), 0];
    }

    /**
     * Ten groups of two seconds at 25 frames a second: a P-frame before the three B-frames it shows
     * after, the middle one first. In an open group the keyframe is decoded before the last three
     * pictures of the group before it.
     *
     * @return list<array{float, bool}>
     */
    private static function packetsOf(bool $open): array
    {
        $packets = [];
        $at = static fn(int $frame, bool $key = false): array => [round($frame * 0.04, 3), $key];
        for ($group = 0; $group < 10; $group++) {
            $first = $group * 48;
            $packets[] = $at($first, true);
            if ($open && $group > 0) {
                array_push($packets, $at($first - 2), $at($first - 3), $at($first - 1));
            }
            for ($p = 4; $p < 48; $p += 4) {
                array_push($packets, $at($first + $p), $at($first + $p - 2), $at($first + $p - 3), $at($first + $p - 1));
            }
            if (!$open) {
                array_push($packets, $at($first + 45), $at($first + 46), $at($first + 47));
            }
        }

        return $packets;
    }

    /**
     * What the dialog says of a place is what the run does there: at every frame within 15 seconds of the
     * read, the answer is that of {@see ExactCutPoint::inRead()} on the packets the run reads around that frame,
     * in a file with an index and in a transport stream. A place the read cannot tell has no answer, and the
     * read made around it exactly has one always.
     *
     * @param list<int> $keyframes The keyframes by frame number, in a file of 2,500 frames at 25 a second.
     * @param float $at Where the dialog read.
     * @param list<string> $reasons What the run says at the places it does not cut exactly.
     */
    #[DataProvider('farKeyframes')]
    public function testEveryPlaceAnswersAsTheRunDoesThere(array $keyframes, float $at, array $reasons): void
    {
        $file = self::fileWith($keyframes);
        foreach ([true, false] as $indexed) {
            $said = [];
            $told = [];
            $starts = null;
            foreach ([15.0, 30.0] as $reach) {
                [$packets, $from] = self::read($file, $at, $reach, $indexed);
                $starts ??= TimelineKeyframes::startsOnAKeyframe($packets, $from);
                self::assertContains($starts, [null, $indexed]);
                $places = TimelineKeyframes::places($packets, $from, $at + $reach, max(0.0, $at - 15.0), $at + 15.0, $reach > 15.0 ? null : $at, $starts);
                for ($frame = max(1, (int) ceil(($at - 15.0) * 25)); $frame <= min(2499, (int) floor(($at + 15.0) * 25)); $frame++) {
                    $cut = round($frame * 0.04, 3);
                    $answer = self::placeAt($places, $cut);
                    if ($answer === null) {
                        continue;
                    }
                    $told[$frame] = true;
                    [$run] = self::read($file, $cut, 15.0, $indexed);
                    $point = ExactCutPoint::inRead($cut, $run, 15.0);
                    self::assertSame($point === null ? ExactCutPoint::why($cut, $run, 15, TimelineKeyframes::PLACE) : null, $answer[2], sprintf('a cut at %.2f, read %d s around %.1f, %s', $cut, $reach, $at, $indexed ? 'indexed' : 'sought'));
                    self::assertSame($point !== null && $point->toTheEnd ? $point->nextKeyframe : null, $answer[3], 'the end at ' . $cut);
                    if ($answer[2] !== null) {
                        $said[$answer[2]] = true;
                    }
                }
            }
            if ($indexed) {
                self::assertSame($reasons, array_keys($said));
                self::assertCount(min(2499, (int) floor(($at + 15.0) * 25)) - max(1, (int) ceil(($at - 15.0) * 25)) + 1, $told, 'the two reads tell every place');
            }
            foreach ([$at - 7.32, $at, $at + 9.6] as $place) {
                $place = max(0.04, round($place, 3));
                [$packets, $from] = self::read($file, $place, 15.0, $indexed);
                self::assertNotNull(self::placeAt(TimelineKeyframes::places($packets, $from, $place + 15.0, max(0.0, $place - 15.0), $place + 15.0, $place), $place), 'asked around ' . $place);
            }
        }
    }

    /** @return iterable<string, array{list<int>, float, list<string>}> */
    public static function farKeyframes(): iterable
    {
        $after = 'because no keyframe lies within 15 seconds after the cut at {cut}';
        yield 'a keyframe every two seconds' => [range(0, 2499, 50), 50.0, []];
        yield 'a keyframe every ten seconds' => [range(0, 2499, 250), 50.0, []];
        yield 'none for 40 seconds after the one at 20 seconds' => [[0, 250, 500, 1500, 1750, 2000, 2250], 30.0, [$after]];
        yield 'the other end of those 40 seconds' => [[0, 250, 500, 1500, 1750, 2000, 2250], 50.0, [$after]];
        yield 'the last at 80 seconds, and the end of the file at 100' => [range(0, 2000, 250), 90.0, [$after]];
        yield 'one 14.8 seconds before the place asked about, and none after it for 10' => [[0, 250, 880, 1500, 1750, 2000, 2250], 50.0, [$after]];
        yield 'the first seconds of a file' => [range(0, 2499, 50), 5.0, []];
    }

    /** A transport stream is read from no keyframe, so a cut more than 15 seconds after the last one is cut on keyframes, and the reason says so. */
    public function testACutFarAfterTheLastKeyframeOfATransportStreamSaysThatNoneLiesBeforeIt(): void
    {
        $file = self::fileWith([0, 250, 500, 1500, 1750]);
        [$packets, $from] = self::read($file, 50.0, 15.0, false);
        $places = TimelineKeyframes::places($packets, $from, 65.0, 35.0, 65.0, 50.0);

        self::assertSame('because no keyframe lies within 15 seconds before the cut at {cut}', self::placeAt($places, 50.0)[2] ?? null);
        self::assertSame('because no keyframe lies within 15 seconds before the cut at {cut}', self::placeAt(TimelineKeyframes::places([[99.0, false]], 85.02, 115.02, 85.02, 115.02, 100.02), 100.02)[2] ?? null, 'a place past the last frame is answered where it was asked');
        self::assertNull(self::placeAt($places, 62.0), 'the read ends before the 15 seconds after it do');
    }

    /** A video of keyframes alone is asked about in a few places, not in thousands. */
    public function testAVideoOfKeyframesAloneIsOneStretch(): void
    {
        $file = self::fileWith(range(0, 2499));
        [$packets, $from] = self::read($file, 50.0, 15.0, true);
        $started = hrtime(true);
        $places = TimelineKeyframes::places($packets, $from, 65.0, 35.0, 65.0, 50.0);
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertSame([[35.0, 64.96, null, null]], $places);
        self::assertLessThan(0.3, $seconds);
    }

    /**
     * @param list<array{float, float, ?string, ?float}> $places
     * @return array{float, float, ?string, ?float}|null
     */
    private static function placeAt(array $places, float $cut): ?array
    {
        return array_find($places, static fn(array $place): bool => $cut > $place[0] + 0.0005 && $cut <= $place[1] + 0.0005);
    }

    /**
     * 2,500 frames at 25 a second in decoding order, a P-frame before the three B-frames shown before it.
     *
     * @param list<int> $keyframes
     * @return list<array{float, bool}>
     */
    private static function fileWith(array $keyframes): array
    {
        $packets = [];
        $isKey = array_fill_keys($keyframes, true);
        $waiting = [];
        for ($frame = 0; $frame < 2500; $frame++) {
            if ($frame % 4 !== 0 && !isset($isKey[$frame]) && $frame < 2496) {
                $waiting[] = $frame;
                continue;
            }
            $packets[] = [round($frame * 0.04, 3), isset($isKey[$frame])];
            foreach ($waiting as $shown) {
                $packets[] = [round($shown * 0.04, 3), false];
            }
            $waiting = [];
        }

        return $packets;
    }

    /**
     * What FFprobe reads around a place: from the keyframe at or before the start in a file with an index, or
     * from the packet decoded about then in one without, to the first packet shown at the end or after it.
     *
     * @param list<array{float, bool}> $file
     * @return array{list<array{float, bool}>, float|null}
     */
    private static function read(array $file, float $at, float $reach, bool $indexed): array
    {
        $from = $at <= $reach ? null : $at - $reach;
        $first = 0;
        foreach ($from === null ? [] : $file as $index => [$time, $isKeyframe]) {
            if ($time <= $from && ($isKeyframe || !$indexed)) {
                $first = $index;
            }
        }
        $read = [];
        foreach (array_slice($file, $first) as $packet) {
            if ($packet[0] >= $at + $reach) {
                break;
            }
            $read[] = $packet;
        }

        return [$read, $from];
    }
}
