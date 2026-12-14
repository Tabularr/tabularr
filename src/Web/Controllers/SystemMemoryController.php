<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Diagnostics\AppMemorySnapshot;
use App\Core\Diagnostics\FrankenPhpRuntime;
use App\Core\Diagnostics\MemoryComposition;
use App\Core\Diagnostics\MemoryCompositionProbe;
use App\Core\Diagnostics\MemoryMetric;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Diagnostics\RunnerReleaseRequest;
use App\Core\Logging\LogCategory;
use App\Core\Logging\Logger;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;

/**
 * The topbar memory widget, its JSON snapshot and the release its button posts, all behind
 * the browser session.
 *
 * {@see SystemMemoryApiController} is the bearer-token release the idle auto-release calls.
 */
final class SystemMemoryController
{
    public function __construct(
        private readonly AppMemoryProbe         $appMemoryProbe,
        private readonly MemoryCompositionProbe $memoryCompositionProbe,
        private readonly MemoryReclaimer        $memoryReclaimer,
        private readonly RunnerReleaseRequest   $runnerReleaseRequest,
        private readonly ByteFormatter          $byteFormatter,
        private readonly ViewRenderer           $viewRenderer,
        private readonly Config                 $config,
        private readonly Logger                 $logger,
    ) {}

    /**
     * The collapsed chip's figure, fetched once the page has painted.
     *
     * {@see AppMemoryProbe::snapshot()} rather than the cached-only reading, because this
     * request is the one that asked for the figure. The layout cannot take the reading,
     * which costs a PowerShell spawn on Windows, measured at 1,450 ms inside the installed
     * app on 2026-09-20.
     */
    public function memSummaryPartial(Request $request): Response
    {
        $snapshot = $this->appMemoryProbe->snapshot();

        return Response::html($this->viewRenderer->render('partials/mem-summary.php', [
            'memSummary' => $this->byteFormatter->formatCompact($snapshot->totalBytes),
            'memTitle'   => sprintf('Tabularr memory across %s', CountFormatter::withNoun($snapshot->processCount(), 'process', 'processes')),
            // No hx-trigger on the swapped-in element: it would fire on arrival and ask
            // again forever. The next navigation renders the layout afresh and re-arms it.
            'memLazy'    => false,
        ]));
    }

    /**
     * The widget's detail panel: the app's memory across every one of its processes.
     *
     * `memory_get_usage()` reports one PHP process's emalloc arena, which is neither the
     * app's total nor a stable per-tier figure. Task workers, the scheduler and the watcher
     * are separate processes and are the ones that reach gigabytes, and the four FrankenPHP
     * workers each have their own arena, so consecutive polls land on different ones.
     * {@see AppMemoryProbe} reads the OS instead, and the arena is kept below as a labeled
     * reference value.
     */
    public function memWidgetPanelPartial(Request $request): Response
    {
        $snapshot = $this->appMemoryProbe->snapshot();

        $html = $this->viewRenderer->render('partials/mem-widget-panel.php', [
            'snapshot'                  => $snapshot,
            'composition'               => $this->composeIfEnabled($snapshot),
            // It is passed separately so the panel can tell a setting that is off from one
            // that is on and unavailable here. Otherwise enabling it on a box without /proc
            // looks like the setting did not save.
            'breakdown_on'              => $this->config->settingBool('general.memory_breakdown'),
            'byteFormatter'             => $this->byteFormatter,
            'php_version'               => PHP_VERSION,
            'sqlite_version'            => \SQLite3::version()['versionString'] ?? 'unknown',
            'worker_mode'               => FrankenPhpRuntime::isWorkerMode(),
            // The panel's auto-release toggle is the setting the General settings page
            // shows. The minutes ride along only for the toggle's title tooltip.
            'auto_release_enabled'      => $this->config->settingBool('memory.auto_release_enabled'),
            'auto_release_idle_minutes' => $this->config->settingInt('memory.auto_release_idle_minutes'),
        ]);

        return Response::html($html);
    }

    /**
     * The web process's memory broken into named slices, or null when the
     * `general.memory_breakdown` preference is off.
     *
     * Gated because it is not free: it reads opcache statistics and issues two
     * PRAGMAs on the library connection, on a partial the widget re-fetches every
     * time the panel is opened. Also null when the snapshot has no process figure to
     * apportion, because an arena-only reading apportions the PHP heap against itself.
     * That is the test rather than a check for Linux. Windows reports a real working set
     * through {@see \App\Core\Diagnostics\WindowsProcessTable}, and it decomposes as
     * legitimately as a PSS reading does, with a larger unattributed remainder, because
     * there are no smaps to name the mappings.
     */
    private function composeIfEnabled(AppMemorySnapshot $snapshot): ?MemoryComposition
    {
        if (!$this->config->settingBool('general.memory_breakdown')) {
            return null;
        }

        $web = $snapshot->web();
        if ($web === null || $snapshot->metric === MemoryMetric::PhpArena) {
            return null;
        }

        return $this->memoryCompositionProbe->compose($web);
    }

    /**
     * `GET /ui/system/memory` returns the app-wide snapshot the widget shows, as JSON,
     * for scripted checks and for reading memory off a box without a browser.
     *
     * `php_arena_bytes` is reported alongside the total and labeled as this process only.
     * It is the figure a reader is most likely to expect, and keeping it visible makes the
     * difference between the two plain.
     */
    public function memoryJson(Request $request): Response
    {
        $snapshot = $this->appMemoryProbe->snapshot();
        $web = $snapshot->web();
        $composition = $this->composeIfEnabled($snapshot);

        return Response::json([
            'breakdown'                       => $composition === null ? null : [
                'process_bytes' => $composition->processBytes,
                'multi_worker'  => $composition->isMultiWorker,
                'components'    => array_map(
                    fn($component): array => [
                        'label'     => $component->label,
                        'bytes'     => $component->bytes,
                        'formatted' => $this->byteFormatter->format($component->bytes),
                        'kind'      => $component->kind->value,
                        'percent'   => $component->percentOf($composition->processBytes),
                        'note'      => $component->note,
                    ],
                    $composition->components,
                ),
                // This is smaps detail for hunting the anonymous remainder without shell
                // access to the box. It carries sizes and classifications and no addresses,
                // because this endpoint is unauthenticated and addresses are the ASLR
                // layout.
                'mappings'      => $composition->mappings === null ? null : [
                    'shared_memory_bytes' => $composition->mappings->sharedMemoryBytes,
                    'largest'             => array_map(
                        fn(array $entry): array => [
                            'kind'      => $entry['kind'],
                            'file'      => $entry['file'],
                            'size'      => $entry['size'],
                            'pss'       => $entry['pss'],
                            'formatted' => $this->byteFormatter->format($entry['pss']),
                        ],
                        $composition->mappings->largest,
                    ),
                ],
            ],
            'ok'                              => true,
            'total_bytes'                     => $snapshot->totalBytes,
            'total'                           => $this->byteFormatter->format($snapshot->totalBytes),
            'metric'                          => $snapshot->metric->value,
            'metric_label'                    => $snapshot->metric->label(),
            'metric_caveat'                   => $snapshot->metric->caveat(),
            'process_count'                   => $snapshot->processCount(),
            'processes'                       => array_map(
                fn($process): array => [
                    'pid'                         => $process->pid,
                    'role'                        => $process->role->value,
                    'role_label'                  => $process->role->label(),
                    'detail'                      => $process->detail,
                    'bytes'                       => $process->bytes,
                    'formatted'                   => $this->byteFormatter->format($process->bytes),
                    'metric'                      => $process->metric->value,
                    'limit_bytes'                 => $process->limitBytes,
                    'arena_bytes'                 => $process->arenaBytes,
                    'arena_peak_bytes'            => $process->arenaPeakBytes,
                    // Percent of memory_limit reached by the arena, which is the only
                    // thing that limit governs. It is not bytes over limit. See
                    // ProcessMemory.
                    'arena_peak_percent_of_limit' => $process->arenaPeakPercentOfLimit(),
                ],
                $snapshot->processes,
            ),
            'web_limit_bytes'                 => $web?->limitBytes,
            'web_arena_peak_percent_of_limit' => $web?->arenaPeakPercentOfLimit(),
            'php_arena_bytes'                 => memory_get_usage(true),
            'php_peak_bytes'                  => memory_get_peak_usage(true),
            'php_version'                     => PHP_VERSION,
            'worker_mode'                     => FrankenPhpRuntime::isWorkerMode(),
        ]);
    }

    /**
     * `POST /ui/system/memory/release` hands this worker's cached memory back to the OS
     * and reports what that recovered.
     *
     * It is a POST rather than a GET because it changes the process's state. A link
     * prefetcher or a crawler fetches a GET, which costs whoever is browsing their warm
     * cache. Nothing calls it on a schedule. See {@see MemoryReclaimer} for why an idle
     * timer cannot work in worker mode.
     *
     * It reaches whichever worker serves the request. On a multi-worker deployment
     * the response says so, so a caller can decide whether to repeat it rather than
     * being told a partial release was the whole story. It also asks the background runner,
     * a process of its own, to release its cached memory at its next look, through
     * {@see RunnerReleaseRequest}, and the figures here are the worker's alone.
     */
    public function releaseMemoryJson(Request $request): Response
    {
        $this->runnerReleaseRequest->ask();
        $result = $this->memoryReclaimer->reclaim();

        $this->logger->info('Memory release freed ' . $this->byteFormatter->format($result->freedBytes()) . '.', LogCategory::forClass(self::class));

        return Response::json([
            'ok'                   => $result->sqliteReleased,
            'measured'             => $result->wasMeasured(),
            'metric'               => $result->metric?->value,
            'before_bytes'         => $result->beforeBytes,
            'before'               => $result->beforeBytes === null ? null : $this->byteFormatter->format($result->beforeBytes),
            'after_bytes'          => $result->afterBytes,
            'after'                => $result->afterBytes === null ? null : $this->byteFormatter->format($result->afterBytes),
            'freed_bytes'          => $result->freedBytes(),
            'freed'                => $this->byteFormatter->format($result->freedBytes()),
            'php_cycles_collected' => $result->phpCyclesCollected,
            // malloc_trim's own answer: true/false from glibc, null when no trim
            // could run here, with the reason beside it. See AllocatorTrimmer.
            'allocator_trimmed'    => $result->allocatorTrimmed,
            'allocator_trim_gap'   => $result->trimGap?->value,
            'note'                 => $result->note(),
            // One request reaches one worker; the caller needs this to know whether
            // the figure above is the whole process or a fraction of it.
            'worker_mode'          => FrankenPhpRuntime::isWorkerMode(),
        ]);
    }
}
