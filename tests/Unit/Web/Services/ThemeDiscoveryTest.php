<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Services\ThemeDiscovery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see ThemeDiscovery}. Theme discovery from web/assets/css/themes/*.css.
 *
 * Exercised against the real shipped themes directory (auto/dark/light), so it also
 * guards that those three built-ins stay discoverable. Pinned: discover() maps each.css filename
 * to a title-cased label sorted by label, getValidKeys()/isValidTheme() derive from it, and
 * the private keyToLabel() word-splits on both '-' and '_'.
 */
final class ThemeDiscoveryTest extends TestCase
{
    public function testDiscoversTheThreeBuiltInThemes(): void
    {
        $themes = (new ThemeDiscovery())->discover();

        // The shipped built-ins must always be present, keyed by filename with a title label.
        self::assertArrayHasKey('light', $themes);
        self::assertArrayHasKey('dark', $themes);
        self::assertArrayHasKey('auto', $themes);
        self::assertSame('Light', $themes['light']);
    }

    public function testDiscoverIsSortedAlphabeticallyByLabel(): void
    {
        $labels = array_values((new ThemeDiscovery())->discover());
        $sorted = $labels;
        usort($sorted, 'strcasecmp');

        self::assertSame($sorted, $labels);
    }

    public function testIsValidThemeReflectsDiscovery(): void
    {
        $discovery = new ThemeDiscovery();

        self::assertTrue($discovery->isValidTheme('dark'));
        self::assertFalse($discovery->isValidTheme('does-not-exist'));
    }

    /**
     * The private keyToLabel is reached through discover()'s labels above; its word-splitting
     * on both separators is asserted here via reflection so a change to the rule is caught.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function labelProvider(): array
    {
        return [
            'single word'   => ['dark', 'Dark'],
            'hyphenated'    => ['high-contrast', 'High Contrast'],
            'underscored'   => ['my_cool_theme', 'My Cool Theme'],
            'mixed'         => ['a-b_c', 'A B C'],
        ];
    }

    #[DataProvider('labelProvider')]
    public function testKeyToLabelTitleCasesAcrossBothSeparators(string $key, string $expected): void
    {
        $method = new \ReflectionMethod(ThemeDiscovery::class, 'keyToLabel');

        self::assertSame($expected, $method->invoke(new ThemeDiscovery(), $key));
    }
}
