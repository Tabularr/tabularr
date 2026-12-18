<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\MediaProcessing\Splitting\SeriesEpisodeLength;
use PHPUnit\Framework\TestCase;

/** A {@see SeriesEpisodeLength} for a split test, which answers one length for every file. */
final class SeriesEpisodeLengths extends TestCase
{
    /** The series' single-episode files run this many seconds. */
    public static function of(float $seconds): SeriesEpisodeLength
    {
        $lengths = self::createStub(SeriesEpisodeLength::class);
        $lengths->method('secondsFor')->willReturn(Result::successWithNullableFloat($seconds));

        return $lengths;
    }

    /** Too few single-episode files of the series are known to give a length. */
    public static function unknown(): SeriesEpisodeLength
    {
        $lengths = self::createStub(SeriesEpisodeLength::class);
        $lengths->method('secondsFor')->willReturn(Result::successWithNullableFloat(null));

        return $lengths;
    }
}
