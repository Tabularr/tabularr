<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\HeldAnswer;
use App\Library\Cleanup\HeldConfigRemoval;
use App\Library\Cleanup\HeldLibraries;
use App\Library\Services\LibraryConfigSyncService;
use App\Web\Http\Request;
use App\Web\Presenters\HeldLibrariesPanel;

/** The held removal of libraries as the pages show it, and the answers they post to it. */
class HeldLibrariesAnswers
{
    /** Where Settings, Status posts an answer. */
    public const string STATUS_URL = '/settings/status/held-libraries';

    /** Where Restore Complete posts an answer. */
    public const string REPORT_URL = '/partials/settings/restore-report/held-libraries';

    public function __construct(
        private readonly HeldConfigRemoval        $record,
        private readonly HeldLibraries            $heldLibraries,
        private readonly LibraryConfigSyncService $libraryConfigSyncService,
        private readonly ConnectionFirstFill      $connectionFirstFill,
        private readonly ResultHandler            $resultHandler,
        private readonly LoggerInterface          $logger,
    ) {}

    /** What to show, or null when no removal is held. It counts files, so a page asks once. */
    public function panel(): ?HeldLibrariesPanel
    {
        $record = $this->record->assessment()->log($this->resultHandler, __METHOD__);
        if ($record->isFailure()) {
            return new HeldLibrariesPanel(null, 'Whether libraries are on hold could not be read. ' . ReaderMessage::of($record));
        }
        if ($record->getValue() === null) {
            return null;
        }
        $current = $this->heldLibraries->current()->log($this->resultHandler, __METHOD__);
        if ($current->isFailure()) {
            return new HeldLibrariesPanel(null, 'The libraries on hold could not be read. ' . ReaderMessage::of($current));
        }
        $removal = $current->getValue();

        return $removal === null
            ? new HeldLibrariesPanel(null, 'config.json no longer removes a library, so the hold ends when Tabularr restarts.')
            : new HeldLibrariesPanel($removal);
    }

    /**
     * Settles the hold the request names, and queues the Update of a connection that serves its
     * first library by it, as a save on the Libraries page does.
     *
     * @return Result<list<string>> the names of the queued tasks, with what was done as its message
     */
    public function answer(Request $request): Result
    {
        $answer = HeldAnswer::tryFrom($request->getStringInput('answer'));
        if ($answer === null) {
            $this->logger->notice('A held removal was answered with neither remove nor keep.', LogCategory::forClass(self::class));

            return Result::invalidArgumentFailure('Choose Remove or Keep.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $servingBefore = $this->connectionFirstFill->beforeSave();
        $settled = $this->libraryConfigSyncService->settleHeldRemoval($request->getStringInput('hold'), $answer)->asAnswer()
            ->log($this->resultHandler, __METHOD__);
        if ($settled->isFailure()) {
            return $settled;
        }

        return Result::successWithArray($this->connectionFirstFill->afterSave($servingBefore), ReaderMessage::of($settled), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
