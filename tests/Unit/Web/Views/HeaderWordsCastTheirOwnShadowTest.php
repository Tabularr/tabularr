<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The library header's words and the title of a movie or show cast the same shadow in every
 * theme, which is why each reads a token of its own from tokens.css rather than
 * `--shadow-text`, a theme primitive that is black in the dark theme and white in the light one.
 *
 * The library header's words are light on the picture in both themes, so they take a soft
 * black shadow that lifts them off a bright picture. The title takes a soft white glow in both
 * themes, so it seems lit from behind. Both keep the shape `--shadow-text` had, one spacing step
 * down and as wide as a large radius, because a tighter or darker halo looks cheap.
 */
final class HeaderWordsCastTheirOwnShadowTest extends TestCase
{
    private const string CSS = 'web/assets/css/app/';

    /** @return iterable<string, array{string, string, string}> */
    public static function headerWords(): iterable
    {
        yield 'the library header words' => ['library-stats-panel.css', '.library-stats-rest', '--header-words-shadow'];
        yield 'the title of a movie or show' => ['media-detail-panel.css', '.media-detail__title', '--header-title-glow'];
    }

    #[DataProvider('headerWords')]
    public function testTheWordsReadTheirOwnTokenRatherThanTheThemesTextShadow(string $file, string $selector, string $token): void
    {
        self::assertSame('var(' . $token . ')', self::declaration($file, $selector, 'text-shadow'));
    }

    public function testTheLibraryHeaderWordsCastBlackAtThirtyFivePercent(): void
    {
        self::assertSame(
            '0 var(--space-1) var(--radius-lg) color-mix(in oklab, var(--black) 35%, transparent)',
            self::declaration('tokens.css', ':root', '--header-words-shadow'),
        );
    }

    public function testTheTitleGlowsWhiteAtThirtyFivePercent(): void
    {
        self::assertSame(
            '0 var(--space-1) var(--radius-lg) color-mix(in oklab, var(--white) 35%, transparent)',
            self::declaration('tokens.css', ':root', '--header-title-glow'),
        );
    }

    public function testNoThemeRedefinesEitherToken(): void
    {
        foreach (['dark.css', 'light.css', 'auto.css'] as $theme) {
            $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/themes/' . $theme);
            self::assertStringNotContainsString('--header-words-shadow', $css, $theme);
            self::assertStringNotContainsString('--header-title-glow', $css, $theme);
        }
    }

    public function testTheRightSideOfTheTitleHeaderKeepsTheThemesTextShadow(): void
    {
        self::assertSame(
            '0 var(--space-1) var(--radius-lg) var(--shadow-text)',
            self::declaration('media-detail-panel.css', '.media-detail__side', 'text-shadow'),
        );
    }

    /** The value of the property in the first rule whose selector is exactly the one given, with its whitespace collapsed. */
    private static function declaration(string $file, string $selector, string $property): string
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/' . self::CSS . $file);
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $pattern = '/(?:^|})\s*' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/';
        if (preg_match($pattern, $css, $rule) !== 1) {
            self::fail($selector . ' has no rule in ' . $file);
        }
        if (preg_match('/(?:^|[;{\s])' . preg_quote($property, '/') . ':\s*([^;]+);/', $rule[1], $match) !== 1) {
            self::fail($selector . ' sets no ' . $property . ' in ' . $file);
        }

        return trim((string) preg_replace('/\s+/', ' ', $match[1]));
    }
}
