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
    /** @param list<string> $copied the text of each part that was copied once more, in order */
    public static function plain(array &$copied = []): SplitPartWriter
    {
        $writer = self::createStub(SplitPartWriter::class);
        $writer->method('read')->willReturnCallback(
            static fn(string $path, float $seconds): Result => Result::successWithObject(new SplitSource($path, $seconds, [], [], [], 0, '0', false)),
        );
        $writer->method('prepareCut')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));
        $writer->method('writePart')->willReturnCallback(static function (SplitSource $source, string $part, string $output) use (&$copied): Result {
            $copied[] = (string) file_get_contents($part);
            copy($part, $output);

            return Result::success();
        });
        $writer->method('checkInADryRun')->willReturn(Result::success());
        $writer->method('streams')->willReturn(Result::successWithArray([]));
        $writer->method('finishPart')->willReturn(Result::success());

        return $writer;
    }
}
