<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A segmented control is a row of buttons, so its frame takes the corner of the button of its
 * size, never a form field's `--ctl-radius`. The media panel's source list is a choice of one
 * and takes the same corner.
 */
final class SegmentedControlTakesTheButtonCornerTest extends TestCase
{
    private const string BUTTONS = 'web/assets/css/app/buttons.css';
    private const string SEGMENTED = 'web/assets/css/app/segmented-control.css';

    /** @return iterable<string, array{list<string>, list<string>}> the frame's selectors and the button's, most specific last */
    public static function sizes(): iterable
    {
        yield 'the default size beside a .btn' => [['.segmented-control'], ['.btn']];
        yield 'the small size beside a .btn--sm' => [['.segmented-control', '.segmented-control--sm'], ['.btn', '.btn--sm']];
    }

    /**
     * @param list<string> $frame
     * @param list<string> $button
     */
    #[DataProvider('sizes')]
    public function testTheFrameTakesTheButtonsCorner(array $frame, array $button): void
    {
        $buttonRadius = self::radius(self::BUTTONS, $button);
        self::assertSame('var(--radius-lg)', $buttonRadius, 'the button corner the frame follows');
        self::assertSame($buttonRadius, self::radius(self::SEGMENTED, $frame));
    }

    public function testTheMediaPanelSourceListTakesTheButtonsCorner(): void
    {
        self::assertSame(
            self::radius(self::BUTTONS, ['.btn']),
            self::radius('web/assets/css/app/media-detail-panel.css', ['.media-detail__source-item']),
        );
    }

    /** @param list<string> $selectors the last selector giving a radius wins, as the cascade does for one element */
    private static function radius(string $stylesheet, array $selectors): string
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 4) . '/' . $stylesheet));
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
        $radius = '';
        foreach ($selectors as $selector) {
            foreach ($blocks as [, $list, $body]) {
                $names = array_map(static fn(string $one): string => (string) preg_replace('/\s+/', ' ', trim($one)), explode(',', $list));
                if (in_array($selector, $names, true) && preg_match('/(?:^|;)\s*border-radius:\s*([^;]+)/', $body, $match) === 1) {
                    $radius = trim($match[1]);
                }
            }
        }

        return $radius;
    }
}
