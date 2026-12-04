<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\TaskPathsDisclosure;
use PHPUnit\Framework\TestCase;

final class TaskPathsDisclosureTest extends TestCase
{
    public function testTheShowLabelNamesAllPathsOnlyWhenNoneAreLeftOut(): void
    {
        self::assertSame('Show All Paths (16 More)', TaskPathsDisclosure::showLabel(16, 0));
        self::assertSame('Show 1,095 More Paths', TaskPathsDisclosure::showLabel(1095, 3));
    }

    public function testTheHideLabelAndTheUnlistedNote(): void
    {
        self::assertSame('Show Fewer Paths', TaskPathsDisclosure::hideLabel());
        self::assertSame('1 more path not listed', TaskPathsDisclosure::unlistedNote(1));
        self::assertSame('1,900 more paths not listed', TaskPathsDisclosure::unlistedNote(1900));
    }
}
