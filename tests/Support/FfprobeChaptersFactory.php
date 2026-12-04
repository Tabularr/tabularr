<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use PHPUnit\Framework\TestCase;

/** Supplies an ffprobe whose chapter read answers the given chapter starts and nothing else. */
final class FfprobeChaptersFactory extends TestCase
{
    public static function at(float ...$starts): FfprobeClient
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('chapterStarts')->willReturn(Result::successWithArray(array_values($starts)));

        return $probe;
    }

    public static function none(): FfprobeClient
    {
        return self::at();
    }
}
