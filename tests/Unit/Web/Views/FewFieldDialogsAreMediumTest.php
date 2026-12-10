<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * A dialog that holds one to three fields is as wide as its fields need, which is
 * `modal-size--md`, 640 pixels, rather than the 900 of `modal-size--lg`. Its described form is
 * balanced, so each description shares its row with its field and takes two lines. The large
 * size stays with a dialog whose content fills it, such as the tag editor, Sync, or Export's JSON.
 */
final class FewFieldDialogsAreMediumTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views/partials/settings/tags/';

    /** The few-field dialogs, by view, each with the class of its described form. */
    private const array DIALOGS = [
        'tag-merge.php' => 'modal-body modal-form-grid modal-form-grid--described modal-form-grid--balanced',
        'review-link-dialog.php' => 'modal-body modal-form-grid modal-form-grid--described modal-form-grid--balanced',
        'appearance-dialog.php' => 'modal-form-grid modal-form-grid--described modal-form-grid--balanced',
    ];

    public function testMergeLinkAndSetAppearanceAreMediumWithABalancedForm(): void
    {
        foreach (self::DIALOGS as $view => $form) {
            $source = (string) file_get_contents(self::VIEWS . $view);
            preg_match_all('/class="modal-content\b[^"]*"/', $source, $dialogs);

            self::assertCount(1, $dialogs[0], $view);
            self::assertStringContainsString('modal-size--md', $dialogs[0][0], $view);
            self::assertStringNotContainsString('modal-size--lg', $dialogs[0][0], $view);
            self::assertStringContainsString('class="' . $form . '"', $source, $view);
        }
    }
}
