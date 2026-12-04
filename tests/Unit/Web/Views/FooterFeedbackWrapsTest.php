<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A dialog footer's feedback wraps its text in the width the buttons leave, and never moves a
 * button. These are the rules in `modals.css` that make it so, which a browser measures in
 * `tests/Visual/modal-feedback.spec.js`. `DialogActionRowsTest` holds the markup to the places
 * these rules cover.
 */
final class FooterFeedbackWrapsTest extends TestCase
{
    private const string STYLESHEET = 'web/assets/css/app/modals.css';

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function rules(): iterable
    {
        $feedback = ['flex' => '1 1 0', 'min-width' => '0', 'contain' => 'inline-size'];
        yield 'feedback before a plain footer\'s buttons' => ['.modal-footer > .inline-status', $feedback];
        yield 'feedback first in the end group' => ['.modal-footer__actions > .inline-status', $feedback];
        yield 'a status bar before a plain footer\'s buttons' => [
            '.modal-footer:not(.modal-footer--split) > .modal-statusbar',
            ['flex-basis' => '0', 'contain' => 'inline-size'],
        ];
        yield 'the end group grows into the free width' => ['.modal-footer__actions', ['flex' => '1 1 auto', 'flex-wrap' => 'wrap']];
    }

    /**
     * A zero basis keeps a long message from taking a row of its own, which pushes the buttons
     * below it, and containment keeps its text out of the end group's width.
     *
     * @param array<string, string> $expected
     */
    #[DataProvider('rules')]
    public function testTheRuleSizesFeedbackToTheFreeWidth(string $selector, array $expected): void
    {
        $declarations = self::declarationsFor($selector);

        $found = array_intersect_key($declarations, $expected);
        ksort($expected);
        ksort($found);
        self::assertSame($expected, $found, $selector . ' in ' . self::STYLESHEET);
    }

    /** @return array<string, string> every declaration the stylesheet gives the selector, the later winning */
    private static function declarationsFor(string $selector): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 4) . '/' . self::STYLESHEET));
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
        $declarations = [];
        foreach ($blocks as [, $selectors, $body]) {
            $list = array_map(static fn(string $one): string => (string) preg_replace('/\s+/', ' ', trim($one)), explode(',', $selectors));
            if (!in_array($selector, $list, true)) {
                continue;
            }
            foreach (explode(';', $body) as $declaration) {
                [$property, $value] = array_map('trim', explode(':', $declaration, 2) + [1 => '']);
                if ($property !== '') {
                    $declarations[$property] = $value;
                }
            }
        }

        return $declarations;
    }
}
