<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Models;

use App\Library\TitleTags\Models\TagGroupCounts;
use PHPUnit\Framework\TestCase;

final class TagGroupCountsTest extends TestCase
{
    public function testAGroupWithNoTagsCountsZero(): void
    {
        $counts = new TagGroupCounts([], [4 => 57], 38);

        self::assertSame(57, $counts->tagCount(4));
        self::assertSame(0, $counts->tagCount(5));
        self::assertSame(38, $counts->ungroupedTagCount);
    }
}
