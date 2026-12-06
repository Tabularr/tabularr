<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Calibration\CalibrationOutcome;
use App\MetadataProvider\Calibration\CalibrationRunRepository;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\MatcherCalibrationSystemTask;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\StatusCallout;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;

/**
 * The developer-only results page of Matcher Calibration and its rescore action.
 *
 * Both answer the router's 404 unless `development_mode` is on, as every developer surface
 * does. The page shows one run: its totals per name style and kind, the outcome curve, each
 * signal alone, the causes of its misses and its results, wrong accepts first.
 */
final class MatcherCalibrationController
{
    /** Runs the page lists to choose from. */
    private const int RUNS_LISTED = 30;

    public function __construct(
        private readonly CalibrationRunRepository $runs,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ViewRenderer $viewRenderer,
        private readonly CsrfService $csrfService,
        private readonly MercureSettings $mercureSettings,
        private readonly Config $config,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    public function page(Request $request): Response
    {
        if (!$this->config->fileSettingBool('development_mode')) {
            return $this->missing($request);
        }

        $runs = $this->runs->latest(self::RUNS_LISTED)->log($this->resultHandler, __METHOD__);
        $runList = $runs->isSuccess() ? $runs->getValue() : [];
        $runId = $request->getIntQuery('run', $runList === [] ? 0 : $runList[0]->id);
        $run = $runId > 0 ? $this->runs->run($runId)->log($this->resultHandler, __METHOD__) : null;
        $selected = $run !== null && $run->isSuccess() ? $run->getValue() : null;

        $outcome = CalibrationOutcome::tryFrom($request->getStringQuery('outcome')) ?? CalibrationOutcome::AcceptedWrong;
        $style = $request->getStringQuery('style');
        $kind = $request->getStringQuery('kind');
        $page = max(1, $request->getIntQuery('page', 1));
        $results = [];
        if ($selected !== null) {
            $rows = $this->runs->page($selected->id, $outcome, $style, $kind, ($page - 1) * SettingsRegistry::METADATA_PROVIDER_CALIBRATION_PAGE_ROWS, SettingsRegistry::METADATA_PROVIDER_CALIBRATION_PAGE_ROWS)
                ->log($this->resultHandler, __METHOD__);
            $results = $rows->isSuccess() ? $rows->getValue() : [];
        }

        $csrfToken = $this->csrfService->ensureSessionToken();
        $content = $this->viewRenderer->render('pages/developer/matcher-calibration.php', [
            'runs'     => $runList,
            'run'      => $selected,
            'results'  => $results,
            'outcome'  => $outcome,
            'style'    => $style,
            'kind'     => $kind,
            'page'     => $page,
            'rescored'  => $request->getBoolQuery('rescored', false),
            'csrfToken' => $csrfToken,
        ]);

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'   => 'Matcher Calibration',
            'activeNav'   => 'developer',
            'contentHtml' => $content,
            'csrfToken'   => $csrfToken,
            'mercureUrl'  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]));
    }

    /** Queues a rescore of one run from its recorded answers, then returns to the run. */
    public function rescore(Request $request): Response
    {
        if (!$this->config->fileSettingBool('development_mode')) {
            return $this->missing($request);
        }
        $runId = $request->getRouteId() ?? 0;
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(MatcherCalibrationSystemTask::class),
            'options'        => ['rescore_run' => $runId],
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailure()) {
            $this->logger->warning('A calibration rescore could not be queued run=' . $runId . ' error=' . $launched->getMessage(), LogCategory::forClass(self::class));
        }

        return Response::redirect('/settings/developer/matcher-calibration?run=' . $runId . '&rescored=1', 303);
    }

    /** The router's own 404, because the page does not exist without development_mode. */
    private function missing(Request $request): Response
    {
        $this->logger->notice('Developer surface requested while development_mode is off path=' . LogText::path($request->getPath()), LogCategory::forClass(self::class));
        if ($request->wantsJson()) {
            return Response::json(['ok' => false, 'error' => 'Route not found'], 404);
        }

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'   => 'Not Found',
            'activeNav'   => 'none',
            'contentHtml' => StatusCallout::error('Route not found.'),
            'csrfToken'   => $this->csrfService->ensureSessionToken(),
            'mercureUrl'  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]), 404);
    }
}
