<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * When the server refuses a Bulk Rename launch it draws the dialog again with the reason in the
 * status line, and `app/bulk-rename` keeps that reason until the person changes the rules,
 * because the live preview would write its count over it within a second. The script knows the
 * line holds a refusal by its `data-br-refusal`, which only a refused launch draws.
 */
final class BulkRenameRefusalStaysTest extends TestCase
{
    public function testTheStatusLineMarksARefusalForThePreviewToKeep(): void
    {
        $view = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/partials/ctx-dialog-bulk-rename.php');

        self::assertSame(1, preg_match('~id="br-status"(.*?)>~s', $view, $status));
        self::assertStringContainsString("\$errorMessage !== '' ? ' data-br-refusal' : ''", $status[1] ?? '');
        self::assertStringContainsString('status.dataset.brRefusal', (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/js/app/bulk-rename.js'));
    }
}
