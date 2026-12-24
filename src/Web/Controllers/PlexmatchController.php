<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Plexmatch\PlexmatchDecider;
use App\MediaServer\Plexmatch\PlexmatchSeries;
use App\MediaServer\Plexmatch\PlexmatchStatus;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Metadata\RemovePlexmatchFiles;
use App\Tasks\User\Metadata\WritePlexmatchFiles;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Web\Config\SettingsDestination;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EpisodeOrderPanelAction;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\RenameInSonarrPreview;
use App\Web\Presenters\ReorderFilesDialog;
use App\Web\Presenters\ReorderFilesQueued;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\EpisodeOrderCards;
use App\Web\Services\NfoScheduleOffer;
use App\Web\Services\RenameInSonarr;
use App\Web\Services\ReorderFiles;
use App\Web\Services\SeriesRuns;
use App\Web\Services\TaskLiveNotices;
use App\Web\Templating\ViewRenderer;

/**
 * What the Order tab says of a series' `.plexmatch`, its two commands, the buttons of an Episode
 * Matching card's panels that queue a task for one series, and the live notices of a task's
 * options.
 */
final class PlexmatchController
{
    public function __construct(
        private readonly PlexmatchStatus $status,
        private readonly PlexmatchDecider $decider,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskLiveNotices $liveNotices,
        private readonly NfoScheduleOffer $nfoSchedule,
        private readonly ViewRenderer $viewRenderer,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly RenameInSonarr $renameInSonarr,
        private readonly ReorderFiles $reorderFiles,
        private readonly SeriesRuns $runs,
        private readonly EpisodeOrderCards $cards,
    ) {}

    /** GET /partials/title/{id}/plexmatch, nothing where the app wrote no file. */
    public function block(Request $request): Response
    {
        $titleId = $request->getRouteId();

        return $titleId === null ? Response::html('', 400) : $this->blockResponse($titleId);
    }

    /** POST /ui/title/{id}/plexmatch/write, the task for this series alone. */
    public function write(Request $request): Response
    {
        return $this->launch($request, WritePlexmatchFiles::class, 'Write .plexmatch Files is queued for this series.');
    }

    /** POST /ui/title/{id}/plexmatch/remove, the task for this series alone. */
    public function remove(Request $request): Response
    {
        return $this->launch($request, RemovePlexmatchFiles::class, 'Remove .plexmatch Files is queued for this series.');
    }

    /**
     * POST /ui/title/{id}/episode-panels/{action}, the button of an Episode Matching card's panel that
     * queues a task for the series alone, Write .plexmatch Files or Rename Files to Episode Order. It
     * answers with the line the panel shows beside the button, which names the run, so the card is
     * drawn again in its own place with what the task did once that run ends. The task acts for the order
     * in use, so the card sends the one it shows as `card_order`, and where another is in use by then, as
     * for a card left open in an old tab, nothing starts, see {@see EpisodeOrderCards::outdated()}.
     */
    public function queuePanelAction(Request $request): Response
    {
        $titleId = $request->getRouteId();
        $action = EpisodeOrderPanelAction::tryFrom(Cast::toString($request->getRouteParam('action', '')));
        [$taskClass, $queued] = match ($action) {
            EpisodeOrderPanelAction::WritePlexmatch => [WritePlexmatchFiles::class, 'Write .plexmatch Files is queued for this series.'],
            EpisodeOrderPanelAction::Rename => [RenameToEpisodeOrder::class, NameMark::fromStars('*Rename Files to Episode Order* is queued for this series.')],
            default => ['', ''],
        };
        if ($titleId === null || $action === null || $taskClass === '') {
            return Response::html(InlineStatus::error('Tabularr does not know this button.', small: true), 400);
        }
        $outdated = $this->cards->outdated($titleId, $action, $request->getStringInput('card_order'), $request->getStringInput('view_group'));
        if ($outdated !== null) {
            $this->logger->notice('A task of an Episode Matching card was not started, because another order is in use than the card showed title=' . $titleId, LogCategory::forClass(self::class));

            return $outdated;
        }
        $series = $this->decider->series($titleId)->log($this->resultHandler, __METHOD__);
        $found = $series->isSuccess() ? $series->getValue() : null;
        if (!$found instanceof PlexmatchSeries) {
            return Response::html(InlineStatus::error('The series could not be read.', small: true));
        }
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor($taskClass),
            'target_paths'   => [$found->titlePath],
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailure()) {
            $this->logger->notice('A task of an Episode Matching card was not queued title=' . $titleId . ' error=' . $launched->getMessage(), LogCategory::forClass(self::class));

            return Response::html(InlineStatus::error(ReaderMessage::of($launched), small: true));
        }

        $jobId = self::jobOf($launched->getValue());
        $this->runs->announce($titleId, $jobId);

        return Response::html(InlineStatus::html($queued, StatusTone::Success, small: true, attributes: ['role' => 'status', 'data-card-run' => (string) $jobId]));
    }

    /**
     * GET /partials/title/{id}/rename-in-sonarr, the dialog that Rename in Sonarr, beside a card's
     * warning of the files named for other episodes, opens, with the names Sonarr would give them.
     */
    public function renameInSonarr(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(InlineStatus::error('Invalid title ID.', small: true), 400);
        }
        $preview = $this->renameInSonarr->preview($titleId)->log($this->resultHandler, __METHOD__);
        if ($preview->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($preview), small: true), 500);
        }

        return Response::html($this->viewRenderer->render('partials/rename-in-sonarr-modal.php', ['titleId' => $titleId, 'preview' => $preview->getValue(), 'sonarrUrl' => $this->reorderFiles->managerUrl($titleId)]));
    }

    /**
     * POST /ui/title/{id}/rename-in-sonarr, Rename in Sonarr's Rename: starts Rename Files in Media
     * Manager on the files the dialog listed for a new name, and draws the dialog again saying so.
     */
    public function startRenameInSonarr(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(InlineStatus::error('Invalid title ID.', small: true), 400);
        }
        $ids = array_values(array_filter(array_map(intval(...), explode(',', $request->getStringInput('file_ids'))), static fn(int $id): bool => $id > 0));
        $started = $this->renameInSonarr->start($titleId, $ids)->log($this->resultHandler, __METHOD__);
        if ($started->isSuccess()) {
            // The dialog shows the sentence in place of its list, so it counts the files and says which were left out since the list was drawn.
            $queued = count($started->getValue()['queued']);
            $left = $started->getValue()['left'];
            $this->runs->announce($titleId, $started->getValue()['job']);

            return Response::html($this->viewRenderer->render('partials/rename-in-sonarr-modal.php', [
                'titleId' => $titleId,
                'preview' => RenameInSonarrPreview::none(),
                'run'     => $this->runs->started(RenameFilesInMediaManager::class, $started->getValue()['job']),
                'queued'  => NameMark::fromStars('*Rename Files in Media Manager* is queued for ') . CountFormatter::withNoun($queued, 'file', 'files') . '.'
                    . ($left > 0 ? ' Tabularr left out ' . CountFormatter::withNoun($left, 'file', 'files') . ' of the list, because ' . ($left === 1 ? 'it' : 'they') . ' changed in Sonarr since the list was drawn.' : ''),
            ]));
        }
        $this->logger->notice(NameMark::fromStars('*Rename in Sonarr* was not queued title=') . $titleId . ' error=' . $started->getMessage(), LogCategory::forClass(self::class));
        $preview = $this->renameInSonarr->preview($titleId)->log($this->resultHandler, __METHOD__);

        return Response::html($this->viewRenderer->render('partials/rename-in-sonarr-modal.php', [
            'titleId' => $titleId,
            'preview' => $preview->isSuccess() ? $preview->getValue() : RenameInSonarrPreview::noAnswer(),
            'error'   => ReaderMessage::of($started),
        ]));
    }

    /**
     * GET or POST /partials/title/{id}/reorder-files, Reorder Files, which an Episode Matching card
     * opens. A POST draws it again with the choices its lists send as `choice[<file>]`, `auto` sets
     * every list by the file names, which Auto Match by Title sends, and `again_all` with `again[]`
     * puts those files back on the episodes they are on now, which Choose Again under the question
     * of two files for one episode sends.
     */
    public function reorderFiles(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(InlineStatus::error('Invalid title ID.', small: true), 400);
        }
        $chosen = $sent = self::choices($request);
        if ($request->getStringInput('again_all') !== '') {
            foreach (Cast::toUniquePositiveIntListFromScalarOrArray($request->getInputParam('again')) as $fileId) {
                unset($chosen[$fileId]);
            }
            $read = $this->reorderFiles->dialog($titleId, $chosen, askSonarr: false)->log($this->resultHandler, __METHOD__);
            if ($read->isSuccess()) {
                $chosen = [];
                foreach ($read->getValue()->files as $file) {
                    $chosen[$file->id] = in_array($file->id, Cast::toUniquePositiveIntListFromScalarOrArray($request->getInputParam('again')), true) ? $file->now : $file->chosen;
                }
            }
        }
        // A redraw keeps what Sonarr answered about renaming when the dialog opened, so it asks Sonarr once.
        $dialog = $this->reorderFiles->dialog($titleId, $chosen, askSonarr: $request->getMethod() === 'GET', auto: $request->getStringInput('auto') !== '')->log($this->resultHandler, __METHOD__);
        if ($dialog->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($dialog), small: true), 500);
        }
        $value = $dialog->getValue();
        // Files that changed since the dialog showed them go back to where they are now, and the dialog says so.
        $seen = self::seen($request);
        $changed = $request->getMethod() !== 'GET' && $value->changedSince($seen);
        if ($changed) {
            $value = $value->withOnlyChoices($value->choicesStillMeant($chosen, $seen));
        }
        $renames = $request->getStringInput('renames');
        if ($request->getMethod() !== 'GET' && $renames !== '') {
            $value = new ReorderFilesDialog($value->mode, $value->files, $value->episodes, $renames === 'yes', $value->orderLabel, $value->empty);
        }

        return Response::html($this->viewRenderer->render('partials/reorder-files-modal.php', ['titleId' => $titleId, 'dialog' => $value, 'error' => $changed ? ReorderFilesDialog::CHANGED : '', 'sent' => $sent]));
    }

    /**
     * POST /ui/title/{id}/reorder-files, the button of Reorder Files: starts the
     * moves and renames of the files chosen for other episodes, with `two`, the answer to two files
     * chosen for one episode, and draws the dialog again saying what is queued.
     */
    public function startReorderFiles(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(InlineStatus::error('Invalid title ID.', small: true), 400);
        }
        $chosen = self::choices($request);
        $renames = match ($request->getStringInput('renames')) {
            'yes' => true,
            'no' => false,
            default => null,
        };
        $seen = self::seen($request);
        $started = $this->reorderFiles->start($titleId, $chosen, $request->getStringInput('two'), $renames, $seen)->log($this->resultHandler, __METHOD__);
        $dialog = $this->reorderFiles->dialog($titleId, $chosen, askSonarr: false)->log($this->resultHandler, __METHOD__);
        if ($dialog->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($dialog), small: true), 500);
        }
        $value = $dialog->getValue();
        if ($value->changedSince($seen)) {
            $value = $value->withOnlyChoices($value->choicesStillMeant($chosen, $seen));
        }
        if ($started->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Reorder Files* queued nothing title=') . $titleId . ' error=' . $started->getMessage(), LogCategory::forClass(self::class));
        }
        $queued = $started->isSuccess() ? $started->getValue() : null;
        if ($queued instanceof ReorderFilesQueued && $queued->run !== null) {
            $this->runs->announce($titleId, $queued->run->jobId);
        }

        $response = Response::html($this->viewRenderer->render('partials/reorder-files-modal.php', [
            'titleId' => $titleId,
            'dialog'  => $value,
            'sent'    => $chosen,
            'queued'  => $queued,
            'error'   => $started->isFailure() ? ReaderMessage::of($started) : '',
        ]));

        // A refusal patches the open dialog in its place, and what is queued takes the place of the whole dialog, list and all.
        return $queued === null ? $response : $response
            ->withHeader('HX-Retarget', '#reorder-files-modal')
            ->withHeader('HX-Reswap', 'outerHTML')
            ->withHeader('HX-Reselect', '#reorder-files-modal');
    }

    /**
     * What the dialog showed of each file, `seen[<file>]`, {@see ReorderFilesDialog::seen()}.
     *
     * @return array<int, string>
     */
    private static function seen(Request $request): array
    {
        $seen = [];
        $sent = $request->getInputParam('seen');
        foreach (is_array($sent) ? $sent : [] as $fileId => $value) {
            if ((int) $fileId > 0 && is_scalar($value)) {
                $seen[(int) $fileId] = (string) $value;
            }
        }

        return $seen;
    }

    /**
     * The episode chosen for each file, from the dialog's lists, `choice[<file>]`.
     *
     * @return array<int, string>
     */
    private static function choices(Request $request): array
    {
        $chosen = [];
        $sent = $request->getInputParam('choice');
        foreach (is_array($sent) ? $sent : [] as $fileId => $key) {
            if ((int) $fileId > 0 && is_scalar($key)) {
                $chosen[(int) $fileId] = trim((string) $key);
            }
        }

        return $chosen;
    }

    /** GET /partials/tasks/live-notices?task_key=, what a connected app does to the task's work now. */
    public function liveNotices(Request $request): Response
    {
        $definition = $this->taskRegistry->get($request->getStringQuery('task_key'));

        return Response::html($this->viewRenderer->render('partials/task-live-notices.php', [
            'notices'     => $definition === null ? [] : $this->liveNotices->of($definition->getClassName()),
            'nfoSchedule' => $definition !== null && $this->liveNotices->offersNfoSchedule($definition->getClassName()),
            'notAllowing' => $definition === null ? [] : $this->liveNotices->withoutReleaseProfiles($definition->getClassName()),
        ]));
    }

    /** POST /ui/tasks/live-notices/nfo-schedule, the schedule that keeps written NFO files current. */
    public function addNfoSchedule(Request $request): Response
    {
        $added = $this->nfoSchedule->add();
        if ($added->isFailure()) {
            $this->logger->warning('The NFO schedule was not added: ' . $added->getMessage(), LogCategory::forClass(self::class));
        }

        return Response::html(Callout::html(
            $added->isFailure()
                ? ViewEscape::escape('The schedule was not added. ' . ReaderMessage::of($added))
                : ViewEscape::escape(sprintf('%s is added, and it runs %s. ', NfoScheduleOffer::SCHEDULE_NAME, lcfirst(NfoScheduleOffer::cadence()->describe()))) . AppLink::html(SettingsDestination::Schedules) . ' changes it.',
            $added->isFailure() ? CalloutTone::Danger : CalloutTone::Success,
            small: true,
            attributes: ['id' => 'nfo-schedule-offer', 'role' => 'status'],
        ));
    }

    /** @param class-string $taskClass */
    private function launch(Request $request, string $taskClass, string $queued): Response
    {
        $titleId = $request->getRouteId();
        $series = $titleId === null ? null : $this->decider->series($titleId)->log($this->resultHandler, __METHOD__);
        $found = $series?->isSuccess() === true ? $series->getValue() : null;
        if ($titleId === null || !$found instanceof PlexmatchSeries) {
            return $titleId === null ? Response::html('', 400) : $this->blockResponse($titleId, 'The series could not be read.', true);
        }
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor($taskClass),
            'target_paths'   => [$found->titlePath],
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailure()) {
            $this->logger->notice('A .plexmatch task was not queued title=' . $titleId . ' error=' . $launched->getMessage(), LogCategory::forClass(self::class));
        } else {
            $this->runs->announce($titleId, self::jobOf($launched->getValue()));
        }

        return $launched->isFailure()
            ? $this->blockResponse($titleId, ReaderMessage::of($launched), true)
            : $this->blockResponse($titleId, $queued);
    }

    /** The run a launch queued, 0 where its answer names none. */
    private static function jobOf(mixed $launch): int
    {
        return Cast::toInt(is_array($launch) ? $launch['job_id'] ?? 0 : 0);
    }

    private function blockResponse(int $titleId, string $notice = '', bool $failed = false): Response
    {
        $status = $this->status->of($titleId)->log($this->resultHandler, __METHOD__);
        if ($status->isFailure()) {
            return Response::html('');
        }
        $found = $status->getValue();

        return $found === null ? Response::html('') : Response::html($this->viewRenderer->render('partials/media-detail/plexmatch.php', [
            'titleId' => $titleId,
            'record'  => $found['record'],
            'missing' => $found['missing'],
            'notice'  => $notice,
            'failed'  => $failed,
        ]));
    }
}
