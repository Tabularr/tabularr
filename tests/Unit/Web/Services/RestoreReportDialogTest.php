<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Backup\RestoreOutcome;
use App\Backup\RestoreReportService;
use App\Core\Utils\ByteFormatter;
use App\Web\Presenters\HeldLibrariesPanel;
use App\Web\Services\HeldLibrariesAnswers;
use App\Web\Services\RestoreReportDialog;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;

/** The Restore Complete dialog as the Backups page draws it. */
final class RestoreReportDialogTest extends TestCase
{
    /** With no restore waiting to be reported, nothing is drawn and the page holds no dialog. */
    public function testNoReportDrawsNothing(): void
    {
        $reports = self::createStub(RestoreReportService::class);
        $reports->method('pendingReport')->willReturn(null);
        $renderer = $this->createMock(ViewRenderer::class);
        $renderer->expects($this->never())->method('render');

        $dialog = new RestoreReportDialog($reports, new ByteFormatter(), self::createStub(HeldLibrariesAnswers::class), $renderer);

        self::assertSame('', $dialog->html());
    }

    /** A waiting report is drawn with the database size in words and the held removal as it is now. */
    public function testAWaitingReportIsDrawnWithItsDetails(): void
    {
        $outcome = RestoreOutcome::fromArray(['backup_id' => 7]);
        $reports = self::createStub(RestoreReportService::class);
        $reports->method('pendingReport')->willReturn([
            'outcome' => $outcome, 'counts' => ['Media files' => 23], 'databasePath' => 'temporary/live.db',
            'databaseBytes' => 2048, 'schemaVersion' => 89,
        ]);
        $held = self::createStub(HeldLibrariesAnswers::class);
        $held->method('panel')->willReturn($panel = new HeldLibrariesPanel(null, 'It could not be read.'));
        $seen = [];
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(static function (string $template, array $data) use (&$seen): string {
            $seen = [$template, $data];

            return '<dialog>restored</dialog>';
        });

        $html = (new RestoreReportDialog($reports, new ByteFormatter(), $held, $renderer))->html();

        self::assertSame([['partials/restore-report-modal.php', [
            'outcome' => $outcome, 'counts' => ['Media files' => 23], 'databasePath' => 'temporary/live.db',
            'databaseSize' => '2.00 KB', 'schemaVersion' => 89, 'heldPanel' => $panel,
        ]], '<dialog>restored</dialog>'], [$seen, $html]);
    }
}
