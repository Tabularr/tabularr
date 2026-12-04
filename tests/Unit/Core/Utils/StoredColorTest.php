<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\Cast;
use App\Core\Utils\StoredColor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Covers {@see StoredColor}. color-picker.test.js reads the same fixture. */
final class StoredColorTest extends TestCase
{
    public function testAColorBecomesItsCss(): void
    {
        $cases = self::fixture()['colors'];
        self::assertIsArray($cases);
        self::assertGreaterThan(5, count($cases));
        foreach ($cases as $case) {
            self::assertIsArray($case);
            $stored = Cast::toString($case['stored']);
            self::assertSame($case['css'], StoredColor::css($stored), $stored);
            self::assertSame($case['text'] ?? $case['css'], StoredColor::textCss($stored), $stored);
            self::assertSame(trim($stored), StoredColor::usable($stored), $stored);
        }
    }

    public function testOtherTextIsNoColor(): void
    {
        $cases = Cast::toStringList(self::fixture()['none'] ?? null);
        self::assertGreaterThan(20, count($cases));
        foreach ($cases as $text) {
            self::assertNull(StoredColor::css($text), $text);
            self::assertNull(StoredColor::textCss($text), $text);
            self::assertSame('', StoredColor::usable($text), $text);
        }
    }

    public function testOnlyThePaletteIsThePalette(): void
    {
        self::assertTrue(StoredColor::isPalette('style-red'));
        self::assertFalse(StoredColor::isPalette('style-red-solid'));
        self::assertFalse(StoredColor::isPalette('accent2-icon'));
    }

    /** @return list<array{string}> */
    public static function themes(): array
    {
        return [['dark'], ['light'], ['auto']];
    }

    /** A token a theme does not define would draw nothing there. */
    #[DataProvider('themes')]
    public function testEveryThemeDefinesEveryToken(string $theme): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/themes/' . $theme . '.css');
        foreach ([...StoredColor::PALETTE, ...StoredColor::THEME_TOKENS] as $token) {
            self::assertStringContainsString('--' . $token . ':', $css, $token);
        }
        foreach (StoredColor::PALETTE as $token) {
            self::assertStringContainsString('--' . $token . '-text:', $css, $token);
        }
    }

    public function testAGrayMixesWithoutAHue(): void
    {
        $cases = self::fixture()['mixes'];
        self::assertIsArray($cases);
        self::assertGreaterThan(5, count($cases));
        foreach ($cases as $case) {
            self::assertIsArray($case);
            [$one, $other] = Cast::toStringListFromScalarOrArray($case['colors']);
            self::assertSame($case['space'], StoredColor::mixSpace($one, $other), json_encode($case['colors'], JSON_THROW_ON_ERROR));
        }
    }

    /** The browser holds the same two lists. */
    public function testThePickerListsTheSameTokens(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/js/app/color-picker.js');
        foreach (['COLOR_SWATCHES' => StoredColor::PALETTE, 'COLOR_THEME_TOKENS' => StoredColor::THEME_TOKENS] as $name => $tokens) {
            self::assertSame(1, preg_match('/export const ' . $name . ' = \[(.*?)\]/s', $js, $match), $name);
            preg_match_all('/"([a-z0-9-]+)"/', $match[1] ?? '', $found);
            self::assertSame($tokens, $found[1], $name);
        }
    }

    /** Every theme color has a name a person reads, and the browser names each one the same. */
    public function testEveryThemeColorHasTheNameThePickerShows(): void
    {
        self::assertSame(StoredColor::THEME_TOKENS, array_keys(StoredColor::THEME_NAMES));
        $js = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/js/app/color-picker.js');
        self::assertSame(1, preg_match('/const THEME_COLOR_NAMES = Object\.freeze\(\{(.*?)\}\)/s', $js, $match));
        preg_match_all('/"([a-z0-9-]+)": "([^"]+)"/', $match[1] ?? '', $found, PREG_SET_ORDER);
        self::assertSame(StoredColor::THEME_NAMES, array_column($found, 2, 1));
        self::assertSame('amber (deeper)', StoredColor::name('warning-icon'));
        self::assertSame('red', StoredColor::name(' style-red '));
        self::assertSame('#abc', StoredColor::name('#abc'));
        self::assertSame('', StoredColor::name('no color'));
    }

    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/tests/Fixtures/stored-color-cases.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($fixture);

        return Cast::toStringKeyedArray($fixture);
    }
}
