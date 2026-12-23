<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\MediaProcessing\Splitting\KeyframePartLines;
use App\MediaProcessing\Splitting\SplitPartLines;
use PHPUnit\Framework\TestCase;

/** Supplies the lines at the cuts of a split on keyframes, for tests that are not about them. */
final class KeyframePartLinesFactory extends TestCase
{
    /** One that finds no line across a cut, so each part stays as FFmpeg cut it. */
    public static function none(): KeyframePartLines
    {
        $lines = self::createStub(KeyframePartLines::class);
        $lines->method('mp4Text')->willReturn(Result::successWithArray([]));
        $lines->method('starts')->willReturn(Result::successWithArray([]));
        $lines->method('ofPart')->willReturn(Result::successWithNullableObject(null, SplitPartLines::class));

        return $lines;
    }
}
