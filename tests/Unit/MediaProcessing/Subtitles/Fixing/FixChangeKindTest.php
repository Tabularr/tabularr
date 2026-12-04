<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\FixChangeKind;
use PHPUnit\Framework\TestCase;

final class FixChangeKindTest extends TestCase
{
    /** The Fix preview counts changes under these labels, so each one reads differently. */
    public function testEveryKindHasADistinctLabel(): void
    {
        $labels = array_map(static fn(FixChangeKind $kind): string => $kind->label(), FixChangeKind::cases());

        self::assertNotContains('', $labels);
        self::assertSame($labels, array_values(array_unique($labels)));
        self::assertSame('Merged', FixChangeKind::Merged->label());
        self::assertSame('Cleaned', FixChangeKind::Cleaned->label());
    }
}
