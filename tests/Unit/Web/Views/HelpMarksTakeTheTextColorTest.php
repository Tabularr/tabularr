<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every help question mark takes the text color, as the top bar's help button does, and none
 * takes the info blue. Hover and focus lift it to the emphasized text color.
 */
final class HelpMarksTakeTheTextColorTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function marks(): iterable
    {
        yield 'the help button' => ['web/assets/css/app/help-panel.css', '.help-button', 'var(--ctl-ghost-text)'];
        yield 'the help button under the pointer' => ['web/assets/css/app/help-panel.css', '.help-button:hover', 'var(--ctl-ghost-text-hover)'];
        yield 'the help button on focus' => ['web/assets/css/app/help-panel.css', '.help-button:focus-visible', 'var(--ctl-ghost-text-hover)'];
        yield 'the help panel title glyph' => ['web/assets/css/app/help-panel.css', '.help-panel-header .modal-title > i', 'inherit'];
        yield 'the glyph in a help sentence' => ['web/assets/css/app/help-page.css', '.help-index-note-glyph', 'var(--ctl-ghost-text)'];
        yield 'help and close on artwork' => ['web/assets/css/app/modal-art.css', '.modal-art :is(.modal-close, .help-button)', 'var(--header-text)'];
        yield 'help and close on artwork under the pointer' => ['web/assets/css/app/modal-art.css', '.modal-art :is(.modal-close, .help-button):hover', 'var(--header-text)'];
    }

    #[DataProvider('marks')]
    public function testTheMarkTakesTheTextColor(string $stylesheet, string $selector, string $color): void
    {
        self::assertSame([$color], self::colors($stylesheet, $selector), $selector . ' in ' . $stylesheet);
    }

    public function testNoHelpMarkTakesTheInfoBlue(): void
    {
        foreach (['help-panel.css', 'help-page.css', 'modal-art.css'] as $name) {
            foreach (self::blocks('web/assets/css/app/' . $name) as [$selectors, $body]) {
                if (preg_match('/help-(button|panel-header|index-note-glyph)/', $selectors) === 1) {
                    self::assertDoesNotMatchRegularExpression('/(?:^|;)\s*color:\s*var\(--(info|header-help)/', $body, $selectors . ' in ' . $name);
                }
            }
        }
    }

    /** @return list<string> every color the stylesheet gives exactly this selector */
    private static function colors(string $stylesheet, string $selector): array
    {
        $colors = [];
        foreach (self::blocks($stylesheet) as [$selectors, $body]) {
            $names = array_map(static fn(string $one): string => (string) preg_replace('/\s+/', ' ', trim($one)), explode(',', $selectors));
            if (!in_array($selector, $names, true) && (string) preg_replace('/\s+/', ' ', trim($selectors)) !== $selector) {
                continue;
            }
            preg_match_all('/(?:^|;)\s*color:\s*([^;]+)/', $body, $matches);
            foreach ($matches[1] as $value) {
                $colors[] = trim($value);
            }
        }

        return $colors;
    }

    /** @return list<array{string, string}> each rule's selector list and body, comments removed */
    private static function blocks(string $stylesheet): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 4) . '/' . $stylesheet));
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);

        return array_map(static fn(array $block): array => [$block[1], $block[2]], $blocks);
    }
}
