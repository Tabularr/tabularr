<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\MediaTable\Presets\UiPreset;
use App\Web\Services\ActiveStylePresets;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Services/ActiveStylePresets.php
 *
 * The Media page and the Preview of a column or filter preset read the style presets a page has
 * on here, so both apply the same presets in the same order.
 */
final class ActiveStylePresetsTest extends TestCase
{
    /** The ids choose the presets and their order, a hidden preset named by its id applies, and a gone one names nothing. */
    public function testTheIdsChooseThePresetsInTheirOrder(): void
    {
        $presets = [self::preset(1), self::preset(2, true), self::preset(3)];

        self::assertSame([3, 2], self::ids(ActiveStylePresets::of($presets, ['3', '9', '2'])));
    }

    /** Every preset the Styles menu lists is every preset that is not hidden. */
    public function testAllIsEveryPresetTheMenuLists(): void
    {
        $presets = [self::preset(1), self::preset(2, true), self::preset(3)];

        self::assertSame([1, 3], self::ids(ActiveStylePresets::of($presets, [ActiveStylePresets::ALL])));
    }

    /** A request names the ids as the Styles menu sends them. */
    public function testARequestNamesTheIdsAsTheMenuSendsThem(): void
    {
        self::assertSame([ActiveStylePresets::ALL], ActiveStylePresets::idsOf(' __ALL__ '));
        self::assertSame([], ActiveStylePresets::idsOf('__none__'));
        self::assertSame([], ActiveStylePresets::idsOf(''));
        self::assertSame(['3', '5'], ActiveStylePresets::idsOf('3, 5,,3'));
    }

    private static function preset(int $id, bool $hidden = false): UiPreset
    {
        return new UiPreset($id, 'style', 'Style ' . $id, false, $hidden, ['version' => 2, 'styles' => []], '', '');
    }

    /**
     * @param list<UiPreset> $presets
     * @return list<int>
     */
    private static function ids(array $presets): array
    {
        return array_map(static fn(UiPreset $preset): int => $preset->id, $presets);
    }
}
