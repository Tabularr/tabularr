<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * A button keeps the height of every control, so a name in its label, which can be as long as a
 * person makes it, cannot wrap there. Every button whose label shows such a name is `btn--cut`,
 * which lets it shrink to the room its row gives it and cuts the label in `.btn__cut` with an
 * ellipsis, and it carries the whole label as its tooltip, so the button never runs off its row or
 * the page.
 */
final class ButtonsWithNamesAreCutTest extends TestCase
{
    /**
     * Buttons whose name sits in an element of their own feature that cuts it already, each with
     * the stylesheet that does.
     */
    private const array CUT_BY_THEIR_FEATURE = [
        'ttag-views-label' => 'settings-title-tags-page.css',
    ];

    /**
     * Labels that show a name Tabularr gives and keeps short rather than one a person types: the
     * tokens a notification's message can hold, such as `{title}`.
     */
    private const array NAMES_TABULARR_GIVES = [
        '<code>{<?= ViewEscape::name($valueName) ?>}</code>',
    ];

    public function testEveryButtonThatShowsANameCutsItInsideItsRoom(): void
    {
        $views = dirname(__DIR__, 4) . '/src/Web/Views';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($views, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('~<button\b((?:<\?=.*?\?>|[^>?]|\?(?!>))*)>(.*?)</button>~s', $source, $buttons, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($buttons as $button) {
                [$attributes, $label] = [$button[1][0], $button[2][0]];
                if (preg_match('~class="[^"]*\bbtn\b~', $attributes) !== 1 || preg_match('~ViewEscape::name\(|\$appList\b~', $label) !== 1) {
                    continue;
                }
                if (array_any(array_keys(self::CUT_BY_THEIR_FEATURE), static fn(string $class): bool => str_contains($label, 'class="' . $class . '"'))
                    || array_any(self::NAMES_TABULARR_GIVES, static fn(string $given): bool => str_contains($label, $given))) {
                    continue;
                }
                $where = substr($file->getPathname(), strlen($views) + 1) . ':' . (substr_count($source, "\n", 0, $button[0][1]) + 1);
                if (preg_match('~class="[^"]*\bbtn--cut\b~', $attributes) !== 1 || !str_contains($label, '<span class="btn__cut">') || !str_contains($attributes, 'ValueTitle::attribute(')) {
                    $found[] = $where;
                }
            }
        }

        self::assertSame([], $found, 'Each of these buttons shows a name, so it is btn--cut, its label sits in <span class="btn__cut">, and ValueTitle::attribute() gives it the whole label as its tooltip.');
    }

    /**
     * A cut button shrinks only as far as the boxes around it let it. A dialog's form grid with
     * no column template grows its one column to the widest name, and the footer's end group
     * grows to its widest button, so either one carried Merge and Delete or a tag editor's
     * connection button past the dialog's edge.
     */
    public function testADialogsFormAndFooterLetACutButtonShrink(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/modals.css');

        self::assertMatchesRegularExpression('~\n\.modal-form-grid \{[^}]*grid-template-columns: minmax\(0, 1fr\);~', $css, 'The form grid\'s column is as wide as the dialog and no wider.');
        self::assertMatchesRegularExpression('~\n\.modal-footer__actions \{[^}]*min-width: 0;~', $css, 'The footer\'s end group may be narrower than its buttons.');
    }

    public function testTheFeaturesThatCutTheirOwnLabelsDoSo(): void
    {
        foreach (self::CUT_BY_THEIR_FEATURE as $class => $stylesheet) {
            $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/' . $stylesheet);
            self::assertMatchesRegularExpression('~\.' . preg_quote($class, '~') . ' \{[^}]*overflow: hidden;[^}]*text-overflow: ellipsis;~s', $css, $class);
        }
    }
}
