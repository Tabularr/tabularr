<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Utils\ResultHandler;
use App\Library\ValueObjects\ScanGates;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\LibraryScanService;
use App\Web\Setup\FirstScanEstimator;
use App\Web\Setup\SetupChecklist;
use App\Web\Setup\SetupMark;
use App\Web\Setup\SetupReturn;
use App\Web\Setup\SetupSavedSteps;
use App\Web\Setup\SetupStep;
use App\Web\Templating\ViewRenderer;

/**
 * The First Scan step's own requests: its estimate, which the step loads after it paints
 * because each media server is asked, and Start Scan.
 *
 * Start Scan queues one Library Scan of every library whose first scan has not finished,
 * through the service the Scan Libraries button uses, so the setup adds no second way to scan.
 */
class SetupFirstScanController
{
    public function __construct(
        private readonly FirstScanEstimator $estimator,
        private readonly LibraryScanService $libraryScanService,
        private readonly ViewRenderer       $viewRenderer,
        private readonly ResultHandler      $resultHandler,
        private readonly SetupSavedSteps    $savedSteps,
        private readonly SetupChecklist     $checklist,
    ) {}

    /**
     * GET /setup/first-scan/actions: the step's buttons, which draw themselves again when a scan
     * starts or ends, so Start Scan is off while a first scan runs and on again after it.
     */
    public function actions(Request $request): Response
    {
        $line = $this->checklist->firstScanLine();

        return Response::html($this->viewRenderer->render('partials/setup/first-scan-actions.php', [
            'firstRun'     => $request->getStringQuery(SetupStep::FIRST_RUN_QUERY) === SetupStep::FIRST_RUN_VALUE,
            'returnTo'     => SetupReturn::accepted($request->getStringQuery(SetupStep::RETURN_QUERY)),
            'scanFinished' => $line->mark === SetupMark::Done,
            'scanRunning'  => $line->value === SetupChecklist::FIRST_SCAN_RUNNING,
        ]));
    }

    /** GET /setup/first-scan/estimate: the step's figures as a fragment. */
    public function estimate(): Response
    {
        // Each media server is asked for its library totals. PHP holds the session file while it waits, so every other request of this
        // browser, Skip included, would wait with it. Nothing below writes the session.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        return Response::html($this->viewRenderer->render('partials/setup/first-scan-estimate.php', [
            'estimate' => $this->estimator->estimate(),
        ]));
    }

    /**
     * POST /setup/first-scan/start: queues the Library Scan of every new library, and saves the
     * step. The request carries nothing, because the server decides which libraries are new.
     */
    public function start(Request $request): Response
    {
        $read = $this->estimator->newLibraries()->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Response::json(['ok' => false, 'error' => 'The libraries could not be read.'], 500);
        }
        $libraryIds = array_keys($read->getValue());
        $this->savedSteps->mark(SetupStep::FirstScan)->log($this->resultHandler, __METHOD__);
        if ($libraryIds === []) {
            return Response::json(['ok' => true, 'message' => 'Every library has had its first scan.', 'data' => ['queued_count' => 0]]);
        }

        return $this->libraryScanService->queueScansForPaths($libraryIds, ScanGates::scan());
    }
}
