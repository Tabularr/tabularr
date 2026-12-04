<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Models;

use App\Library\TitleTags\Models\TagGroup;
use PHPUnit\Framework\TestCase;

final class TagGroupTest extends TestCase
{
    public function testFromRowCastsEveryColumn(): void
    {
        $group = TagGroup::fromRow([
            'id' => '3',
            'name' => 'Release groups',
            'name_normalized' => 'release groups',
            'color' => 'style-slate',
            'sort_order' => '2',
            'join_filters_json' => '[]',
            'created_at' => '2026-09-27 01:00:00',
            'updated_at' => '2026-09-27 02:00:00',
        ]);

        self::assertSame(3, $group->id);
        self::assertSame('Release groups', $group->name);
        self::assertSame('release groups', $group->nameNormalized);
        self::assertSame('style-slate', $group->color);
        self::assertSame(2, $group->sortOrder);
        self::assertSame('[]', $group->joinFiltersJson);
        self::assertSame('2026-09-27 01:00:00', $group->createdAt);
        self::assertSame('2026-09-27 02:00:00', $group->updatedAt);
        self::assertSame('var(--style-slate)', $group->colorCssValue());
    }

    public function testAGroupWithNoColorHasNoCssValue(): void
    {
        $group = TagGroup::fromRow(['id' => 1, 'name' => 'Kometa', 'color' => null]);

        self::assertNull($group->color);
        self::assertNull($group->colorCssValue());
    }
}
