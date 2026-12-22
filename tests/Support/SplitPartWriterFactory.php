<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\MediaProcessing\Splitting\SplitPartWriter;
use App\MediaProcessing\Splitting\SplitSource;
use PHPUnit\Framework\TestCase;

/** Supplies a part writer for a file that holds nothing but its tracks, for tests of the cut alone. */
final class SplitPartWriterFactory extends TestCase
{
    public static function plain(): SplitPartWriter
    {
        $writer = self::createStub(SplitPartWriter::class);
        $writer->method('read')->willReturnCallback(
            static fn(string $path, float $seconds): Result => Result::successWithObject(new SplitSource($path, $seconds, [], [], [], 0, '0', false)),
        );
        $writer->method('prepareCut')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));
        $writer->method('checkInADryRun')->willReturn(Result::success());
        $writer->method('streams')->willReturn(Result::successWithArray([]));

        return $writer;
    }
}
