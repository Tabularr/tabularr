<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\FixProvenance;
use App\MediaProcessing\Subtitles\Fixing\TracedCue;
use PHPUnit\Framework\TestCase;

final class FixProvenanceTest extends TestCase
{
    public function testTheDefaultIsARunThatParsedNothing(): void
    {
        $provenance = new FixProvenance();

        self::assertSame([], $provenance->sourceCues);
        self::assertSame([], $provenance->outputCues);
        self::assertSame([], $provenance->droppedCues);
    }

    public function testItHoldsTheThreeLists(): void
    {
        $source = new TracedCue(1, 0, 1000, 'A', [1], []);
        $output = new TracedCue(1, 0, 1200, 'A', [1], []);
        $dropped = new TracedCue(1, 2000, 3000, '', [2], []);

        $provenance = new FixProvenance([$source], [$output], [$dropped]);

        self::assertSame([$source], $provenance->sourceCues);
        self::assertSame([$output], $provenance->outputCues);
        self::assertSame([$dropped], $provenance->droppedCues);
    }
}
