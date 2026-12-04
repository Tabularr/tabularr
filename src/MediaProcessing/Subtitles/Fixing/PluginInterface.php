<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * One step of the fix pipeline.
 *
 * The constructor signature is mandated so {@see PluginRegistry} can build any plugin
 * uniformly, which is also why every plugin is handed the full set of collaborators and
 * most ignore some of them. Only 3 of the 16 write to the report collector, and none keeps
 * the line factory. That is the price of the uniform construction.
 *
 * Everything here is per-run. The printer and the report collector belong to one SubFixer
 * run, so no plugin can be a container singleton and none may outlive the run that built
 * it.
 */
interface PluginInterface
{
    public function __construct(
        SubFixerOptions $config,
        ConsoleReportPrinter $printer,
        FixReportCollector $reports,
        SubFixerTextTools $utils,
        SrtLineFactory $srtLineFactory,
    );

    public function newFileInit(SrtFile $srtFile, SubFixerStats $stats): void;

    /** @param array<string, mixed> $options */
    public function run(array $options = []): void;
}
