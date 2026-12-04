<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * Accumulates the run's report entries, the findings a plugin wants shown in the job log
 * rather than only in the scrolling console text.
 *
 * The buffers are private and the only way in is an `add*()` call, so a plugin can
 * contribute to a report but cannot corrupt one it does not own.
 *
 * Per-run state, like everything else in the pipeline: one collector per SubFixer run,
 * built by {@see SubFixerPipelineFactory} and handed to the plugins. Never a singleton.
 *
 * The `add*()` methods take a fully-built entry and append it verbatim. They do not format.
 * The eight call sites build their entry with the same shape,
 * `"\n" . trim($echo) . "\n" . <file in dark gray> . "\n\n"`, but not the same bytes:
 * {@see CueTextTransformer} uses `PHP_EOL` where the plugins hardcode `"\n"`, which is
 * identical on the Linux deployment box and different on Windows. Folding that into a
 * shared formatter here would change the Windows output, and no golden covers the
 * unfixable report.
 */
final class FixReportCollector
{
    private string $movedLinesUp = '';
    private string $tooManyCharsBreak = '';
    private string $tooFastCharPerSec = '';
    private string $tooManyCharsForceSplit = '';
    private string $minRatioBreak = '';
    private string $overlapping = '';
    private string $durationTooLong = '';
    private string $unfixable = '';

    public function addMovedLinesUp(string $entry): void
    {
        $this->movedLinesUp .= $entry;
    }

    public function addTooManyCharsBreak(string $entry): void
    {
        $this->tooManyCharsBreak .= $entry;
    }

    public function addTooFastCharPerSec(string $entry): void
    {
        $this->tooFastCharPerSec .= $entry;
    }

    public function addTooManyCharsForceSplit(string $entry): void
    {
        $this->tooManyCharsForceSplit .= $entry;
    }

    public function addMinRatioBreak(string $entry): void
    {
        $this->minRatioBreak .= $entry;
    }

    public function addOverlapping(string $entry): void
    {
        $this->overlapping .= $entry;
    }

    public function addDurationTooLong(string $entry): void
    {
        $this->durationTooLong .= $entry;
    }

    public function addUnfixable(string $entry): void
    {
        $this->unfixable .= $entry;
    }

    /**
     * The non-empty findings, as plain `title => body` pairs.
     *
     * The FixSubtitleFiles task puts these in the job's per-file log, in this order.
     *
     * @return array<string, string>
     */
    public function sections(): array
    {
        $all = [
            'Duration Too Long'           => $this->durationTooLong,
            'Overlapping'                 => $this->overlapping,
            'Too Unbalanced'              => $this->minRatioBreak,
            'Too Many Characters'         => $this->tooManyCharsForceSplit,
            'Too Many Characters In Break' => $this->tooManyCharsBreak,
            'Too Fast'                    => $this->tooFastCharPerSec,
            'Moved Lines Up'              => $this->movedLinesUp,
            'Unfixable'                   => $this->unfixable,
        ];

        return array_filter($all, static fn(string $body): bool => trim($body) !== '');
    }
}
