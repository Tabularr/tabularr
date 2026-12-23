<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\MediaProcessing\Pipeline\Services\Mp4StreamCopy;
use PHPUnit\Framework\TestCase;

/** Supplies a stream copy that leaves each command as it is, for tests of the command alone. */
final class Mp4StreamCopyFactory extends TestCase
{
    /** @param ?Result<null> $finished what putting into a MOV what FFmpeg left out of it answers, a success when null */
    public static function unchanged(?Result $finished = null): Mp4StreamCopy
    {
        $copy = self::createStub(Mp4StreamCopy::class);
        $unchanged = static fn(CommandLine $command): Result => Result::successWithObject($command);
        $copy->method('prepare')->willReturnCallback($unchanged);
        $copy->method('prepareSplit')->willReturnCallback($unchanged);
        $copy->method('keepDolbyVision')->willReturnCallback($unchanged);
        $copy->method('checkBeforeTheCopy')->willReturn(Result::success());
        $copy->method('finish')->willReturn($finished ?? Result::success());
        $copy->method('finishPart')->willReturn(Result::success());

        return $copy;
    }
}
