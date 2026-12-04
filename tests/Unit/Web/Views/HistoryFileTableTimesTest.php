<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\DateFormatter;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The history timeline formats its times with the request's `$dateFormatter`, so a version dot
 * and a task dot read in the language of the browser asking.
 */
#[RequiresPhpExtension('intl')]
final class HistoryFileTableTimesTest extends TestCase
{
    public function testVersionAndTaskDotsUseTheRequestsFormatter(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('dateFormatter', new DateFormatter(DateFormatter::FORMAT_LOCALE, 'UTC', 'de_DE'));

        $html = $renderer->render('partials/history-file-table.php', [
            'history_rows' => [[
                'is_live' => true,
                'filename' => 'a.mkv',
                'created_at_raw' => '2026-05-31 14:22:00',
                'tasks' => [['task_label' => 'Convert', 'created_at_raw' => '2026-05-29 08:00:00']],
            ]],
            'scope_path' => '/media/a.mkv',
        ]);

        self::assertStringContainsString('31.05.2026, 14:22', $html);
        self::assertStringContainsString('29.05.2026, 08:00', $html);
    }

    public function testDetailsWordsTheReasonAndKeepsTheStoredValueInItsTooltip(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $html = $renderer->render('partials/history-file-table.php', [
            'history_rows' => [[
                'is_live' => false,
                'filename' => 'a.mkv',
                'deleted_reason' => 'processed',
                'deleted_reason_text' => 'Rewritten by a task',
                'fate_label' => 'Replaced',
                'replaced_by_job' => 12,
                'tasks' => [],
            ]],
            'scope_path' => '/media/a.mkv',
        ]);

        self::assertStringContainsString('data-tooltip="media_files.deleted_reason: processed">Reason: Rewritten by a task</span>', $html);
        self::assertStringNotContainsString('>processed<', $html);
    }
}
