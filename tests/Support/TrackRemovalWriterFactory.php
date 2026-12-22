<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use PHPUnit\Framework\TestCase;

/** Supplies a track removal writer whose dry runs lose no language, for tests of what a task reads. */
final class TrackRemovalWriterFactory extends TestCase
{
    public static function losingNothing(): TrackRemovalWriter
    {
        $writer = self::createStub(TrackRemovalWriter::class);
        $writer->method('checkInADryRun')->willReturn(Result::success());

        return $writer;
    }
}
