<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Backup\RestoreReportService;
use App\Core\Utils\ByteFormatter;
use App\Web\Templating\ViewRenderer;

/**
 * The Restore Complete dialog for the restore that just happened, drawn the same way wherever
 * it is shown.
 *
 * Settings, Backups draws it into the page it sends, so the dialog opens as the page loads
 * rather than after the page's other sections have answered. The restore-report partial draws
 * it again after the held-libraries answer or a dismissal. Both read it here, so the two cannot
 * show different reports.
 */
final readonly class RestoreReportDialog
{
    public function __construct(
        private RestoreReportService $restoreReportService,
        private ByteFormatter        $byteFormatter,
        private HeldLibrariesAnswers $heldLibraries,
        private ViewRenderer         $viewRenderer,
    ) {}

    /**
     * The dialog's markup, or an empty string when no restore waits to be reported, so that a
     * page without a report holds nothing that could be opened by accident.
     */
    public function html(): string
    {
        $report = $this->restoreReportService->pendingReport();
        if ($report === null) {
            return '';
        }

        return $this->viewRenderer->render('partials/restore-report-modal.php', [
            'outcome'       => $report['outcome'],
            'counts'        => $report['counts'],
            'databasePath'  => $report['databasePath'],
            'databaseSize'  => $this->byteFormatter->format($report['databaseBytes']),
            'schemaVersion' => $report['schemaVersion'],
            // Read when the dialog is drawn. On the deferred path the sync the guard stops runs
            // after the outcome is written, and an answer ends the hold.
            'heldPanel'     => $this->heldLibraries->panel(),
        ]);
    }
}
