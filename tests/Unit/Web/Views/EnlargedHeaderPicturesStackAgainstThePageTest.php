<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The enlarged poster that opens from the title header is a `.chip-tooltip` inside the poster's
 * frame, and its z-index counts only inside the nearest stacking context around it. When the frame,
 * or any box between the frame and the page, makes one, the table and its toolbar come later in the
 * page and draw over the enlarged poster, which is what a poster frame with `isolation: isolate`
 * did. So no rule for a box on that path may make a stacking context, and the tooltip's own
 * z-index stays above the layers the table and its toolbar use.
 *
 * The frame keeps the loading glyph behind its picture by paint order instead: the glyph comes
 * first and the picture after it, both positioned, so neither needs a z-index.
 */
final class EnlargedHeaderPicturesStackAgainstThePageTest extends TestCase
{
    private const string CSS = 'web/assets/css/app/';

    /**
     * The classes of the boxes between the enlarged poster and the page, from the tooltip's host
     * out to the media panel, which a browser check of the title header listed.
     *
     * @return iterable<string, array{string}>
     */
    public static function boxesAroundTheEnlargedPoster(): iterable
    {
        foreach (['chip-tooltip-host', 'chip-tooltip-host--image', 'media-panel-poster', 'media-panel-poster--square', 'media-detail__poster', 'media-detail__band', 'media-detail', 'media-panel-view', 'media-panel-view--details', 'media-panel-shell'] as $class) {
            yield $class => [$class];
        }
    }

    #[DataProvider('boxesAroundTheEnlargedPoster')]
    public function testNoBoxAroundTheEnlargedPosterMakesAStackingContext(string $class): void
    {
        $found = [];
        foreach (self::rulesFor($class) as [$file, $selector, $body]) {
            foreach (self::stackingDeclarations($body) as $declaration) {
                $found[] = $file . ': ' . $selector . ' { ' . $declaration . ' }';
            }
        }

        self::assertSame([], $found, 'A stacking context around the enlarged poster lets the table and its toolbar draw over it.');
    }

    public function testTheEnlargedPosterStacksAboveTheTableAndItsToolbar(): void
    {
        $tooltip = (int) self::declaration('chip-tooltip.css', '.chip-tooltip', 'z-index');
        foreach (['--z-table-header', '--z-table-overlay', '--z-content-header', '--z-popover'] as $token) {
            self::assertGreaterThan((int) self::declaration('tokens.css', ':root', $token), $tooltip, $token);
        }
    }

    public function testThePictureInAFramePaintsOverItsLoadingGlyphWithoutAZIndex(): void
    {
        self::assertSame('absolute', self::declaration('media-panel.css', '.media-panel-poster__placeholder', 'position'));
        self::assertSame([], self::stackingDeclarations(self::rule('media-panel.css', '.media-panel-poster__placeholder')));
        self::assertSame('relative', self::declaration('media-panel.css', '.media-panel-poster > img', 'position'));
        self::assertSame('relative', self::declaration('chip-tooltip.css', '.chip-tooltip-host', 'position'));
    }

    /**
     * Every rule in the app's stylesheets whose selector ends on an element with the class, so it
     * styles that element itself rather than a descendant or a pseudo-element of it.
     *
     * @return list<array{string, string, string}>
     */
    private static function rulesFor(string $class): array
    {
        $rules = [];
        foreach (glob(self::root() . self::CSS . '*.css') ?: [] as $path) {
            $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($path));
            preg_match_all('/([^{};]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
            foreach ($blocks as [, $selectorList, $body]) {
                foreach (explode(',', $selectorList) as $selector) {
                    $parts = preg_split('/[\s>+~]+/', trim($selector), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $last = (string) end($parts);
                    if (!str_contains($last, '::') && preg_match('/\.' . preg_quote($class, '/') . '(?![\w-])/', $last) === 1) {
                        $rules[] = [basename($path), trim($selector), $body];
                    }
                }
            }
        }

        return $rules;
    }

    /**
     * The declarations in a rule's body that make the element a stacking context, given that every
     * box on the path is positioned or a flex or grid item.
     *
     * @return list<string>
     */
    private static function stackingDeclarations(string $body): array
    {
        $found = [];
        preg_match_all('/(?:^|;)\s*([a-z-]+)\s*:\s*([^;]+)/', $body, $declarations, PREG_SET_ORDER);
        foreach ($declarations as [, $property, $value]) {
            $value = trim($value);
            $makes = match ($property) {
                'isolation'                                          => $value === 'isolate',
                'z-index'                                            => $value !== 'auto',
                'transform', 'filter', 'backdrop-filter', 'perspective', 'clip-path', 'mask', 'mask-image' => $value !== 'none',
                'opacity'                                            => $value !== '1',
                'mix-blend-mode'                                     => $value !== 'normal',
                'contain'                                            => preg_match('/\b(layout|paint|strict|content)\b/', $value) === 1,
                'will-change'                                        => preg_match('/\b(transform|opacity|filter|z-index)\b/', $value) === 1,
                'container-type'                                     => $value !== 'normal',
                default                                              => false,
            };
            if ($makes) {
                $found[] = $property . ': ' . $value;
            }
        }

        return $found;
    }

    /** The body of the first rule whose selector is exactly the one given. */
    private static function rule(string $file, string $selector): string
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(self::root() . self::CSS . $file));
        if (preg_match('/(?:^|})\s*' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/', $css, $rule) !== 1) {
            self::fail($selector . ' has no rule in ' . $file);
        }

        return $rule[1];
    }

    /** The value of the property in the first rule whose selector is exactly the one given. */
    private static function declaration(string $file, string $selector, string $property): string
    {
        if (preg_match('/(?:^|[;{\s])' . preg_quote($property, '/') . ':\s*([^;]+);/', self::rule($file, $selector), $match) !== 1) {
            self::fail($selector . ' sets no ' . $property . ' in ' . $file);
        }

        return trim($match[1]);
    }

    private static function root(): string
    {
        return dirname(__DIR__, 4) . '/';
    }
}
