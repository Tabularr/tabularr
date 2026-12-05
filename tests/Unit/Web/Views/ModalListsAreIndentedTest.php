<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * A numbered or bulleted list in a dialog stands indented from the paragraphs around it, so its
 * numbers and bullets do not line up with the start of a paragraph, as a person reads the Turn
 * On Tabularr Metadata Provider dialog. The dialog's lists set no indent of their own and take
 * the indent of every list with markers, `--list-indent`, from the base rule, which is wider than
 * a number and its dot, so the markers stand in from the paragraph's edge.
 * ListsWithMarkersShareOneIndentTest holds that no other list sets an indent of its own either.
 */
final class ModalListsAreIndentedTest extends TestCase
{
    private const string STYLESHEET = 'web/assets/css/app/modals.css';

    public function testEachDialogListTakesTheIndentOfEveryListWithMarkers(): void
    {
        $root = dirname(__DIR__, 4);
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($root . '/' . self::STYLESHEET));
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
        $found = [];
        foreach ($blocks as [, $selectors, $body]) {
            $list = array_map(static fn(string $one): string => (string) preg_replace('/\s+/', ' ', trim($one)), explode(',', $selectors));
            if ($list === ['.modal-steps', '.modal-points']) {
                $found[] = trim($body);
            }
        }

        self::assertCount(1, $found, 'One rule gives both lists their place.');
        self::assertMatchesRegularExpression('/margin:\s*0 0 var\(--space-6\);/', $found[0], 'The lists keep the space below them and add no left margin.');
        self::assertDoesNotMatchRegularExpression('/\b(padding|padding-left|padding-inline|padding-inline-start|margin-left|margin-inline-start)\s*:/', $found[0], 'The lists take their indent from --list-indent.');

        $tokens = (string) file_get_contents($root . '/web/assets/css/app/tokens.css');
        self::assertMatchesRegularExpression('/--list-indent:\s*2em;/', $tokens, 'The indent is two characters, wider than a number and its dot.');
        $base = (string) file_get_contents($root . '/web/assets/css/app/base.css');
        self::assertMatchesRegularExpression('/:where\(ul,\s*ol\)\s*\{\s*padding-inline-start:\s*var\(--list-indent\);/', $base, 'Every list with markers takes the indent.');
    }
}
