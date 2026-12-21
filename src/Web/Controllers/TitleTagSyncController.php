<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Sync\TagSyncChoices;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncEngine;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncPlan;
use App\Library\TitleTags\Sync\TagSyncReapplyService;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Scheduling\Models\Schedule;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\TitleTagSyncSchedules;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\TagAppsIsland;
use App\Web\Presenters\TagSyncDialogPresenter;
use App\Web\Query\TagSyncDialogQuery;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;

/**
 * The sync settings and preview dialogs of the Title Tags page, and a card's mode control.
 *
 * The settings dialog holds its edits until Save, and plans them without saving for its
 * summary and its preview. Turning a connection on from Off opens its settings with the
 * chosen mode. Saving those settings opens the preview. The preview stages row
 * choices and its confirm applies the plan it showed, then queues a scoped reconcile.
 */
final class TitleTagSyncController
{
    /** The keys of the settings form, each a key {@see TagSyncSettingsService::save()} accepts. */
    private const array SETTING_KEYS = [
        'mode', 'direction', 'schedule', 'interval_minutes', 'scope', 'remote_delete',
        'clean_separators', 'smart_case', 'keep_short_upper', 'random_colors', 'random_icons',
        'color_source', 'icon_source', 'color', 'icon', 'show_in_media_panel',
        'link_same_names',
    ];

    /** Where the preview lands when it opens over the settings dialog. */
    private const string PREVIEW_LAYER = '#ttag-sync-preview-layer';

    public function __construct(
        private readonly TagSyncSettingsService $settingsService,
        private readonly TagSyncReapplyService $reapplyService,
        private readonly TagSyncEngine $syncEngine,
        private readonly TagSyncDialogQuery $dialogQuery,
        private readonly TagSyncDialogPresenter $presenter,
        private readonly ScheduleRepository $scheduleRepository,
        private readonly TaskHandler $taskHandler,
        private readonly TagAppsIsland $appsIsland,
        private readonly ViewRenderer $viewRenderer,
        private readonly CsrfService $csrfService,
        private readonly MercurePublisher $mercurePublisher,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly Config $config,
        private readonly RemoteTagGatewayRegistry $gateways,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /** GET /partials/tags/sync/{connectionId} */
    public function dialog(Request $request): Response
    {
        $connectionId = $request->getIntRoute('connectionId');
        $connection = $this->settingsService->connection($connectionId)->log($this->resultHandler, __METHOD__);
        if ($connection->isFailure()) {
            return Response::html($this->viewRenderer->render('partials/settings/tags/sync-error.php', [
                'message' => ReaderMessage::of($connection),
            ]));
        }
        return $this->dialogResponse($connection->getValue());
    }

    /**
     * POST /partials/tags/sync/{connectionId}/live
     *
     * The summary, the name preview and the matching example for the dialog's unsaved
     * settings. A refused setting shows its reason in the summary and leaves the rest.
     */
    public function liveSummary(Request $request): Response
    {
        $connection = $this->settingsService->connection($request->getIntRoute('connectionId'))->log($this->resultHandler, __METHOD__);
        if ($connection->isFailure()) {
            return Response::html($this->viewRenderer->render('partials/settings/tags/sync-live.php', [
                'live' => ['error' => ReaderMessage::of($connection)],
                'oob' => false,
            ]));
        }

        return Response::html($this->viewRenderer->render('partials/settings/tags/sync-live.php', [
            'live' => $this->live($connection->getValue(), self::settingsInput($request)),
            'oob' => true,
        ]));
    }

    /**
     * POST /ui/tags/sync/{connectionId}/read
     *
     * Reads the connection's tags once in the background, for a dialog whose connection was
     * never read, so its names, counts, and preview fill before a first library scan or a first
     * sync. The read is a preview run of Sync Title Tags scoped to this connection: it reads
     * the app in one request and writes the catalog, and applies no plan whatever the mode. The
     * answer replaces the name preview with a line that waits for the run, which
     * `app/settings-title-tags-sync` follows to its end and then asks for the dialog's live
     * parts again.
     */
    public function readTags(Request $request): Response
    {
        $connection = $this->settingsService->connection($request->getIntRoute('connectionId'))->log($this->resultHandler, __METHOD__);
        if ($connection->isFailure()) {
            return Response::html($this->viewRenderer->render('partials/settings/tags/sync-live.php', [
                'live' => ['error' => ReaderMessage::of($connection)],
                'part' => 'summary',
            ]));
        }
        $launched = $this->taskHandler->launch([
            'task_key' => $this->taskRegistry->keyFor(SyncTitleTagsSystemTask::class),
            'trigger_source' => 'manual',
            'options' => ['connection_ids' => [$connection->getValue()->connectionId], 'dry_run' => true],
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        $refused = $launched->isFailureOrNoOp();

        return Response::html($this->viewRenderer->render('partials/settings/tags/sync-live.php', [
            'live' => [
                'connection' => $connection->getValue(),
                'neverRead' => true,
                'readJob' => $refused ? 0 : Cast::toInt(Cast::toStringKeyedArray($launched->getValue())['job_id'] ?? 0),
                'readRefused' => $refused ? ReaderMessage::of($launched) : '',
            ],
            'part' => 'names',
        ]));
    }

    /**
     * POST /ui/tags/sync/{connectionId}
     *
     * Saves every setting the dialog posts. Turning the connection on from Off answers with
     * the preview over the dialog instead, and saves when the preview is confirmed.
     */
    public function save(Request $request): Response
    {
        $connectionId = $request->getIntRoute('connectionId');
        $connection = $this->settingsService->connection($connectionId)->log($this->resultHandler, __METHOD__);
        if ($connection->isFailure()) {
            return $this->status(ReaderMessage::of($connection));
        }
        $input = self::settingsInput($request);
        $mode = TagSyncMode::tryFrom(is_string($input['mode'] ?? null) ? $input['mode'] : '');
        if ($connection->getValue()->settings->mode === TagSyncMode::Off && $mode !== null && $mode !== TagSyncMode::Off) {
            return $this->previewResponse($connection->getValue(), $input, TagSyncChoices::none(), 'all', '', 'settings', null)
                ->withHeader('HX-Retarget', self::PREVIEW_LAYER)
                ->withHeader('HX-Reswap', 'innerHTML');
        }

        $reapply = $request->getStringInput('reapply_existing') === '1';
        $notice = 'Settings saved';
        if ($reapply) {
            $reapplied = $this->reapplyService->saveAndReapply($connectionId, $input)->log($this->resultHandler, __METHOD__);
            if ($reapplied->isFailure()) {
                return $this->status(ReaderMessage::of($reapplied));
            }
            $counts = $reapplied->getValue();
            $notice .= sprintf('; %s updated', CountFormatter::withNoun($counts['changed'], 'tag', 'tags'));
            if ($counts['name_conflicts'] > 0) {
                $notice .= sprintf('; %s kept because another tag has that name', CountFormatter::withNoun($counts['name_conflicts'], 'name', 'names'));
            }
        } else {
            $saved = $this->settingsService->save($connectionId, $input)->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return $this->status(ReaderMessage::of($saved));
            }
        }

        return $this->changed(Response::html($this->appsIsland->html([], [$connectionId => $notice], closeDialog: true)));
    }

    /**
     * POST /ui/tags/sync/{connectionId}/preview
     *
     * The preview of the posted settings with the posted row choices. `from` says whether it
     * opens over the settings dialog or alone from a card's mode control.
     */
    public function preview(Request $request): Response
    {
        $connection = $this->settingsService->connection($request->getIntRoute('connectionId'))->log($this->resultHandler, __METHOD__);
        if ($connection->isFailure()) {
            return Response::html($this->viewRenderer->render('partials/settings/tags/sync-error.php', [
                'message' => ReaderMessage::of($connection),
            ]));
        }
        $choices = TagSyncChoices::fromArray($request->getBodyParam('choices'))->log($this->resultHandler, __METHOD__);
        if ($choices->isFailure()) {
            return $this->previewResponse($connection->getValue(), self::settingsInput($request), TagSyncChoices::none(), 'all', '', self::origin($request), ReaderMessage::of($choices));
        }
        $staged = $choices->getValue();
        $clear = $request->getStringInput('clear');
        if ($clear !== '') {
            $staged = $staged->without($clear);
        }

        return $this->previewResponse(
            $connection->getValue(),
            self::settingsInput($request),
            $staged,
            self::show($request->getStringInput('show', 'all')),
            $request->getStringInput('q'),
            self::origin($request),
            null,
        );
    }

    /**
     * POST /ui/tags/sync/{connectionId}/confirm
     *
     * Applies the plan the preview showed, then records the run and queues a
     * reconcile scoped to the connection for its pushes. A plan that changed since the preview
     * writes nothing and answers with the preview again.
     */
    public function confirm(Request $request): Response
    {
        $connectionId = $request->getIntRoute('connectionId');
        $connection = $this->settingsService->connection($connectionId)->log($this->resultHandler, __METHOD__);
        if ($connection->isFailure()) {
            return Response::html($this->appsIsland->html([$connectionId => ReaderMessage::of($connection)], [], closeDialog: true))
                ->withHeader('HX-Retarget', '#ttag-apps')
                ->withHeader('HX-Reswap', 'outerHTML');
        }
        $input = self::settingsInput($request);
        $origin = self::origin($request);
        $choices = TagSyncChoices::fromArray($request->getBodyParam('choices'))->log($this->resultHandler, __METHOD__);
        if ($choices->isFailure()) {
            return $this->previewResponse($connection->getValue(), $input, TagSyncChoices::none(), 'all', '', $origin, ReaderMessage::of($choices));
        }

        $applied = $this->syncEngine->applyPreviewed($connectionId, $input, $choices->getValue(), $request->getStringInput('fingerprint'))
            ->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            $reloaded = $this->settingsService->connection($connectionId)->log($this->resultHandler, __METHOD__);

            return $this->previewResponse(
                $reloaded->isSuccess() ? $reloaded->getValue() : $connection->getValue(),
                $input,
                $choices->getValue(),
                'all',
                '',
                $origin,
                ReaderMessage::of($applied),
                stale: $applied->isSubtype(ResultSubtype::UnexpectedValueFailure),
            );
        }
        $this->settingsService->recordRun($connectionId, null)->log($this->resultHandler, __METHOD__);
        $counts = $applied->getValue()->plan->counts();
        $imported = $counts['created'] + $counts['linked'];
        $notice = $imported > 0 ? sprintf('%s imported', CountFormatter::withNoun($imported, 'tag', 'tags')) : 'Settings saved';

        $errors = [];
        $launched = $this->taskHandler->launch([
            'task_key' => $this->taskRegistry->keyFor(SyncTitleTagsSystemTask::class),
            'trigger_source' => 'manual',
            'options' => ['connection_ids' => [$connectionId]],
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($launched->isFailureOrNoOp()) {
            $errors[$connectionId] = 'The sync was applied, and its follow-up run could not be queued. ' . ReaderMessage::of($launched);
        }

        return $this->changed(Response::html($this->appsIsland->html($errors, [$connectionId => $notice], closeDialog: true))
            ->withHeader('HX-Retarget', '#ttag-apps')
            ->withHeader('HX-Reswap', 'outerHTML'));
    }

    /**
     * POST /ui/tags/sync/{connectionId}/mode
     *
     * Saves `mode` alone. Turning a connection on from Off opens its settings first.
     */
    public function setMode(Request $request): Response
    {
        $connectionId = $request->getIntRoute('connectionId');
        $mode = TagSyncMode::tryFrom($request->getStringInput('mode'));
        if ($mode === null) {
            $this->logger->notice(
                sprintf('tag sync mode refused connection=%d mode="%s"', $connectionId, $request->getStringInput('mode')),
                LogCategory::forClass(self::class),
            );
            return Response::html($this->appsIsland->html([$connectionId => NameMark::fromStars('Choose *Off*, *Review*, or *Automatic*.')]));
        }
        $connection = $this->settingsService->connection($connectionId)->log($this->resultHandler, __METHOD__);
        if ($connection->isFailure()) {
            return Response::html($this->appsIsland->html([$connectionId => ReaderMessage::of($connection)]));
        }
        $current = $connection->getValue()->settings->mode;
        if ($current === $mode) {
            return Response::html($this->appsIsland->html());
        }

        if ($current === TagSyncMode::Off) {
            $dialog = $this->dialogResponse($connection->getValue(), $mode);

            return Response::html($dialog->getBody() . $this->appsIsland->html(outOfBand: true), $dialog->getStatusCode())
                ->withHeader('HX-Retarget', '#ctx-dialog-anchor')
                ->withHeader('HX-Reswap', 'innerHTML');
        }

        $saved = $this->settingsService->save($connectionId, ['mode' => $mode->value])->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return Response::html($this->appsIsland->html([$connectionId => ReaderMessage::of($saved)]));
        }

        return $this->changed(Response::html($this->appsIsland->html()));
    }

    /** Renders one connection's settings with an optional unsaved mode choice. */
    private function dialogResponse(TagSyncConnection $connection, ?TagSyncMode $selectedMode = null): Response
    {
        $minimum = $this->config->settingInt('schedules.minimum_interval_minutes');
        $input = $selectedMode === null ? null : ['mode' => $selectedMode->value];
        $eligible = $this->reapplyService->eligibleCount($connection->connectionId)->log($this->resultHandler, __METHOD__);

        $links = $this->dialogQuery->linkCount($connection->connectionId)->log($this->resultHandler, __METHOD__);

        return Response::html($this->viewRenderer->render('partials/settings/tags/sync-dialog.php', [
            'connection' => $connection,
            'linkCount' => $links->isSuccess() ? $links->getValue() : 0,
            'selectedMode' => $selectedMode,
            'membershipComesFromLibrarySync' => $this->gateways->forProvider($connection->type)?->membershipComesFromLibrarySync() ?? false,
            'reapplyCount' => $eligible->isSuccess() ? $eligible->getValue() : 0,
            'live' => $this->live($connection, $input),
            'schedule' => $this->schedule($connection->connectionId),
            'intervals' => self::intervals($connection->settings->intervalMinutes, $minimum),
            'csrfToken' => $this->csrfService->ensureSessionToken(),
        ]));
    }

    /**
     * Refreshes this tab's cards, nav and pane through the trigger and every other open tab
     * through the hub, since a saved setting or mode reaches them no other way.
     */
    private function changed(Response $response): Response
    {
        $this->mercurePublisher->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forCatalog())
            ->log($this->resultHandler, __METHOD__);

        return JsonResponseHeader::apply($response, [TitleTagPageController::SYNC_CHANGED_EVENT => null], $this->logger);
    }

    /**
     * The preview dialog for `$input` and `$choices`. A plan that cannot be built renders the
     * dialog with its reason and no rows.
     *
     * @param array<string, mixed> $input
     */
    private function previewResponse(
        TagSyncConnection $connection,
        array $input,
        TagSyncChoices $choices,
        string $show,
        string $search,
        string $origin,
        ?string $message,
        bool $stale = false,
    ): Response {
        $plan = $this->syncEngine->preview($connection->connectionId, $input, $choices)->log($this->resultHandler, __METHOD__);
        $data = [
            'connection' => $connection,
            'input' => $input,
            'choices' => $choices,
            'show' => $show,
            'search' => $search,
            'origin' => $origin,
            'message' => $message,
            'stale' => $stale,
            'plan' => null,
            'csrfToken' => $this->csrfService->ensureSessionToken(),
        ];
        if ($plan->isFailure()) {
            $data['message'] = ReaderMessage::of($plan);
            $data['refusalReason'] = $plan->getFailureReason();

            return Response::html($this->viewRenderer->render('partials/settings/tags/sync-preview.php', $data));
        }
        $plan = $plan->getValue();
        $tags = $this->dialogQuery->tags(self::tagIds($plan))->log($this->resultHandler, __METHOD__);

        return Response::html($this->viewRenderer->render('partials/settings/tags/sync-preview.php', [
            'plan' => $plan,
            'showCounts' => $this->presenter->showCounts($plan),
            'rows' => $this->presenter->rows($plan, $choices, $tags->isSuccess() ? $tags->getValue() : [], $show, $search),
        ] + $data));
    }

    /**
     * The summary, the name preview and the matching example of `$input`, or of the saved
     * settings when it is null.
     *
     * @param array<string, mixed>|null $input
     * @return array<string, mixed>
     */
    private function live(TagSyncConnection $connection, ?array $input): array
    {
        $plan = $this->syncEngine->preview($connection->connectionId, $input)->log($this->resultHandler, __METHOD__);
        if ($plan->isFailure()) {
            return ['error' => ReaderMessage::of($plan)];
        }
        $plan = $plan->getValue();
        $names = $this->dialogQuery->names($connection)->log($this->resultHandler, __METHOD__);
        $catalog = $names->isSuccess() ? $names->getValue() : [];
        $links = $this->dialogQuery->linkCount($connection->connectionId)->log($this->resultHandler, __METHOD__);
        $inCatalog = $this->dialogQuery->catalogLinkCount($connection->connectionId)->log($this->resultHandler, __METHOD__);
        $example = $plan->settings->linkSameNames ? $this->presenter->sameNameExample($plan) : null;
        $exampleTag = null;
        if ($example !== null) {
            $tags = $this->dialogQuery->tags([$example['tagId']])->log($this->resultHandler, __METHOD__);
            $exampleTag = $tags->isSuccess() ? ($tags->getValue()[$example['tagId']] ?? null) : null;
        }

        return [
            'error' => null,
            'mode' => $plan->settings->mode,
            'summary' => $this->presenter->summary(
                $plan,
                count($catalog),
                $links->isSuccess() ? $links->getValue() : 0,
                $inCatalog->isSuccess() ? $inCatalog->getValue() : 0,
            ),
            'samples' => $this->presenter->nameSamples($catalog, $plan->settings),
            // A connection with no catalog that never ran has not been read, which a library
            // scan or a sync does, so its name preview offers to read it now. One whose last read
            // failed before any tag was read offers it again with the reason, because its tags are
            // not known and saying it has none would be wrong.
            'neverRead' => $catalog === [] && ($connection->settings->lastRunAt === null || $connection->settings->lastError !== null),
            'readError' => $catalog === [] ? ($connection->settings->lastError ?? '') : '',
            'example' => $example,
            'exampleTag' => $exampleTag,
            'connection' => $connection,
        ];
    }

    /**
     * The connection's own schedule row, when it has one.
     *
     * @return array{nextDueAt: string, enabled: bool}|null
     */
    private function schedule(int $connectionId): ?array
    {
        $found = $this->scheduleRepository->getBySystemKey(TitleTagSyncSchedules::keyFor($connectionId));
        if ($found->isFailure()) {
            if (!$found->isSubtype(ResultSubtype::FileNotFoundFailure)) {
                $found->log($this->resultHandler, __METHOD__);
            }
            return null;
        }
        $schedule = $found->getValue();
        if (!$schedule instanceof Schedule) {
            return null;
        }

        return ['nextDueAt' => $schedule->nextDueAt, 'enabled' => $schedule->enabled];
    }

    /** The dialog's save refused, shown in its status line. */
    private function status(string $message): Response
    {
        return Response::html(InlineStatus::html($message, StatusTone::Error, small: true, attributes: ['id' => 'ttag-sync-status', 'role' => 'alert']))
            ->withHeader('HX-Retarget', '#ttag-sync-status')
            ->withHeader('HX-Reswap', 'outerHTML');
    }

    /**
     * The settings a form posted, keyed as {@see TagSyncSettingsService::save()} reads them.
     * `filters_present` marks a form that carries the filter rows, so removing the last row
     * saves no filter rather than leaving the saved ones.
     *
     * @return array<string, mixed>
     */
    private static function settingsInput(Request $request): array
    {
        $body = $request->getBodyParams();
        $input = [];
        foreach (self::SETTING_KEYS as $key) {
            if (array_key_exists($key, $body)) {
                $input[$key] = $body[$key];
            }
        }
        if (array_key_exists('filters_present', $body)) {
            $filters = $body['filters'] ?? [];
            $input['filters'] = is_array($filters) ? array_values($filters) : [];
        }

        return $input;
    }

    /** @return list<int> */
    private static function tagIds(TagSyncPlan $plan): array
    {
        $ids = [];
        foreach ($plan->rows as $row) {
            if ($row->tagId !== null) {
                $ids[] = $row->tagId;
            }
        }

        return $ids;
    }

    /**
     * The own-schedule intervals the dialog offers: those at or above the minimum, and the
     * connection's own interval when it is none of them.
     *
     * @return list<int>
     */
    private static function intervals(int $current, int $minimum): array
    {
        $intervals = array_values(array_filter(SettingsRegistry::TITLE_TAG_SYNC_INTERVAL_CHOICES_MINUTES, static fn(int $minutes): bool => $minutes >= $minimum));
        if (!in_array($current, $intervals, true)) {
            $intervals[] = $current;
            sort($intervals);
        }

        return $intervals;
    }

    private static function origin(Request $request): string
    {
        return $request->getStringInput('from') === 'mode' ? 'mode' : 'settings';
    }

    private static function show(string $show): string
    {
        return array_key_exists($show, TagSyncDialogPresenter::SHOWS) ? $show : 'all';
    }

}
