<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * What one file's SubFixer run produced, for a caller that wants the result rather
 * than a side effect on disk.
 *
 * {@see SubFixerRunner::fixFile()} returns it. A task has to decide whether anything changed,
 * install the bytes through its own path, and put the findings in a job log.
 *
 * Plain data: strings, ints and an array, with no pipeline objects. A task has no business
 * holding a {@see FixReportCollector} or a {@see SubFixerStats}, so the pipeline's
 * internals cannot leak into a caller and be mutated after the run.
 * `NoNewOfInjectableClassRule` also forbids `new`-ing a class with class-typed constructor
 * dependencies outside a factory.
 */
final readonly class SubFixerFileOutcome
{
    /**
     * @param string $srtText The finished SRT, as the caller installs it.
     * @param array<string, string> $reportSections This file's non-empty findings, as
     *                        `title => body`. See {@see FixReportCollector::sections()}.
     * @param int $newTotalLines Cue count of `$srtText`. The caller passes it to
     *                        {@see CueLossGuard} before it installs the text.
     * @param string $console The scrolling transcript. It is large and mostly debug output,
     *                        because {@see ConsoleReportPrinter::printPregReplace()} has no
     *                        verbosity guard, so every text-changing regex contributes a
     *                        colored diff and a typical file runs to 20 KB. It is returned
     *                        rather than dropped, so ignoring it is the caller's choice.
     * @param FixProvenance $provenance Where each cue of `$srtText` came from and why it
     *                        changed, which the Fix preview reads.
     */
    public function __construct(
        public string $srtText,
        public array $reportSections,
        public int $newTotalLines,
        public string $console,
        public FixProvenance $provenance = new FixProvenance(),
    ) {}
}
