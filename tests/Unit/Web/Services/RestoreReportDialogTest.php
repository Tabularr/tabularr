<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Backup\RestoreOutcome;
use App\Backup\RestoreReportService;
use App\Core\Utils\ByteFormatter;
use App\Web\Services\RestoreReportDialog;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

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

        $dialog = new RestoreReportDialog($reports, new ByteFormatter(), $renderer);

        self::assertSame('', $dialog->html());
    }

    /** A waiting report is drawn with the database size in words. */
    public function testAWaitingReportIsDrawnWithItsDetails(): void
    {
        $outcome = RestoreOutcome::fromArray(['backup_id' => 7]);
        $reports = self::createStub(RestoreReportService::class);
        $reports->method('pendingReport')->willReturn([
            'outcome' => $outcome, 'counts' => ['Media files' => 23], 'databasePath' => 'temporary/live.db',
            'databaseBytes' => 2048, 'schemaVersion' => 89,
        ]);
        $seen = [];
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(static function (string $template, array $data) use (&$seen): string {
            $seen = [$template, $data];

            return '<dialog>restored</dialog>';
        });

        $html = (new RestoreReportDialog($reports, new ByteFormatter(), $renderer))->html();

        self::assertSame([['partials/restore-report-modal.php', [
            'outcome' => $outcome, 'counts' => ['Media files' => 23], 'databasePath' => 'temporary/live.db',
            'databaseSize' => '2.00 KB', 'schemaVersion' => 89,
        ]], '<dialog>restored</dialog>'], [$seen, $html]);
    }

    /**
     * The libraries and the connections are restored with the database, and a backup's config.json
     * holds neither since the database is their one store, so the dialog names only what that file
     * replaces and what the saved copy of it holds.
     */
    public function testTheSavedConfigurationFileIsSaidToHoldWhatItHolds(): void
    {
        $reports = self::createStub(RestoreReportService::class);
        $reports->method('pendingReport')->willReturn([
            'outcome' => RestoreOutcome::fromArray(['backup_id' => 7, 'config_recovered_path' => '/data/config.restored-from-backup.json']),
            'counts' => [], 'databasePath' => '/data/live.db', 'databaseBytes' => 2048, 'schemaVersion' => 366,
        ]);

        $html = (new RestoreReportDialog($reports, new ByteFormatter(), new CheckedViewRenderer(\dirname(__DIR__, 4) . '/src/Web/Views')))->html();
        $text = preg_replace('/\s+/', ' ', strip_tags($html)) ?? '';

        self::assertStringContainsString("The backup's path mappings and preferences replace the ones in this machine's config.json", $text);
        self::assertStringContainsString('It holds secret keys, so delete it once you no longer need it.', $text);
        self::assertStringNotContainsString('API key', $text);
    }
}
