<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\MediaServer\SeriesWriters\SeriesTwins;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use PHPUnit\Framework\MockObject\Stub;

/** Makes the {@see SeriesWriters} of a test, where every series is its own show and no history is put back. */
final class SeriesWritersFactory
{
    public static function in(string $directory, SeriesTwins&Stub $twins, WatchPutBackService $putBack): SeriesWriters
    {
        $twins->method('with')->willReturnCallback(static fn(array $paths): Result => Result::successWithArray($paths));

        return new SeriesWriters($directory, $twins, $putBack);
    }
}
