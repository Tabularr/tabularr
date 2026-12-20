<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * Factory for SrtLine instances.
 *
 * SubFixerOptions, ConsoleReportPrinter and SubFixerTextTools are supplied by
 * {@see SubFixerPipelineFactory}, because they are per-run rather than container
 * singletons. SrtFile is passed at call time, since it varies per subtitle file.
 */
class SrtLineFactory
{
    public function __construct(
        private readonly SubFixerOptions    $config,
        private readonly ConsoleReportPrinter $printer,
        private readonly SubFixerTextTools  $utils,
        private readonly CueAnalyzer        $analyzer,
        private readonly CueTextTransformer $transformer,
        private readonly FixRecordPool      $records = new FixRecordPool(),
    ) {}

    /**
     * Builds a line from one parsed SRT cue, fully initialized.
     *
     * This is the only way a line is created from scratch. The plugins duplicate an
     * existing line with `clone` instead.
     *
     * @param SrtFile $srtFile
     * @param int $key
     * @param int $index
     * @param string $txtStart
     * @param string $txtEnd
     * @param int $start
     * @param int $end
     * @param string $text
     * @return SrtLine
     */
    public function createFromCue(
        SrtFile $srtFile,
        int     $key,
        int     $index,
        string  $txtStart,
        string  $txtEnd,
        int     $start,
        int     $end,
        string  $text,
    ): SrtLine {
        return new SrtLine(
            config: $this->config,
            printer: $this->printer,
            srtFile: $srtFile,
            utils: $this->utils,
            analyzer: $this->analyzer,
            transformer: $this->transformer,
            key: $key,
            index: $index,
            txtStart: $txtStart,
            txtEnd: $txtEnd,
            start: $start,
            end: $end,
            text: $text,
            records: $this->records,
        );
    }
}
