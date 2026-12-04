<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * A numbered or bulleted list in a dialog stands indented from the paragraphs around it, so its
 * numbers and bullets do not line up with the start of a paragraph, as a person reads the Turn
 * On Tabularr Metadata Provider dialog. Its own left margin does that, on top of the padding its markers stand in.
 */
final class ModalListsAreIndentedTest extends TestCase
{
    private const string STYLESHEET = 'web/assets/css/app/modals.css';

    public function testEachDialogListHasALeftMarginBesideThePaddingOfItsMarkers(): void
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 4) . '/' . self::STYLESHEET));
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
        $found = [];
        foreach ($blocks as [, $selectors, $body]) {
            $list = array_map(static fn(string $one): string => (string) preg_replace('/\s+/', ' ', trim($one)), explode(',', $selectors));
            if ($list === ['.modal-steps', '.modal-points']) {
                $found[] = trim($body);
            }
        }

        self::assertCount(1, $found, 'One rule gives both lists their place.');
        self::assertMatchesRegularExpression('/margin:\s*0 0 var\(--space-6\) var\(--space-8\);/', $found[0]);
        self::assertMatchesRegularExpression('/padding-left:\s*var\(--space-7\);/', $found[0]);
    }
}
