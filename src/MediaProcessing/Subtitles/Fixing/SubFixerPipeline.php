<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * One SubFixer run's object graph, built by {@see SubFixerPipelineFactory}.
 *
 * Every collaborator SubFixer has is per-run rather than a container singleton.
 * {@see PluginInterface} mandates
 * `__construct(SubFixerOptions, ConsoleReportPrinter, FixReportCollector,
 * SubFixerTextTools, SrtLineFactory)`, so each of the 16 plugins is constructed with the
 * run's options and its mutable report collector. {@see PluginRegistry} builds those
 * plugins, and {@see FixReportCollector} accumulates the run's report entries. None of them
 * can be shared across runs.
 *
 * The run's graph is bundled here and kept in a local variable of {@see SubFixerRunner},
 * which is what keeps the runner safe to hold as a memoized singleton.
 *
 * The properties are readonly references rather than deep immutability, and `reports`
 * changes throughout a run. The counts and the finished SRT text are per-file, and live on
 * {@see SrtFile::$fileStats} and {@see SrtFile::$srtText}.
 */
final readonly class SubFixerPipeline
{
    public function __construct(
        public SubFixerOptions      $options,
        public SubFixerTextTools    $textTools,
        public ConsoleReportPrinter $printer,
        public FixReportCollector   $reports,
        public SrtFinalizer         $finalizer,
        public SrtLineFactory       $srtLineFactory,
        public PluginRegistry        $pluginManager,
    ) {}
}
