<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\Web\Query\TagPageSummaryQuery;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;

/**
 * The app cards of the Title Tags page as HTML, which every route that changes a
 * connection's sync answers with.
 *
 * A refusal or a notice lands on the card it concerns, and `$closeDialog` also empties the
 * dialog anchor out of band once a dialog's save or confirm went through. `$outOfBand` swaps
 * the cards beside an answer that targets the pane.
 */
final readonly class TagAppsIsland
{
    public function __construct(
        private TagPageSummaryQuery $summaryQuery,
        private ViewRenderer $viewRenderer,
        private CsrfService $csrfService,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * @param array<int, string> $errors connection id to the message its card shows
     * @param array<int, string> $notices connection id to a status its card shows
     * @param bool $outOfBand swap the island out of band, beside another answer
     */
    public function html(array $errors = [], array $notices = [], bool $closeDialog = false, bool $outOfBand = false): string
    {
        $summary = $this->summaryQuery->summary()->log($this->resultHandler, __METHOD__);
        if ($summary->isFailure()) {
            return StatusCallout::error('Could not load the connections. ' . ReaderMessage::of($summary));
        }

        return $this->viewRenderer->render('partials/settings/tags/apps.php', [
            'summary' => $summary->getValue(),
            'errors' => $errors,
            'notices' => $notices,
            'csrfToken' => $this->csrfService->ensureSessionToken(),
            'swapHeader' => true,
            'closeDialog' => $closeDialog,
            'outOfBand' => $outOfBand,
        ]);
    }
}
