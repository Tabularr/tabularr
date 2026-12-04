<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\Core\Utils\Cast;
use App\MediaTable\Presets\StyleIcon;
use App\Web\Presenters\IconSpecRenderer;
use App\Web\Services\AutomaticIcon;
use PHPUnit\Framework\TestCase;

/** Covers {@see StyleIcon}. icon-picker-validation.test.js reads the same fixture. */
final class StyleIconTest extends TestCase
{
    public function testAnIconStaysAsItIs(): void
    {
        $icons = self::cases('icons');
        self::assertGreaterThan(20, count($icons));
        foreach ($icons as $icon) {
            self::assertSame($icon, StyleIcon::usable(' ' . $icon . ' '), $icon);
        }
    }

    public function testOtherTextIsNoIcon(): void
    {
        $texts = self::cases('none');
        self::assertGreaterThan(20, count($texts));
        foreach ($texts as $text) {
            self::assertSame('', StyleIcon::usable($text === trim($text) ? $text : $text . '!'), json_encode($text, JSON_THROW_ON_ERROR));
        }
    }

    /** Text that is no icon draws the caller's own fallback or the plain file, and none of itself. */
    public function testTheRendererDrawsNoneOfSuchText(): void
    {
        foreach (self::cases('none') as $text) {
            $html = IconSpecRenderer::render($text, unknownHtml: '');
            self::assertContains($html, [
                '', IconSpecRenderer::PLAIN_FILE_ICON,
                // A catalog name whose color is unreadable draws without the color.
                '<span class="style-deco-icon-mask" style="mask-image:url(/ui/icons/iconify/mdi/film)" aria-hidden="true"></span>',
            ], json_encode($text, JSON_THROW_ON_ERROR));
        }
    }

    public function testAFontAwesomeNameAndItsColorAreRead(): void
    {
        self::assertSame(['class' => 'fa-film', 'color' => ''], StyleIcon::fontAwesome('fa-solid-film'));
        self::assertSame(['class' => 'fa-film', 'color' => '#00Ae9e'], StyleIcon::fontAwesome('fa-film-#00Ae9e'));
        self::assertNull(StyleIcon::fontAwesome('mdi-film'));
    }

    public function testEveryAutomaticIconIsListed(): void
    {
        self::assertSame(array_map(static fn(AutomaticIcon $icon): string => $icon->value, AutomaticIcon::cases()), StyleIcon::AUTOMATIC);
    }

    /** @return list<string> */
    private static function cases(string $key): array
    {
        $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/tests/Fixtures/style-icon-cases.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($fixture);

        return Cast::toStringList($fixture[$key] ?? null);
    }
}
