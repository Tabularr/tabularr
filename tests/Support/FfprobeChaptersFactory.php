<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use PHPUnit\Framework\TestCase;

/**
 * Supplies an ffprobe whose chapter read answers the given chapter starts, and whose keyframe read
 * finds the given keyframes, or none within reach of a cut.
 */
final class FfprobeChaptersFactory extends TestCase
{
    public static function at(float ...$starts): FfprobeClient
    {
        return self::withKeyframes(array_values($starts), []);
    }

    /**
     * Chapter marks at `$starts` and keyframes at `$keyframes`, of which a read returns those
     * between the times it asks for, in a file whose video starts at `$videoStart` and which itself starts
     * at `$fileStart`, both in its own timestamps.
     *
     * @param list<float> $starts
     * @param list<float> $keyframes
     */
    public static function withKeyframes(array $starts, array $keyframes, float $videoStart = 0.0, float $fileStart = 0.0): FfprobeClient
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('chapterStarts')->willReturn(Result::successWithArray($starts));
        $probe->method('videoTiming')->willReturn(Result::successWithArray(['start' => $videoStart, 'fileStart' => $fileStart, 'frame' => 0.04]));
        $probe->method('keyframeTimes')->willReturnCallback(static fn(string $path, float $from, float $to): Result => Result::successWithArray([
            'times' => array_values(array_filter($keyframes, static fn(float $key): bool => $key >= $from && $key <= $to)),
            'frame' => 0.04,
        ]));

        return $probe;
    }

    public static function none(): FfprobeClient
    {
        return self::at();
    }
}
