<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\MediaProcessing\Splitting\ExactCutFiles;
use App\MediaProcessing\Splitting\ExactCutPlan;
use App\MediaProcessing\Splitting\ExactCutter;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/** Supplies an exact cutter for tests of a split or a join that is not about Exact Cuts. */
final class ExactCutterFactory extends TestCase
{
    /**
     * A cutter that cannot read a file's video for an exact cut, so a split or a trim with Exact
     * Cuts on cuts on keyframes as it does with the option off, and says nothing of it.
     */
    public static function unread(): ExactCutter
    {
        $cutter = self::createStub(ExactCutter::class);
        $cutter->method('plan')->willReturn(Result::commandFailure('ffprobe could not read the video stream'));
        $cutter->method('refusal')->willReturn(null);

        return $cutter;
    }

    /**
     * Gives a stubbed cutter a part to write, which is the text `part ` and the cut it starts at, or
     * `first`, and notes the cuts, the streams, and the names it worked with.
     *
     * @param list<string> $written
     */
    public static function writesParts(ExactCutter&Stub $cutter, array &$written = []): ExactCutter
    {
        $cutter->method('writePart')->willReturnCallback(
            static function (string $source, ExactCutPlan $plan, ?int $from, ?int $to, array $streams, string $output, ExactCutFiles $files) use (&$written): Result {
                $written[] = 'part ' . ($from ?? 'first') . ' to ' . ($to ?? 'end');
                $files->record($output . '-piece');
                file_put_contents($output . '-piece', 'piece');
                file_put_contents($output, 'part ' . ($from ?? 'first'));

                return Result::success();
            },
        );

        return $cutter;
    }

    /** A cutter that answers `$refusal` for every file, as for a file Exact Cuts does not cut. */
    public static function refusing(string $refusal): ExactCutter
    {
        $cutter = self::createStub(ExactCutter::class);
        $cutter->method('plan')->willReturn(Result::successWithObject(ExactCutPlan::refused($refusal)));
        $cutter->method('refusal')->willReturn($refusal);

        return $cutter;
    }
}
